<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use Pdo\Pgsql;

/**
 * Validates a file row by row and copies it into a temporary table. Only one batch is in memory.
 */
final readonly class StageLoader
{
    private const int BATCH_SIZE = 2000;

    private const string COLUMNS = 'line, file_line, raw, email, first_name, last_name, course_code, role, '
        . 'starts_at, ends_at, status, source_updated_at, action, reason, message';

    public function __construct(private Pgsql $db, private RowValidator $validator = new RowValidator())
    {
    }

    public function load(CsvReader $reader): StagedFile
    {
        $this->db->exec(<<<'SQL'
            CREATE TEMP TABLE import_stage (
                line              int PRIMARY KEY,
                file_line         int NOT NULL,
                raw               jsonb NOT NULL,
                email             text NOT NULL,
                first_name        text NOT NULL,
                last_name         text NOT NULL,
                course_code       text NOT NULL,
                role              text NOT NULL,
                starts_at         timestamptz,
                ends_at           timestamptz,
                status            text NOT NULL,
                source_updated_at timestamptz,
                action            text,
                reason            text,
                message           text,
                changes           jsonb,
                name_source       boolean NOT NULL DEFAULT false,
                person_action     text
            )
            SQL);

        $batch = [];
        $validRows = 0;
        $suspectFileLine = null;
        foreach ($reader->records() as $record) {
            $row = $this->validator->validate($record);
            $validRows += $row->isValid() ? 1 : 0;
            if ($record->looksLikeJoinedRows()) {
                $suspectFileLine ??= $record->fileLine;
            }

            $batch[] = self::copyLine($row);
            if (count($batch) === self::BATCH_SIZE) {
                $this->copy($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->copy($batch);
        }

        $this->db->exec('CREATE INDEX ON import_stage (email, course_code)');
        $this->db->exec('ANALYZE import_stage');

        return new StagedFile($validRows, $suspectFileLine);
    }

    /**
     * @param list<string> $lines
     */
    private function copy(array $lines): void
    {
        $this->db->copyFromArray('import_stage', $lines, "\t", '\\\\N', self::COLUMNS);
    }

    /**
     * One line in PostgreSQL's COPY text format.
     */
    private static function copyLine(ValidatedRow $row): string
    {
        $values = [
            (string) $row->line,
            (string) $row->fileLine,
            json_encode($row->cells, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $row->email,
            $row->firstName,
            $row->lastName,
            $row->courseCode,
            $row->role,
            self::timestamp($row->startsAt),
            self::timestamp($row->endsAt),
            $row->status,
            self::timestamp($row->sourceUpdatedAt),
            $row->isValid() ? null : Action::Skip->value,
            $row->reason?->value,
            $row->message,
        ];

        return implode("\t", array_map(
            static fn (?string $value): string => $value === null
                ? '\N'
                : strtr($value, ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r']),
            $values,
        ));
    }

    private static function timestamp(?\DateTimeImmutable $instant): ?string
    {
        return $instant?->format('Y-m-d H:i:s.uP');
    }
}
