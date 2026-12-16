<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Writes rejects.csv: every row that was not imported (skip or conflict), with its values as
 * they were in the file.
 */
final class RejectsWriter
{
    /**
     * The extra columns come first. A row with the wrong number of values would push columns
     * at the end out of place, so these stay lined up for every row.
     */
    private const array EXTRA_COLUMNS = ['line', 'file_line', 'reason', 'errors'];

    /**
     * @param resource $out
     * @param list<string> $header the file's column names
     * @param iterable<StagedRow> $rows every row of the file, in file order
     */
    public static function write($out, array $header, iterable $rows): void
    {
        fputcsv($out, [...self::EXTRA_COLUMNS, ...$header], escape: '');

        foreach ($rows as $row) {
            if ($row->action !== Action::Skip && $row->action !== Action::Conflict) {
                continue;
            }

            // Every problem with the row (DECISIONS.md: "Checking each row"). A row that only repeats another one has its reason.
            $errors = $row->errors === []
                ? $row->reason?->value
                : implode('; ', array_map(static fn (RowError $error): string => $error->reason->value, $row->errors));

            fputcsv($out, [$row->line, $row->fileLine, $row->reason?->value, $errors, ...$row->rawFields], escape: '');
        }
    }
}
