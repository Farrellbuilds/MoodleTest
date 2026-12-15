<?php

declare(strict_types=1);

namespace App\Api;

use App\Import\Action;
use App\Import\ImportStoppedException;
use App\Import\Pause;
use App\Import\Reason;
use App\Import\StagedRow;
use App\Import\Staging;
use Generator;
use PDO;

/**
 * The API's previews, kept in the imports, import_rows and import_removals tables.
 *
 * A preview first lives in the temporary staging and removal tables (see Staging), which
 * PostgreSQL deletes when the request's connection closes. save() copies it into these
 * permanent tables, so later requests can page through it.
 */
final class SavedPreviews
{
    private const int PAGE_SIZE = 1000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function tablesExist(): bool
    {
        return $this->pdo->query("SELECT to_regclass('imports') IS NOT NULL")->fetchColumn() === true;
    }

    /**
     * Copies the preview in this connection's staging and removal tables.
     *
     * @param list<string> $header the file's column names
     * @return string the new preview's id
     */
    public function save(Staging $staging, string $fileName, array $header): string
    {
        $pauses = array_map(
            static fn (Pause $pause): array => [
                'course_code' => $pause->courseCode,
                'email' => $pause->email,
                'lines' => $pause->lines,
            ],
            $staging->pauses(),
        );

        $insert = $this->pdo->prepare(
            'INSERT INTO imports (file_name, header, counts, pauses) VALUES (?, ?, ?, ?) RETURNING id',
        );
        $insert->execute([
            $fileName,
            json_encode($header, JSON_THROW_ON_ERROR),
            json_encode($staging->actionCounts(), JSON_THROW_ON_ERROR),
            json_encode($pauses, JSON_THROW_ON_ERROR),
        ]);
        $id = (string) $insert->fetchColumn();

        // Copied inside PostgreSQL, so the rows never pass through PHP's memory.
        $this->pdo->prepare(<<<'SQL'
            INSERT INTO import_rows (import_id, line, file_line, action, reason, errors, raw_fields, changes)
            SELECT ?, line, file_line, action, reason, errors, raw_fields, changes FROM staging
            SQL)->execute([$id]);
        $this->pdo->prepare(
            'INSERT INTO import_removals (import_id, course_code, email) SELECT ?, course_code, email FROM removal',
        )->execute([$id]);

        return $id;
    }

    /**
     * @return array<string, mixed>|null the preview's summary, or null when there is no such preview
     */
    public function summary(string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }

        $find = $this->pdo->prepare(<<<'SQL'
            SELECT id, file_name, header, counts, pauses,
                   to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS created_at,
                   to_char(applied_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS applied_at,
                   (SELECT count(*) FROM import_removals WHERE import_id = imports.id) AS removal_count
            FROM imports
            WHERE id = ?
            SQL);
        $find->execute([$id]);
        $record = $find->fetch(PDO::FETCH_ASSOC);

        if ($record === false) {
            return null;
        }

        /** @var array<string, int> $saved */
        $saved = json_decode((string) $record['counts'], true, flags: JSON_THROW_ON_ERROR);
        $counts = [];

        // jsonb sorts the keys its own way, so put them back in the order of the Action enum.
        foreach (Action::cases() as $action) {
            $counts[$action->value] = $saved[$action->value] ?? 0;
        }

        return [
            'id' => $record['id'],
            'file_name' => $record['file_name'],
            'created_at' => $record['created_at'],
            'applied_at' => $record['applied_at'],
            'header' => json_decode((string) $record['header'], true, flags: JSON_THROW_ON_ERROR),
            'total_rows' => array_sum($counts),
            'counts' => $counts,
            'removal_count' => (int) $record['removal_count'],
            // Rebuilt for the same reason: course, person, then lines.
            'pauses' => array_map(
                static fn (array $pause): array => [
                    'course_code' => $pause['course_code'],
                    'email' => $pause['email'],
                    'lines' => $pause['lines'],
                ],
                json_decode((string) $record['pauses'], true, flags: JSON_THROW_ON_ERROR),
            ),
        ];
    }

    /**
     * One page of rows in file order, optionally only those with one action and/or reason.
     *
     * @return array{list<StagedRow>, int} the page, and how many rows match in total
     */
    public function rows(string $id, ?Action $action, ?Reason $reason, int $page, int $perPage): array
    {
        $where = 'import_id = ?';
        $values = [$id];

        if ($action !== null) {
            $where .= ' AND action = ?';
            $values[] = $action->value;
        }

        if ($reason !== null) {
            $where .= ' AND reason = ?';
            $values[] = $reason->value;
        }

        $count = $this->pdo->prepare("SELECT count(*) FROM import_rows WHERE $where");
        $count->execute($values);

        $select = $this->pdo->prepare(<<<SQL
            SELECT line, file_line, action, reason, errors, raw_fields, changes
            FROM import_rows
            WHERE $where
            ORDER BY line
            LIMIT ? OFFSET ?
            SQL);
        $select->execute([...$values, $perPage, ($page - 1) * $perPage]);

        return [
            array_map(StagedRow::fromRecord(...), $select->fetchAll(PDO::FETCH_ASSOC)),
            (int) $count->fetchColumn(),
        ];
    }

    /**
     * One page of the enrolments the import removes, by course and then email.
     *
     * @return array{list<array{email: string, course_code: string}>, int} the page, and the total
     */
    public function removals(string $id, int $page, int $perPage): array
    {
        $count = $this->pdo->prepare('SELECT count(*) FROM import_removals WHERE import_id = ?');
        $count->execute([$id]);

        $select = $this->pdo->prepare(<<<'SQL'
            SELECT email, course_code
            FROM import_removals
            WHERE import_id = ?
            ORDER BY course_code, email
            LIMIT ? OFFSET ?
            SQL);
        $select->execute([$id, $perPage, ($page - 1) * $perPage]);

        return [$select->fetchAll(PDO::FETCH_ASSOC), (int) $count->fetchColumn()];
    }

    /**
     * The rows that were not imported (skip or conflict), in file order, one page at a time.
     *
     * @return Generator<int, StagedRow>
     */
    public function rejectedRows(string $id): Generator
    {
        $page = $this->pdo->prepare(<<<'SQL'
            SELECT line, file_line, action, reason, errors, raw_fields, changes
            FROM import_rows
            WHERE import_id = ? AND action IN ('skip', 'conflict') AND line > ?
            ORDER BY line
            LIMIT ?
            SQL);
        $lastLine = 0;

        do {
            $page->execute([$id, $lastLine, self::PAGE_SIZE]);
            $found = 0;

            while (($record = $page->fetch(PDO::FETCH_ASSOC)) !== false) {
                $found++;
                $lastLine = (int) $record['line'];

                yield StagedRow::fromRecord($record);
            }
        } while ($found === self::PAGE_SIZE);
    }

    /**
     * Marks the preview as applied, but only if the fresh comparison in this connection's
     * staging and removal tables gives exactly the saved preview. Call it inside the import's
     * lock and transaction, so a failed import also undoes the mark.
     *
     * @throws ImportStoppedException when the preview is gone, already applied, or out of date
     */
    public function claimForApply(string $id): void
    {
        // FOR UPDATE: an upload that deletes old previews waits until this import ends,
        // so the preview cannot disappear halfway.
        $find = $this->pdo->prepare('SELECT applied_at FROM imports WHERE id = ? FOR UPDATE');
        $find->execute([$id]);
        $record = $find->fetch(PDO::FETCH_ASSOC);

        if ($record === false) {
            throw new ImportStoppedException('This preview has expired. Upload the file again.');
        }

        if ($record['applied_at'] !== null) {
            throw new ImportStoppedException('This preview was already applied.');
        }

        // The file is the same, so it has the same lines. Any line with a different action,
        // reason or change, or any different removal, means the database changed.
        $differs = $this->pdo->prepare(<<<'SQL'
            SELECT EXISTS (
                SELECT line, action, reason, changes FROM staging
                EXCEPT
                SELECT line, action, reason, changes FROM import_rows WHERE import_id = ?
            ) OR EXISTS (
                SELECT course_code, email FROM removal
                EXCEPT
                SELECT course_code, email FROM import_removals WHERE import_id = ?
            ) OR EXISTS (
                SELECT course_code, email FROM import_removals WHERE import_id = ?
                EXCEPT
                SELECT course_code, email FROM removal
            )
            SQL);
        $differs->execute([$id, $id, $id]);

        if ($differs->fetchColumn() === true) {
            throw new ImportStoppedException(
                'The database changed since this preview, so nothing was applied. Preview the file again.',
            );
        }

        $this->pdo->prepare('UPDATE imports SET applied_at = now() WHERE id = ?')->execute([$id]);
    }

    /**
     * Deletes the previews made more than the given number of hours ago, with their rows.
     *
     * @return list<string> the ids of the deleted previews, so their files can be deleted too
     */
    public function deleteOlderThan(int $hours): array
    {
        $delete = $this->pdo->prepare(
            "DELETE FROM imports WHERE created_at < now() - make_interval(hours => ?) RETURNING id",
        );
        $delete->execute([$hours]);

        return $delete->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * True for a UUID such as 0b6f8c3e-1c2d-4e5f-8a9b-0c1d2e3f4a5b. Checked before any query,
     * because PostgreSQL rejects other text where it expects a uuid.
     */
    public static function isId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }
}
