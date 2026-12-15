<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Import\ValidatedRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private const array VALID = [
        'email' => 'ana@example.com',
        'first_name' => 'Ana',
        'last_name' => 'Silva',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-11-01T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-01T08:00:00',
    ];

    public function testAValidRowIsNormalised(): void
    {
        $row = $this->validate([
            'email' => ' ANA@Example.com ',
            'first_name' => 'ANA',
            'course_code' => 'cs101',
            'role' => 'Student',
            'status' => 'ACTIVE',
        ]);

        self::assertTrue($row->isValid());
        self::assertNull($row->message);
        self::assertSame(
            ['ana@example.com', 'Ana', 'CS101', 'student', 'active'],
            [$row->email, $row->firstName, $row->courseCode, $row->role, $row->status],
        );
        self::assertSame('2026-02-28T20:00:00+00:00', $row->startsAt?->format('c'));
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('problems')]
    public function testProblems(array $fields, Reason $reason, string $message): void
    {
        $row = $this->validate($fields);

        self::assertSame($reason, $row->reason);
        self::assertSame($message, $row->message);
    }

    /**
     * @return iterable<string, array{array<string, string>, Reason, string}>
     */
    public static function problems(): iterable
    {
        $format = 'is not a valid date (expected ISO 8601, for example 2026-03-11T09:00:00)';

        yield 'bad email' => [['email' => 'x'], Reason::InvalidEmail, 'email "x" is not a valid address'];
        yield 'empty email' => [['email' => ' '], Reason::MissingField, 'email is empty'];
        yield 'name of invisible characters' => [
            ['last_name' => "\u{200B}\u{A0}"],
            Reason::MissingField,
            'last_name is empty',
        ];
        yield 'unknown role' => [
            ['role' => 'Lecturer'],
            Reason::MissingField,
            'role "lecturer" is not one of student, teacher, assistant',
        ];
        yield 'unknown status' => [
            ['status' => 'deleted'],
            Reason::MissingField,
            'status "deleted" is not one of active, suspended',
        ];
        yield 'bad date' => [['starts_at' => '11/03/2026'], Reason::BadDate, "starts_at \"11/03/2026\" {$format}"];
        yield 'ends before it starts' => [
            ['ends_at' => '2026-02-01'],
            Reason::EndsBeforeStart,
            'ends_at "2026-02-01" is before starts_at "2026-03-01T09:00:00"',
        ];
        yield 'every problem is listed and the first code in the brief wins' => [
            ['source_updated_at' => 'x', 'ends_at' => '2026-02-01', 'role' => '', 'email' => 'x'],
            Reason::InvalidEmail,
            'role is empty; email "x" is not a valid address; '
                . "source_updated_at \"x\" {$format}; "
                . 'ends_at "2026-02-01" is before starts_at "2026-03-01T09:00:00"',
        ];
        yield 'missing field before bad date' => [
            ['role' => '', 'starts_at' => 'x'],
            Reason::MissingField,
            "role is empty; starts_at \"x\" {$format}",
        ];
    }

    public function testInvisibleCharactersDoNotSpoilAValue(): void
    {
        $fields = array_map(static fn (string $value): string => "\u{200E}{$value}\u{200D}\u{2060}", self::VALID);
        unset($fields['first_name'], $fields['last_name']);

        self::assertNull($this->validate($fields)->message);
    }

    public function testEndingAtTheStartIsAllowed(): void
    {
        self::assertTrue($this->validate(['ends_at' => self::VALID['starts_at']])->isValid());
    }

    public function testDatesAreComparedAsInstants(): void
    {
        // The row starts at 09:00 in Auckland, which is 20:00 the day before in UTC.
        self::assertTrue($this->validate(['ends_at' => '2026-02-28T20:00:01Z'])->isValid());
        self::assertSame(
            Reason::EndsBeforeStart,
            $this->validate(['ends_at' => '2026-02-28T19:59:59Z'])->reason,
        );
    }

    public function testAnOverlongCourseCodeIsRejectedAndCutForStaging(): void
    {
        $row = $this->validate(['course_code' => str_repeat('é', 5000)]);

        self::assertSame(Reason::MissingField, $row->reason);
        self::assertSame('course_code is longer than 255 characters', $row->message);
        self::assertSame(255, mb_strlen($row->courseCode));
    }

    public function testTooFewFields(): void
    {
        $cells = array_slice(array_values(self::VALID), 0, 8);
        $row = $this->validate(['source_updated_at' => ''], $cells);

        self::assertSame(Reason::MissingField, $row->reason);
        self::assertSame('row has 8 fields but the header has 9; source_updated_at is empty', $row->message);
    }

    public function testTrailingOptionalCellsMayBeLeftOut(): void
    {
        $row = $this->validate([], headerWidth: 10);

        self::assertTrue($row->isValid());
        self::assertNull($row->message);
    }

    public function testARowOverSeveralLinesNeedsEveryCell(): void
    {
        // A stray quote can leave joined rows that happen to end after the last required column.
        $row = $this->validate([], physicalLines: 2, headerWidth: 10);

        self::assertSame(Reason::MissingField, $row->reason);
        self::assertSame(
            'lines 2 to 3 of the file were read as one row: check for an unclosed quote',
            $row->message,
        );
    }

    public function testTooManyFields(): void
    {
        $row = $this->validate([], [...array_values(self::VALID), 'extra']);

        self::assertSame(Reason::MissingField, $row->reason);
        self::assertSame(
            'row has 10 fields but the header has 9 (check for an unquoted delimiter)',
            $row->message,
        );
    }

    public function testAWrongFieldCountOverSeveralLinesPointsAtTheQuote(): void
    {
        $row = $this->validate([], [...array_values(self::VALID), 'extra'], physicalLines: 3);

        self::assertStringContainsString(
            'lines 2 to 4 of the file were read as one row: check for an unclosed quote',
            (string) $row->message,
        );
    }

    public function testInvalidRowsKeepTheKeyTheyMention(): void
    {
        $row = $this->validate(['email' => 'ANA@example.com', 'course_code' => 'cs101', 'starts_at' => 'x']);

        self::assertFalse($row->isValid());
        self::assertSame(['ana@example.com', 'CS101'], [$row->email, $row->courseCode]);
        self::assertNull($row->startsAt);
    }

    /**
     * @param array<string, string> $fields
     * @param ?list<string>         $cells
     */
    private function validate(
        array $fields,
        ?array $cells = null,
        int $physicalLines = 1,
        ?int $headerWidth = null,
    ): ValidatedRow {
        $fields += self::VALID;

        return (new RowValidator())->validate(new CsvRecord(
            line: 1,
            fileLine: 2,
            physicalLines: $physicalLines,
            cells: $cells ?? array_values($fields),
            fields: $fields,
            headerWidth: $headerWidth ?? count(self::VALID),
            requiredWidth: count(self::VALID),
        ));
    }
}
