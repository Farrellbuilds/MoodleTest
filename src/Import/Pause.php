<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Removals that wait, because some rows could not be imported (DECISIONS.md: "A broken row pauses removals").
 * Creates and updates still happen.
 */
final readonly class Pause
{
    /**
     * @param string|null $courseCode the course whose removals wait, or null
     * @param string|null $email the person whose enrolments are kept in every course, or null
     * @param list<int> $lines the rows that could not be imported
     */
    public function __construct(
        public ?string $courseCode,
        public ?string $email,
        public array $lines,
    ) {
    }

    /** No course and no person: every removal in the file waits. */
    public function isWholeFile(): bool
    {
        return $this->courseCode === null && $this->email === null;
    }
}
