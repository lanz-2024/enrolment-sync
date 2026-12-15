<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The result could not be written, for example because the disk is full or the reader went away.
 */
final class OutputError extends SyncException
{
}
