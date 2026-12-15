<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The file as a whole cannot be read as an enrolment CSV, so no row can be trusted.
 */
final class CsvFormatError extends SyncException
{
}
