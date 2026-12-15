<?php

declare(strict_types=1);

namespace App\Cli;

use App\Import\Staging;

/**
 * Writes {"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}, exactly the brief's shape.
 * One row at a time, so a large file never sits in memory as one big string.
 */
final class JsonOutput
{
    /**
     * @param resource $out
     */
    public static function write($out, Staging $staging): void
    {
        fwrite($out, '{"rows":[');
        $separator = '';

        foreach ($staging->rows() as $row) {
            fwrite($out, $separator . json_encode(
                ['line' => $row->line, 'action' => $row->action?->value, 'reason' => $row->reason?->value],
                JSON_THROW_ON_ERROR,
            ));
            $separator = ',';
        }

        fwrite($out, "]}\n");
    }
}
