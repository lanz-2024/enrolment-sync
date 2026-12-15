<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Pdo\Pgsql;

/**
 * Read access to a classified file. The rows stay in PostgreSQL and are fetched in small portions,
 * so a Plan is only usable inside the callback it is passed to, while its transaction is open.
 */
final class Plan
{
    private const int FETCH_SIZE = 1000;

    private int $cursors = 0;

    /**
     * @param list<string> $header   header cells as written in the file
     * @param string       $digest   changes whenever the plan would do something different
     * @param list<string> $warnings things the person running the import should know
     */
    public function __construct(
        private readonly Pgsql $db,
        public readonly array $header,
        public readonly string $fileSha256,
        public readonly string $digest,
        public readonly PlanSummary $summary,
        public readonly array $warnings,
    ) {
    }

    /**
     * Every row of the file, in file order.
     *
     * @return \Generator<int, PlanRow>
     */
    public function rows(): \Generator
    {
        $rows = $this->fetch('SELECT line, file_line, action, reason, message, email, course_code, role, changes
                              FROM import_stage ORDER BY line');
        /** @var array{line: int, file_line: int, action: string, reason: string, message: ?string, email: string, course_code: string, role: string, changes: ?string} $row */
        foreach ($rows as $row) {
            /** @var array<string, array{?string, ?string}>|null $changes */
            $changes = $row['changes'] === null
                ? null
                : json_decode($row['changes'], true, flags: JSON_THROW_ON_ERROR);

            yield new PlanRow(
                line: $row['line'],
                fileLine: $row['file_line'],
                action: Action::from($row['action']),
                reason: Reason::from($row['reason']),
                message: $row['message'],
                email: $row['email'],
                courseCode: $row['course_code'],
                role: $row['role'],
                changes: $changes,
            );
        }
    }

    /**
     * The rows that were skipped or are in conflict, in file order.
     *
     * @return \Generator<int, RejectedRow>
     */
    public function rejects(): \Generator
    {
        $rows = $this->fetch("SELECT line, file_line, reason, message, raw FROM import_stage
                              WHERE action IN ('skip', 'conflict') ORDER BY line");
        /** @var array{line: int, file_line: int, reason: string, message: ?string, raw: string} $row */
        foreach ($rows as $row) {
            /** @var list<string> $cells */
            $cells = json_decode($row['raw'], true, flags: JSON_THROW_ON_ERROR);

            yield new RejectedRow(
                line: $row['line'],
                fileLine: $row['file_line'],
                reason: Reason::from($row['reason']),
                message: $row['message'] ?? '',
                cells: $cells,
            );
        }
    }

    /**
     * Stored enrolments that applying the plan deletes, by email and course.
     *
     * @return \Generator<int, Removal>
     */
    public function removals(): \Generator
    {
        $rows = $this->fetch('SELECT email, course_code, role, status, ends_at
                              FROM import_removals ORDER BY email, course_code');
        /** @var array{email: string, course_code: string, role: string, status: string, ends_at: string} $row */
        foreach ($rows as $row) {
            yield new Removal(
                email: $row['email'],
                courseCode: $row['course_code'],
                role: $row['role'],
                status: $row['status'],
                endsAt: new \DateTimeImmutable($row['ends_at']),
            );
        }
    }

    /**
     * Uses a server-side cursor: an ordinary query would load the whole result into this process.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function fetch(string $sql): \Generator
    {
        $cursor = 'plan_cursor_' . ++$this->cursors;
        $this->db->exec("DECLARE {$cursor} NO SCROLL CURSOR FOR {$sql}");
        do {
            $portion = $this->db->query(sprintf('FETCH %d FROM %s', self::FETCH_SIZE, $cursor));
            \assert($portion !== false);
            /** @var list<array<string, mixed>> $rows */
            $rows = $portion->fetchAll();
            yield from $rows;
        } while (count($rows) === self::FETCH_SIZE);
        $this->db->exec("CLOSE {$cursor}");
    }
}
