<?php

declare(strict_types=1);

namespace App\Import;

/**
 * A row as the staging table holds it, after the checks that have run so far.
 */
final readonly class StagedRow
{
    /**
     * @param Action|null $action null until the row is compared with the database
     * @param list<RowError> $errors every validation error, most important first
     * @param list<string> $rawFields the values exactly as they are in the file
     * @param list<Change> $changes what an update changes, empty for any other action
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public ?Action $action,
        public ?Reason $reason,
        public array $errors,
        public array $rawFields,
        public array $changes = [],
    ) {
    }
}
