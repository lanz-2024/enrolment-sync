<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * PostgreSQL could not be reached or refused a statement.
 */
final class DatabaseError extends SyncException
{
}
