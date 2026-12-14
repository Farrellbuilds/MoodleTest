<?php

declare(strict_types=1);

namespace App\Import;

final readonly class RawRow
{
    /**
     * @param int $line the data row number, starting at 1 after the header
     * @param int $fileLine the line in the file where the row starts, as a text editor counts it (the header is line 1)
     * @param list<string> $fields the values exactly as they are in the file
     */
    public function __construct(
        public int $line,
        public int $fileLine,
        public array $fields,
    ) {
    }
}
