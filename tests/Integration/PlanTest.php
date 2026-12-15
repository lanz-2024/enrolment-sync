<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\PlanRow;
use EnrolmentSync\Import\Removal;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * How rows are classified, against each other and against stored data.
 */
final class PlanTest extends ImportTestCase
{
    public function testSameEnrolmentTwiceKeepsTheFirstRow(): void
    {
        $rows = $this->previewRows($this->csv(
            self::row(updated: '2026-02-02T08:00:00'),
            self::row(updated: '2026-02-02T08:00:00'),
            self::row(email: 'ANA@example.com', course: 'cs101', updated: '2026-02-01T08:00:00'),
            self::row(updated: '2026-02-03T08:00:00'),
        ));

        self::assertSame(['create/ok', 'skip/duplicate_in_file', 'skip/stale_source', 'skip/duplicate_in_file'], [
            self::outcome($rows[1]), self::outcome($rows[2]), self::outcome($rows[3]), self::outcome($rows[4]),
        ]);
        self::assertStringContainsString('as line 1,', (string) $rows[2]->message);
        self::assertStringContainsString('this row is older', (string) $rows[3]->message);
        self::assertStringContainsString('this row is newer', (string) $rows[4]->message);
    }

    public function testAFirstRowOlderThanTheStoredEnrolmentIsNotCalledUsed(): void
    {
        $this->apply($this->csv(self::row(updated: '2026-05-01T08:00:00')));

        $rows = $this->previewRows($this->csv(
            self::row(updated: '2026-03-01T08:00:00'),
            self::row(updated: '2026-07-01T08:00:00'),
        ));

        self::assertSame('skip/stale_source', self::outcome($rows[1]));
        self::assertSame('skip/duplicate_in_file', self::outcome($rows[2]));
        self::assertSame(
            'same email, course and role as line 1, which comes first and decides, but is older than the stored '
            . 'enrolment; note that this row is newer',
            $rows[2]->message,
        );
    }

    public function testDifferentRolesRejectEveryRowOfTheGroup(): void
    {
        $rows = $this->previewRows($this->csv(
            self::row(role: 'student'),
            self::row(role: 'student'),
            self::row(role: 'teacher'),
            self::row(course: 'BIO150', role: 'teacher'),
        ));

        foreach ([1, 2, 3] as $line) {
            self::assertSame('conflict/role_conflict_in_file', self::outcome($rows[$line]));
            self::assertSame(
                'ana@example.com has different roles in CS101: line 1 (student), line 2 (student), line 3 (teacher)',
                $rows[$line]->message,
            );
        }
        self::assertSame('create/ok', self::outcome($rows[4]));
    }

    public function testAnInvisibleCharacterDoesNotHideARoleConflict(): void
    {
        self::assertSame(
            [1 => 'conflict/role_conflict_in_file', 2 => 'conflict/role_conflict_in_file'],
            $this->outcomes($this->csv(self::row(), self::row(course: "CS101\u{200E}", role: 'teacher'))),
        );
    }

    public function testALongConflictMessageIsCut(): void
    {
        $rows = $this->previewRows($this->csv(
            self::row(role: 'teacher'),
            ...array_fill(0, 14, self::row(role: 'student')),
        ));

        self::assertStringEndsWith('line 10 (student) and 5 more', (string) $rows[15]->message);
    }

    public function testInvalidRowsTakeNoPartInLaterChecks(): void
    {
        self::assertSame(
            [1 => 'skip/bad_date', 2 => 'create/ok', 3 => 'skip/missing_field'],
            $this->outcomes($this->csv(
                self::row(role: 'teacher', starts: '2026-02-30'),
                self::row(role: 'student'),
                self::row(role: 'assistant', last: ''),
            )),
        );
    }

    public function testComparisonWithStoredEnrolments(): void
    {
        $this->apply($this->csv(
            self::row(email: 'same@example.com'),
            self::row(email: 'changed@example.com'),
            self::row(email: 'older@example.com'),
            self::row(email: 'touched@example.com'),
            self::row(email: 'equal@example.com'),
        ));

        $rows = $this->previewRows($this->csv(
            self::row(email: 'same@example.com'),
            self::row(
                email: 'changed@example.com',
                role: 'teacher',
                status: 'suspended',
                updated: '2026-02-02T08:00:00',
            ),
            self::row(email: 'older@example.com', role: 'teacher', updated: '2026-01-31T08:00:00'),
            self::row(email: 'touched@example.com', updated: '2026-02-02T08:00:00'),
            self::row(email: 'equal@example.com', status: 'suspended'),
            self::row(email: 'new@example.com'),
        ));

        self::assertSame(
            ['unchanged/ok', 'update/ok', 'skip/stale_source', 'update/ok', 'update/ok', 'create/ok'],
            array_map(self::outcome(...), array_values($rows)),
        );
        self::assertNull($rows[1]->changes);
        self::assertEquals(
            [
                'role' => ['student', 'teacher'],
                'status' => ['active', 'suspended'],
                'source_updated_at' => ['2026-01-31T19:00:00+00:00', '2026-02-01T19:00:00+00:00'],
            ],
            $rows[2]->changes,
        );
        self::assertSame(
            'the stored enrolment is newer (2026-01-31T19:00:00+00:00); this row is from 2026-01-30T19:00:00+00:00',
            $rows[3]->message,
        );
        self::assertNull($rows[3]->changes);
        self::assertSame(['source_updated_at'], array_keys($rows[4]->changes ?? []));
        self::assertEquals(['status' => ['active', 'suspended']], $rows[5]->changes);
    }

    public function testANewNameTurnsAnUnchangedEnrolmentIntoAnUpdate(): void
    {
        $this->apply($this->csv(self::row(last: 'Silva')));

        $rows = $this->previewRows($this->csv(self::row(last: 'Santos')));

        self::assertSame('update/ok', self::outcome($rows[1]));
        self::assertEquals(['last_name' => ['Silva', 'Santos']], $rows[1]->changes);
    }

    public function testRemovalsAreEnrolmentsTheFileDoesNotMention(): void
    {
        $this->apply($this->csv(
            self::row(),
            self::row(course: 'BIO150'),
            self::row(email: 'ben@example.com'),
            self::row(email: 'cy@example.com'),
        ));
        $next = $this->csv(
            self::row(),
            // Rejected rows still mention their enrolment, so ben and cy keep theirs.
            self::row(email: 'BEN@example.com', starts: 'soon'),
            self::row(email: 'cy@example.com', role: 'student'),
            self::row(email: 'cy@example.com', role: 'teacher'),
        );

        self::assertSame(['ana@example.com BIO150'], $this->removals($next));
        self::assertSame([], $this->removals($next, keepMissing: true));
    }

    /**
     * The columns of a rejected row cannot be trusted, so it may mean any enrolment of the person.
     */
    #[DataProvider('unreliableRows')]
    public function testARejectedRowProtectsEveryEnrolmentOfThePerson(string $row, string $outcome): void
    {
        $this->apply($this->csv(
            self::row(),
            self::row(course: 'BIO150'),
            self::row(email: 'ben@example.com'),
            self::row(email: 'cy@example.com'),
        ));
        $next = $this->csv($row, self::row(email: 'ben@example.com'));

        self::assertSame([1 => $outcome, 2 => 'unchanged/ok'], $this->outcomes($next));
        self::assertSame(['cy@example.com CS101'], $this->removals($next));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreliableRows(): iterable
    {
        yield 'unquoted comma in the name' => [self::row(last: 'Silva, Jr'), 'skip/missing_field'];
        yield 'both names in one cell' => [
            str_replace('Ana,Silva', 'Ana Silva', self::row()),
            'skip/missing_field',
        ];
        yield 'bad date' => [self::row(starts: 'soon'), 'skip/bad_date'];
        yield 'ends before it starts' => [self::row(ends: '2026-02-01'), 'skip/ends_before_start'];
    }

    public function testAnAcceptedRowProtectsOnlyTheEnrolmentItNames(): void
    {
        $this->apply($this->csv(self::row(), self::row(course: 'BIO150'), self::row(course: 'ENG1')));

        self::assertSame(['ana@example.com ENG1'], $this->removals($this->csv(
            self::row(),
            self::row(),
            self::row(course: 'BIO150', role: 'student'),
            self::row(course: 'BIO150', role: 'teacher'),
        )));
    }

    public function testRowsJoinedByALoneCarriageReturnRemoveNothing(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com'), self::row(email: 'cy@example.com')));

        $file = $this->csv(
            self::row() . "\r" . self::row(email: 'ben@example.com'),
            self::row(email: 'dee@example.com'),
        );

        self::assertSame([1 => 'skip/missing_field', 2 => 'create/ok'], $this->outcomes($file));
        self::assertSame([], $this->removals($file));
        self::assertSame([
            'the record on line 2 of the file looks like several rows joined into one, '
            . 'so no stored enrolments will be removed',
        ], $this->warnings($file));
        self::assertStringStartsWith(
            'line 2 of the file holds a lone carriage return and too many fields: it is probably several rows',
            (string) $this->previewRows($file)[1]->message,
        );
    }

    public function testRowsWithoutALineBreakBetweenThemRemoveNothing(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com'), self::row(email: 'cy@example.com')));

        // Two exports pasted together, the first without a line break at its end.
        $file = $this->csv(
            self::row() . self::row(email: 'ben@example.com'),
            self::row(email: 'dee@example.com'),
        );

        self::assertSame([1 => 'skip/missing_field', 2 => 'create/ok'], $this->outcomes($file));
        self::assertSame([], $this->removals($file));
        self::assertSame([
            'the record on line 2 of the file looks like several rows joined into one, '
            . 'so no stored enrolments will be removed',
        ], $this->warnings($file));
        self::assertStringStartsWith(
            'line 2 of the file has enough fields for several rows: check for a missing line break',
            (string) $this->previewRows($file)[1]->message,
        );
    }

    public function testAFewStrayDelimitersDoNotLookLikeASecondRow(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com'), self::row(email: 'cy@example.com')));

        $file = $this->csv(
            self::row() . str_repeat(',x', 7),
            self::row(email: 'ben@example.com') . str_repeat(',', 20),
        );

        self::assertSame([1 => 'skip/missing_field', 2 => 'unchanged/ok'], $this->outcomes($file));
        self::assertSame(['cy@example.com CS101'], $this->removals($file));
        self::assertSame([], $this->warnings($file));
    }

    public function testARemovalCarriesWhatThePreviewShows(): void
    {
        $this->apply($this->csv(
            self::row(),
            self::row(email: 'ben@example.com', role: 'teacher', status: 'suspended'),
        ));
        $endsAt = new \DateTimeImmutable('2026-11-01T04:00:00Z');
        $expected = new Removal('ben@example.com', 'CS101', 'teacher', 'suspended', $endsAt);

        $removals = $this->service()->preview(
            $this->csv(self::row()),
            new ImportOptions(),
            static fn (Plan $plan): array => iterator_to_array($plan->removals(), false),
        );

        self::assertEquals(
            [$expected],
            $removals,
        );
    }

    public function testRowsWithoutAUsableEmailAreMentionedWhenSomethingIsRemoved(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com'), self::row(email: 'cy@example.com')));

        // A typo in Ben's address: nothing connects the row to his stored enrolment.
        $one = $this->csv(self::row(), self::row(email: 'ben@example'));
        self::assertSame(['ben@example.com CS101', 'cy@example.com CS101'], $this->removals($one));
        self::assertSame([
            '1 row has no usable email address, so its stored enrolment may be among those removed: '
            . 'check the list before applying',
        ], $this->warnings($one));

        self::assertSame([
            '2 rows have no usable email address, so their stored enrolments may be among those removed: '
            . 'check the list before applying',
        ], $this->warnings($this->csv(self::row(), self::row(email: 'ben@example'), self::row(email: ''))));
    }

    public function testRowsWithoutAUsableEmailNeedNoWarningWhenNothingIsRemoved(): void
    {
        $this->apply($this->csv(self::row()));

        self::assertSame([], $this->warnings($this->csv(self::row(), self::row(email: 'ben@example'))));
    }

    public function testAFileWithoutValidRowsRemovesNothing(): void
    {
        $this->apply($this->csv(self::row()));

        foreach ([$this->csv(), $this->csv(self::row(email: 'x', course: 'ENG1'))] as $file) {
            self::assertSame([], $this->removals($file));
            self::assertStringContainsString('no valid rows', $this->warnings($file)[0]);
        }
    }

    public function testAStrayQuoteThatJoinsRowsRemovesNothing(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com'), self::row(email: 'cy@example.com')));

        // The quote before Ana opens a field that only closes at the one before Cy.
        $file = $this->file(
            self::HEADER . "\n" . self::row(email: 'dee@example.com') . "\n"
            . self::row(first: '"Ana') . "\n" . self::row(email: 'ben@example.com') . "\n"
            . self::row(email: 'cy@example.com', first: '"Cy') . "\n",
        );

        self::assertSame([1 => 'create/ok', 2 => 'skip/missing_field'], $this->outcomes($file));
        self::assertSame([], $this->removals($file));
        self::assertStringContainsString('the record on line 3', $this->warnings($file)[0]);
    }

    public function testRowsInsideAStrayQuoteAreReportedAndKept(): void
    {
        $header = self::HEADER . ",notes\n";
        $row = static fn (string $name, string $note): string => self::row(email: "{$name}@example.com") . ",{$note}\n";
        $this->apply($this->file($header . $row('f1', '') . $row('f2', '') . $row('f3', '') . $row('f4', '')));

        // Only an opening quote in the first note; the inch mark in the third closes it.
        $file = $this->file($header . $row('f1', '"see note') . $row('f2', '') . $row('f3', '5"') . $row('f4', ''));

        $rows = $this->previewRows($file);
        self::assertSame(['skip/missing_field', 'unchanged/ok'], array_map(self::outcome(...), array_values($rows)));
        self::assertSame(
            'lines 2 to 4 of the file were read as one row: check for an unclosed quote',
            $rows[1]->message,
        );
        self::assertSame([], $this->removals($file));
        self::assertStringContainsString('the record on line 2', $this->warnings($file)[0]);
    }

    public function testValuesSurviveTheCopyFormat(): void
    {
        $cells = ['a@b.co', "back\\slash \\N \\t", "tab\there", "new\nline\r\nhere", 'x', 'x', 'x', 'x', '"quoted" é😀'];
        $file = $this->file('');
        $handle = fopen($file, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, self::HEADER . "\n");
        fputcsv($handle, $cells, ',', '"', '');
        fclose($handle);

        $rejected = $this->service()->preview(
            $file,
            new ImportOptions(),
            static fn (Plan $plan): array => iterator_to_array($plan->rejects(), false),
        );

        self::assertCount(1, $rejected);
        self::assertSame($cells, $rejected[0]->cells);
    }

    public function testSummaryCountsEveryActionAndReason(): void
    {
        $summary = $this->service()->preview(
            $this->csv(self::row(), self::row(), self::row(email: 'x')),
            new ImportOptions(),
            static fn (Plan $plan): array => [$plan->summary->toArray(), $plan->summary->rejected()],
        );

        self::assertSame([[
            'total' => 3,
            'byAction' => ['create' => 1, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 0],
            'byReason' => [
                'ok' => 1,
                'invalid_email' => 1,
                'missing_field' => 0,
                'bad_date' => 0,
                'ends_before_start' => 0,
                'role_conflict_in_file' => 0,
                'stale_source' => 0,
                'duplicate_in_file' => 1,
            ],
            'removals' => 0,
        ], 2], $summary);
    }

    public function testRowsAreFetchedCompletelyAcrossPortions(): void
    {
        $lines = [];
        for ($i = 1; $i <= 4321; $i++) {
            $lines[] = self::row(email: "user{$i}@example.com");
        }

        $rows = $this->previewRows($this->csv(...$lines));

        self::assertSame(range(1, 4321), array_keys($rows));
        self::assertSame(Action::Create, $rows[4321]->action);
    }

    private static function outcome(PlanRow $row): string
    {
        return $row->action->value . '/' . $row->reason->value;
    }
}
