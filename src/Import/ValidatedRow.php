<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * One normalised row, ready for staging. Invalid rows keep what could be read of them: their email
 * and course still show that the file mentions the enrolment.
 */
final readonly class ValidatedRow
{
    /**
     * @param list<string> $cells   original cells, for rejects.csv
     * @param ?Reason      $reason  null when the row passed validation
     * @param ?string      $message every problem found, null when there is none
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public array $cells,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public ?\DateTimeImmutable $startsAt,
        public ?\DateTimeImmutable $endsAt,
        public string $status,
        public ?\DateTimeImmutable $sourceUpdatedAt,
        public ?Reason $reason,
        public ?string $message,
    ) {
    }

    public function isValid(): bool
    {
        return $this->reason === null;
    }
}
