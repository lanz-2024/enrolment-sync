<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class PlanSummary
{
    /**
     * @param array<string, int> $byAction every action, including those with no rows
     * @param array<string, int> $byReason every reason, including those with no rows
     */
    public function __construct(
        public int $total,
        public array $byAction,
        public array $byReason,
        public int $removals,
    ) {
    }

    /**
     * The counterpart of toArray(). PostgreSQL does not keep the key order of jsonb, so it is restored.
     *
     * @param array{total: int, byAction: array<string, int>, byReason: array<string, int>, removals: int} $data
     */
    public static function fromArray(array $data): self
    {
        $byAction = [];
        foreach (Action::cases() as $action) {
            $byAction[$action->value] = $data['byAction'][$action->value] ?? 0;
        }
        $byReason = [];
        foreach (Reason::cases() as $reason) {
            $byReason[$reason->value] = $data['byReason'][$reason->value] ?? 0;
        }

        return new self($data['total'], $byAction, $byReason, $data['removals']);
    }

    public function count(Action $action): int
    {
        return $this->byAction[$action->value];
    }

    public function rejected(): int
    {
        return $this->count(Action::Skip) + $this->count(Action::Conflict);
    }

    /**
     * @return array{total: int, byAction: array<string, int>, byReason: array<string, int>, removals: int}
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'byAction' => $this->byAction,
            'byReason' => $this->byReason,
            'removals' => $this->removals,
        ];
    }
}
