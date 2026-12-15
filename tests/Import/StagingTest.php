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
