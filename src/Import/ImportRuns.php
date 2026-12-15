<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Pdo\Pgsql;

/**
 * Looks up committed imports.
 */
final readonly class ImportRuns
{
    public function __construct(private Pgsql $db)
    {
    }

    public function findByPreview(string $previewId): ?ImportRun
    {
        $statement = $this->db->prepare(
            'SELECT id, summary, finished_at FROM import_runs WHERE preview_id = ? AND finished_at IS NOT NULL',
        );
        $statement->execute([$previewId]);
        /** @var array{id: int, summary: string, finished_at: string}|false $run */
        $run = $statement->fetch();
        if ($run === false) {
            return null;
        }

        /** @var array{total: int, byAction: array<string, int>, byReason: array<string, int>, removals: int} $summary */
        $summary = json_decode($run['summary'], true, flags: JSON_THROW_ON_ERROR);

        return new ImportRun(
            $run['id'],
            PlanSummary::fromArray($summary),
            new \DateTimeImmutable($run['finished_at']),
        );
    }
}
