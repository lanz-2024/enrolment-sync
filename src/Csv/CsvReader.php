<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatError;
use EnrolmentSync\Exception\FileError;

/**
 * Streams an export one record at a time, so memory use does not depend on the file size.
 *
 * Physical lines are read and joined here rather than by fgetcsv(). That gives exact line numbers
 * for quoted newlines, and it lets a quote that never closes be reported: fgetcsv() would return
 * the rest of the file as a single cell without any sign that something was wrong.
 */
final class CsvReader
{
    private const array DELIMITERS = [',', ';', "\t", '|'];

    /** A longer record means a stray quote is swallowing the file. */
    private const int MAX_RECORD_BYTES = 1_048_576;

    private const int SNIFF_BYTES = 65_536;

    public readonly Header $header;

    public readonly string $sha256;

    private readonly string $delimiter;

    private readonly string $lineEnding;

    /** Physical lines read so far. */
    private int $linesRead = 0;

    /** Whether the record read last has text right after a closing quote. */
    private bool $textAfterQuote = false;

    /** Whether a line after the first one of that record has as many delimiters as a row. */
    private bool $rowLikeLine = false;

    /**
     * @param resource $handle
     */
    private function __construct(private $handle)
    {
        $this->sha256 = $this->hash();
        $this->skipByteOrderMark();
        $this->lineEnding = $this->detectLineEnding();

        $first = $this->firstLine();
        // In UTF-16 every character of the header has a NUL byte. One further down is only stray.
        if (str_contains($first, "\0")) {
            throw new CsvFormatError('the file looks like UTF-16 without a byte order mark: export it as UTF-8');
        }
        $this->delimiter = self::detectDelimiter($first);
        $headerLine = $this->linesRead;
        $record = $this->completeRecord($first);
        $cells = $this->parse($record);
        if ($this->isHeaderJoinedWithRow($record, $cells)) {
            throw new CsvFormatError(sprintf(
                'the header on line %d looks joined with the row after it: '
                . 'check for an unclosed quote, a lone carriage return or a missing line break',
                $headerLine,
            ));
        }
        $this->header = Header::fromCells($cells);
    }

    public static function open(string $path): self
    {
        if (!file_exists($path)) {
            throw new FileError(sprintf('file not found: %s', $path));
        }
        if (is_dir($path)) {
            throw new FileError(sprintf('%s is a directory, not a file', $path));
        }
        if (!is_file($path)) {
            throw new FileError(sprintf('%s is not a regular file', $path));
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new FileError(sprintf('cannot read %s: check the file permissions', $path));
        }
        if ((fstat($handle)['size'] ?? 0) === 0) {
            throw new FileError(sprintf('%s is empty', $path));
        }

        return new self($handle);
    }

    public function __destruct()
    {
        fclose($this->handle);
    }

    /**
     * Can be consumed once: the file is read as the generator advances.
     *
     * @return \Generator<int, CsvRecord>
     */
    public function records(): \Generator
    {
        $line = 0;
        while (($first = $this->readLine()) !== null) {
            $fileLine = $this->linesRead;
            $record = rtrim($this->completeRecord($first), "\r\n");
            $cells = $this->parse($record);
            if (self::isBlank($cells)) {
                continue;
            }

            yield new CsvRecord(
                line: ++$line,
                fileLine: $fileLine,
                physicalLines: $this->linesRead - $fileLine + 1,
                cells: $cells,
                fields: $this->header->fields($cells),
                headerWidth: $this->header->width(),
                requiredWidth: $this->header->requiredWidth(),
                textAfterQuote: $this->textAfterQuote,
                swallowedRow: $this->hasSwallowedRow($cells),
                loneCarriageReturn: preg_match('/\r(?!\n)/', $record) === 1,
            );
        }
    }

    /**
     * Hashes through the handle that is parsed next, so both see the same file even if the path
     * is replaced in between.
     */
    private function hash(): string
    {
        $context = hash_init('sha256');
        hash_update_stream($context, $this->handle);
        rewind($this->handle);

        return hash_final($context);
    }

    /**
     * Skips a UTF-8 byte order mark; a UTF-16 one switches to a converted copy of the file.
     */
    private function skipByteOrderMark(): void
    {
        $start = (string) fread($this->handle, 3);
        if (str_starts_with($start, "\xFF\xFE")) {
            $this->convertFromUtf16('UTF-16LE');
        } elseif (str_starts_with($start, "\xFE\xFF")) {
            $this->convertFromUtf16('UTF-16BE');
        } else {
            fseek($this->handle, str_starts_with($start, "\xEF\xBB\xBF") ? 3 : 0);
        }
    }

    /**
     * Not done with the convert.iconv stream filter: that ends the stream at the first malformed
     * character, and every row after it would silently be treated as absent from the file.
     * mbstring substitutes the character and carries on. php://temp moves to disk above 1 MB.
     */
    private function convertFromUtf16(string $encoding): void
    {
        $converted = fopen('php://temp/maxmemory:1048576', 'w+b');
        \assert($converted !== false);
        $highByte = $encoding === 'UTF-16LE' ? 1 : 0;

        fseek($this->handle, 2);
        $carry = '';
        while (!feof($this->handle)) {
            $chunk = $carry . fread($this->handle, self::SNIFF_BYTES);
            $usable = strlen($chunk) & ~1;
            // The first half of a surrogate pair waits for its other half in the next chunk.
            if ($usable >= 2 && (ord($chunk[$usable - 2 + $highByte]) & 0xFC) === 0xD8) {
                $usable -= 2;
            }
            $carry = substr($chunk, $usable);
            fwrite($converted, self::toUtf8(substr($chunk, 0, $usable), $encoding));
        }
        if ($carry !== '') {
            fwrite($converted, self::toUtf8($carry, $encoding));
        }

        rewind($converted);
        fclose($this->handle);
        $this->handle = $converted;
    }

    /**
     * "\n" also covers "\r\n". A file with only "\r" comes from old Mac tools.
     */
    private function detectLineEnding(): string
    {
        $position = (int) ftell($this->handle);
        $start = (string) fread($this->handle, self::SNIFF_BYTES);
        fseek($this->handle, $position);

        return str_contains($start, "\r") && !str_contains($start, "\n") ? "\r" : "\n";
    }

    private function readLine(): ?string
    {
        $line = $this->lineEnding === "\n"
            ? fgets($this->handle, self::MAX_RECORD_BYTES + 2)
            : stream_get_line($this->handle, self::MAX_RECORD_BYTES + 1, "\r");
        if ($line === false) {
            return null;
        }

        $this->linesRead++;
        if (strlen($line) > self::MAX_RECORD_BYTES) {
            throw new CsvFormatError(sprintf('line %d is longer than 1 MB', $this->linesRead));
        }

        return $this->lineEnding === "\n" ? $line : $line . "\n";
    }

    /**
     * Adds physical lines until every quoted field is closed.
     */
    private function completeRecord(string $record): string
    {
        $startLine = $this->linesRead;
        $this->textAfterQuote = false;
        $this->rowLikeLine = false;
        $open = $this->endsInsideQuotes($record, false);
        while ($open) {
            $next = $this->readLine();
            if ($next === null || strlen($record) + strlen($next) > self::MAX_RECORD_BYTES) {
                throw new CsvFormatError(sprintf(
                    'a quoted field in the record starting on line %d is never closed',
                    $startLine,
                ));
            }
            $record .= $next;
            $this->rowLikeLine = $this->rowLikeLine || $this->hasDelimitersOfARow($next);
            $open = $this->endsInsideQuotes($next, true);
        }

        return $record;
    }

    /**
     * Follows str_getcsv(): a quote opens a field only at its start (leading white space allowed),
     * so the one in `5" pipe` is an ordinary character.
     *
     * @param bool $inside whether a quoted field was already open before this line
     */
    private function endsInsideQuotes(string $line, bool $inside): bool
    {
        if (!str_contains($line, '"')) {
            return $inside;
        }

        $space = str_replace($this->delimiter, '', " \t\r\n\v\f");
        $position = 0;
        while (true) {
            if (!$inside) {
                $position += strspn($line, $space, $position);
                $inside = ($line[$position] ?? '') === '"';
                $position += $inside ? 1 : 0;
            }
            $quoted = $inside;
            while ($inside) {
                $quote = strpos($line, '"', $position);
                if ($quote === false) {
                    return true;
                }
                $inside = ($line[$quote + 1] ?? '') === '"';
                $position = $quote + ($inside ? 2 : 1);
            }
            if ($quoted) {
                $position += strspn($line, $space, $position);
                if (!in_array($line[$position] ?? '', ['', $this->delimiter], true)) {
                    $this->textAfterQuote = true;
                }
            }

            $next = strpos($line, $this->delimiter, $position);
            if ($next === false) {
                return false;
            }
            $position = $next + 1;
        }
    }

    /**
     * The row would count as extra column names and disappear.
     *
     * @param list<string> $cells
     */
    private function isHeaderJoinedWithRow(string $record, array $cells): bool
    {
        if ($this->hasSwallowedRow($cells) || (substr_count($record, "\n") > 1 && $this->textAfterQuote)) {
            return true;
        }

        $parts = preg_split('/\r(?!\n)/', $record) ?: [];

        return count(array_filter($parts, $this->hasDelimitersOfARow(...))) > 1
            || self::isHeaderWithoutLineBreak($cells);
    }

    /**
     * The last column name and the first cell of the row then count as one. Many cells alone prove
     * nothing, because a header may have any number of unknown columns, but none is named like an
     * email address.
     *
     * @param list<string> $cells
     */
    private static function isHeaderWithoutLineBreak(array $cells): bool
    {
        return count($cells) >= 2 * count(Header::REQUIRED) - 1
            && str_contains(implode('', $cells), '@');
    }

    /**
     * The delimiters must also be inside the field that spans the lines: after a note in an early
     * column, the last line of the note goes on with the rest of its own row.
     *
     * @param list<string> $cells of the record read last
     */
    private function hasSwallowedRow(array $cells): bool
    {
        if (!$this->rowLikeLine) {
            return false;
        }
        foreach ($cells as $cell) {
            if (str_contains($cell, "\n") && $this->hasDelimitersOfARow($cell)) {
                return true;
            }
        }

        return false;
    }

    private function hasDelimitersOfARow(string $text): bool
    {
        return substr_count($text, $this->delimiter) >= count(Header::REQUIRED) - 1;
    }

    /**
     * @return list<string>
     */
    private function parse(string $record): array
    {
        $record = rtrim($record, "\r\n");
        $isUtf8 = mb_check_encoding($record, 'UTF-8');

        $cells = [];
        foreach (str_getcsv($record, $this->delimiter, '"', '') as $cell) {
            $cell = (string) $cell;
            if (!$isUtf8 && !mb_check_encoding($cell, 'UTF-8')) {
                $cell = self::toUtf8($cell, 'Windows-1252');
            }
            // PostgreSQL cannot store NUL in text.
            $cells[] = str_replace("\0", '', $cell);
        }

        return $cells;
    }

    private static function toUtf8(string $bytes, string $encoding): string
    {
        $text = mb_convert_encoding($bytes, 'UTF-8', $encoding);
        if ($text === false) {
            throw new CsvFormatError(sprintf('the file cannot be converted from %s to UTF-8', $encoding));
        }

        return $text;
    }

    /**
     * @param list<string> $cells
     */
    private static function isBlank(array $cells): bool
    {
        return trim(implode('', $cells)) === '';
    }

    private function firstLine(): string
    {
        while (($line = $this->readLine()) !== null) {
            // Excel writes "sep=;" above the header to announce the delimiter.
            if (trim($line) !== '' && preg_match('/^"?sep=.?"?$/i', rtrim($line, "\r\n")) !== 1) {
                return $line;
            }
        }

        throw new CsvFormatError('the file has no header line');
    }

    private static function detectDelimiter(string $line): string
    {
        $best = self::DELIMITERS[0];
        $bestScore = -1;
        foreach (self::DELIMITERS as $delimiter) {
            /** @var list<string> $cells */
            $cells = str_getcsv($line, $delimiter, '"', '');
            $score = Header::countRequired($cells);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$delimiter, $score];
            }
        }

        return $best;
    }
}
