<?php

declare(strict_types=1);

namespace App\Tests\Cli;

use App\Tests\DatabaseTestCase;

final class CreateSchemaTest extends DatabaseTestCase
{
    public function testCreatesTheTableOnAnEmptyDatabase(): void
    {
        [$exitCode] = $this->runSync(['create-schema'], self::testEnv());

        self::assertSame(0, $exitCode);
        self::assertSame(0, $this->countEnrolments());
    }

    public function testRunningTwiceKeepsExistingRows(): void
    {
        $this->runSync(['create-schema'], self::testEnv());
        $this->insertEnrolment('jane@example.com', 'MATH101', 'student');

        [$exitCode] = $this->runSync(['create-schema'], self::testEnv());

        self::assertSame(0, $exitCode);
        self::assertSame(1, $this->countEnrolments());
    }

    public function testNamesTheMissingEnvironmentVariable(): void
    {
        $env = self::testEnv();
        unset($env['DB_HOST']);

        [$exitCode, $stderr] = $this->runSync(['create-schema'], $env);

        self::assertSame(1, $exitCode);
        self::assertSame("Missing environment variable: DB_HOST\n", $stderr);
    }

    public function testSuggestsTheRightCommandForAnUnknownOne(): void
    {
        [$exitCode, $stderr] = $this->runSync(['banana'], self::testEnv());

        self::assertSame(1, $exitCode);
        self::assertSame("Unknown command: banana. Try: create-schema\n", $stderr);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string} exit code and stderr
     */
    private function runSync(array $arguments, array $env): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/sync', ...$arguments],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        $stderr = stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr];
    }
}
