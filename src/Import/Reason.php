<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Why a row got its action. The brief fixes this list, so problems it has no code for (an unknown
 * role or status, a wrong number of fields) are reported as missing_field with a precise message.
 */
enum Reason: string
{
    case Ok = 'ok';
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case RoleConflictInFile = 'role_conflict_in_file';
    case StaleSource = 'stale_source';
    case DuplicateInFile = 'duplicate_in_file';

    /**
     * Validation failures, most important first: a row with several problems reports the first.
     */
    public const array VALIDATION_ORDER = [
        self::InvalidEmail,
        self::MissingField,
        self::BadDate,
        self::EndsBeforeStart,
    ];
}
