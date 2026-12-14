<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/**
 * A problem with the file as a whole. Nothing from the file is imported.
 */
final class ImportFileException extends RuntimeException
{
}
