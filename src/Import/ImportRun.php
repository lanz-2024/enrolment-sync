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

    /**
     * @return array{importRunId: int, appliedAt: string, summary: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'importRunId' => $this->id,
            'appliedAt' => $this->appliedAt->format(\DATE_ATOM),
            'summary' => $this->summary->toArray(),
        ];
    }
}
