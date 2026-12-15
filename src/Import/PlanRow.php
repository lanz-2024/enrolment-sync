<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class PlanRow
{
    /**
     * @param ?string                                     $message explanation for people, if there is one
     * @param array<string, array{?string, ?string}>|null $changes field => [stored value, new value]
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public Action $action,
        public Reason $reason,
        public ?string $message,
        public string $email,
        public string $courseCode,
        public string $role,
        public ?array $changes,
    ) {
    }
}
