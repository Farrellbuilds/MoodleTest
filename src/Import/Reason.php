<?php

declare(strict_types=1);

namespace App\Import;

/**
 * The reason codes from the brief.
 */
enum Reason: string
{
    // Validation errors. The order matters: when a row has several, the earliest one here is reported.
    case MissingField = 'missing_field';
    case InvalidEmail = 'invalid_email';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';

    // Results of comparing a valid row with other rows or with the database.
    case Ok = 'ok';
    case RoleConflictInFile = 'role_conflict_in_file';
    case DuplicateInFile = 'duplicate_in_file';
    case StaleSource = 'stale_source';

    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
