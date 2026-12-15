<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Plain-language text for a row and a pause, shared by the CLI's text output and the MCP server.
 * The web UI has the same wording in web/src/text.ts.
 */
final class Explain
{
    /** A pause lists at most this many lines, so one bad export does not print thousands. */
    private const int MAX_LINES_SHOWN = 10;

    /**
     * Why a row has its action and reason, or what an update changes. Empty when there is nothing to add.
     */
    public static function row(StagedRow $row): string
    {
        if ($row->errors !== []) {
            return implode('; ', array_map(static fn (RowError $error): string => $error->message, $row->errors));
        }

        if ($row->changes !== []) {
            if (count($row->changes) === 1 && $row->changes[0]->column === 'source_updated_at') {
                return 'only source_updated_at changed';
            }

            return implode('; ', array_map(
                static fn (Change $change): string => "$change->column: $change->old → $change->new",
                $row->changes,
            ));
        }

        return match ($row->reason) {
            Reason::RoleConflictInFile => 'the file gives this person more than one role in this course',
            Reason::DuplicateInFile => 'an earlier row has the same email and course',
            Reason::StaleSource => 'older than the data already kept for this enrolment',
            default => '',
        };
    }

    /**
     * Which removals a pause stops, and which lines caused it.
     */
    public static function pause(Pause $pause): string
    {
        $count = count($pause->lines);
        $rows = $count === 1 ? '1 row' : "$count rows";
        $shown = array_slice($pause->lines, 0, self::MAX_LINES_SHOWN);
        $lines = ($count === 1 ? 'line ' : 'lines ') . implode(', ', $shown)
            . ($count > self::MAX_LINES_SHOWN ? ' and ' . ($count - self::MAX_LINES_SHOWN) . ' more' : '');

        return match (true) {
            $pause->isWholeFile() => "All removals paused: $rows with a broken email and no course could not be imported ($lines)",
            $pause->courseCode !== null => "Removals in $pause->courseCode paused: $rows could not be imported ($lines)",
            default => "Removals for $pause->email paused in every course: $rows with no course could not be imported ($lines)",
        };
    }
}
