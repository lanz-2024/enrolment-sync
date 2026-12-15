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
        // Without the byte order mark Excel reads the file as Windows-1252 and garbles names like Māia.
        fwrite($stream, "\xEF\xBB\xBF");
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
     * Spreadsheets run cells that start with = + - @ as formulas, and the values come from outside.
     * A cell can also start inside a value: where Excel splits on semicolons, "x;=1" is two cells.
     * The added quote changes such a value, which is the price of opening the file safely.
     */
    private static function neutralise(string $cell): string
    {
        // Every match consumes its whole run of white space, so long runs are read only once.
        $safe = preg_replace_callback(
            '/((?:^|[;|\t\r\n])[\s"]*+)([=+\-@＝＋－＠]?)/u',
            static fn (array $match): string => $match[1] . ($match[2] === '' ? '' : "'" . $match[2]),
            $cell,
        ) ?? "'" . $cell;

        return $safe !== '' && str_contains("\t\r\n", $safe[0]) ? "'" . $safe : $safe;
    }
}
