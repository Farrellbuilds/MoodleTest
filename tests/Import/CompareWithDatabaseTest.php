<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Database\Schema;
use App\Import\Change;
use App\Import\CheckedRow;
use App\Import\CsvReader;
use App\Import\Pause;
use App\Import\RawRow;
use App\Import\Removal;
use App\Import\RowValidator;
use App\Import\StagedRow;
use App\Import\Staging;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

final class CompareWithDatabaseTest extends DatabaseTestCase
{
    private const array ROW = [
        'email' => 'jane@example.com',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'course_code' => 'MATH101',
        'role' => 'student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-11-01T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-10T08:00:00',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create($this->pdo);
    }

    /**
     * @param array<string, string> $stored changes to ROW for the stored enrolment
     * @param array<string, string> $inFile changes to ROW for the file row
     * @param list<string> $expectedChanges
     */
    #[DataProvider('comparisons')]
    public function testComparesARowWithTheStoredEnrolment(
        array $stored,
        array $inFile,
        string $expected,
        array $expectedChanges = [],
    ): void {
        $this->store($stored);

        $row = $this->preview([$inFile])[0];

        self::assertSame($expected, "{$row->action?->value} / {$row->reason?->value}");
        self::assertSame(
            $expectedChanges,
            array_map(static fn (Change $change): string => "$change->column: $change->old → $change->new", $row->changes),
        );
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: array<string, string>, 2: string, 3?: list<string>}>
     */
    public static function comparisons(): iterable
    {
        yield 'not stored yet' => [['email' => 'bob@example.com'], [], 'create / ok'];
        yield 'file is older' => [[], ['source_updated_at' => '2026-02-01T08:00:00', 'status' => 'suspended'], 'skip / stale_source'];
        yield 'same date, same data' => [[], [], 'unchanged / ok'];
        yield 'same date, other data: the file wins' => [
            [],
            ['status' => 'suspended'],
            'update / ok',
            ['status: active → suspended'],
        ];
        yield 'file is newer, other data' => [
            [],
            ['source_updated_at' => '2026-02-20T08:00:00', 'last_name' => 'Smith'],
            'update / ok',
            ['last_name: Doe → Smith', 'source_updated_at: 2026-02-09 19:00:00+00 → 2026-02-19 19:00:00+00'],
        ];
        yield 'file is newer, same data: only the date changes' => [
            [],
            ['source_updated_at' => '2026-02-20T08:00:00'],
            'update / ok',
            ['source_updated_at: 2026-02-09 19:00:00+00 → 2026-02-19 19:00:00+00'],
        ];
        yield 'new role for the same person and course' => [
            [],
            ['role' => 'teacher'],
            'update / ok',
            ['role: student → teacher'],
        ];
        yield 'stored names are compared after cleaning' => [[], ['first_name' => ' JANE '], 'unchanged / ok'];
    }

    public function testTreatsAMissingTableAsNoEnrolments(): void
    {
        $this->pdo->exec('DROP TABLE enrolments');
        $staging = $this->stage([[]]);

        self::assertFalse($staging->compareWithDatabase());
        self::assertSame('create', iterator_to_array($staging->rows(), false)[0]->action?->value);
        self::assertSame([], iterator_to_array($staging->removals(), false));
        self::assertFalse($this->tableExists('enrolments'));
    }

    /**
     * @param list<array<string, string>> $stored
     * @param list<array<string, string>> $inFile
     * @param list<string> $expectedRemovals "email course"
     * @param list<string> $expectedPauses
     */
    #[DataProvider('removalCases')]
    public function testRemovesWhatIsNotInTheFile(
        array $stored,
        array $inFile,
        array $expectedRemovals,
        array $expectedPauses = [],
    ): void {
        foreach ($stored as $enrolment) {
            $this->store($enrolment);
        }

        $staging = $this->stage($inFile);
        $staging->compareWithDatabase();

        self::assertSame($expectedRemovals, array_map(
            static fn (Removal $removal): string => "$removal->email $removal->courseCode",
            iterator_to_array($staging->removals(), false),
        ));
        self::assertSame($expectedPauses, array_map(
            static fn (Pause $pause): string => match (true) {
                $pause->isWholeFile() => 'whole file',
                $pause->courseCode !== null => "course $pause->courseCode",
                default => "person $pause->email",
            } . ': lines ' . implode(', ', $pause->lines),
            $staging->pauses(),
        ));
    }

    /**
     * @return iterable<string, array{0: list<array<string, string>>, 1: list<array<string, string>>, 2: list<string>, 3?: list<string>}>
     */
    public static function removalCases(): iterable
    {
        $bob = ['email' => 'bob@example.com'];
        $bobInBio = ['email' => 'bob@example.com', 'course_code' => 'BIO150'];

        yield 'missing from a course in the file' => [[$bob], [[]], ['bob@example.com MATH101']];
        yield 'course not in the file is kept' => [[$bobInBio], [[]], []];
        yield 'invalid row keeps its own enrolment and pauses the course' => [
            [$bob, ['email' => 'amy@example.com']],
            [[], ['email' => 'bob@example.com', 'starts_at' => 'soon']],
            [],
            ['course MATH101: lines 2'],
        ];
        yield 'pause in one course does not stop another' => [
            [$bob, ['email' => 'amy@example.com', 'course_code' => 'BIO150']],
            [[], ['email' => 'bob@example.com', 'starts_at' => 'soon'], ['course_code' => 'BIO150']],
            ['amy@example.com BIO150'],
            ['course MATH101: lines 2'],
        ];
        yield 'empty course keeps that person in every course' => [
            [$bob, ['email' => 'amy@example.com']],
            [[], ['email' => 'amy@example.com', 'course_code' => '']],
            ['bob@example.com MATH101'],
            ['person amy@example.com: lines 2'],
        ];
        yield 'broken email and empty course stop every removal' => [
            [$bob],
            [[], ['email' => 'anna@@example.com', 'course_code' => '']],
            [],
            ['whole file: lines 2'],
        ];
        yield 'role conflict pauses the course' => [
            [$bob],
            [[], ['email' => 'carl@example.com'], ['email' => 'carl@example.com', 'role' => 'teacher']],
            [],
            ['course MATH101: lines 2, 3'],
        ];
        yield 'duplicate and stale rows pause nothing' => [
            [$bob],
            [[], [], ['source_updated_at' => '2026-02-01T08:00:00']],
            ['bob@example.com MATH101'],
        ];
    }

    /**
     * @param list<array<string, string>> $rows changes to ROW, one entry per file row
     * @return list<StagedRow>
     */
    private function preview(array $rows): array
    {
        $staging = $this->stage($rows);
        $staging->compareWithDatabase();

        return iterator_to_array($staging->rows(), false);
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function stage(array $rows): Staging
    {
        $staging = new Staging($this->pdo);
        $staging->load(array_map(
            fn (array $changes, int $i): CheckedRow => $this->checked($changes, $i + 1),
            $rows,
            array_keys($rows),
        ));
        $staging->markRepeatsInFile();

        return $staging;
    }

    /**
     * Stores an enrolment with the cleaned values the validator gives, as an import would.
     *
     * @param array<string, string> $changes
     */
    private function store(array $changes): void
    {
        $row = $this->checked($changes, 1);
        $time = static fn (?DateTimeImmutable $time): ?string => $time?->format('Y-m-d H:i:s.uP');

        $this->pdo->prepare(<<<'SQL'
            INSERT INTO enrolments
                (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL)->execute([
                $row->email, $row->firstName, $row->lastName, $row->courseCode, $row->role,
                $time($row->startsAt), $time($row->endsAt), $row->status, $time($row->sourceUpdatedAt),
            ]);
    }

    /**
     * @param array<string, string> $changes
     */
    private function checked(array $changes, int $line): CheckedRow
    {
        $validator = new RowValidator(CsvReader::REQUIRED_COLUMNS, new DateTimeImmutable('2026-12-15'));

        return $validator->check(new RawRow($line, $line + 1, array_values([...self::ROW, ...$changes])));
    }

    private function tableExists(string $name): bool
    {
        return $this->pdo->query("SELECT to_regclass('$name') IS NOT NULL")->fetchColumn() === true;
    }
}
