<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ImportOptions
{
    /**
     * @param bool $keepMissing leave stored enrolments alone when the file does not mention them
     */
    public function __construct(public bool $keepMissing = false)
    {
    }
}
