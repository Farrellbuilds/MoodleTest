<?php

declare(strict_types=1);

namespace App\Cli;

use App\Database\Connection;
use App\Database\DatabaseConfig;
use App\Database\Schema;
use PDOException;
use RuntimeException;

final class Application
{
    /**
     * @param list<string> $arguments the command-line arguments after the script name
     * @param array<string, string> $env
     * @return int the process exit code
     */
    public function run(array $arguments, array $env): int
    {
        try {
            return match ($arguments[0] ?? null) {
                'create-schema' => $this->createSchema($env),
                null => $this->fail('No command given. Usage: php bin/sync create-schema'),
                default => $this->fail("Unknown command: {$arguments[0]}. Try: create-schema"),
            };
        } catch (PDOException $e) {
            return $this->fail('Database error: ' . $e->getMessage());
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @param array<string, string> $env
     */
    private function createSchema(array $env): int
    {
        Schema::create(Connection::open(DatabaseConfig::fromEnv($env)));
        fwrite(STDOUT, "Schema is ready.\n");

        return 0;
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, $message . "\n");

        return 1;
    }
}
