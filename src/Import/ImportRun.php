<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A committed import.
 */
final readonly class ImportRun
{
    public function __construct(
        public int $id,
        public PlanSummary $summary,
        public \DateTimeImmutable $appliedAt,
    ) {
    }
}
