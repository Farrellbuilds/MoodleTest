<?php

declare(strict_types=1);

namespace App\Import;

/**
 * A stored enrolment that is not in the file, so the import deletes it.
 */
final readonly class Removal
{
    public function __construct(
        public string $email,
        public string $courseCode,
    ) {
    }
}
