<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A stored enrolment that the file no longer mentions.
 */
final readonly class Removal
{
    public function __construct(
        public string $email,
        public string $courseCode,
        public string $role,
        public string $status,
        public \DateTimeImmutable $endsAt,
    ) {
    }
}
