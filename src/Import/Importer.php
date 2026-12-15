<?php

declare(strict_types=1);

namespace App\Import;

use Closure;
use DateTimeImmutable;
use Generator;
use PDO;
use PDOException;
use Throwable;

/**
 * Runs an import from start to end: read, check, compare, and (for apply) write.
 * The CLI, the API and the MCP server all go through this class.
 */
final class Importer
{
    /**
     * Every import takes the lock with this number, so only one import writes at a time.
     * The number itself means nothing; it only has to be the same everywhere.
     */
    public const int LOCK_KEY = 4_204_001;

    public const int DEFAULT_LOCK_WAIT_SECONDS = 60;

    /** PostgreSQL's error code when a lock wait passes lock_timeout. */
    private const string LOCK_TIMEOUT = '55P03';

    /**
     * @param DateTimeImmutable $now used to reject a source_updated_at far in the future
     * @param int $lockWaitSeconds how long to wait for another import before giving up
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly DateTimeImmutable $now,
        private readonly int $lockWaitSeconds = self::DEFAULT_LOCK_WAIT_SECONDS,
    ) {
    }

    /**
     * Works out what an import of the file would do, without changing the enrolments table.
     */
    public function preview(string $path): ImportResult
    {
        [$header, $staging] = $this->stage($path);
        $tableExists = $staging->compareWithDatabase();

        return new ImportResult($header, $staging, $tableExists, applied: false);
    }

    /**
     * Imports the file in one transaction: everything is written, or nothing is.
     *
     * @param Closure(string): void|null $notice receives messages such as "Waiting for another import"
     * @param Closure(Staging): void|null $beforeWrite runs inside the lock, after the comparison and
     *     before anything is written; it can throw ImportStoppedException to stop the import
     * @throws ImportFileException when the file as a whole cannot be imported
     * @throws ImportStoppedException when the import stops before writing
     */
    public function apply(string $path, ?Closure $notice = null, ?Closure $beforeWrite = null): ImportResult
    {
        // Reading and checking the file can take seconds, and it does not need the lock.
        [$header, $staging] = $this->stage($path);

        $this->pdo->beginTransaction();

        try {
            $this->lock($notice ?? static function (string $message): void {
            });

            // Compared only now, inside the lock: if another import ran while this one
            // waited, this sees what it wrote.
            if (!$staging->compareWithDatabase()) {
                throw new ImportStoppedException('The enrolments table does not exist. Run create-schema first.');
            }

            if ($beforeWrite !== null) {
                $beforeWrite($staging);
            }

            $staging->saveRows();
            $staging->removeMissing();
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return new ImportResult($header, $staging, tableExists: true, applied: true);
    }

    /**
     * @return array{list<string>, Staging} the file's header, and its checked rows
     */
    private function stage(string $path): array
    {
        $reader = new CsvReader($path);
        $validator = new RowValidator($reader->header, $this->now);

        $staging = new Staging($this->pdo);
        $staging->load(self::check($reader, $validator));
        $staging->markRepeatsInFile();

        return [$reader->header, $staging];
    }

    /**
     * @return Generator<int, CheckedRow>
     */
    private static function check(CsvReader $reader, RowValidator $validator): Generator
    {
        foreach ($reader->rows() as $row) {
            yield $validator->check($row);
        }
    }

    /**
     * Takes the import lock until the transaction ends. If another import holds it,
     * says so and waits up to the limit.
     *
     * @param Closure(string): void $notice
     */
    private function lock(Closure $notice): void
    {
        $locked = $this->pdo->query('SELECT pg_try_advisory_xact_lock(' . self::LOCK_KEY . ')')->fetchColumn();

        if ($locked === true) {
            return;
        }

        $notice('Waiting for another import to finish...');
        // SET LOCAL lasts until the end of this transaction only.
        $this->pdo->exec("SET LOCAL lock_timeout = '{$this->lockWaitSeconds}s'");

        try {
            $this->pdo->query('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
        } catch (PDOException $e) {
            if ($e->getCode() !== self::LOCK_TIMEOUT) {
                throw $e;
            }

            throw new ImportStoppedException(
                "Another import is still running after {$this->lockWaitSeconds} s. Nothing was changed; try again later.",
            );
        }
    }
}
