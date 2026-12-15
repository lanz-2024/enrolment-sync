<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The preview was applied before; applying it again would repeat the import.
 */
final class AlreadyApplied extends SyncException
{
}
