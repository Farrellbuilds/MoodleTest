<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Mcp\ImportTools;
use App\Mcp\Server;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The protocol side only: these messages never reach the database.
 */
final class ServerTest extends TestCase
{
    private Server $server;

    protected function setUp(): void
    {
        $this->server = new Server(new ImportTools(
            static fn (): PDO => throw new RuntimeException('no database in this test'),
            static fn (): DateTimeImmutable => new DateTimeImmutable(),
            'secret',
        ));
    }

    public function testInitializeUsesTheAgentsVersionWhenKnown(): void
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]);

        self::assertSame(1, $answer['id']);
        self::assertSame('2025-06-18', $answer['result']['protocolVersion']);
        self::assertSame('enrolment-sync', $answer['result']['serverInfo']['name']);
        self::assertArrayHasKey('tools', $answer['result']['capabilities']);
    }

    public function testInitializeOffersItsNewestVersionForAnUnknownOne(): void
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);

        self::assertSame('2025-11-25', $answer['result']['protocolVersion']);
    }

    public function testANotificationGetsNoAnswer(): void
    {
        self::assertNull($this->server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
    }

    public function testToolsListNamesBothTools(): void
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'tools/list']);

        self::assertSame('a', $answer['id']);
        self::assertSame(['preview_import', 'apply_import'], array_column($answer['result']['tools'], 'name'));
        self::assertSame(['file', 'token'], $answer['result']['tools'][1]['inputSchema']['required']);
    }

    public function testPingAnswersWithAnEmptyObject(): void
    {
        self::assertSame('{"jsonrpc":"2.0","id":7,"result":{}}', json_encode($this->server->handle('{"jsonrpc":"2.0","id":7,"method":"ping"}')));
    }

    public function testAnUnknownMethodIsAnError(): void
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list']);

        self::assertSame(-32601, $answer['error']['code']);
    }

    public function testBrokenJsonIsAParseError(): void
    {
        $answer = $this->server->handle('{not json');

        self::assertNotNull($answer);
        self::assertNull($answer['id']);
        self::assertSame(-32700, $answer['error']['code']);
    }

    public function testAMissingArgumentIsAToolErrorTheAgentCanRead(): void
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => [
            'name' => 'apply_import',
            'arguments' => ['file' => 'a.csv'],
        ]]);

        self::assertTrue($answer['result']['isError']);
        self::assertSame(
            ['error' => 'The argument "token" is required and must be text.'],
            json_decode($answer['result']['content'][0]['text'], true),
        );
    }

    public function testAnUnknownToolIsAToolError(): void
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'drop_tables']]);

        self::assertTrue($answer['result']['isError']);
        self::assertStringContainsString('Unknown tool: drop_tables', $answer['result']['content'][0]['text']);
    }

    public function testRunWritesOneLinePerAnswer(): void
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        fwrite($in, "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"ping\"}\n\n{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"ping\"}\n");
        rewind($in);

        $this->server->run($in, $out);
        rewind($out);

        self::assertSame(
            "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{}}\n{\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{}}\n",
            stream_get_contents($out),
        );
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function send(array $message): array
    {
        $answer = $this->server->handle(json_encode($message, JSON_THROW_ON_ERROR));
        self::assertNotNull($answer);

        return json_decode(json_encode($answer, JSON_THROW_ON_ERROR), true);
    }
}
