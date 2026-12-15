<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What the import does with a row.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';

    /**
     * Whether someone has to fix the row before it can be imported.
     */
    public function isRejected(): bool
    {
        return $this === self::Skip || $this === self::Conflict;
    }
}
