<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Exception\CsvFormatError;
use EnrolmentSync\Exception\FileError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const string HEADER
        = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
        $this->files = [];
    }

    public function testReadsFieldsByColumnName(): void
    {
        [$record] = $this->read(self::HEADER . "\na@b.co,Ana,Silva,CS101,student,s,e,active,u\n");

        self::assertSame(1, $record->line);
        self::assertSame(2, $record->fileLine);
        self::assertSame('a@b.co', $record->fields['email']);
        self::assertSame('u', $record->fields['source_updated_at']);
    }

    public function testColumnOrderIsFreeAndUnknownColumnsStayInTheRawCells(): void
    {
        [$record] = $this->read(
            "notes,source_updated_at,status,ends_at,starts_at,role,course_code,last_name,first_name,email\n"
            . "hello,u,active,e,s,student,CS101,Silva,Ana,a@b.co\n",
        );

        self::assertSame('Ana', $record->fields['first_name']);
        self::assertArrayNotHasKey('notes', $record->fields);
        self::assertSame('hello', $record->cells[0]);
    }

    public function testHeaderAliasesFromOtherSystemsAreRecognised(): void
    {
        [$record] = $this->read(
            "E-Mail;Given Name;SURNAME;Course ID;Role;Start Date;End Date;Enrolment Status;Last Modified\n"
            . "a@b.co;Ana;Silva;CS101;student;s;e;active;u\n",
        );

        self::assertSame('a@b.co', $record->fields['email']);
        self::assertSame('Ana', $record->fields['first_name']);
        self::assertSame('Silva', $record->fields['last_name']);
        self::assertSame('CS101', $record->fields['course_code']);
        self::assertSame('s', $record->fields['starts_at']);
        self::assertSame('e', $record->fields['ends_at']);
        self::assertSame('active', $record->fields['status']);
        self::assertSame('u', $record->fields['source_updated_at']);
    }

    #[TestWith(['course_id,' . self::HEADER, 'OTHER,a@b.co,Ana,S,C,r,s,e,a,u'])]
    #[TestWith([self::HEADER . ',course_id', 'a@b.co,Ana,S,C,r,s,e,a,u,OTHER'])]
    #[TestWith(['course,course_id,' . self::HEADER, 'OTHER,OTHER,a@b.co,Ana,S,C,r,s,e,a,u'])]
    public function testTheExactColumnNameWinsOverAnAlias(string $header, string $row): void
    {
        [$record] = $this->read("{$header}\n{$row}\n");

        self::assertSame('C', $record->fields['course_code']);
        self::assertContains('OTHER', $record->cells);
    }

    public function testARowOnlyNeedsToReachTheLastRequiredColumn(): void
    {
        $records = $this->read(
            self::HEADER . ",notes\n" . "a@b.co,Ana,S,C,r,s,e,a,u\na@b.co,Ana,S,C,r,s,e,a\n",
        );

        self::assertSame(
            [false, true],
            array_map(static fn (CsvRecord $r): bool => $r->lacksRequiredCells(), $records),
        );
    }

    #[DataProvider('delimiters')]
    public function testDelimiterIsDetected(string $delimiter): void
    {
        [$record] = $this->read(
            str_replace(',', $delimiter, self::HEADER . "\na@b.co,Ana,Silva,CS101,student,s,e,active,u\n"),
        );

        self::assertSame('CS101', $record->fields['course_code']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function delimiters(): iterable
    {
        yield 'comma' => [','];
        yield 'semicolon' => [';'];
        yield 'tab' => ["\t"];
        yield 'pipe' => ['|'];
    }

    public function testAHeaderCellMayHoldALineBreak(): void
    {
        foreach (["\n", "\r"] as $break) {
            [$record] = $this->read(
                "\"Email{$break}address\"," . substr(self::HEADER, strlen('email,')) . "\na@b.co,Ana,S,C,r,s,e,a,u\n",
            );

            self::assertSame('a@b.co', $record->fields['email']);
        }
    }

    public function testExcelSeparatorLineIsSkipped(): void
    {
        [$record] = $this->read(
            "sep=;\r\n" . str_replace(',', ';', self::HEADER) . "\r\na@b.co;Ana;S;C;r;s;e;a;u\r\n",
        );

        self::assertSame('Ana', $record->fields['first_name']);
        self::assertSame(3, $record->fileLine);
    }

    public function testUtf8ByteOrderMarkIsSkipped(): void
    {
        [$record] = $this->read("\xEF\xBB\xBF" . self::HEADER . "\na@b.co,Zoë,S,C,r,s,e,a,u\n");

        self::assertSame('a@b.co', $record->fields['email']);
        self::assertSame('Zoë', $record->fields['first_name']);
    }

    #[DataProvider('utf16')]
    public function testUtf16IsConverted(string $mark, string $encoding): void
    {
        // Large enough for several chunks, with surrogate pairs at varying offsets.
        $text = self::HEADER . "\r\n";
        for ($i = 0; $i < 4000; $i++) {
            $text .= "a{$i}@b.co,Zoë 😀,S" . str_repeat('x', $i % 3) . ",C,r,s,e,a,u\r\n";
        }

        $records = $this->read($mark . mb_convert_encoding($text, $encoding, 'UTF-8'));

        self::assertCount(4000, $records);
        self::assertSame(['Zoë 😀'], array_values(array_unique(
            array_map(static fn (CsvRecord $r): string => $r->fields['first_name'], $records),
        )));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function utf16(): iterable
    {
        yield 'little endian' => ["\xFF\xFE", 'UTF-16LE'];
        yield 'big endian' => ["\xFE\xFF", 'UTF-16BE'];
    }

    public function testAMalformedUtf16CharacterDoesNotLoseTheRowsAfterIt(): void
    {
        $encode = static fn (string $text): string => mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $row = "a@b.co,Ana,S,C,r,s,e,a,u\n";

        $records = $this->read(
            "\xFF\xFE" . $encode(self::HEADER . "\nx@b.co,") . "\x00\xD8" . $encode(",S,C,r,s,e,a,u\n" . $row . $row),
        );

        self::assertCount(3, $records);
        self::assertSame('Ana', $records[2]->fields['first_name']);
    }

    public function testWindows1252CellsAreConvertedWithoutTouchingUtf8Ones(): void
    {
        $records = $this->read(
            self::HEADER . "\na@b.co,Zo\xEB,O\x92Brien,C,r,s,e,a,u\nb@b.co,Zoë,S,C,r,s,e,a,u\n",
        );

        self::assertSame('Zoë', $records[0]->fields['first_name']);
        self::assertSame('O’Brien', $records[0]->fields['last_name']);
        self::assertSame('Zoë', $records[1]->fields['first_name']);
    }

    public function testQuotedFieldsMayHoldDelimitersQuotesAndNewlines(): void
    {
        $records = $this->read(
            self::HEADER . ",notes\n"
            . "a@b.co,\"Ana \"\"Nan\"\"\",\"Silva, Jr\",C,r,s,e,a,u,\"one\ntwo\r\nthree\"\n"
            . "b@b.co,Ben,S,C,r,s,e,a,u,\n",
        );

        self::assertSame('Ana "Nan"', $records[0]->fields['first_name']);
        self::assertSame('Silva, Jr', $records[0]->fields['last_name']);
        self::assertSame("one\ntwo\r\nthree", $records[0]->cells[9]);
        self::assertSame([1, 2, 3], [$records[0]->line, $records[0]->fileLine, $records[0]->physicalLines]);
        self::assertSame([2, 5, 1], [$records[1]->line, $records[1]->fileLine, $records[1]->physicalLines]);
    }

    public function testAQuoteInsideAnUnquotedFieldIsAnOrdinaryCharacter(): void
    {
        $records = $this->read(self::HEADER . "\na@b.co,Ana \"Nan,S,C,r,s,e,a,u\nb@b.co,Ben,S,C,r,s,e,a,u\n");

        self::assertCount(2, $records);
        self::assertSame('Ana "Nan', $records[0]->fields['first_name']);
    }

    public function testBackslashBeforeAQuoteIsNotAnEscape(): void
    {
        [$record] = $this->read(self::HEADER . "\na@b.co,\"Ana\\\",S,C,r,s,e,a,u\n");

        self::assertSame('Ana\\', $record->fields['first_name']);
        self::assertSame('S', $record->fields['last_name']);
    }

    public function testBlankRecordsAreIgnoredAndNotCounted(): void
    {
        $records = $this->read(
            "\n" . self::HEADER . "\n\na@b.co,Ana,S,C,r,s,e,a,u\n,,,,,,,,\n  \nb@b.co,Ben,S,C,r,s,e,a,u\n\n",
        );

        self::assertSame([1, 2], array_map(static fn (CsvRecord $r): int => $r->line, $records));
        self::assertSame([4, 7], array_map(static fn (CsvRecord $r): int => $r->fileLine, $records));
    }

    public function testOldMacLineEndings(): void
    {
        $records = $this->read(self::HEADER . "\ra@b.co,Ana,S,C,r,s,e,a,u\rb@b.co,Ben,S,C,r,s,e,a,u");

        self::assertCount(2, $records);
        self::assertSame('Ben', $records[1]->fields['first_name']);
        self::assertSame('u', $records[1]->fields['source_updated_at']);
    }

    public function testLastLineMayLackANewline(): void
    {
        self::assertCount(1, $this->read(self::HEADER . "\na@b.co,Ana,S,C,r,s,e,a,u"));
    }

    public function testCellCountMismatches(): void
    {
        $records = $this->read(
            self::HEADER . "\na@b.co,Ana\na@b.co,Ana,S,C,r,s,e,a,u,extra\na@b.co,Ana,S,C,r,s,e,a,u,,\n",
        );

        self::assertTrue($records[0]->hasTooFewCells());
        self::assertSame('', $records[0]->fields['role']);
        self::assertTrue($records[1]->hasTooManyCells());
        self::assertFalse($records[2]->hasTooManyCells());
    }

    public function testRowsJoinedByAStrayQuoteAreRecognised(): void
    {
        $records = $this->read(
            self::HEADER . "\n"
            . "a@b.co,\"Ana,S,C,r,s,e,a,u\nb@b.co,Ben,S,C,r,s,e,a,u\nc@b.co,\"Cy\",S,C,r,s,e,a,u\n"
            . "d@b.co,\"Dee\nAnn\" ,S,C,r,s,e,a,u\n"
            . "e@b.co,\"Eve\"x,S,C,r,s,e,a,u\n",
        );

        // The joined record has the right number of cells, so only the text after the quote gives it away.
        self::assertCount(9, $records[0]->cells);
        self::assertSame(
            [true, false, false],
            array_map(static fn (CsvRecord $r): bool => $r->looksLikeJoinedRows(), $records),
        );
    }

    /**
     * @param list<bool> $joined
     */
    #[DataProvider('multiLineRecords')]
    public function testASwallowedRowIsToldFromAMultiLineNote(string $contents, array $joined): void
    {
        self::assertSame(
            $joined,
            array_map(static fn (CsvRecord $r): bool => $r->looksLikeJoinedRows(), $this->read($contents)),
        );
    }

    /**
     * @return iterable<string, array{string, list<bool>}>
     */
    public static function multiLineRecords(): iterable
    {
        $row = static fn (string $email): string => "{$email},Ana,S,C,r,s,e,a,u";
        $notesLast = self::HEADER . ",notes\n";
        $notesFirst = 'notes,' . self::HEADER . "\n";

        yield 'quote closing at the end of a later row' => [
            $notesLast . $row('f1@b.co') . ",\"see note\n" . $row('f2@b.co') . ",\n"
                . $row('f3@b.co') . ",5\"\n" . $row('f4@b.co') . ",\n",
            [true, false],
        ];
        yield 'quote closing in the first column of the next row' => [
            $notesFirst . '"see,' . $row('f1@b.co') . "\n5\"," . $row('f2@b.co') . "\n",
            [true],
        ];
        yield 'quote closing in a middle column of the next row' => [
            self::HEADER . "\nf1@b.co,\"Ana,S,C,r,s,e,a,u\nf2@b.co,Ben\",S,C,r,s,e,a,u\n",
            [true],
        ];
        yield 'note with a few commas' => [
            $notesLast . $row('f1@b.co') . ",\"first, second\nthird, fourth, fifth\"\n" . $row('f2@b.co') . ",\n",
            [false, false],
        ];
        yield 'long note with commas on every line' => [
            $notesLast . $row('f1@b.co') . ',"' . str_repeat("one, two, three\n", 10) . "\"\n",
            [false],
        ];
        // The last line of the note also holds the rest of the row, with all its commas.
        yield 'note before the other columns' => [
            $notesFirst . "\"first, second\nthird, fourth\"," . $row('f1@b.co') . "\n," . $row('f2@b.co') . "\n",
            [false, false],
        ];
    }

    public function testNulBytesAreDropped(): void
    {
        [$record] = $this->read(self::HEADER . "\na@b.co,A\0na,S,C,r,s,e,a,u\n");

        self::assertSame('Ana', $record->cells[1]);
    }

    #[DataProvider('unreadableFiles')]
    public function testFilesThatCannotBeParsedAreRejectedAsAWhole(string $contents, string $message): void
    {
        $this->expectException(CsvFormatError::class);
        $this->expectExceptionMessage($message);

        $this->read($contents);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableFiles(): iterable
    {
        yield 'missing columns' => [
            "email,first_name,last_name,course_code,starts_at,ends_at,source_updated_at\n",
            'missing required columns: role, status',
        ];
        yield 'one missing column' => [
            str_replace(',role', '', self::HEADER) . "\n",
            'missing required column: role',
        ];
        yield 'no header' => ["a@b.co,Ana,S,CS101,student,s,e,active,u\n", 'missing required columns'];
        yield 'two columns for one field' => [
            self::HEADER . ",Email\n",
            'two columns for email: "email" and "Email"',
        ];
        yield 'two exact names' => [
            self::HEADER . ",Course Code\n",
            'two columns for course_code: "course_code" and "Course Code"',
        ];
        yield 'two aliases without the exact name' => [
            str_replace('course_code', 'course,course_id', self::HEADER) . "\n",
            'two columns for course_code: "course" and "course_id"',
        ];
        yield 'only blank lines' => ["\n\n  \n", 'no header line'];
        yield 'quote never closed' => [
            self::HEADER . "\na@b.co,Ana,S,C,r,s,e,a,u\nb@b.co,\"Ben,S,C,r,s,e,a,u\nc@b.co,Cy,S,C,r,s,e,a,u\n",
            'starting on line 3 is never closed',
        ];
        yield 'quote swallowing a large file' => [
            self::HEADER . "\nb@b.co,\"Ben,S\n" . str_repeat("c@b.co,Cy,S,C,r,s,e,a,u\n", 60_000),
            'starting on line 2 is never closed',
        ];
        foreach (['UTF-16LE', 'UTF-16BE'] as $encoding) {
            yield "{$encoding} without a byte order mark" => [
                mb_convert_encoding(
                    self::HEADER . "\r\na@b.co,Māia,Nguyễn,C,r,s,e,a,u\r\n",
                    $encoding,
                    'UTF-8',
                ),
                'the file looks like UTF-16 without a byte order mark: export it as UTF-8',
            ];
        }
        $joined = 'the header on line 1 looks joined with the row after it';
        yield 'header with a quote that swallows a row' => [
            self::HEADER . ",\"notes\na@b.co,Ana,S,C,r,s,e,a,u,5\"\nb@b.co,Ben,S,C,r,s,e,a,u,\n",
            $joined,
        ];
        yield 'header followed by a lone carriage return' => [
            self::HEADER . ",notes\ra@b.co,Ana,S,C,r,s,e,a,u,\nb@b.co,Ben,S,C,r,s,e,a,u,\n",
            $joined,
        ];
        yield 'header without a line break at its end' => [
            self::HEADER . ",notesa@b.co,Ana,S,C,r,s,e,a,u,\nb@b.co,Ben,S,C,r,s,e,a,u,\n",
            $joined,
        ];
        yield 'endless line' => [self::HEADER . "\n" . str_repeat('x', 1_100_000), 'line 2 is longer than 1 MB'];
    }

    public function testAHeaderWithManyUnknownColumnsIsNotTakenForAJoinedRow(): void
    {
        $path = $this->file(self::HEADER . ",x1,x2,x3,x4,x5,x6,x7,x8,x9,x10\na@b.co,Ana,S,C,r,s,e,a,u\n");

        self::assertSame(19, CsvReader::open($path)->header->width());
    }

    public function testFileProblemsAreNamed(): void
    {
        $missing = sys_get_temp_dir() . '/no-such-file.csv';
        self::assertSame("file not found: {$missing}", $this->openError($missing));
        self::assertStringContainsString('is a directory', $this->openError(sys_get_temp_dir()));
        self::assertStringContainsString('is empty', $this->openError($this->file('')));
        self::assertStringContainsString('is not a regular file', $this->openError('/dev/null'));
    }

    public function testUnreadableFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read every file');
        }
        $path = $this->file(self::HEADER);
        chmod($path, 0000);

        self::assertStringContainsString('check the file permissions', $this->openError($path));
    }

    public function testSha256IsThatOfTheFile(): void
    {
        $path = $this->file("\xEF\xBB\xBF" . self::HEADER . "\n");

        self::assertSame(hash_file('sha256', $path), CsvReader::open($path)->sha256);
    }

    private function openError(string $path): string
    {
        try {
            CsvReader::open($path);
        } catch (FileError $e) {
            return $e->getMessage();
        }

        self::fail("{$path} should have been refused");
    }

    /**
     * @return list<CsvRecord>
     */
    private function read(string $contents): array
    {
        return iterator_to_array(CsvReader::open($this->file($contents))->records(), false);
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv-');
        self::assertIsString($path);
        $this->files[] = $path;
        file_put_contents($path, $contents);

        return $path;
    }
}
