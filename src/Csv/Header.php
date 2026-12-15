<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatError;

/**
 * Maps the header cells of one file to the column names the import works with.
 */
final readonly class Header
{
    public const array REQUIRED = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /** Names used by other exporting systems, after normalisation. */
    private const array ALIASES = [
        'email_address' => 'email',
        'e_mail' => 'email',
        'mail' => 'email',
        'firstname' => 'first_name',
        'given_name' => 'first_name',
        'forename' => 'first_name',
        'lastname' => 'last_name',
        'surname' => 'last_name',
        'family_name' => 'last_name',
        'course' => 'course_code',
        'coursecode' => 'course_code',
        'course_id' => 'course_code',
        'role_name' => 'role',
        'start' => 'starts_at',
        'start_date' => 'starts_at',
        'startdate' => 'starts_at',
        'starts' => 'starts_at',
        'start_at' => 'starts_at',
        'end' => 'ends_at',
        'end_date' => 'ends_at',
        'enddate' => 'ends_at',
        'ends' => 'ends_at',
        'end_at' => 'ends_at',
        'enrolment_status' => 'status',
        'enrollment_status' => 'status',
        'state' => 'status',
        'updated_at' => 'source_updated_at',
        'last_modified' => 'source_updated_at',
        'modified_at' => 'source_updated_at',
        'source_updated' => 'source_updated_at',
        'last_updated' => 'source_updated_at',
    ];

    /**
     * @param list<string>       $cells   as written in the file
     * @param array<string, int> $columns required column name => position
     */
    private function __construct(public array $cells, private array $columns)
    {
    }

    /**
     * @param list<string> $cells
     */
    public static function fromCells(array $cells): self
    {
        $columns = [];
        foreach ($cells as $position => $cell) {
            $name = self::canonicalName($cell);
            if (!in_array($name, self::REQUIRED, true)) {
                continue;
            }
            if (isset($columns[$name])) {
                throw new CsvFormatError(sprintf(
                    'the header has two columns for %s: "%s" and "%s"',
                    $name,
                    trim($cells[$columns[$name]]),
                    trim($cell),
                ));
            }
            $columns[$name] = $position;
        }

        $missing = array_values(array_diff(self::REQUIRED, array_keys($columns)));
        if ($missing !== []) {
            throw new CsvFormatError(sprintf(
                'the header is missing required column%s: %s',
                count($missing) === 1 ? '' : 's',
                implode(', ', $missing),
            ));
        }

        return new self($cells, $columns);
    }

    /**
     * How many different required columns these cells name; used to pick the delimiter.
     *
     * @param list<string> $cells
     */
    public static function countRequired(array $cells): int
    {
        return count(array_intersect(self::REQUIRED, array_map(self::canonicalName(...), $cells)));
    }

    public function width(): int
    {
        return count($this->cells);
    }

    /**
     * @param list<string> $cells
     *
     * @return array<string, string>
     */
    public function fields(array $cells): array
    {
        $fields = [];
        foreach ($this->columns as $name => $position) {
            $fields[$name] = $cells[$position] ?? '';
        }

        return $fields;
    }

    private static function canonicalName(string $cell): string
    {
        $name = strtolower(str_replace("\u{FEFF}", '', $cell));
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '_', $name), '_');

        return self::ALIASES[$name] ?? $name;
    }
}
