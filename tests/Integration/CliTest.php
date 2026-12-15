<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Cli\Application;

final class CliTest extends CliTestCase
{
    private const string SAMPLE = self::ROOT . '/sample/enrolments_sample.csv';

    /**
     * The expected file was written from the rules in the brief: line 5 has two @ signs, line 10 no
     * last name, and lines 15 and 16 give the same person (once in capitals) two roles in ENG120.
     */
    public function testSampleDryRun(): void
    {
        [$exitCode, $stdout, $stderr] = $this->sync(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        self::assertStringEqualsFile(self::ROOT . '/tests/fixtures/sample_dry_run.json', $stdout);
        self::assertSame(
            0,
            $this->countRows('people') + $this->countRows('enrolments') + $this->countRows('import_runs'),
        );
    }

    public function testSampleImportThenAgain(): void
    {
        [$exitCode, $stdout] = $this->sync(['import', '--file', self::SAMPLE, '--format=json']);
        self::assertSame(0, $exitCode);
        self::assertStringEqualsFile(self::ROOT . '/tests/fixtures/sample_dry_run.json', $stdout);
        self::assertSame(32, $this->countRows('enrolments'));
        $before = $this->databaseState();

        [$exitCode, $stdout] = $this->sync(['import', '--file', self::SAMPLE, '--format=json']);

        self::assertSame(0, $exitCode);
        self::assertSame(32, substr_count($stdout, '"action":"unchanged","reason":"ok"'));
        self::assertSame($before, $this->databaseState());
    }

    public function testSchemaCanBeCreatedAndIsOptionalForADryRun(): void
    {
        $this->useNewSchema();
        $file = $this->csv(self::row());

        [$exitCode, $stdout, $stderr] = $this->sync(['import', '--file', $file, '--dry-run', '--format=json']);
        self::assertSame(0, $exitCode);
        self::assertSame("{\"rows\":[{\"line\":1,\"action\":\"create\",\"reason\":\"ok\"}]}\n", $stdout);
        self::assertStringContainsString('schema not created yet', $stderr);

        [$exitCode, $stdout, $stderr] = $this->sync(['import', '--file', $file]);
        self::assertSame([1, ''], [$exitCode, $stdout]);
        self::assertStringContainsString('run "php bin/sync create-schema" first', $stderr);

        self::assertSame([0, "Schema is ready.\n", ''], $this->sync(['create-schema']));
        self::assertSame([0, "Schema is ready.\n", ''], $this->sync(['create-schema']));
        self::assertSame(0, $this->countRows('enrolments'));
    }

    public function testTextOutputExplainsTheOutcome(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'gone@example.com')));
        $file = $this->csv(self::row(status: 'suspended', updated: '2026-02-01T08:00:00'), self::row(email: 'x'));

        [$exitCode, $stdout] = $this->sync(['import', '--file', $file, '--dry-run']);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('ana@example.com CS101; status: active -> suspended', $stdout);
        self::assertStringContainsString('email "x" is not a valid address', $stdout);
        self::assertStringContainsString(
            "\nWould remove (not in this file):\n  gone@example.com  CS101  student\n",
            $stdout,
        );
        self::assertStringContainsString('2 rows: create 0, update 1, unchanged 0, skip 1, conflict 0', $stdout);
        self::assertStringEndsWith("Rejected rows: 1\nRemovals: 1\nDry run: nothing was written.\n", $stdout);

        [, $stdout] = $this->sync(['import', '--file', $file, '--keep-missing']);
        self::assertStringEndsWith("Removals: 0\nApplied: import run #2\n", $stdout);
    }

    public function testRemovalsAreListedInTextAndCountedBesideJson(): void
    {
        $this->apply($this->csv(
            self::row(),
            self::row(email: 'zed@example.com', role: 'teacher'),
            self::row(email: 'ben@example.com', course: 'B2'),
            self::row(email: 'ben@example.com', course: 'A1'),
        ));
        $file = $this->csv(self::row());
        $json = "{\"rows\":[{\"line\":1,\"action\":\"unchanged\",\"reason\":\"ok\"}]}\n";

        self::assertSame(
            [0, $json, "3 stored enrolments not in this file will be removed\n"],
            $this->sync(['import', '--file', $file, '--dry-run', '--format=json']),
        );
        self::assertSame(4, $this->countRows('enrolments'));

        [$exitCode, $stdout, $stderr] = $this->sync(['import', '--file', $file]);
        self::assertSame([0, ''], [$exitCode, $stderr]);
        self::assertStringContainsString(
            "\nRemoved (not in this file):\n  ben@example.com  A1  student\n"
            . "  ben@example.com  B2  student\n  zed@example.com  CS101  teacher\n",
            $stdout,
        );
        self::assertSame(1, $this->countRows('enrolments'));

        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com')));
        self::assertSame(
            [0, $json, "1 stored enrolment not in this file was removed\n"],
            $this->sync(['import', '--file', $file, '--format=json']),
        );
    }

    public function testAHeaderWithoutRowsIsAnEmptyResult(): void
    {
        [$exitCode, $stdout] = $this->sync(['import', '--file', $this->csv(), '--format=json']);

        self::assertSame([0, "{\"rows\":[]}\n"], [$exitCode, $stdout]);
    }

    public function testWrongUsageExitsWithTwo(): void
    {
        [$exitCode, $stdout, $stderr] = $this->sync(['import', '--file', self::SAMPLE, '--dryrun']);

        self::assertSame([2, ''], [$exitCode, $stdout]);
        self::assertStringContainsString('unknown option "--dryrun"', $stderr);
        self::assertStringContainsString('Usage:', $stderr);
    }

    public function testFailuresExitWithOneAndKeepStdoutEmpty(): void
    {
        $good = $this->csv(self::row());
        $failures = [
            'file not found' => ['/no/such.csv', []],
            'missing required columns' => [$this->file("a,b\n1,2\n"), []],
            'cannot connect to PostgreSQL' => [$good, ['DB_PORT' => '1']],
            'DB_PORT must be a whole number' => [$good, ['DB_PORT' => 'x']],
        ];

        foreach ($failures as $message => [$file, $env]) {
            [$exitCode, $stdout, $stderr] = $this->sync(['import', '--file', $file, '--format=json'], $env);

            self::assertSame([1, ''], [$exitCode, $stdout], $message);
            self::assertStringContainsString($message, $stderr);
            self::assertStringNotContainsString('#0', $stderr, 'no stack traces');
        }
    }

    public function testOutputThatCannotBeWrittenIsAFailure(): void
    {
        $file = $this->csv(self::row());
        $stdout = fopen('php://memory', 'rb');
        $stderr = fopen('php://memory', 'w+b');
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);

        $exitCode = (new Application(getenv(), $stdout, $stderr))->run(['import', '--file', $file]);

        rewind($stderr);
        self::assertSame(1, $exitCode);
        self::assertSame(
            "Error: the output could not be written completely; import run #1 was applied\n",
            stream_get_contents($stderr),
        );
    }
}
