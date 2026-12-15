<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/**
 * The size and memory limit the brief asks for.
 */
#[Group('slow')]
final class LargeFileTest extends CliTestCase
{
    private const int ROWS = 200_000;

    public function testTwoHundredThousandRowsWithin128Megabytes(): void
    {
        $file = $this->largeFile();

        foreach (
            [
                'dry run' => [['--dry-run', '--format=json'], '"action":"create"'],
                'import' => [['--format=json'], '"action":"create"'],
                'same import again' => [['--format=json'], '"action":"unchanged"'],
                'text output' => [['--dry-run'], '  unchanged  '],
            ] as $name => [$options, $accepted]
        ) {
            $peakFile = $this->file('');
            $start = microtime(true);
            [$exitCode, $stdout, $stderr] = $this->sync(
                ['import', '--file', $file, ...$options],
                ['PEAK_MEMORY_FILE' => $peakFile],
                [
                    '-d', 'memory_limit=128M',
                    '-d', 'auto_prepend_file=' . self::ROOT . '/tests/fixtures/report_peak_memory.php',
                ],
            );
            $peak = (int) file_get_contents($peakFile) / 1048576;
            fwrite(STDERR, sprintf("\n[200k %s: peak %.1f MB, %.1f s]", $name, $peak, microtime(true) - $start));

            self::assertSame([0, ''], [$exitCode, $stderr], $name);
            self::assertGreaterThan(0, $peak);
            // Far below the limit: memory must not grow with the file.
            self::assertLessThan(32, $peak, $name);
            // One row in a hundred has a bad email and one is a duplicate.
            self::assertSame(self::ROWS / 100 * 98, substr_count($stdout, $accepted), $name);
        }

        self::assertSame(self::ROWS / 100 * 98, $this->countRows('enrolments'));
    }

    private function largeFile(): string
    {
        $path = $this->file('');
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, self::HEADER . "\n");
        for ($i = 0; $i < self::ROWS; $i++) {
            $person = intdiv($i, 2);
            fwrite($handle, match ($i % 100) {
                50 => self::row(email: 'not an address'),
                51 => self::row(email: 'User0@example.com', first: 'Zoë', course: 'C0'),
                default => self::row(email: "User{$person}@example.com", first: 'Zoë', course: 'C' . $i % 2),
            } . "\n");
        }
        fclose($handle);

        return $path;
    }
}
