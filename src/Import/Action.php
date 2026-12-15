<?php

declare(strict_types=1);

namespace App\Import;

/**
 * What an import does with a row. The codes come from the brief.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';
}
