<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\CheckedRow;
use App\Import\CsvReader;
use App\Import\RawRow;
use App\Import\RowValidator;
use App\Import\StagedRow;
use App\Import\Staging;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

final class StagingTest extends DatabaseTestCase
{
    public function testReadsRowsBackInFileOrder(): void
    {
        $staging = new Staging($this->pdo);
        $staging->load($this->checked([
            ['jane@example.com', 'MATH101', 'student', '2026-02-10T08:00:00'],
            ['anna@@example.com', 'MATH101', 'student', '2026-02-10T08:00:00'],
        ]));

        $rows = iterator_to_array($staging->rows(), false);

        self::assertSame([1, 2], array_map(static fn (StagedRow $row): int => $row->line, $rows));
        self::assertNull($rows[0]->action);
        self::assertSame(['skip', 'invalid_email'], [$rows[1]->action?->value, $rows[1]->reason?->value]);
        self::assertSame('email "anna@@example.com" is not valid', $rows[1]->errors[0]->message);
        self::assertSame('anna@@example.com', $rows[1]->rawFields[0]);
    }

    public function testReadsMoreRowsThanOnePage(): void
    {
        $rows = [];

        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = ["user$i@example.com", 'MATH101', 'student', '2026-02-10T08:00:00'];
        }

        $staging = new Staging($this->pdo);
        $staging->load($this->checked($rows));
        $lines = array_map(static fn (StagedRow $row): int => $row->line, iterator_to_array($staging->rows(), false));

        self::assertSame(range(1, 2500), $lines);
    }

    /**
     * @param list<array{string, string, string, string}> $rows email, course, role, source_updated_at
     * @param list<string> $expected "action / reason" for each row, or "pending" for a row that goes on to the database check
     */
    #[DataProvider('filesWithRepeats')]
    public function testMarksConflictsAndDuplicatesInTheFile(array $rows, array $expected): void
    {
        $staging = new Staging($this->pdo);
        $staging->load($this->checked($rows));
        $staging->markRepeatsInFile();

        $results = array_map(
            static fn (StagedRow $row): string => $row->action === null
                ? 'pending'
                : "{$row->action->value} / {$row->reason?->value}",
            iterator_to_array($staging->rows(), false),
        );

        self::assertSame($expected, $results);
    }

    /**
     * @return iterable<string, array{list<array{string, string, string, string}>, list<string>}>
     */
    public static function filesWithRepeats(): iterable
    {
        $jane = 'jane@example.com';

        yield 'two roles in one course' => [
            [[$jane, 'MATH101', 'student', '2026-02-10T08:00:00'], [$jane, 'MATH101', 'teacher', '2026-02-10T08:00:00']],
            ['conflict / role_conflict_in_file', 'conflict / role_conflict_in_file'],
        ];
        yield 'later row is older' => [
            [[$jane, 'MATH101', 'student', '2026-02-10T08:00:00'], [$jane, 'MATH101', 'student', '2026-02-01T08:00:00']],
            ['pending', 'skip / stale_source'],
        ];
        yield 'later row is newer: the first row still wins' => [
            [[$jane, 'MATH101', 'student', '2026-02-10T08:00:00'], [$jane, 'MATH101', 'student', '2026-02-20T08:00:00']],
            ['pending', 'skip / duplicate_in_file'],
        ];
        yield 'later row has the same date' => [
            [[$jane, 'MATH101', 'student', '2026-02-10T08:00:00'], [$jane, 'MATH101', 'student', '2026-02-10T08:00:00']],
            ['pending', 'skip / duplicate_in_file'],
        ];
        yield 'conflict comes before duplicate' => [
            [
                [$jane, 'MATH101', 'student', '2026-02-10T08:00:00'],
                [$jane, 'MATH101', 'student', '2026-02-10T08:00:00'],
                [$jane, 'MATH101', 'teacher', '2026-02-10T08:00:00'],
            ],
            ['conflict / role_conflict_in_file', 'conflict / role_conflict_in_file', 'conflict / role_conflict_in_file'],
        ];
        yield 'different courses' => [
            [[$jane, 'MATH101', 'student', '2026-02-10T08:00:00'], [$jane, 'BIO150', 'teacher', '2026-02-10T08:00:00']],
            ['pending', 'pending'],
        ];
        yield 'invalid row takes no part' => [
            [['jane@@example.com', 'MATH101', 'teacher', '2026-02-10T08:00:00'], [$jane, 'MATH101', 'student', '2026-02-10T08:00:00']],
            ['skip / invalid_email', 'pending'],
        ];
        yield 'email case does not matter' => [
            [['JANE@example.com', 'MATH101', 'student', '2026-02-10T08:00:00'], [$jane, 'MATH101', 'student', '2026-02-10T08:00:00']],
            ['pending', 'skip / duplicate_in_file'],
        ];
    }

    public function testMarksTheSampleFile(): void
    {
        $reader = new CsvReader(__DIR__ . '/../../sample/enrolments_sample.csv');
        $validator = new RowValidator($reader->header, new DateTimeImmutable('2026-12-15'));
        $staging = new Staging($this->pdo);
        $staging->load((static function () use ($reader, $validator): iterable {
            foreach ($reader->rows() as $row) {
                yield $validator->check($row);
            }
        })());
        $staging->markRepeatsInFile();

        $marked = [];

        foreach ($staging->rows() as $row) {
            if ($row->action !== null) {
                $marked[$row->line] = "{$row->action->value} / {$row->reason?->value}";
            }
        }

        self::assertSame([
            5 => 'skip / invalid_email',
            10 => 'skip / missing_field',
            15 => 'conflict / role_conflict_in_file',
            16 => 'conflict / role_conflict_in_file',
        ], $marked);
    }

    public function testKeepsFractionsOfASecond(): void
    {
        $staging = new Staging($this->pdo);
        $staging->load($this->checked([['jane@example.com', 'MATH101', 'student', '2026-02-10T08:00:00.123456']]));

        $stored = $this->pdo->query('SELECT source_updated_at FROM staging')->fetchColumn();

        self::assertSame('2026-02-09 19:00:00.123456+00', $stored);
    }

    /**
     * Runs each row through the real validator, so the tests use cleaned values.
     *
     * @param list<array{string, string, string, string}> $rows email, course, role, source_updated_at
     * @return iterable<CheckedRow>
     */
    private function checked(array $rows): iterable
    {
        $validator = new RowValidator(CsvReader::REQUIRED_COLUMNS, new DateTimeImmutable('2026-12-15'));

        foreach ($rows as $i => [$email, $course, $role, $updatedAt]) {
            $fields = [
                $email, 'Jane', 'Doe', $course, $role,
                '2026-03-01T09:00:00', '2026-11-01T17:00:00', 'active', $updatedAt,
            ];

            yield $validator->check(new RawRow($i + 1, $i + 2, $fields));
        }
    }
}
