<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;
use Generator;
use PDO;

/**
 * Keeps the rows of one file in a temporary table, so a large file does not fill PHP's memory.
 *
 * A temporary table belongs to one database connection only, and PostgreSQL deletes it when
 * the connection closes. So a dry run leaves nothing behind.
 */
final class Staging
{
    private const int BATCH_SIZE = 1000;

    /** Keeps the fractions of a second, which PostgreSQL stores up to 6 digits. */
    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private const array COLUMNS = [
        'line', 'file_line', 'raw_fields', 'errors', 'action', 'reason',
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->exec('DROP TABLE IF EXISTS pg_temp.staging');
        $this->pdo->exec(<<<'SQL'
            CREATE TEMPORARY TABLE staging (
                line              integer PRIMARY KEY,
                file_line         integer NOT NULL,
                raw_fields        jsonb   NOT NULL,
                errors            jsonb   NOT NULL,
                action            text,
                reason            text,
                email             text,
                first_name        text,
                last_name         text,
                course_code       text,
                role              text,
                starts_at         timestamptz,
                ends_at           timestamptz,
                status            text,
                source_updated_at timestamptz
            )
            SQL);
    }

    /**
     * Saves the rows in batches. Only one batch is in PHP's memory at a time.
     *
     * @param iterable<CheckedRow> $rows
     */
    public function load(iterable $rows): void
    {
        $batch = [];

        foreach ($rows as $row) {
            $batch[] = $row;

            if (count($batch) === self::BATCH_SIZE) {
                $this->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->insert($batch);
        }

        // Makes the checks below fast on large files.
        $this->pdo->exec('CREATE INDEX ON staging (email, course_code, line)');
    }

    /**
     * Marks valid rows that repeat an enrolment (same email and course) in the same file.
     * Rows that failed validation already have an action, so they take no part.
     */
    public function markRepeatsInFile(): void
    {
        // One person has one role per course. If the file gives two roles, we cannot tell
        // which one is right, so every row of that enrolment is a conflict (D4).
        $this->pdo->exec(<<<'SQL'
            UPDATE staging
            SET action = 'conflict', reason = 'role_conflict_in_file'
            WHERE action IS NULL
              AND (email, course_code) IN (
                  SELECT email, course_code
                  FROM staging
                  WHERE action IS NULL
                  GROUP BY email, course_code
                  HAVING count(DISTINCT role) > 1
              )
            SQL);

        // The first row of each enrolment wins. A later row is stale when it is older
        // than the first one, and a duplicate in every other case (D3).
        $this->pdo->exec(<<<'SQL'
            UPDATE staging AS later
            SET action = 'skip',
                reason = CASE
                    WHEN later.source_updated_at < first.source_updated_at THEN 'stale_source'
                    ELSE 'duplicate_in_file'
                END
            FROM (
                SELECT DISTINCT ON (email, course_code) email, course_code, line, source_updated_at
                FROM staging
                WHERE action IS NULL
                ORDER BY email, course_code, line
            ) AS first
            WHERE later.action IS NULL
              AND later.email = first.email
              AND later.course_code = first.course_code
              AND later.line > first.line
            SQL);
    }

    /**
     * Reads the rows back in file order, one page at a time.
     *
     * @return Generator<int, StagedRow>
     */
    public function rows(): Generator
    {
        $page = $this->pdo->prepare(<<<'SQL'
            SELECT line, file_line, action, reason, errors, raw_fields
            FROM staging
            WHERE line > ?
            ORDER BY line
            LIMIT ?
            SQL);
        $lastLine = 0;

        do {
            $page->execute([$lastLine, self::BATCH_SIZE]);
            $found = 0;

            while (($record = $page->fetch(PDO::FETCH_ASSOC)) !== false) {
                $found++;
                $lastLine = (int) $record['line'];

                yield self::toStagedRow($record);
            }
        } while ($found === self::BATCH_SIZE);
    }

    /**
     * @param list<CheckedRow> $batch
     */
    private function insert(array $batch): void
    {
        $placeholders = '(' . implode(', ', array_fill(0, count(self::COLUMNS), '?')) . ')';
        $sql = 'INSERT INTO staging (' . implode(', ', self::COLUMNS) . ') VALUES '
            . implode(', ', array_fill(0, count($batch), $placeholders));

        $values = [];

        foreach ($batch as $row) {
            array_push($values, ...self::values($row));
        }

        $this->pdo->prepare($sql)->execute($values);
    }

    /**
     * @return list<int|string|null> in the order of COLUMNS
     */
    private static function values(CheckedRow $row): array
    {
        $errors = array_map(
            static fn (RowError $error): array => ['reason' => $error->reason->value, 'message' => $error->message],
            $row->errors,
        );

        return [
            $row->raw->line,
            $row->raw->fileLine,
            json_encode($row->raw->fields, JSON_THROW_ON_ERROR),
            json_encode($errors, JSON_THROW_ON_ERROR),
            // A row that failed validation takes no part in the later checks.
            $row->isValid() ? null : Action::Skip->value,
            $row->errors[0]->reason->value ?? null,
            $row->email,
            $row->firstName,
            $row->lastName,
            $row->courseCode,
            $row->role,
            self::time($row->startsAt),
            self::time($row->endsAt),
            $row->status,
            self::time($row->sourceUpdatedAt),
        ];
    }

    private static function time(?DateTimeImmutable $time): ?string
    {
        return $time?->format(self::TIME_FORMAT);
    }

    /**
     * @param array<string, string|int|null> $record
     */
    private static function toStagedRow(array $record): StagedRow
    {
        /** @var list<array{reason: string, message: string}> $errors */
        $errors = json_decode((string) $record['errors'], true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $rawFields */
        $rawFields = json_decode((string) $record['raw_fields'], true, flags: JSON_THROW_ON_ERROR);

        return new StagedRow(
            line: (int) $record['line'],
            fileLine: (int) $record['file_line'],
            action: $record['action'] === null ? null : Action::from((string) $record['action']),
            reason: $record['reason'] === null ? null : Reason::from((string) $record['reason']),
            errors: array_map(
                static fn (array $error): RowError => new RowError(Reason::from($error['reason']), $error['message']),
                $errors,
            ),
            rawFields: $rawFields,
        );
    }
}
