<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * Base for every failure whose message is written for the person running the import.
 */
abstract class SyncException extends \RuntimeException
{
}
