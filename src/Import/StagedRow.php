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

    /**
     * Builds a row from a database record: the staging table, or the API's saved preview.
     *
     * @param array<string, string|int|null> $record with line, file_line, action, reason,
     *     and errors, raw_fields and changes as JSON text
     */
    public static function fromRecord(array $record): self
    {
        /** @var list<array{reason: string, message: string}> $errors */
        $errors = json_decode((string) $record['errors'], true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array{column: string, old: string, new: string}> $changes */
        $changes = json_decode((string) $record['changes'], true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $rawFields */
        $rawFields = json_decode((string) $record['raw_fields'], true, flags: JSON_THROW_ON_ERROR);

        return new self(
            line: (int) $record['line'],
            fileLine: (int) $record['file_line'],
            action: $record['action'] === null ? null : Action::from((string) $record['action']),
            reason: $record['reason'] === null ? null : Reason::from((string) $record['reason']),
            errors: array_map(
                static fn (array $error): RowError => new RowError(Reason::from($error['reason']), $error['message']),
                $errors,
            ),
            rawFields: $rawFields,
            changes: array_map(
                static fn (array $change): Change => new Change($change['column'], $change['old'], $change['new']),
                $changes,
            ),
        );
    }
}
