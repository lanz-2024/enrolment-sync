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
        $exact = $aliased = [];
        foreach ($cells as $position => $cell) {
            $written = self::normalise($cell);
            if (in_array($written, self::REQUIRED, true)) {
                $exact[$written][] = $position;
            } elseif (isset(self::ALIASES[$written])) {
                $aliased[self::ALIASES[$written]][] = $position;
            }
        }

        $columns = [];
        // A column with the name itself wins; an alias next to it is just another unknown column.
        foreach ($exact + $aliased as $name => $positions) {
            if (count($positions) > 1) {
                throw new CsvFormatError(sprintf(
                    'the header has two columns for %s: "%s" and "%s"',
                    $name,
                    trim($cells[$positions[0]]),
                    trim($cells[$positions[1]]),
                ));
            }
            $columns[$name] = $positions[0];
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
     * How many cells a row needs to reach every required column.
     */
    public function requiredWidth(): int
    {
        $last = 0;
        foreach ($this->columns as $position) {
            $last = max($last, $position);
        }

        return $last + 1;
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
        $name = self::normalise($cell);

        return self::ALIASES[$name] ?? $name;
    }

    private static function normalise(string $cell): string
    {
        $name = strtolower(str_replace("\u{FEFF}", '', $cell));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $name), '_');
    }
}
