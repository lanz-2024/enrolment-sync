<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * One data record, as it was in the file apart from the conversion to UTF-8.
 */
final readonly class CsvRecord
{
    /**
     * @param int                   $line          1-based data record number: header and blank records excluded
     * @param int                   $fileLine      physical line the record starts on, as a text editor shows it
     * @param int                   $physicalLines how many physical lines the record covers
     * @param list<string>          $cells         every cell in file order, including unknown columns
     * @param array<string, string> $fields        canonical column name => cell ('' when the cell is absent)
     * @param int                   $headerWidth   number of columns in the header
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public int $physicalLines,
        public array $cells,
        public array $fields,
        public int $headerWidth,
    ) {
    }

    public function hasTooFewCells(): bool
    {
        return count($this->cells) < $this->headerWidth;
    }

    /**
     * Extra cells only matter when they hold something; trailing delimiters are common and harmless.
     */
    public function hasTooManyCells(): bool
    {
        foreach (array_slice($this->cells, $this->headerWidth) as $extra) {
            if (trim($extra) !== '') {
                return true;
            }
        }

        return false;
    }
}
