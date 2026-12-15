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
     * @param int                   $requiredWidth cells needed to reach every required column
     * @param bool                  $textAfterQuote a quoted field is followed by more text: "a"b
     * @param bool                  $swallowedRow  a quoted field seems to hold a whole row
     * @param bool                  $loneCarriageReturn holds a "\r" that did not end the line
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public int $physicalLines,
        public array $cells,
        public array $fields,
        public int $headerWidth,
        public int $requiredWidth,
        public bool $textAfterQuote = false,
        public bool $swallowedRow = false,
        public bool $loneCarriageReturn = false,
    ) {
    }

    /**
     * True when this is probably several rows, so that the rows after the first would go unnoticed.
     */
    public function looksLikeJoinedRows(): bool
    {
        return $this->isJoinedByQuote()
            || $this->isJoinedByCarriageReturn()
            || $this->isJoinedWithoutLineBreak();
    }

    /**
     * A stray quote probably swallowed the rows after it. The cell count alone does not show that:
     * the quote usually ends inside a later row, and what is left of that row can make the count
     * right again.
     */
    public function isJoinedByQuote(): bool
    {
        return $this->physicalLines > 1
            && ($this->textAfterQuote || $this->swallowedRow || $this->hasTooFewCells() || $this->hasTooManyCells());
    }

    /**
     * In a file whose lines end in "\n", some tools still write "\r" alone between two rows.
     */
    public function isJoinedByCarriageReturn(): bool
    {
        return $this->loneCarriageReturn && $this->hasTooManyCells();
    }

    /**
     * Pasting one export after another leaves two rows on one line when the first has no line break
     * at its end. The last cell of one row and the first of the next then count as one.
     */
    public function isJoinedWithoutLineBreak(): bool
    {
        return $this->hasTooManyCells()
            && count($this->cells) >= $this->headerWidth + count(Header::REQUIRED) - 1;
    }

    public function hasTooFewCells(): bool
    {
        return count($this->cells) < $this->headerWidth;
    }

    /**
     * Optional columns at the end may be left out, as many exporters do for empty ones.
     */
    public function lacksRequiredCells(): bool
    {
        return count($this->cells) < $this->requiredWidth;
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
