<?php

declare(strict_types=1);

namespace App\Import;

/**
 * One value that an update changes, for example status: active → suspended.
 */
final readonly class Change
{
    public function __construct(
        public string $column,
        public string $old,
        public string $new,
    ) {
    }
}
