<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Exception\OutputError;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportRun;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\PlanRow;

/**
 * Prints a plan row by row, so the output of a large import is never held in memory.
 */
final readonly class PlanPrinter
{
    /**
     * @param resource $stream
     */
    public function __construct(private mixed $stream)
    {
    }

    /**
     * The shape the brief prescribes, for dry runs and real imports alike.
     */
    public function json(Plan $plan): void
    {
        $this->write('{"rows":[');
        $separator = '';
        foreach ($plan->rows() as $row) {
            $this->write($separator . json_encode([
                'line' => $row->line,
                'action' => $row->action->value,
                'reason' => $row->reason->value,
            ], JSON_THROW_ON_ERROR));
            $separator = ',';
        }
        $this->write("]}\n");
    }

    /**
     * @param ?ImportRun $run null for a dry run
     */
    public function text(Plan $plan, ?ImportRun $run): void
    {
        $format = "%6s  %9s  %-9s  %-21s  %s\n";
        $this->write(sprintf($format, 'line', 'file line', 'action', 'reason', 'details'));
        foreach ($plan->rows() as $row) {
            $this->write(sprintf(
                $format,
                $row->line,
                $row->fileLine,
                $row->action->value,
                $row->reason->value,
                self::details($row),
            ));
        }

        $summary = $plan->summary;
        if ($summary->removals > 0) {
            $this->write(sprintf(
                "\nStored enrolments that are not in the file (%s):\n",
                $run === null ? 'an import removes them' : 'removed',
            ));
            foreach ($plan->removals() as $removal) {
                $this->write(sprintf("  %s  %s  %s\n", $removal->email, $removal->courseCode, $removal->role));
            }
        }

        $counts = array_map(
            static fn (Action $action): string => sprintf('%s %d', $action->value, $summary->count($action)),
            Action::cases(),
        );
        $this->write(sprintf(
            "\n%d rows: %s\nRejected rows: %d\nRemovals: %d\n%s\n",
            $summary->total,
            implode(', ', $counts),
            $summary->rejected(),
            $summary->removals,
            $run === null ? 'Dry run: nothing was written.' : sprintf('Applied: import run #%d', $run->id),
        ));
    }

    private static function details(PlanRow $row): string
    {
        $details = [trim("{$row->email} {$row->courseCode}")];
        foreach ($row->changes ?? [] as $field => [$old, $new]) {
            $details[] = sprintf('%s: %s -> %s', $field, $old, $new);
        }
        if ($row->message !== null) {
            $details[] = $row->message;
        }

        return implode('; ', $details);
    }

    private function write(string $text): void
    {
        // Output that is cut short must not look like success.
        if (@fwrite($this->stream, $text) !== strlen($text)) {
            throw new OutputError('the output could not be written completely');
        }
    }
}
