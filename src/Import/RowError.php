<?php

declare(strict_types=1);

namespace App\Import;

final readonly class RowError
{
    public function __construct(
        public Reason $reason,
        public string $message,
    ) {
    }
}
