<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Writes rejects.csv: every skipped or conflicting row with its original values and the reason.
 */
final class RejectsWriter
{
    /**
     * @param resource $stream
     */
    public function write(Plan $plan, $stream): void
    {
        self::put($stream, ['line', 'file_line', 'reason', 'message', ...$plan->header]);
        foreach ($plan->rejects() as $row) {
            self::put($stream, [
                (string) $row->line,
                (string) $row->fileLine,
                $row->reason->value,
                $row->message,
                ...$row->cells,
            ]);
        }
    }

    /**
     * @param resource     $stream
     * @param list<string> $cells
     */
    private static function put($stream, array $cells): void
    {
        fputcsv($stream, array_map(self::neutralise(...), $cells), ',', '"', '', "\r\n");
    }

    /**
     * Spreadsheets run cells that start with these characters as formulas, and the values come from
     * outside. The added quote changes such a value, which is the price of opening the file safely.
     */
    private static function neutralise(string $cell): string
    {
        return $cell !== '' && str_contains("=+-@\t\r", $cell[0]) ? "'" . $cell : $cell;
    }
}
