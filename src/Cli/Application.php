<?php

declare(strict_types=1);

namespace App\Cli;

use App\Database\Connection;
use App\Database\DatabaseConfig;
use App\Database\Schema;
use App\Env;
use App\Import\Importer;
use App\Import\RejectsWriter;
use DateTimeImmutable;
use PDOException;
use RuntimeException;

final class Application
{
    private const string COMMANDS = 'create-schema or import';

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
                'import' => $this->import(array_slice($arguments, 1), $env),
                null => $this->fail('No command given. Try: ' . self::COMMANDS),
                default => $this->fail("Unknown command: {$arguments[0]}. Try: " . self::COMMANDS),
            };
        } catch (UsageException $e) {
            return $this->fail($e->getMessage() . "\n" . ImportOptions::USAGE);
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

    /**
     * Exits 0 whenever the import ran, even when some rows were skipped: those are in the output.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function import(array $arguments, array $env): int
    {
        $options = ImportOptions::parse($arguments);
        $lockWaitSeconds = Env::positiveInt($env, 'IMPORT_LOCK_WAIT_SECONDS', Importer::DEFAULT_LOCK_WAIT_SECONDS);

        // Opened before the import, so a path we cannot write to stops it before anything changes.
        $rejects = $options->rejects === null ? null : self::openForWriting($options->rejects);

        $importer = new Importer(Connection::open(DatabaseConfig::fromEnv($env)), new DateTimeImmutable(), $lockWaitSeconds);
        $result = $options->dryRun
            ? $importer->preview($options->file)
            : $importer->apply($options->file, static function (string $message): void {
                fwrite(STDERR, $message . "\n");
            });

        // Each fwrite to STDOUT goes straight to the system, and one write per row is slow on some
        // disks: 200k rows of JSON into a Docker Desktop folder on Windows took 59 s instead of 15 s.
        // php://output goes through PHP's output buffer, which sends the rows in 64 KB pieces.
        $out = fopen('php://output', 'w');
        ob_start(null, 65536);

        if ($options->format === 'json') {
            JsonOutput::write($out, $result->staging);
        } else {
            TextOutput::write($out, $result);
        }

        ob_end_flush();

        if ($rejects !== null) {
            RejectsWriter::write($rejects, $result->header, $result->staging->rows());
            fclose($rejects);
        }

        return 0;
    }

    /**
     * @return resource
     */
    private static function openForWriting(string $path)
    {
        $handle = @fopen($path, 'wb');

        if ($handle === false) {
            throw new RuntimeException("Cannot write the rejects file: $path");
        }

        return $handle;
    }

    private function fail(string $message): int
    {
        fwrite(STDERR, $message . "\n");

        return 1;
    }
}
