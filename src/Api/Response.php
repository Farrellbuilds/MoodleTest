<?php

declare(strict_types=1);

namespace App\Api;

use Closure;

/**
 * An HTTP response. The body is written by a function, so a large CSV can be sent
 * a row at a time instead of being built as one big string.
 */
final readonly class Response
{
    /**
     * @param array<string, string> $headers
     * @param Closure(resource): void $body writes the body to the given stream
     */
    public function __construct(
        public int $status,
        public array $headers,
        public Closure $body,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(int $status, array $data): self
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        return new self($status, ['Content-Type' => 'application/json'], static function ($out) use ($json): void {
            fwrite($out, $json);
        });
    }

    public static function error(int $status, string $message): self
    {
        return self::json($status, ['error' => $message]);
    }

    /**
     * Writes the response to the client. Only public/index.php calls this; tests read the body instead.
     */
    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }

        $out = fopen('php://output', 'wb');
        ($this->body)($out);
        fclose($out);
    }

    /**
     * The whole body as a string, for tests.
     */
    public function bodyText(): string
    {
        $out = fopen('php://memory', 'w+b');
        ($this->body)($out);
        rewind($out);
        $text = (string) stream_get_contents($out);
        fclose($out);

        return $text;
    }
}
