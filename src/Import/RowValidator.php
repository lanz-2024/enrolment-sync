<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Csv\Header;

/**
 * Checks one row on its own. Comparing rows with each other and with the database is the planner's job.
 */
final readonly class RowValidator
{
    private const array ROLES = ['student', 'teacher', 'assistant'];

    private const array STATUSES = ['active', 'suspended'];

    private const array DATES = ['starts_at', 'ends_at', 'source_updated_at'];

    /** Keeps the (email, course_code) index entry well inside PostgreSQL's limit. */
    private const int MAX_KEY_LENGTH = 255;

    public function __construct(
        private Normalizer $normalizer = new Normalizer(),
        private DateParser $dates = new DateParser(),
    ) {
    }

    public function validate(CsvRecord $record): ValidatedRow
    {
        $values = $this->normalise($record->fields);
        $problems = [];

        if ($record->isJoinedByQuote()) {
            $problems[] = [Reason::MissingField, sprintf(
                'lines %d to %d of the file were read as one row: check for an unclosed quote',
                $record->fileLine,
                $record->fileLine + $record->physicalLines - 1,
            )];
        } elseif ($record->isJoinedByCarriageReturn()) {
            $problems[] = [Reason::MissingField, sprintf(
                'line %d of the file holds a lone carriage return and too many fields: it is probably several rows',
                $record->fileLine,
            )];
        } elseif ($record->isJoinedWithoutLineBreak()) {
            $problems[] = [Reason::MissingField, sprintf(
                'line %d of the file has enough fields for several rows: check for a missing line break',
                $record->fileLine,
            )];
        }
        if ($record->lacksRequiredCells() || $record->hasTooManyCells()) {
            $problems[] = [Reason::MissingField, sprintf(
                'row has %d fields but the header has %d%s',
                count($record->cells),
                $record->headerWidth,
                $record->hasTooManyCells() ? ' (check for an unquoted delimiter)' : '',
            )];
        }

        foreach (Header::REQUIRED as $field) {
            if ($values[$field] === '') {
                $problems[] = [Reason::MissingField, sprintf('%s is empty', $field)];
            }
        }

        if ($values['email'] !== '' && !$this->normalizer->isEmail($values['email'])) {
            $problems[] = [
                Reason::InvalidEmail,
                sprintf('email "%s" is not a valid address', self::shorten($values['email'])),
            ];
        }
        if (mb_strlen($values['course_code']) > self::MAX_KEY_LENGTH) {
            $problems[] = [
                Reason::MissingField,
                sprintf('course_code is longer than %d characters', self::MAX_KEY_LENGTH),
            ];
        }
        foreach (['role' => self::ROLES, 'status' => self::STATUSES] as $field => $allowed) {
            if ($values[$field] !== '' && !in_array($values[$field], $allowed, true)) {
                $problems[] = [
                    Reason::MissingField,
                    sprintf(
                        '%s "%s" is not one of %s',
                        $field,
                        self::shorten($values[$field]),
                        implode(', ', $allowed),
                    ),
                ];
            }
        }

        $dates = [];
        foreach (self::DATES as $field) {
            $dates[$field] = null;
            if ($values[$field] === '') {
                continue;
            }
            try {
                $dates[$field] = $this->dates->parse($values[$field]);
            } catch (InvalidDate $e) {
                $problems[] = [
                    Reason::BadDate,
                    sprintf('%s "%s" %s', $field, self::shorten($values[$field]), $e->getMessage()),
                ];
            }
        }
        if ($dates['starts_at'] !== null && $dates['ends_at'] !== null && $dates['ends_at'] < $dates['starts_at']) {
            $problems[] = [
                Reason::EndsBeforeStart,
                sprintf('ends_at "%s" is before starts_at "%s"', $values['ends_at'], $values['starts_at']),
            ];
        }

        return new ValidatedRow(
            line: $record->line,
            fileLine: $record->fileLine,
            cells: $record->cells,
            email: mb_substr($values['email'], 0, self::MAX_KEY_LENGTH),
            firstName: $values['first_name'],
            lastName: $values['last_name'],
            courseCode: mb_substr($values['course_code'], 0, self::MAX_KEY_LENGTH),
            role: $values['role'],
            startsAt: $dates['starts_at'],
            endsAt: $dates['ends_at'],
            status: $values['status'],
            sourceUpdatedAt: $dates['source_updated_at'],
            reason: self::mostImportant(array_column($problems, 0)),
            message: $problems === [] ? null : implode('; ', array_column($problems, 1)),
        );
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private function normalise(array $fields): array
    {
        $values = [];
        foreach ($fields as $name => $value) {
            $values[$name] = match ($name) {
                'email' => $this->normalizer->email($value),
                'first_name', 'last_name' => $this->normalizer->name($value),
                'course_code' => $this->normalizer->courseCode($value),
                'role', 'status' => $this->normalizer->keyword($value),
                default => $this->normalizer->key($value),
            };
        }

        return $values;
    }

    /**
     * @param list<Reason> $reasons
     */
    private static function mostImportant(array $reasons): ?Reason
    {
        foreach (Reason::VALIDATION_ORDER as $reason) {
            if (in_array($reason, $reasons, true)) {
                return $reason;
            }
        }

        return null;
    }

    private static function shorten(string $value): string
    {
        return mb_strlen($value) > 80 ? mb_substr($value, 0, 79) . '…' : $value;
    }
}
