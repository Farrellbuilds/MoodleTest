<?php

declare(strict_types=1);

namespace App\Cli;

use App\Import\Explain;
use App\Import\ImportResult;
use App\Import\StagedRow;

/**
 * Writes the result for a person to read: one line per row, then a summary,
 * the removals and the pauses (DECISIONS.md: "The CLI").
 */
final class TextOutput
{
    /**
     * @param resource $out
     */
    public static function write($out, ImportResult $result): void
    {
        $staging = $result->staging;

        foreach ($staging->rows() as $row) {
            fwrite($out, self::rowLine($row) . "\n");
        }

        $counts = [];

        foreach ($staging->actionCounts() as $action => $count) {
            $counts[] = "$count $action";
        }

        fwrite($out, "\nSummary: " . implode(', ', $counts) . "\n");

        if (!$result->tableExists) {
            fwrite($out, "Note: the enrolments table does not exist yet, so every valid row is shown as new.\n");
        }

        $removalCount = $staging->removalCount();
        fwrite($out, ($result->applied ? 'Removed' : 'Will remove') . " $removalCount" . ($removalCount > 0 ? ':' : '.') . "\n");

        foreach ($staging->removals() as $removal) {
            fwrite($out, "  $removal->email · $removal->courseCode\n");
        }

        foreach ($staging->pauses() as $pause) {
            fwrite($out, Explain::pause($pause) . "\n");
        }

        fwrite($out, $result->applied ? "Import applied.\n" : "Dry run: nothing was changed.\n");
    }

    private static function rowLine(StagedRow $row): string
    {
        $line = "line $row->line (file line $row->fileLine): {$row->action?->value} / {$row->reason?->value}";
        $details = Explain::row($row);

        return $details === '' ? $line : "$line: $details";
    }
}
