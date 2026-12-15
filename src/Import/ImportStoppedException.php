<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/**
 * The import stopped before writing anything, for a reason outside the file:
 * no enrolments table, another import held the lock for too long, or (in the API) the
 * database changed since the preview.
 */
final class ImportStoppedException extends RuntimeException
{
}
