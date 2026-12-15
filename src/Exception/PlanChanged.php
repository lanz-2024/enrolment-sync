<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The plan computed at apply time is not the one that was previewed.
 */
final class PlanChanged extends SyncException
{
}
