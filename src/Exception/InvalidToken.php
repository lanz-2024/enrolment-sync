<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * A preview token is malformed, expired, or was issued for something else.
 */
final class InvalidToken extends SyncException
{
}
