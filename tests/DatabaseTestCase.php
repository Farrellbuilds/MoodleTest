<?php

declare(strict_types=1);

namespace App\Tests;

use App\Database\Connection;
use App\Database\DatabaseConfig;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Gives each test an empty database called "<DB_NAME>_test", so tests never touch real data.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;

    protected function setUp(): void
    {
        $testName = self::testEnv()['DB_NAME'];
        $main = Connection::open(DatabaseConfig::fromEnv(getenv()));
        $exists = $main->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $exists->execute([$testName]);

        if ($exists->fetchColumn() === false) {
            $main->exec("CREATE DATABASE \"$testName\"");
        }

        $this->pdo = Connection::open(DatabaseConfig::fromEnv(self::testEnv()));
        $this->pdo->exec('DROP TABLE IF EXISTS import_removals, import_rows, imports, enrolments');
    }

    /**
     * @return array<string, string>
     */
    protected static function testEnv(): array
    {
        $env = getenv();
        $env['DB_NAME'] .= '_test';

        return $env;
    }

    protected function insertEnrolment(string $email, string $course, string $role, string $status = 'active'): void
    {
        $this->pdo->prepare(<<<'SQL'
            INSERT INTO enrolments
                (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at)
            VALUES
                (?, 'Jane', 'Doe', ?, ?, '2026-03-01T00:00Z', '2026-11-01T00:00Z', ?, '2026-02-01T00:00Z')
            SQL)->execute([$email, $course, $role, $status]);
    }

    /**
     * Runs bin/sync in its own process, as a person would from a terminal.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string, string} exit code, stdout and stderr
     */
    protected function runSync(array $arguments, array $env): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../bin/sync', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /**
     * @return list<string> "email course" for every stored enrolment
     */
    protected function enrolmentKeys(): array
    {
        return $this->pdo->query("SELECT email || ' ' || course_code FROM enrolments ORDER BY email, course_code")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    protected function countEnrolments(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }
}
