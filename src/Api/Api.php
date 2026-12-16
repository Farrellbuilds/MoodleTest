<?php

declare(strict_types=1);

namespace App\Api;

use App\Import\Action;
use App\Import\Change;
use App\Import\Importer;
use App\Import\ImportFileException;
use App\Import\ImportStoppedException;
use App\Import\Reason;
use App\Import\RejectsWriter;
use App\Import\RowError;
use App\Import\StagedRow;
use DateTimeImmutable;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * The HTTP API: matches the method and path to a handler, and turns every error into
 * a JSON body {"error": "..."} with a fitting status.
 *
 *   GET  /health
 *   POST /imports                       upload a CSV as the form field "file"; returns the preview's summary
 *   GET  /imports/{id}                  the summary
 *   GET  /imports/{id}/rows             ?action=&reason=&page=&per_page=
 *   GET  /imports/{id}/removals         ?page=&per_page=
 *   POST /imports/{id}/apply
 *   GET  /imports/{id}/rejects.csv
 */
final class Api
{
    public const int DEFAULT_KEEP_HOURS = 24;

    private const int DEFAULT_PER_PAGE = 50;

    private const int MAX_PER_PAGE = 500;

    private readonly SavedPreviews $previews;

    /**
     * @param string $uploadDir where uploaded files are kept until their preview is deleted
     * @param int $keepHours how long a preview is kept before the next upload deletes it
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $uploadDir,
        private readonly int $keepHours = self::DEFAULT_KEEP_HOURS,
        private readonly int $lockWaitSeconds = Importer::DEFAULT_LOCK_WAIT_SECONDS,
    ) {
        $this->previews = new SavedPreviews($pdo);
    }

    /**
     * @param array<string, mixed> $query the query string values ($_GET)
     * @param array<string, mixed> $files the uploaded files ($_FILES)
     */
    public function handle(string $method, string $path, array $query = [], array $files = []): Response
    {
        try {
            return $this->route($method, $path, $query, $files);
        } catch (HttpError $e) {
            return Response::error($e->status, $e->getMessage());
        } catch (ImportFileException $e) {
            return Response::error(400, $e->getMessage());
        } catch (ImportStoppedException $e) {
            return Response::error(409, $e->getMessage());
        } catch (PDOException $e) {
            return Response::error(500, 'Database error: ' . $e->getMessage());
        } catch (Throwable $e) {
            return Response::error(500, 'Unexpected error: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $files
     */
    private function route(string $method, string $path, array $query, array $files): Response
    {
        if ($path === '/health') {
            self::allow($method, 'GET');

            return Response::json(200, ['status' => 'ok']);
        }

        if ($path === '/imports') {
            self::allow($method, 'POST');

            return $this->upload($files);
        }

        if (preg_match('#^/imports/([^/]+)(?:/(rows|removals|apply|rejects\.csv))?$#', $path, $match) !== 1) {
            throw new HttpError(404, "Not found: $path");
        }

        $id = $match[1];
        $part = $match[2] ?? '';
        self::allow($method, $part === 'apply' ? 'POST' : 'GET');
        $summary = $this->summary($id);

        return match ($part) {
            '' => Response::json(200, $summary),
            'rows' => $this->rows($id, $query),
            'removals' => $this->removals($id, $query),
            'apply' => $this->apply($id),
            'rejects.csv' => $this->rejects($id, $summary['header']),
        };
    }

    /**
     * @param array<string, mixed> $files
     */
    private function upload(array $files): Response
    {
        if (!$this->previews->tablesExist()) {
            throw new HttpError(503, 'The database has no tables yet. Run create-schema first.');
        }

        $upload = self::uploadedFile($files);

        foreach ($this->previews->deleteOlderThan($this->keepHours) as $oldId) {
            $oldFile = $this->filePath($oldId);

            if (is_file($oldFile)) {
                unlink($oldFile);
            }
        }

        $result = $this->importer()->preview($upload['tmp_name']);

        $this->pdo->beginTransaction();

        try {
            $id = $this->previews->save($result->staging, $upload['name'], $result->header);
            self::keepFile($upload['tmp_name'], $this->uploadDir, $this->filePath($id));
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return Response::json(201, $this->summary($id));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function rows(string $id, array $query): Response
    {
        $action = self::filter($query, 'action', Action::class);
        $reason = self::filter($query, 'reason', Reason::class);
        [$page, $perPage] = self::paging($query);
        [$rows, $total] = $this->previews->rows($id, $action, $reason, $page, $perPage);

        return Response::json(200, [
            'rows' => array_map(self::rowData(...), $rows),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function removals(string $id, array $query): Response
    {
        [$page, $perPage] = self::paging($query);
        [$removals, $total] = $this->previews->removals($id, $page, $perPage);

        return Response::json(200, [
            'removals' => $removals,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    private function apply(string $id): Response
    {
        $file = $this->filePath($id);

        if (!is_file($file)) {
            throw new HttpError(409, 'The uploaded file is no longer kept. Upload it again.');
        }

        // Compared inside the lock: any difference from the saved preview stops the import (DECISIONS.md: "How the API holds a preview, and when Apply is refused").
        $this->importer()->apply($file, beforeWrite: function () use ($id): void {
            $this->previews->claimForApply($id);
        });

        return Response::json(200, $this->summary($id));
    }

    /**
     * @param list<string> $header
     */
    private function rejects(string $id, array $header): Response
    {
        return new Response(
            200,
            [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="rejects.csv"',
            ],
            function ($out) use ($id, $header): void {
                RejectsWriter::write($out, $header, $this->previews->rejectedRows($id));
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $id): array
    {
        return $this->previews->summary($id)
            ?? throw new HttpError(404, "No preview with id $id. It may have expired; upload the file again.");
    }

    private function importer(): Importer
    {
        return new Importer($this->pdo, new DateTimeImmutable(), $this->lockWaitSeconds);
    }

    private function filePath(string $id): string
    {
        return $this->uploadDir . '/' . $id . '.csv';
    }

    private static function allow(string $method, string $allowed): void
    {
        if ($method !== $allowed) {
            throw new HttpError(405, "Method $method is not allowed here. Use $allowed.");
        }
    }

    /**
     * @param array<string, mixed> $files
     * @return array{name: string, tmp_name: string}
     */
    private static function uploadedFile(array $files): array
    {
        $file = $files['file'] ?? null;

        if (!is_array($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            throw new HttpError(400, 'No file uploaded. Send the CSV as the form field "file".');
        }

        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpError(413, 'The file is larger than the upload limit of ' . ini_get('upload_max_filesize') . '.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new HttpError(500, "The upload failed (PHP upload error {$file['error']}).");
        }

        return ['name' => basename((string) $file['name']), 'tmp_name' => (string) $file['tmp_name']];
    }

    /**
     * Copies the upload out of PHP's temporary folder, which is emptied when the request ends.
     */
    private static function keepFile(string $from, string $dir, string $to): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create the upload folder: $dir");
        }

        if (!@copy($from, $to)) {
            throw new RuntimeException("Cannot save the uploaded file in $dir");
        }
    }

    /**
     * @template T of Action|Reason
     * @param array<string, mixed> $query
     * @param class-string<T> $enum
     * @return T|null
     */
    private static function filter(array $query, string $name, string $enum): Action|Reason|null
    {
        $value = $query[$name] ?? '';

        if ($value === '') {
            return null;
        }

        $found = is_string($value) ? $enum::tryFrom($value) : null;

        if ($found === null) {
            $allowed = implode(', ', array_map(static fn (Action|Reason $case): string => $case->value, $enum::cases()));

            throw new HttpError(400, "Unknown $name: " . (is_string($value) ? $value : '(not text)') . ". Use one of: $allowed");
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{int, int} the page number (from 1) and the rows per page
     */
    private static function paging(array $query): array
    {
        $page = self::wholeNumber($query, 'page', 1);
        $perPage = self::wholeNumber($query, 'per_page', self::DEFAULT_PER_PAGE);

        if ($perPage > self::MAX_PER_PAGE) {
            throw new HttpError(400, 'per_page can be at most ' . self::MAX_PER_PAGE . ".");
        }

        return [$page, $perPage];
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function wholeNumber(array $query, string $name, int $default): int
    {
        $value = $query[$name] ?? '';

        if ($value === '') {
            return $default;
        }

        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new HttpError(400, "$name must be a whole number, 1 or more.");
        }

        return (int) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function rowData(StagedRow $row): array
    {
        return [
            'line' => $row->line,
            'file_line' => $row->fileLine,
            'action' => $row->action?->value,
            'reason' => $row->reason?->value,
            'errors' => array_map(
                static fn (RowError $error): array => ['reason' => $error->reason->value, 'message' => $error->message],
                $row->errors,
            ),
            'changes' => array_map(
                static fn (Change $change): array => ['column' => $change->column, 'old' => $change->old, 'new' => $change->new],
                $row->changes,
            ),
            'fields' => $row->rawFields,
        ];
    }
}
