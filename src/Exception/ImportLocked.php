<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * Another import holds the import lock and did not finish in time.
 */
final class ImportLocked extends SyncException
{
}
