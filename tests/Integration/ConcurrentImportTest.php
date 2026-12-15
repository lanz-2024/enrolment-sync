<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

/**
 * Real processes importing at the same time.
 */
final class ConcurrentImportTest extends CliTestCase
{
    private const string LOCK = "hashtextextended('enrolment-sync:import', 0)";

    public function testTheSameFileTwiceAtOnceEqualsOneImport(): void
    {
        $file = $this->manyRows('active', '2026-02-01T08:00:00');

        $outputs = $this->importTogether($file, $file);
        $together = $this->storedValues();

        // One of them created everything, the other found nothing left to do.
        $created = array_map(static fn (string $out): int => substr_count($out, '"create"'), $outputs);
        $unchanged = array_map(static fn (string $out): int => substr_count($out, '"unchanged"'), $outputs);
        self::assertEqualsCanonicalizing([500, 0], $created);
        self::assertEqualsCanonicalizing([0, 500], $unchanged);

        $this->useNewSchema();
        $this->sync(['create-schema']);
        $this->apply($file);
        self::assertSame($this->storedValues(), $together);
    }

    public function testTheNewerFileWinsWhicheverRunsFirst(): void
    {
        $this->importTogether(
            $this->manyRows('suspended', '2026-02-02T08:00:00'),
            $this->manyRows('active', '2026-02-01T08:00:00'),
        );

        self::assertSame(
            [['status' => 'suspended', 'n' => 500]],
            $this->query('SELECT status, count(*) AS n FROM enrolments GROUP BY status'),
        );
    }

    /**
     * Holds the import lock until every process is waiting for it, so they really overlap.
     *
     * @return list<string> what each process printed
     */
    private function importTogether(string ...$files): array
    {
        $this->db->beginTransaction();
        $this->db->exec('SELECT pg_advisory_xact_lock(' . self::LOCK . ')');
        $started = [];
        foreach ($files as $file) {
            $started[] = $this->start(['import', '--file', $file, '--format=json']);
        }

        $deadline = microtime(true) + 30;
        do {
            usleep(20_000);
            $waiting = $this->query("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND NOT granted");
        } while ($waiting[0]['n'] < count($files) && microtime(true) < $deadline);
        self::assertSame(count($files), $waiting[0]['n'], 'every process should be waiting for the lock');
        $this->db->commit();

        $outputs = [];
        foreach ($started as $process) {
            [$exitCode, $stdout, $stderr] = $this->finish($process);
            self::assertSame([0, ''], [$exitCode, $stderr]);
            $outputs[] = $stdout;
        }

        return $outputs;
    }

    private function manyRows(string $status, string $updated): string
    {
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            // Opposite orders would deadlock two imports that lock rows as they go.
            $number = $status === 'active' ? $i : 499 - $i;
            $rows[] = self::row(
                email: "user{$number}@example.com",
                course: 'C' . $number % 7,
                status: $status,
                updated: $updated,
            );
        }

        return $this->csv(...$rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function storedValues(): array
    {
        return $this->query('SELECT p.email, p.first_name, p.last_name, e.course_code, e.role, e.starts_at,
                                    e.ends_at, e.status, e.source_updated_at
                             FROM people p JOIN enrolments e USING (email) ORDER BY p.email, e.course_code');
    }
}
