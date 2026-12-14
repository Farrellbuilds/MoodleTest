<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Why a row is invalid. The order matters: when a row has several errors, the earliest case here is reported.
 */
enum Reason: string
{
    case MissingField = 'missing_field';
    case InvalidEmail = 'invalid_email';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';

    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
