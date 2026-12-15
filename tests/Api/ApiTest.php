<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Api\Api;
use App\Database\Schema;
use App\Import\Importer;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

final class ApiTest extends DatabaseTestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private const string HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private string $uploadDir;

    /** @var list<string> files to delete after the test */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create($this->pdo);
        $this->uploadDir = sys_get_temp_dir() . '/sync-api-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ([...$this->files, ...(glob($this->uploadDir . '/*') ?: [])] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->uploadDir)) {
            rmdir($this->uploadDir);
        }
    }

    public function testUploadGivesTheSameCountsAsTheCliDryRun(): void
    {
        [$status, $summary] = $this->upload(self::SAMPLE);

        $expected = (new Importer($this->pdo, new DateTimeImmutable()))->preview(self::SAMPLE)->staging->actionCounts();
        self::assertSame(201, $status);
        self::assertSame($expected, $summary['counts']);
        self::assertSame(array_sum($expected), $summary['total_rows']);
        self::assertSame('enrolments_sample.csv', $summary['file_name']);
        self::assertNull($summary['applied_at']);
        self::assertSame([], $this->enrolmentKeys(), 'a preview never writes enrolments');
    }

    public function testRowsCanBeFilteredByActionAndReason(): void
    {
        $id = $this->upload(self::SAMPLE)[1]['id'];

        $skips = $this->json('GET', "/imports/$id/rows", ['action' => 'skip', 'per_page' => '500'])[1];
        $badEmails = $this->json('GET', "/imports/$id/rows", ['reason' => 'invalid_email'])[1];
        $conflicts = $this->json('GET', "/imports/$id/rows", ['action' => 'conflict', 'reason' => 'role_conflict_in_file'])[1];

        self::assertNotSame([], $skips['rows']);
        self::assertSame(['skip'], array_values(array_unique(array_column($skips['rows'], 'action'))));
        self::assertSame(count($skips['rows']), $skips['total']);
        self::assertContains(5, array_column($badEmails['rows'], 'line'));
        self::assertSame(['invalid_email'], array_values(array_unique(array_column($badEmails['rows'], 'reason'))));
        self::assertSame([15, 16], array_column($conflicts['rows'], 'line'));
    }

    public function testRowsComeInPages(): void
    {
        $id = $this->upload(self::SAMPLE)[1]['id'];

        [$status, $page] = $this->json('GET', "/imports/$id/rows", ['page' => '2', 'per_page' => '5']);

        self::assertSame(200, $status);
        self::assertSame([6, 7, 8, 9, 10], array_column($page['rows'], 'line'));
        self::assertSame(2, $page['page']);
        self::assertSame(5, $page['per_page']);
        self::assertSame(36, $page['total']);
        self::assertSame(
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at', 'notes'],
            array_keys(array_combine($this->json('GET', "/imports/$id")[1]['header'], $page['rows'][0]['fields'])),
        );
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('badQueries')]
    public function testABadQueryIsRefused(array $query, string $message): void
    {
        $id = $this->upload(self::SAMPLE)[1]['id'];

        self::assertSame([400, ['error' => $message]], $this->json('GET', "/imports/$id/rows", $query));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function badQueries(): iterable
    {
        yield 'unknown action' => [
            ['action' => 'delete'],
            'Unknown action: delete. Use one of: create, update, unchanged, skip, conflict',
        ];
        yield 'unknown reason' => [
            ['reason' => 'typo'],
            'Unknown reason: typo. Use one of: missing_field, invalid_email, bad_date, ends_before_start, ok, '
            . 'role_conflict_in_file, duplicate_in_file, stale_source',
        ];
        yield 'page 0' => [['page' => '0'], 'page must be a whole number, 1 or more.'];
        yield 'page not a number' => [['page' => 'two'], 'page must be a whole number, 1 or more.'];
        yield 'page too big' => [['per_page' => '501'], 'per_page can be at most 500.'];
    }

    public function testApplyWritesTheRowsAndCannotRunTwice(): void
    {
        $id = $this->upload(self::SAMPLE)[1]['id'];

        [$status, $summary] = $this->json('POST', "/imports/$id/apply");
        $stored = $this->enrolmentKeys();
        $again = $this->json('POST', "/imports/$id/apply");

        self::assertSame(200, $status);
        self::assertNotNull($summary['applied_at']);
        self::assertCount($summary['counts']['create'], $stored);
        self::assertSame([409, ['error' => 'This preview was already applied.']], $again);
        self::assertSame($stored, $this->enrolmentKeys());
    }

    public function testASecondFileWithOneMoreRowCreatesOnlyThatRow(): void
    {
        $rows = array_map(self::row(...), range(1, 100));
        $first = $this->upload($this->csv($rows))[1]['id'];
        $this->json('POST', "/imports/$first/apply");

        [, $summary] = $this->upload($this->csv([...$rows, self::row(101)]));
        [$status] = $this->json('POST', "/imports/{$summary['id']}/apply");

        self::assertSame(100, $summary['counts']['unchanged']);
        self::assertSame(1, $summary['counts']['create']);
        self::assertSame(200, $status);
        self::assertSame(101, $this->countEnrolments());
    }

    public function testApplyIsRefusedWhenTheDatabaseChangedSinceThePreview(): void
    {
        [, $summary] = $this->upload($this->csv([self::row(1)]));
        self::assertSame(0, $summary['removal_count']);

        // Another import adds someone to the same course after the preview.
        $this->insertEnrolment('jane@example.com', 'MATH101', 'student');
        $response = $this->json('POST', "/imports/{$summary['id']}/apply");

        self::assertSame(
            [409, ['error' => 'The database changed since this preview, so nothing was applied. Preview the file again.']],
            $response,
        );
        self::assertSame(['jane@example.com MATH101'], $this->enrolmentKeys());
        self::assertNull($this->json('GET', "/imports/{$summary['id']}")[1]['applied_at']);
    }

    public function testRemovalsAreListedAndApplied(): void
    {
        $this->insertEnrolment('jane@example.com', 'MATH101', 'student');
        [, $summary] = $this->upload($this->csv([self::row(1)]));

        [$status, $removals] = $this->json('GET', "/imports/{$summary['id']}/removals");
        $this->json('POST', "/imports/{$summary['id']}/apply");

        self::assertSame(200, $status);
        self::assertSame(1, $summary['removal_count']);
        self::assertSame([['email' => 'jane@example.com', 'course_code' => 'MATH101']], $removals['removals']);
        self::assertSame(1, $removals['total']);
        self::assertSame(['person1@example.com MATH101'], $this->enrolmentKeys());
    }

    public function testRejectsCsvMatchesTheCli(): void
    {
        $id = $this->upload(self::SAMPLE)[1]['id'];
        $cliRejects = tempnam(sys_get_temp_dir(), 'sync');
        $this->files[] = $cliRejects;
        $this->runSync(['import', '--file', self::SAMPLE, '--dry-run', '--rejects', $cliRejects], self::testEnv());

        $response = (new Api($this->pdo, $this->uploadDir))->handle('GET', "/imports/$id/rejects.csv");

        self::assertSame(200, $response->status);
        self::assertSame('text/csv; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame(file_get_contents($cliRejects), $response->bodyText());
    }

    public function testOldPreviewsAreDeletedByTheNextUpload(): void
    {
        $old = $this->upload(self::SAMPLE)[1]['id'];
        $this->pdo->exec("UPDATE imports SET created_at = now() - interval '25 hours'");
        $recent = $this->upload(self::SAMPLE)[1]['id'];
        $this->pdo->exec("UPDATE imports SET created_at = now() - interval '23 hours' WHERE id = '$recent'");

        $this->upload(self::SAMPLE);

        self::assertSame(404, $this->json('GET', "/imports/$old")[0]);
        self::assertFileDoesNotExist("$this->uploadDir/$old.csv");
        self::assertSame(200, $this->json('GET', "/imports/$recent")[0]);
        self::assertFileExists("$this->uploadDir/$recent.csv");
        self::assertSame(0, (int) $this->pdo->query("SELECT count(*) FROM import_rows WHERE import_id = '$old'")->fetchColumn());
    }

    public function testAnUploadThatIsNotAWholeFileIsRefused(): void
    {
        $notUtf8 = $this->csv(["jos\xE9@example.com,Jos\xE9,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00"]);
        $noEmailColumn = tempnam(sys_get_temp_dir(), 'sync');
        $this->files[] = $noEmailColumn;
        file_put_contents($noEmailColumn, "first_name,last_name\nJane,Doe\n");

        self::assertSame(
            [400, ['error' => 'No file uploaded. Send the CSV as the form field "file".']],
            $this->json('POST', '/imports'),
        );
        self::assertSame(400, $this->upload($notUtf8)[0]);
        self::assertStringContainsString('UTF-8', $this->upload($notUtf8)[1]['error']);
        self::assertSame(400, $this->upload($noEmailColumn)[0]);
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM imports')->fetchColumn());
    }

    public function testAnUploadTooLargeForPhpIsRefused(): void
    {
        $files = ['file' => ['name' => 'big.csv', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE]];

        [$status, $body] = $this->json('POST', '/imports', files: $files);

        self::assertSame(413, $status);
        self::assertStringStartsWith('The file is larger than the upload limit of ', $body['error']);
    }

    public function testUnknownPathsIdsAndMethodsAreRefused(): void
    {
        self::assertSame([404, ['error' => 'Not found: /nothing']], $this->json('GET', '/nothing'));
        self::assertSame(
            [404, ['error' => 'No preview with id not-an-id. It may have expired; upload the file again.']],
            $this->json('GET', '/imports/not-an-id'),
        );
        self::assertSame(404, $this->json('GET', '/imports/00000000-0000-4000-8000-000000000000/rows')[0]);
        self::assertSame(
            [405, ['error' => 'Method GET is not allowed here. Use POST.']],
            $this->json('GET', '/imports/00000000-0000-4000-8000-000000000000/apply'),
        );
        self::assertSame([200, ['status' => 'ok']], $this->json('GET', '/health'));
    }

    public function testUploadWithoutTheTablesSaysToRunCreateSchema(): void
    {
        $this->pdo->exec('DROP TABLE import_removals, import_rows, imports');

        self::assertSame(
            [503, ['error' => 'The database has no tables yet. Run create-schema first.']],
            $this->upload(self::SAMPLE),
        );
    }

    /**
     * Uploads a copy of the file, as PHP would hand it over after a real upload.
     *
     * @return array{int, array<string, mixed>}
     */
    private function upload(string $file): array
    {
        $copy = tempnam(sys_get_temp_dir(), 'upload');
        copy($file, $copy);
        $this->files[] = $copy;

        return $this->json('POST', '/imports', files: [
            'file' => ['name' => basename($file), 'tmp_name' => $copy, 'error' => UPLOAD_ERR_OK, 'size' => filesize($copy)],
        ]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $files
     * @return array{int, array<string, mixed>} the status and the decoded JSON body
     */
    private function json(string $method, string $path, array $query = [], array $files = []): array
    {
        $response = (new Api($this->pdo, $this->uploadDir, lockWaitSeconds: 5))->handle($method, $path, $query, $files);
        self::assertSame('application/json', $response->headers['Content-Type']);

        return [$response->status, json_decode($response->bodyText(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private static function row(int $number): string
    {
        return "person$number@example.com,Jane,Doe,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00";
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
}
