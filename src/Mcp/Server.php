<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\ImportFileException;
use App\Import\ImportStoppedException;
use JsonException;
use PDOException;
use Throwable;

/**
 * An MCP server over stdio: the agent starts this program, writes one JSON-RPC message per line
 * to its stdin, and reads one answer per line from its stdout. Nothing else may go to stdout.
 *
 * Only four messages matter here:
 * - initialize: the agent says hello; we answer with our protocol version and that we have tools.
 * - notifications/initialized (or any notification): a message without "id", which gets no answer.
 * - tools/list: the two tools and their arguments.
 * - tools/call: run one tool.
 * ping is answered too, because the protocol says a server must.
 */
final class Server
{
    /** Protocol versions this server can speak, newest first. */
    private const array PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    // JSON-RPC error codes.
    private const int PARSE_ERROR = -32700;
    private const int INVALID_REQUEST = -32600;
    private const int METHOD_NOT_FOUND = -32601;
    private const int INVALID_PARAMS = -32602;

    public function __construct(private readonly ImportTools $tools)
    {
    }

    /**
     * Answers messages until the agent closes stdin.
     *
     * @param resource $in
     * @param resource $out
     */
    public function run($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            if (trim($line) === '') {
                continue;
            }

            $answer = $this->handle($line);

            if ($answer !== null) {
                fwrite($out, json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                fflush($out);
            }
        }
    }

    /**
     * @return array<string, mixed>|null the answer, or null for a notification
     */
    public function handle(string $line): ?array
    {
        try {
            $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return self::error(null, self::PARSE_ERROR, 'Not valid JSON: ' . $e->getMessage());
        }

        if (!is_array($message) || array_is_list($message) || !is_string($message['method'] ?? null)) {
            return self::error(null, self::INVALID_REQUEST, 'Expected one JSON-RPC message with a "method".');
        }

        // A message without an id is a notification, and a notification never gets an answer.
        if (!array_key_exists('id', $message)) {
            return null;
        }

        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($message['method']) {
            'initialize' => self::result($id, self::initialize($params)),
            'ping' => self::result($id, new \stdClass()),
            'tools/list' => self::result($id, ['tools' => ImportTools::definitions()]),
            'tools/call' => $this->callTool($id, $params),
            default => self::error($id, self::METHOD_NOT_FOUND, "Unknown method: {$message['method']}"),
        };
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private static function initialize(array $params): array
    {
        $asked = $params['protocolVersion'] ?? null;

        return [
            // Use the agent's version when we know it; otherwise offer our newest, and the agent decides.
            'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
            'instructions' => 'Call preview_import first and show the preview to a person. '
                . 'apply_import needs the token from that preview.',
        ];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name) || !is_array($arguments)) {
            return self::error($id, self::INVALID_PARAMS, 'tools/call needs a "name" and an "arguments" object.');
        }

        // A tool that fails still answers with a result, marked isError, so the agent sees the message.
        try {
            $data = $this->tools->call($name, $arguments);
            $isError = false;
        } catch (ToolError | ImportFileException | ImportStoppedException $e) {
            $data = ['error' => $e->getMessage()];
            $isError = true;
        } catch (PDOException $e) {
            $data = ['error' => 'Database error: ' . $e->getMessage()];
            $isError = true;
        } catch (Throwable $e) {
            $data = ['error' => 'Unexpected error: ' . $e->getMessage()];
            $isError = true;
        }

        $text = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
