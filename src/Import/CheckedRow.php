<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;

/**
 * A row after cleaning and validation. A value is null when it is missing or invalid.
 */
final readonly class CheckedRow
{
    /**
     * @param list<RowError> $errors most important first, empty when the row is valid
     */
    public function __construct(
        public RawRow $raw,
        public array $errors,
        public ?string $email = null,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $courseCode = null,
        public ?string $role = null,
        public ?DateTimeImmutable $startsAt = null,
        public ?DateTimeImmutable $endsAt = null,
        public ?string $status = null,
        public ?DateTimeImmutable $sourceUpdatedAt = null,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
