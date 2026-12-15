<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A row someone has to fix, with the cells exactly as the file had them.
 */
final readonly class RejectedRow
{
    /**
     * @param list<string> $cells
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public Reason $reason,
        public string $message,
        public array $cells,
    ) {
    }
}
