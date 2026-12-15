<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * The entry point an import came through, recorded with each run.
 */
enum ImportSource: string
{
    case Cli = 'cli';
    case Api = 'api';
    case Mcp = 'mcp';
}
