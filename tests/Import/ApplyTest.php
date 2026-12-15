<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Database\Connection;
use App\Database\DatabaseConfig;
use App\Database\Schema;
use App\Import\Importer;
use App\Import\ImportStoppedException;
use App\Import\Removal;
use App\Import\StagedRow;
use App\Import\Staging;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use PDO;

final class ApplyTest extends DatabaseTestCase
{
    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    /** @var list<string> files to delete after the test */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $this->importer()->apply(self::SAMPLE);
        $before = $this->enrolments();

        $result = $this->importer()->apply(self::SAMPLE);

        $actions = array_unique(array_map(
            static fn (StagedRow $row): string => (string) $row->action?->value,
            iterator_to_array($result->staging->rows(), false),
        ));
        sort($actions);
        self::assertSame(['conflict', 'skip', 'unchanged'], $actions);
        self::assertSame([], iterator_to_array($result->staging->removals(), false));
        self::assertSame($before, $this->enrolments());
    }

    public function testAnOlderFileDoesNotOverwriteNewerData(): void
    {
        $this->importer()->apply($this->csv(['jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-20T08:00:00']));

        $result = $this->importer()->apply($this->csv(['jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00']));

        self::assertSame(['skip / stale_source'], $this->results($result->staging));
        self::assertSame('suspended', $this->column('status'));
    }

    public function testTheWriteRefusesOlderDataEvenWhenTheComparisonIsOutOfDate(): void
    {
        $this->importer()->apply($this->csv(['jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00']));
        $staging = $this->importer()->preview($this->csv(['jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-15T08:00:00']))->staging;
        self::assertSame(['update / ok'], $this->results($staging));

        // Newer data arrives after the comparison, without the lock.
        $this->pdo->exec("UPDATE enrolments SET status = 'active', source_updated_at = '2026-02-20T00:00Z'");
        $staging->saveRows();

        self::assertSame('active', $this->column('status'));
    }

    public function testDeletesEnrolmentsMissingFromACourseInTheFile(): void
    {
        $this->insertEnrolment('bob@example.com', 'MATH101', 'student');
        $this->insertEnrolment('bob@example.com', 'BIO150', 'student');

        $result = $this->importer()->apply($this->csv(['jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00']));

        self::assertSame(['bob@example.com MATH101'], $this->removed($result->staging));
        self::assertSame(['bob@example.com BIO150', 'jane@example.com MATH101'], $this->enrolmentKeys());
    }

    public function testABrokenRowPausesRemovalsInItsCourse(): void
    {
        $this->insertEnrolment('bob@example.com', 'MATH101', 'student');

        $result = $this->importer()->apply($this->csv([
            'jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            'anna@@example.com,Anna,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
        ]));

        self::assertSame([], $this->removed($result->staging));
        self::assertSame(['bob@example.com MATH101', 'jane@example.com MATH101'], $this->enrolmentKeys());
    }

    public function testStopsWhenTheTableIsMissing(): void
    {
        $this->pdo->exec('DROP TABLE enrolments');

        try {
            $this->importer()->apply(self::SAMPLE);
            self::fail('The import did not stop.');
        } catch (ImportStoppedException $e) {
            self::assertSame('The enrolments table does not exist. Run create-schema first.', $e->getMessage());
        }

        self::assertFalse($this->pdo->query("SELECT to_regclass('enrolments') IS NOT NULL")->fetchColumn());
    }

    public function testGivesUpWhenAnotherImportHoldsTheLockTooLong(): void
    {
        $other = $this->holdLock();
        $notices = [];

        try {
            (new Importer($this->pdo, new DateTimeImmutable('2026-12-15'), lockWaitSeconds: 1))
                ->apply(self::SAMPLE, static function (string $message) use (&$notices): void {
                    $notices[] = $message;
                });
            self::fail('The import did not stop.');
        } catch (ImportStoppedException $e) {
            self::assertSame('Another import is still running after 1 s. Nothing was changed; try again later.', $e->getMessage());
        }

        self::assertSame(['Waiting for another import to finish...'], $notices);
        self::assertSame(0, $this->countEnrolments());
        $other->rollBack();
    }

    public function testWaitsForAnotherImportAndSeesWhatItWrote(): void
    {
        $file = $this->csv(['jane@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00']);
        $other = $this->holdLock();

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Fixtures/apply.php', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            self::testEnv(),
        );
        self::assertIsResource($process);
        self::assertSame("Waiting for another import to finish...\n", fgets($pipes[1]));

        // The other import writes newer data for Jane, then finishes.
        $other->exec(<<<'SQL'
            INSERT INTO enrolments
                (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at)
            VALUES
                ('jane@example.com', 'Jane', 'Doe', 'MATH101', 'student',
                 '2026-03-01T00:00Z', '2026-11-01T00:00Z', 'suspended', '2026-02-20T00:00Z')
            SQL);
        $other->commit();

        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        self::assertSame("skip / stale_source\n", $output);
        self::assertSame('suspended', $this->column('status'));
    }

    private function importer(): Importer
    {
        return new Importer($this->pdo, new DateTimeImmutable('2026-12-15'));
    }

    /**
     * A second connection that takes the import lock, as a running import would.
     */
    private function holdLock(): PDO
    {
        $other = Connection::open(DatabaseConfig::fromEnv(self::testEnv()));
        $other->beginTransaction();
        $other->query('SELECT pg_advisory_xact_lock(' . Importer::LOCK_KEY . ')');

        return $other;
    }

    /**
     * @param list<string> $rows
     */
    private function csv(array $rows): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sync');
        file_put_contents($file, implode("\n", [self::HEADER, ...$rows]) . "\n");
        $this->files[] = $file;

        return $file;
    }

    /**
     * @return list<string> "action / reason" for every row
     */
    private function results(Staging $staging): array
    {
        return array_map(
            static fn (StagedRow $row): string => "{$row->action?->value} / {$row->reason?->value}",
            iterator_to_array($staging->rows(), false),
        );
    }

    /**
     * @return list<string> "email course" for every removal
     */
    private function removed(Staging $staging): array
    {
        return array_map(
            static fn (Removal $removal): string => "$removal->email $removal->courseCode",
            iterator_to_array($staging->removals(), false),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function enrolments(): array
    {
        return $this->pdo->query('SELECT * FROM enrolments ORDER BY email, course_code')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function column(string $name): string
    {
        return (string) $this->pdo->query("SELECT $name FROM enrolments")->fetchColumn();
    }
}
