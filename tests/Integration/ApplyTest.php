<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Exception\AlreadyApplied;
use EnrolmentSync\Exception\DatabaseError;
use EnrolmentSync\Exception\ImportLocked;
use EnrolmentSync\Exception\PlanChanged;
use EnrolmentSync\Exception\SchemaMissing;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportRun;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSource;
use EnrolmentSync\Import\Plan;

/**
 * What ends up in the database.
 */
final class ApplyTest extends ImportTestCase
{
    public function testStoresNormalisedValuesInUtc(): void
    {
        $run = $this->apply($this->csv(self::row(
            email: ' ANA@Example.com',
            first: 'ANA',
            last: "O'BRIEN",
            course: 'cs101',
            starts: '2026-07-01T09:00:00',
        )));

        $person = $this->query('SELECT * FROM people')[0];
        self::assertSame(
            ['ana@example.com', 'Ana', "O'Brien"],
            [$person['email'], $person['first_name'], $person['last_name']],
        );
        $enrolment = $this->query('SELECT * FROM enrolments')[0];
        self::assertSame('CS101', $enrolment['course_code']);
        self::assertSame('2026-06-30 21:00:00+00', $enrolment['starts_at']);
        self::assertSame('2026-11-01 04:00:00+00', $enrolment['ends_at']);
        self::assertSame($run->id, $enrolment['last_import_id']);
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $file = $this->csv(
            self::row(first: 'Anna', updated: '2026-02-01T08:00:00'),
            self::row(course: 'BIO150', updated: '2026-02-03T08:00:00'),
            self::row(course: 'ENG120', first: 'Annie', updated: '2026-02-03T08:00:00'),
            self::row(course: 'ENG120', updated: '2026-02-09T08:00:00'),
            self::row(email: 'ben@example.com', role: 'student'),
            self::row(email: 'ben@example.com', role: 'teacher'),
            self::row(email: 'broken'),
        );
        $this->apply($file);
        $before = $this->databaseState();

        $second = $this->apply($file);

        self::assertSame($before, $this->databaseState());
        self::assertSame(0, $second->summary->count(Action::Create));
        self::assertSame(0, $second->summary->count(Action::Update));
        self::assertSame(3, $second->summary->count(Action::Unchanged));
        self::assertSame(0, $second->summary->removals);
        self::assertSame(2, $this->countRows('import_runs'));
    }

    public function testOlderRowsDoNotOverwriteStoredData(): void
    {
        $this->apply($this->csv(self::row()));
        $before = $this->databaseState();

        $this->apply($this->csv(
            self::row(first: 'Old', role: 'teacher', status: 'suspended', updated: '2026-01-01T08:00:00'),
        ));

        self::assertSame($before, $this->databaseState());
    }

    public function testNewerRowsAreStored(): void
    {
        $this->apply($this->csv(self::row()));

        $this->apply($this->csv(self::row(
            role: 'teacher',
            ends: '2026-12-01T17:00:00',
            status: 'suspended',
            updated: '2026-02-02T08:00:00',
        )));

        $row = $this->query('SELECT * FROM enrolments')[0];
        self::assertSame(
            ['teacher', 'suspended', '2026-12-01 04:00:00+00', '2026-02-01 19:00:00+00'],
            [$row['role'], $row['status'], $row['ends_at'], $row['source_updated_at']],
        );
    }

    public function testTheNewestRowOfTheFileSuppliesTheName(): void
    {
        $this->apply($this->csv(
            self::row(course: 'A1', first: 'Newest', updated: '2026-02-03T08:00:00'),
            self::row(course: 'B1', first: 'Older', updated: '2026-02-01T08:00:00'),
        ));

        self::assertSame('Newest', $this->query('SELECT first_name FROM people')[0]['first_name']);
    }

    public function testAnOlderNameDoesNotReplaceAStoredOne(): void
    {
        $this->apply($this->csv(self::row(course: 'A1', first: 'Current', updated: '2026-02-03T08:00:00')));
        $file = $this->csv(
            self::row(course: 'A1', first: 'Current', updated: '2026-02-01T08:00:00'),
            self::row(course: 'B1', first: 'Former', updated: '2026-02-01T08:00:00'),
        );

        $rows = $this->previewRows($file);
        $this->apply($file);

        self::assertSame(Action::Create, $rows[2]->action);
        self::assertStringContainsString('the stored name "Current Silva" is newer', (string) $rows[2]->message);
        self::assertSame('Current', $this->query('SELECT first_name FROM people')[0]['first_name']);
        self::assertSame(2, $this->countRows('enrolments'));
    }

    public function testAConfirmedNameIsAsNewAsTheFileThatConfirmedIt(): void
    {
        $this->apply($this->csv(self::row(course: 'A1', first: 'Ana', updated: '2026-02-01T08:00:00')));
        $this->apply($this->csv(self::row(course: 'A1', first: 'Ana', updated: '2026-02-05T08:00:00')));

        $this->apply($this->csv(
            self::row(course: 'A1', first: 'Ana', updated: '2026-02-01T08:00:00'),
            self::row(course: 'B1', first: 'Wrong', updated: '2026-02-03T08:00:00'),
        ));

        self::assertSame('Ana', $this->query('SELECT first_name FROM people')[0]['first_name']);
    }

    public function testMissingEnrolmentsAreRemovedUnlessKept(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com')));
        $file = $this->csv(self::row());

        $kept = $this->apply($file, keepMissing: true);
        self::assertSame([0, 2], [$kept->summary->removals, $this->countRows('enrolments')]);

        $removed = $this->apply($file);
        self::assertSame([1, 1], [$removed->summary->removals, $this->countRows('enrolments')]);
        self::assertSame(2, $this->countRows('people'));
    }

    public function testAPreviewWritesNothing(): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'gone@example.com')));
        $before = $this->databaseState();

        $this->previewRows($this->csv(self::row(role: 'teacher', updated: '2026-03-01'), self::row(email: 'n@b.co')));

        self::assertSame($before, $this->databaseState());
        self::assertSame(1, $this->countRows('import_runs'));
    }

    public function testWithoutTablesAPreviewWorksAndAnImportExplainsWhatToDo(): void
    {
        $this->useNewSchema();
        $file = $this->csv(self::row());

        self::assertSame([1 => 'create/ok'], $this->outcomes($file));
        self::assertSame(['schema not created yet; compared against an empty database'], $this->warnings($file));
        self::assertNull($this->query("SELECT to_regclass('enrolments') AS t")[0]['t']);

        $this->expectException(SchemaMissing::class);
        $this->expectExceptionMessage('php bin/sync create-schema');
        $this->apply($file);
    }

    public function testApplyingThePreviewedPlan(): void
    {
        $file = $this->csv(self::row());

        $this->apply($file, expectedDigest: $this->digest($file));

        self::assertSame(1, $this->countRows('enrolments'));
    }

    public function testAPlanThatChangedSinceThePreviewIsRefused(): void
    {
        $file = $this->csv(self::row());
        $digest = $this->digest($file);
        $this->apply($this->csv(self::row(status: 'suspended', updated: '2026-02-02T08:00:00')));
        $before = $this->databaseState();

        try {
            $this->apply($file, expectedDigest: $digest);
            self::fail('the changed plan should have been refused');
        } catch (PlanChanged) {
            self::assertSame($before, $this->databaseState());
            self::assertSame(1, $this->countRows('import_runs'));
        }
    }

    public function testTheDigestCoversRemovalsAndOptions(): void
    {
        $file = $this->csv(self::row());
        $this->apply($file);
        $digest = $this->digest($file);
        self::assertSame($digest, $this->digest($file));
        self::assertNotSame($digest, $this->digest($file, keepMissing: true));

        $this->apply($this->csv(self::row(), self::row(email: 'ben@example.com')));

        self::assertNotSame($digest, $this->digest($file));
    }

    public function testTheLastCheckCanStopAnImport(): void
    {
        try {
            $this->service()->apply(
                $this->csv(self::row()),
                new ImportOptions(),
                ImportSource::Mcp,
                beforeWrite: static fn (Plan $plan) => throw new PlanChanged('stopped at ' . $plan->summary->total),
            );
            self::fail('the check should have stopped the import');
        } catch (PlanChanged $e) {
            self::assertSame('stopped at 1', $e->getMessage());
            self::assertSame(0, $this->countRows('people') + $this->countRows('import_runs'));
        }
    }

    public function testTheRunIsRecordedAndItsPlanIsReadableAfterwards(): void
    {
        $file = $this->csv(self::row());
        $seen = [];

        $run = $this->service()->apply(
            $file,
            new ImportOptions(),
            ImportSource::Api,
            fileName: 'export.csv',
            consumer: static function (Plan $plan, ImportRun $run) use (&$seen): void {
                $seen = [$run->id, count(iterator_to_array($plan->rows(), false))];
            },
        );

        self::assertSame([$run->id, 1], $seen);
        $stored = $this->query('SELECT * FROM import_runs')[0];
        self::assertSame(
            ['api', 'export.csv', hash_file('sha256', $file)],
            [$stored['source'], $stored['file_name'], $stored['file_sha256']],
        );
        self::assertEquals($run->summary->toArray(), json_decode((string) $stored['summary'], true));
        self::assertNotNull($stored['finished_at']);
    }

    public function testAPreviewCanBeAppliedOnlyOnce(): void
    {
        $file = $this->csv(self::row());
        $apply = fn (): ImportRun => $this->service()->apply(
            $file,
            new ImportOptions(),
            ImportSource::Api,
            previewId: 'p1',
        );
        self::assertNull($this->service()->findAppliedPreview('p1'));

        $run = $apply();

        self::assertEquals($run, $this->service()->findAppliedPreview('p1'));
        self::assertNull($this->service()->findAppliedPreview('p2'));
        $this->expectException(AlreadyApplied::class);
        $apply();
    }

    public function testAnImportThatCannotGetTheLockGivesUp(): void
    {
        $other = ConnectionFactory::connect(self::config());
        $other->beginTransaction();
        $other->exec("SELECT pg_advisory_xact_lock(hashtextextended('enrolment-sync:import', 0))");
        $impatient = new ImportService(Config::fromEnv(['IMPORT_LOCK_TIMEOUT' => '1'] + getenv()));
        $file = $this->csv(self::row());

        // Previews do not wait for imports.
        self::assertSame([1 => 'create/ok'], $this->outcomes($file));

        try {
            $impatient->apply($file, new ImportOptions(), ImportSource::Cli);
            self::fail('the lock should have been unavailable');
        } catch (ImportLocked $e) {
            self::assertStringContainsString('another import is running', $e->getMessage());
            self::assertSame(0, $this->countRows('enrolments'));
        }
    }

    public function testADatabaseErrorLeavesNothingBehind(): void
    {
        $this->db->exec("ALTER TABLE enrolments ADD CONSTRAINT no_bio CHECK (course_code <> 'BIO150')");

        try {
            $this->apply($this->csv(self::row(), self::row(course: 'BIO150')));
            self::fail('the constraint should have failed the import');
        } catch (DatabaseError $e) {
            self::assertStringContainsString('no_bio', $e->getMessage());
        }

        self::assertSame(0, $this->countRows('people') + $this->countRows('import_runs'));
    }
}
