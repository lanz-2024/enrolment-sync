<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What loading a file into the staging table showed about it.
 */
final readonly class StagedFile
{
    /**
     * @param int  $validRows       rows that passed validation
     * @param ?int $suspectFileLine first record that looks like several rows joined by a stray quote
     */
    public function __construct(
        public int $validRows,
        public ?int $suspectFileLine,
    ) {
    }
}
