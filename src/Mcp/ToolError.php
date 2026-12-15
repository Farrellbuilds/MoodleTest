<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

/**
 * A tool call that cannot be done, with a message for the agent (bad arguments, a bad token).
 * The server sends it back as a tool result marked isError, so the agent can read it and react.
 */
final class ToolError extends RuntimeException
{
}
