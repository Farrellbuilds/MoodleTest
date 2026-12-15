<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Database\Connection;
use App\Database\DatabaseConfig;
use App\Database\Schema;
use App\Import\ImportStoppedException;
use App\Mcp\ImportTools;
use App\Mcp\ToolError;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use PDO;

final class ImportToolsTest extends DatabaseTestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private DateTimeImmutable $now;

    /** @var list<string> files to delete after the test */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create($this->pdo);
        $this->now = new DateTimeImmutable('2026-12-15T10:00:00Z');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testPreviewShowsWhatToCheckAndWritesNothing(): void
    {
        $preview = $this->tools()->call('preview_import', ['file' => self::SAMPLE]);

        self::assertSame(36, $preview['total_rows']);
        self::assertSame(['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2], $preview['counts']);
        // Only the rows a person should look at are listed; the 32 creates are only counted.
        self::assertSame([5, 10, 15, 16], array_column($preview['rows'], 'line'));
        self::assertSame('the file gives this person more than one role in this course', $preview['rows'][2]['details']);
        self::assertSame(0, $preview['more_rows']);
        self::assertSame('Removals in ENG120 paused: 2 rows could not be imported (lines 15, 16)', $preview['pauses'][1]['message']);
        self::assertSame([15, 16], $preview['pauses'][1]['lines']);
        self::assertSame(2, $preview['pauses'][1]['line_count']);
        self::assertSame(0, $preview['removal_count']);
        self::assertSame('2026-12-15T10:15:00+00:00', $preview['token_expires_at']);
        self::assertSame([], $this->enrolmentKeys());
    }

    public function testApplyWithTheTokenWritesTheImport(): void
    {
        $tools = $this->tools();
        $preview = $tools->call('preview_import', ['file' => self::SAMPLE]);

        $result = $tools->call('apply_import', ['file' => self::SAMPLE, 'token' => $preview['token']]);

        self::assertTrue($result['applied']);
        self::assertSame($preview['counts'], $result['counts']);
        self::assertCount(32, $this->enrolmentKeys());
    }

    public function testATokenWorksOnlyOnce(): void
    {
        $tools = $this->tools();
        $token = $tools->call('preview_import', ['file' => self::SAMPLE])['token'];
        $tools->call('apply_import', ['file' => self::SAMPLE, 'token' => $token]);

        $this->expectExceptionObject(new ToolError('This preview was already applied. Call preview_import to import again.'));
        $tools->call('apply_import', ['file' => self::SAMPLE, 'token' => $token]);
    }

    public function testATokenThatThisServerDidNotMakeIsRefused(): void
    {
        $token = $this->tools('another secret')->call('preview_import', ['file' => self::SAMPLE])['token'];

        try {
            $this->tools()->call('apply_import', ['file' => self::SAMPLE, 'token' => $token]);
            self::fail('The token was accepted.');
        } catch (ToolError $e) {
            self::assertStringStartsWith('The token is not valid.', $e->getMessage());
        }

        self::assertSame([], $this->enrolmentKeys());
    }

    public function testAChangedTokenIsRefused(): void
    {
        $tools = $this->tools();
        $token = $tools->call('preview_import', ['file' => self::SAMPLE])['token'];
        // Make the token look newer: the signature no longer matches.
        $changed = (string) ((int) $token + 600) . substr($token, strpos($token, '.'));

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('The token is not valid.');
        $tools->call('apply_import', ['file' => self::SAMPLE, 'token' => $changed]);
    }

    public function testATokenExpiresAfterItsMinutes(): void
    {
        $tools = $this->tools();
        $token = $tools->call('preview_import', ['file' => self::SAMPLE])['token'];
        $this->now = $this->now->modify('+15 minutes +1 second');

        $this->expectExceptionObject(new ToolError('The token has expired (it lasts 15 minutes). Call preview_import again.'));
        $tools->call('apply_import', ['file' => self::SAMPLE, 'token' => $token]);
    }

    public function testATokenIsForOneFileOnly(): void
    {
        $file = $this->csv(['a@example.com,Ann,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00']);
        $tools = $this->tools();
        $token = $tools->call('preview_import', ['file' => $file])['token'];
        file_put_contents($file, "\nb@example.com,Bo,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00", FILE_APPEND);

        try {
            $tools->call('apply_import', ['file' => $file, 'token' => $token]);
            self::fail('The changed file was applied.');
        } catch (ToolError $e) {
            self::assertStringStartsWith('The file changed since its preview', $e->getMessage());
        }

        $this->expectException(ToolError::class);
        $tools->call('apply_import', ['file' => self::SAMPLE, 'token' => $token]);
    }

    public function testApplyStopsWhenTheDatabaseChangedSinceThePreview(): void
    {
        $file = $this->csv(['a@example.com,Ann,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00']);
        $tools = $this->tools();
        $preview = $tools->call('preview_import', ['file' => $file]);
        self::assertSame(0, $preview['removal_count']);
        // Another import adds Bob to MATH101; this file would now remove him, which the preview did not show.
        $this->insertEnrolment('bob@example.com', 'MATH101', 'student');

        try {
            $tools->call('apply_import', ['file' => $file, 'token' => $preview['token']]);
            self::fail('The import was applied.');
        } catch (ImportStoppedException $e) {
            self::assertSame('The database changed since this preview, so nothing was applied. Call preview_import again.', $e->getMessage());
        }

        self::assertSame(['bob@example.com MATH101'], $this->enrolmentKeys());
    }

    public function testThePreviewListsAtMost100Removals(): void
    {
        for ($i = 1; $i <= 105; $i++) {
            $this->insertEnrolment(sprintf('user%03d@example.com', $i), 'MATH101', 'student');
        }

        $file = $this->csv(['a@example.com,Ann,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00']);
        $preview = $this->tools()->call('preview_import', ['file' => $file]);

        self::assertSame(105, $preview['removal_count']);
        self::assertCount(100, $preview['removals']);
        self::assertSame(['email' => 'user001@example.com', 'course_code' => 'MATH101'], $preview['removals'][0]);
        self::assertSame(5, $preview['more_removals']);
    }

    public function testAMissingFileIsAClearError(): void
    {
        $this->expectExceptionMessage('File not found: no-such-file.csv');
        $this->tools()->call('preview_import', ['file' => 'no-such-file.csv']);
    }

    public function testTheRealProgramAnswersOverStdio(): void
    {
        $messages = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'preview_import', 'arguments' => ['file' => self::SAMPLE]]],
        ];
        $input = implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages));

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            self::testEnv(),
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);

        $lines = explode("\n", rtrim($stdout, "\n"));
        self::assertCount(2, $lines, 'one answer per request, none for the notification');
        $call = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $call['id']);
        self::assertFalse($call['result']['isError']);
        self::assertSame(32, json_decode($call['result']['content'][0]['text'], true)['counts']['create']);
    }

    private function tools(string $secret = 'test secret'): ImportTools
    {
        return new ImportTools(
            static fn (): PDO => Connection::open(DatabaseConfig::fromEnv(self::testEnv())),
            fn (): DateTimeImmutable => $this->now,
            $secret,
            lockWaitSeconds: 1,
        );
    }

    /**
     * @param list<string> $rows
     */
    private function csv(array $rows): string
    {
        $file = tempnam(sys_get_temp_dir(), 'mcp-test-');
        self::assertIsString($file);
        file_put_contents($file, self::HEADER . "\n" . implode("\n", $rows));
        $this->files[] = $file;

        return $file;
    }
}
