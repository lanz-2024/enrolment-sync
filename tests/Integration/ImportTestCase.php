<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportRun;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSource;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\PlanRow;

/**
 * Shorthand for tests that preview and apply files.
 */
abstract class ImportTestCase extends DatabaseTestCase
{
    protected function service(): ImportService
    {
        return new ImportService(self::config());
    }

    protected function apply(string $path, bool $keepMissing = false, ?string $expectedDigest = null): ImportRun
    {
        return $this->service()->apply(
            $path,
            new ImportOptions($keepMissing),
            ImportSource::Cli,
            expectedDigest: $expectedDigest,
        );
    }

    /**
     * @return array<int, PlanRow> by line
     */
    protected function previewRows(string $path): array
    {
        $rows = [];
        $this->service()->preview($path, new ImportOptions(), static function (Plan $plan) use (&$rows): void {
            foreach ($plan->rows() as $row) {
                $rows[$row->line] = $row;
            }
        });

        return $rows;
    }

    /**
     * @return array<int, string> line => "action/reason"
     */
    protected function outcomes(string $path): array
    {
        return array_map(
            static fn (PlanRow $row): string => $row->action->value . '/' . $row->reason->value,
            $this->previewRows($path),
        );
    }

    protected function digest(string $path, bool $keepMissing = false): string
    {
        return $this->service()->preview(
            $path,
            new ImportOptions($keepMissing),
            static fn (Plan $plan): string => $plan->digest,
        );
    }

    /**
     * @return list<string> "email course" of the enrolments a preview would remove
     */
    protected function removals(string $path, bool $keepMissing = false): array
    {
        return $this->service()->preview(
            $path,
            new ImportOptions($keepMissing),
            static function (Plan $plan): array {
                $found = [];
                foreach ($plan->removals() as $removal) {
                    $found[] = "{$removal->email} {$removal->courseCode}";
                }
                self::assertCount($plan->summary->removals, $found);

                return $found;
            },
        );
    }

    /**
     * @return list<string>
     */
    protected function warnings(string $path): array
    {
        return $this->service()->preview($path, new ImportOptions(), static fn (Plan $plan): array => $plan->warnings);
    }
}
