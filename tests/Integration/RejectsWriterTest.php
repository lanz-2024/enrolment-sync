<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\RejectsWriter;
use PHPUnit\Framework\Attributes\DataProvider;

final class RejectsWriterTest extends ImportTestCase
{
    public function testWritesRejectedRowsWithTheirOriginalValues(): void
    {
        $file = $this->file(
            'E-Mail,' . substr(self::HEADER, strlen('email,')) . ",notes\n"
            . self::row(email: 'ok@example.com') . ",fine\n"
            . self::row(email: ' ANA@Example.com ', last: '') . ",\"a, \"\"b\"\"\"\n",
        );

        self::assertSame(
            "\xEF\xBB\xBF"
            . 'line,file_line,reason,message,E-Mail,' . substr(self::HEADER, strlen('email,')) . ",notes\r\n"
            . '2,3,missing_field,"last_name is empty"," ANA@Example.com ",Ana,,CS101,student,'
            . "2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00,\"a, \"\"b\"\"\"\r\n",
            $this->rejects($file),
        );
    }

    public function testACorrectedFileCanBeImportedAgain(): void
    {
        $rejects = $this->rejects($this->csv(self::row(first: 'Māia', last: 'Nguyễn', starts: 'soon')));
        $corrected = $this->file(str_replace(',soon,', ',2026-03-01T09:00:00,', $rejects));

        $this->apply($corrected, keepMissing: true);

        self::assertSame(
            [['first_name' => 'Māia', 'last_name' => 'Nguyễn']],
            $this->query('SELECT first_name, last_name FROM people'),
        );
    }

    public function testFormulasAreNeutralised(): void
    {
        $csv = $this->rejects($this->csv(
            self::row(email: 'x', first: '=HYPERLINK(1)', last: '@SUM', course: '+1', role: '-2'),
        ));

        self::assertStringContainsString("x,'=HYPERLINK(1),'@SUM,'+1,'-2,2026-03-01T09:00:00", $csv);
    }

    /**
     * Excel splits on semicolons in many countries, so a formula can also start in mid-cell. The
     * comma needs no care: cells that contain one are quoted.
     */
    #[DataProvider('hiddenFormulas')]
    public function testFormulasBehindAnotherSeparatorAreNeutralised(string $value, string $expected): void
    {
        $file = $this->file(
            self::HEADER . ",notes\n" . self::row(last: '') . ',"' . str_replace('"', '""', $value) . "\"\n",
        );

        $cells = [];
        foreach (explode("\r\n", $this->rejects($file), 2) as $part) {
            $cells = str_getcsv(rtrim($part, "\r\n"), ',', '"', '');
        }

        self::assertSame($expected, end($cells));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hiddenFormulas(): iterable
    {
        yield 'semicolon' => ['x;=1+1', "x;'=1+1"];
        yield 'semicolon, space and quote' => ['x; "=1+1', "x; \"'=1+1"];
        yield 'pipe' => ['x|@SUM(1)', "x|'@SUM(1)"];
        yield 'tab' => ["x\t-1", "x\t'-1"];
        yield 'new line' => ["x\n=1", "x\n'=1"];
        yield 'leading space' => [' =1', " '=1"];
        yield 'leading tab' => ["\tx", "'\tx"];
        yield 'separators in a row' => ["x;\n;=1", "x;\n;'=1"];
        yield 'full-width sign' => ['＝1+1', "'＝1+1"];
        yield 'harmless text is untouched' => ['a-b; c=d, -e', 'a-b; c=d, -e'];
    }

    /**
     * Processor time rather than elapsed time, so that a busy machine does not fail the test.
     */
    public function testALongRunOfWhiteSpaceIsHandledInLinearTime(): void
    {
        $run = str_repeat("\t", 200_000);
        $file = $this->file(self::HEADER . ",notes\n" . self::row(last: '') . ",\"x{$run}x\"\n");
        $before = self::processorSeconds();

        $csv = $this->rejects($file);

        self::assertLessThan(2, self::processorSeconds() - $before);
        self::assertStringContainsString("x{$run}x", $csv);
    }

    private static function processorSeconds(): float
    {
        $usage = getrusage();
        self::assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000;
    }

    private function rejects(string $file): string
    {
        return $this->service()->preview($file, new ImportOptions(), static function (Plan $plan): string {
            $stream = fopen('php://memory', 'w+b');
            self::assertNotFalse($stream);
            (new RejectsWriter())->write($plan, $stream);
            rewind($stream);

            return (string) stream_get_contents($stream);
        });
    }
}
