<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use Pdo\Pgsql;

/**
 * Decides what happens to every staged row. The comparisons run as set operations in PostgreSQL,
 * so they need no PHP memory, and each step only looks at rows the steps before it left open.
 */
final readonly class Planner
{
    /** At most this many rows are named in a conflict message. */
    private const int LISTED_ROWS = 10;

    public function __construct(private Pgsql $db)
    {
    }

    /**
     * @param ?string $notice a warning raised before planning, shown first
     */
    public function plan(CsvReader $reader, StagedFile $file, ImportOptions $options, ?string $notice = null): Plan
    {
        $warnings = $notice === null ? [] : [$notice];
        $findRemovals = !$options->keepMissing;
        if ($findRemovals && $file->validRows === 0) {
            $findRemovals = false;
            $warnings[] = 'the file has no valid rows, so no stored enrolments will be removed';
        } elseif ($findRemovals && $file->suspectFileLine !== null) {
            $findRemovals = false;
            $warnings[] = sprintf(
                'the record on line %d of the file looks like several rows joined by a stray quote or a lone '
                . 'carriage return, so no stored enrolments will be removed',
                $file->suspectFileLine,
            );
        }

        $this->markRoleConflicts();
        $this->markDuplicates();
        $this->compareWithStoredEnrolments();
        $this->compareNames();
        $this->collectRemovals($findRemovals);

        $summary = $this->summarise();
        $unidentified = $summary->removals > 0 ? $this->countRowsWithoutEmail() : 0;
        if ($unidentified > 0) {
            $warnings[] = $unidentified === 1
                ? '1 row has no usable email address, so its stored enrolment may be among those removed: '
                    . 'check the list before applying'
                : sprintf(
                    '%d rows have no usable email address, so their stored enrolments may be among those removed: '
                    . 'check the list before applying',
                    $unidentified,
                );
        }

        return new Plan(
            $this->db,
            $reader->header->cells,
            $reader->sha256,
            $this->digest($options),
            $summary,
            $warnings,
        );
    }

    /**
     * A person has one role per course. Rows that disagree are all rejected: nothing in the file
     * says which one is right.
     */
    private function markRoleConflicts(): void
    {
        $this->db->exec(sprintf(<<<'SQL'
            WITH numbered AS (
                SELECT email, course_code, role, line,
                       row_number() OVER (PARTITION BY email, course_code ORDER BY line) AS position
                FROM import_stage
                WHERE reason IS NULL
            ), conflicts AS (
                SELECT email, course_code,
                       string_agg(format('line %%s (%%s)', line, role), ', ' ORDER BY line)
                           FILTER (WHERE position <= %1$d) AS listed,
                       count(*) - %1$d AS unlisted
                FROM numbered
                GROUP BY email, course_code
                HAVING count(DISTINCT role) > 1
            )
            UPDATE import_stage s
            SET action = 'conflict',
                reason = 'role_conflict_in_file',
                message = format('%%s has different roles in %%s: %%s', c.email, c.course_code, c.listed)
                    || CASE WHEN c.unlisted > 0 THEN format(' and %%s more', c.unlisted) ELSE '' END
            FROM conflicts c
            WHERE s.reason IS NULL AND s.email = c.email AND s.course_code = c.course_code
            SQL, self::LISTED_ROWS));
    }

    /**
     * The first row wins even when a later one is newer: the brief says so explicitly.
     */
    private function markDuplicates(): void
    {
        $this->db->exec(<<<'SQL'
            WITH ranked AS (
                SELECT line, email, course_code,
                       first_value(line) OVER same_enrolment AS first_line,
                       first_value(source_updated_at) OVER same_enrolment AS first_updated_at
                FROM import_stage
                WHERE reason IS NULL
                WINDOW same_enrolment AS (PARTITION BY email, course_code ORDER BY line)
            )
            UPDATE import_stage s
            SET action = 'skip',
                reason = CASE WHEN s.source_updated_at < r.first_updated_at
                              THEN 'stale_source' ELSE 'duplicate_in_file' END,
                message = format('same email, course and role as line %s, which comes first and ', r.first_line)
                    || CASE WHEN r.first_updated_at < e.source_updated_at
                            THEN 'decides, but is older than the stored enrolment' ELSE 'is used' END
                    || CASE WHEN s.source_updated_at < r.first_updated_at THEN '; this row is older'
                            WHEN s.source_updated_at > r.first_updated_at THEN '; note that this row is newer'
                            ELSE '' END
            FROM ranked r
            LEFT JOIN enrolments e ON e.email = r.email AND e.course_code = r.course_code
            WHERE s.line = r.line AND r.first_line <> r.line
            SQL);
    }

    private function compareWithStoredEnrolments(): void
    {
        $this->db->exec(<<<'SQL'
            UPDATE import_stage s
            SET action = CASE
                    WHEN e.email IS NULL THEN 'create'
                    WHEN s.source_updated_at < e.source_updated_at THEN 'skip'
                    WHEN (s.role, s.starts_at, s.ends_at, s.status, s.source_updated_at)
                       = (e.role, e.starts_at, e.ends_at, e.status, e.source_updated_at) THEN 'unchanged'
                    ELSE 'update'
                END,
                reason = CASE WHEN s.source_updated_at < e.source_updated_at THEN 'stale_source' ELSE 'ok' END,
                message = CASE WHEN s.source_updated_at < e.source_updated_at THEN
                    format('the stored enrolment is newer (%s); this row is from %s',
                           to_jsonb(e.source_updated_at) #>> '{}', to_jsonb(s.source_updated_at) #>> '{}') END,
                changes = CASE WHEN s.source_updated_at >= e.source_updated_at THEN
                    nullif(jsonb_strip_nulls(jsonb_build_object(
                        'role', CASE WHEN s.role <> e.role
                                     THEN jsonb_build_array(e.role, s.role) END,
                        'starts_at', CASE WHEN s.starts_at <> e.starts_at
                                          THEN jsonb_build_array(e.starts_at, s.starts_at) END,
                        'ends_at', CASE WHEN s.ends_at <> e.ends_at
                                        THEN jsonb_build_array(e.ends_at, s.ends_at) END,
                        'status', CASE WHEN s.status <> e.status
                                       THEN jsonb_build_array(e.status, s.status) END,
                        'source_updated_at', CASE WHEN s.source_updated_at <> e.source_updated_at
                                                  THEN jsonb_build_array(e.source_updated_at, s.source_updated_at) END
                    )), '{}'::jsonb) END
            FROM import_stage i
            LEFT JOIN enrolments e ON e.email = i.email AND e.course_code = i.course_code
            WHERE i.line = s.line AND s.reason IS NULL
            SQL);
    }

    /**
     * A person has one name but may have many rows. The newest accepted row supplies it, the last
     * one in the file if several are equally new.
     */
    private function compareNames(): void
    {
        $this->db->exec(<<<'SQL'
            WITH sources AS (
                SELECT DISTINCT ON (email) line, email, first_name, last_name, source_updated_at
                FROM import_stage
                WHERE reason = 'ok'
                ORDER BY email, source_updated_at DESC, line DESC
            ), compared AS (
                SELECT n.line,
                       p.first_name AS stored_first, p.last_name AS stored_last,
                       p.source_updated_at AS stored_updated_at,
                       CASE WHEN p.email IS NULL THEN 'create'
                            WHEN (n.first_name, n.last_name) = (p.first_name, p.last_name) THEN 'unchanged'
                            WHEN n.source_updated_at < p.source_updated_at THEN 'stale'
                            ELSE 'update' END AS person_action
                FROM sources n
                LEFT JOIN people p ON p.email = n.email
            )
            UPDATE import_stage s
            SET name_source = true,
                person_action = c.person_action,
                action = CASE WHEN s.action = 'unchanged' AND c.person_action = 'update'
                              THEN 'update' ELSE s.action END,
                changes = CASE WHEN c.person_action = 'update' THEN
                    coalesce(s.changes, '{}'::jsonb) || jsonb_strip_nulls(jsonb_build_object(
                        'first_name', CASE WHEN s.first_name <> c.stored_first
                                           THEN jsonb_build_array(c.stored_first, s.first_name) END,
                        'last_name', CASE WHEN s.last_name <> c.stored_last
                                          THEN jsonb_build_array(c.stored_last, s.last_name) END
                    )) ELSE s.changes END,
                message = CASE WHEN c.person_action = 'stale' THEN concat_ws('; ', s.message,
                    format('the stored name "%s %s" is newer (%s) and is kept', c.stored_first, c.stored_last,
                           to_jsonb(c.stored_updated_at) #>> '{}')) ELSE s.message END
            FROM compared c
            WHERE s.line = c.line
            SQL);

        $this->db->exec(<<<'SQL'
            UPDATE import_stage s
            SET message = concat_ws('; ', s.message,
                format('the name "%s %s" is not used: line %s has the newest name for %s',
                       s.first_name, s.last_name, n.line, s.email))
            FROM import_stage n
            WHERE n.name_source AND n.email = s.email AND s.reason = 'ok' AND NOT s.name_source
              AND (s.first_name, s.last_name) <> (n.first_name, n.last_name)
            SQL);
    }

    /**
     * A row that failed validation keeps every enrolment of the person: its other columns cannot be
     * trusted, the course included. Two conditions rather than one with OR, which PostgreSQL could
     * only join on the email, comparing every pair when many rows share one.
     */
    private function collectRemovals(bool $enabled): void
    {
        $failedValidation = implode(', ', array_map(
            fn (Reason $reason): string => (string) $this->db->quote($reason->value),
            Reason::VALIDATION_ORDER,
        ));
        $this->db->exec(sprintf(<<<'SQL'
            CREATE TEMP TABLE import_removals AS
            SELECT e.id, e.email, e.course_code, e.role, e.status, e.ends_at, e.source_updated_at
            FROM enrolments e
            WHERE %s AND NOT EXISTS (
                SELECT 1 FROM import_stage s WHERE s.email = e.email AND s.course_code = e.course_code
            ) AND NOT EXISTS (
                SELECT 1 FROM import_stage s WHERE s.email = e.email AND s.reason IN (%s)
            )
            SQL, $enabled ? 'true' : 'false', $failedValidation));
    }

    /**
     * Such a row cannot protect anyone's enrolments, because it does not say whose they are.
     */
    private function countRowsWithoutEmail(): int
    {
        $count = $this->db->query("SELECT count(*) FROM import_stage WHERE reason = 'invalid_email' OR email = ''");
        \assert($count !== false);

        return (int) $count->fetchColumn();
    }

    /**
     * Identifies everything the plan would do, so that applying can be refused when the database
     * changed after the preview.
     */
    private function digest(ImportOptions $options): string
    {
        $statement = $this->db->prepare(<<<'SQL'
            SELECT encode(sha256(convert_to(concat_ws(E'\n',
                :keep_missing::text,
                (SELECT string_agg(jsonb_build_array(line, action, reason, changes, person_action)::text,
                                   E'\n' ORDER BY line) FROM import_stage),
                'removals',
                (SELECT string_agg(jsonb_build_array(id, source_updated_at)::text,
                                   E'\n' ORDER BY id) FROM import_removals)
            ), 'UTF8')), 'hex')
            SQL);
        $statement->execute(['keep_missing' => $options->keepMissing ? 'keep' : 'remove']);

        return (string) $statement->fetchColumn();
    }

    private function summarise(): PlanSummary
    {
        $byAction = array_fill_keys(array_column(Action::cases(), 'value'), 0);
        $byReason = array_fill_keys(array_column(Reason::cases(), 'value'), 0);
        $total = 0;
        $groups = $this->db->query('SELECT action, reason, count(*) AS n FROM import_stage GROUP BY action, reason');
        \assert($groups !== false);
        /** @var array{action: string, reason: string, n: int} $group */
        foreach ($groups as $group) {
            $byAction[$group['action']] += $group['n'];
            $byReason[$group['reason']] += $group['n'];
            $total += $group['n'];
        }

        $removals = $this->db->query('SELECT count(*) FROM import_removals');
        \assert($removals !== false);

        return new PlanSummary($total, $byAction, $byReason, (int) $removals->fetchColumn());
    }
}
