<?php

declare(strict_types=1);

namespace App\Import;

/**
 * What an import found, and for apply, what it did.
 */
final readonly class ImportResult
{
    /**
     * @param list<string> $header the file's column names, normalised
     * @param Staging $staging the file's rows with their final action and reason
     * @param bool $tableExists false when the enrolments table did not exist (a dry run then shows every valid row as new)
     * @param bool $applied true when the changes were written to the database
     */
    public function __construct(
        public array $header,
        public Staging $staging,
        public bool $tableExists,
        public bool $applied,
    ) {
    }
}
