<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Pdo\Pgsql;

/**
 * Carries out a plan. Must run in the transaction that computed it, under the import lock.
 *
 * The comparisons on source_updated_at repeat what the planner already decided. They are there for
 * writers that do not take the import lock, such as someone working in psql.
 */
final readonly class PlanWriter
{
    public function __construct(private Pgsql $db)
    {
    }

    public function write(Plan $plan, ImportSource $source, string $fileName, ?string $previewId): ImportRun
    {
        $run = $this->db->prepare('INSERT INTO import_runs (source, file_name, file_sha256, plan_digest, preview_id)
                                   VALUES (?, ?, ?, ?, ?) RETURNING id');
        $run->execute([$source->value, $fileName, $plan->fileSha256, $plan->digest, $previewId]);
        $runId = (int) $run->fetchColumn();

        $this->writePeople();
        $this->writeEnrolments($runId);
        $this->db->exec('DELETE FROM enrolments e USING import_removals r WHERE e.id = r.id');

        $finish = $this->db->prepare('UPDATE import_runs SET summary = ?, finished_at = clock_timestamp()
                                      WHERE id = ? RETURNING finished_at');
        $finish->execute([json_encode($plan->summary->toArray(), JSON_THROW_ON_ERROR), $runId]);
        /** @var string $finishedAt */
        $finishedAt = $finish->fetchColumn();

        return new ImportRun($runId, $plan->summary, new \DateTimeImmutable($finishedAt));
    }

    /**
     * An unchanged name still moves source_updated_at forward: the file confirmed it at that time,
     * and an older file must not replace it later.
     */
    private function writePeople(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO people AS p (email, first_name, last_name, source_updated_at)
            SELECT email, first_name, last_name, source_updated_at
            FROM import_stage
            WHERE name_source AND person_action IN ('create', 'update', 'unchanged')
            ORDER BY email
            ON CONFLICT (email) DO UPDATE
            SET first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = now()
            WHERE p.source_updated_at <= EXCLUDED.source_updated_at
              AND (p.first_name, p.last_name, p.source_updated_at)
               <> (EXCLUDED.first_name, EXCLUDED.last_name, EXCLUDED.source_updated_at)
            SQL);
    }

    private function writeEnrolments(int $runId): void
    {
        $this->db->prepare(<<<'SQL'
            INSERT INTO enrolments
                (email, course_code, role, starts_at, ends_at, status, source_updated_at, last_import_id)
            SELECT email, course_code, role, starts_at, ends_at, status, source_updated_at, ?
            FROM import_stage
            WHERE action = 'create'
            ORDER BY line
            SQL)->execute([$runId]);

        // A row can be an update only because of the person's name; the enrolment is then left alone.
        $this->db->prepare(<<<'SQL'
            UPDATE enrolments e
            SET role = s.role,
                starts_at = s.starts_at,
                ends_at = s.ends_at,
                status = s.status,
                source_updated_at = s.source_updated_at,
                updated_at = now(),
                last_import_id = ?
            FROM import_stage s
            WHERE s.action = 'update'
              AND e.email = s.email AND e.course_code = s.course_code
              AND e.source_updated_at <= s.source_updated_at
              AND (e.role, e.starts_at, e.ends_at, e.status, e.source_updated_at)
               <> (s.role, s.starts_at, s.ends_at, s.status, s.source_updated_at)
            SQL)->execute([$runId]);
    }
}
