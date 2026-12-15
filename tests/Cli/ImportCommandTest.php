<?php

declare(strict_types=1);

namespace App\Tests\Cli;

use App\Database\Schema;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ImportCommandTest extends DatabaseTestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** Same dates as insertEnrolment(): 13:00 in Auckland is 00:00 UTC in March and November. */
    private const string JANE = 'jane@example.com,Jane,Doe,MATH101,student,2026-03-01T13:00:00,2026-11-01T13:00:00';

    /** @var list<string> files to delete after the test */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testDryRunJsonMatchesTheBriefOnADatabaseWithoutTheTable(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync(['import', '--file', self::SAMPLE, '--dry-run'], self::testEnv());

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame(file_get_contents(__DIR__ . '/../Fixtures/sample-dry-run.json'), $stdout);
        self::assertSame('', $stderr);
    }

    public function testDryRunJsonIsTheSameWithAnEmptyTable(): void
    {
        Schema::create($this->pdo);

        [, $stdout] = $this->runSync(['import', '--file=' . self::SAMPLE, '--dry-run', '--format=json'], self::testEnv());

        self::assertSame(file_get_contents(__DIR__ . '/../Fixtures/sample-dry-run.json'), $stdout);
    }

    public function testDryRunChangesNothing(): void
    {
        Schema::create($this->pdo);
        $this->insertEnrolment('bob@example.com', 'PHY210', 'student');

        [$exitCode] = $this->runSync(['import', '--file', self::SAMPLE, '--dry-run'], self::testEnv());

        self::assertSame(0, $exitCode);
        self::assertSame(['bob@example.com PHY210'], $this->enrolmentKeys());
    }

    public function testTextOutputShowsChangesRemovalsAndPauses(): void
    {
        Schema::create($this->pdo);
        $this->insertEnrolment('jane@example.com', 'MATH101', 'student');
        $this->insertEnrolment('bob@example.com', 'MATH101', 'student');
        $this->insertEnrolment('amy@example.com', 'BIO150', 'student');
        $file = $this->csv([
            self::JANE . ',suspended,2026-02-20T08:00:00',
            'carl@example.com,Carl,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            'anna@@example.com,Anna,Lee,BIO150,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
        ]);

        [$exitCode, $stdout] = $this->runSync(['import', '--file', $file, '--dry-run', '--format=text'], self::testEnv());

        self::assertSame(0, $exitCode);
        self::assertSame(<<<'TEXT'
            line 1 (file line 2): update / ok: status: active → suspended; source_updated_at: 2026-02-01 00:00:00+00 → 2026-02-19 19:00:00+00
            line 2 (file line 3): create / ok
            line 3 (file line 4): skip / invalid_email: email "anna@@example.com" is not valid

            Summary: 1 create, 1 update, 0 unchanged, 1 skip, 0 conflict
            Will remove 1:
              bob@example.com · MATH101
            Removals in BIO150 paused: 1 row could not be imported (line 3)
            Dry run: nothing was changed.

            TEXT, $stdout);
    }

    public function testTextOutputNotesAMissingTable(): void
    {
        [, $stdout] = $this->runSync(['import', '--file', $this->csv([self::JANE . ',active,2026-02-01T13:00:00']), '--dry-run', '--format=text'], self::testEnv());

        self::assertStringContainsString(
            "Note: the enrolments table does not exist yet, so every valid row is shown as new.\n",
            $stdout,
        );
    }

    public function testImportWritesTheChangesAndSaysSo(): void
    {
        Schema::create($this->pdo);
        $this->insertEnrolment('bob@example.com', 'MATH101', 'student');

        [$exitCode, $stdout] = $this->runSync(
            ['import', '--file', $this->csv([self::JANE . ',active,2026-02-01T13:00:00']), '--format=text'],
            self::testEnv(),
        );

        self::assertSame(0, $exitCode);
        self::assertStringContainsString("Removed 1:\n  bob@example.com · MATH101\nImport applied.\n", $stdout);
        self::assertSame(['jane@example.com MATH101'], $this->enrolmentKeys());
    }

    public function testImportWithoutTheTableAsksForCreateSchema(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync(['import', '--file', self::SAMPLE], self::testEnv());

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertSame("The enrolments table does not exist. Run create-schema first.\n", $stderr);
    }

    public function testWritesRejectsWhenAsked(): void
    {
        $rejects = $this->path();
        $file = $this->csv([
            self::JANE . ',active,2026-02-01T13:00:00',
            'anna@@example.com,Anna,Lee,MATH101,student,soon,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            self::JANE . ',active,2026-02-01T13:00:00',
            'short,row',
        ]);

        [$exitCode] = $this->runSync(['import', '--file', $file, '--dry-run', '--rejects', $rejects], self::testEnv());

        self::assertSame(0, $exitCode);
        self::assertSame(
            "line,file_line,reason,errors," . self::HEADER . "\n"
            . "2,3,invalid_email,\"invalid_email; bad_date\",anna@@example.com,Anna,Lee,MATH101,student,soon,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            . "3,4,duplicate_in_file,duplicate_in_file," . self::JANE . ",active,2026-02-01T13:00:00\n"
            . "4,5,missing_field,missing_field,short,row\n",
            file_get_contents($rejects),
        );
    }

    public function testWritesNoRejectsFileByDefault(): void
    {
        $before = scandir(dirname(self::SAMPLE));

        $this->runSync(['import', '--file', self::SAMPLE, '--dry-run'], self::testEnv());

        self::assertSame($before, scandir(dirname(self::SAMPLE)));
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('badArguments')]
    public function testRejectsBadArguments(array $arguments, string $expected): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync(['import', ...$arguments], self::testEnv());

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertSame($expected, $stderr);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function badArguments(): iterable
    {
        $usage = "\nUsage: php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects <csv>]\n";

        yield 'no --file' => [['--dry-run'], "Missing --file.$usage"];
        yield '--file without a value' => [['--file'], "--file needs a value.$usage"];
        yield '--file followed by another option' => [['--file', '--dry-run'], "--file needs a value.$usage"];
        yield 'unknown option' => [['--file', 'a.csv', '--force'], "Unknown option: --force$usage"];
        yield 'unknown format' => [['--file', 'a.csv', '--format=xml'], "Unknown format \"xml\". Use json or text.$usage"];
        yield 'option given twice' => [['--file', 'a.csv', '--file', 'b.csv'], "--file is given twice.$usage"];
        yield 'value for --dry-run' => [['--file', 'a.csv', '--dry-run=yes'], "--dry-run takes no value.$usage"];
        yield 'stray argument' => [['a.csv'], "Unexpected argument: a.csv$usage"];
        yield 'file not found' => [['--file', '/no/such/file.csv', '--dry-run'], "File not found: /no/such/file.csv\n"];
        yield 'rejects path not writable' => [
            ['--file', self::SAMPLE, '--dry-run', '--rejects', '/no/such/dir/rejects.csv'],
            "Cannot write the rejects file: /no/such/dir/rejects.csv\n",
        ];
    }

    public function testStopsOnAMissingColumn(): void
    {
        $file = $this->path();
        file_put_contents($file, "e-mail,first_name\nx,y\n");

        [$exitCode, $stdout, $stderr] = $this->runSync(['import', '--file', $file, '--dry-run'], self::testEnv());

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringStartsWith('missing column: email', $stderr);
    }

    public function testRejectsABadLockWaitSetting(): void
    {
        $env = self::testEnv();
        $env['IMPORT_LOCK_WAIT_SECONDS'] = 'soon';

        [$exitCode, , $stderr] = $this->runSync(['import', '--file', self::SAMPLE, '--dry-run'], $env);

        self::assertSame(1, $exitCode);
        self::assertSame("IMPORT_LOCK_WAIT_SECONDS must be a whole number, 1 or more. Found: soon\n", $stderr);
    }

    /**
     * @param list<string> $rows
     */
    private function csv(array $rows): string
    {
        $file = $this->path();
        file_put_contents($file, implode("\n", [self::HEADER, ...$rows]) . "\n");

        return $file;
    }

    private function path(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sync');
        $this->files[] = $file;

        return $file;
    }
}
