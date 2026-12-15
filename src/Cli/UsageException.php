<?php

declare(strict_types=1);

namespace App\Cli;

use RuntimeException;

/**
 * The command-line arguments are wrong. The message says what is wrong; the usage line follows it.
 */
final class UsageException extends RuntimeException
{
}
