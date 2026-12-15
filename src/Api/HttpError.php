<?php

declare(strict_types=1);

namespace App\Api;

use RuntimeException;

/**
 * Stops a request with an HTTP status and a message for the client.
 */
final class HttpError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
