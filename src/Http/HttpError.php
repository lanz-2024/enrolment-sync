<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * A request that cannot be served, with the status and code the client gets.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
