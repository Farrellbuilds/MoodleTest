<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\Action;
use App\Import\Explain;
use App\Import\Importer;
use App\Import\ImportStoppedException;
use App\Import\Pause;
use App\Import\Staging;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * The two MCP tools. preview_import works out what an import would do and gives a token;
 * apply_import only runs with that token, for the same file, while the database still
 * gives the same result (the same rule as the API's Apply).
 */
final class ImportTools
{
    public const int DEFAULT_TOKEN_MINUTES = 15;

    /** The preview lists at most this many rows and this many removals; the rest are only counted. */
    public const int MAX_LISTED = 100;

    /** A pause lists at most this many of its lines. */
    private const int MAX_PAUSE_LINES = 10;

    /** The actions a person should look at. Plain creates and unchanged rows are only counted. */
    private const array LISTED_ACTIONS = [Action::Update, Action::Skip, Action::Conflict];

    /** @var array<string, true> tokens already used, so one preview is applied only once */
    private array $used = [];

    /**
     * @param Closure(): PDO $connect opens a database connection; called for each tool call
     * @param Closure(): DateTimeImmutable $clock the current time
     * @param string $secret signs the tokens; made new for each server run
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly Closure $clock,
        private readonly string $secret,
        private readonly int $tokenMinutes = self::DEFAULT_TOKEN_MINUTES,
        private readonly int $lockWaitSeconds = Importer::DEFAULT_LOCK_WAIT_SECONDS,
    ) {
    }

    /**
     * The tool list that tools/list sends, with a JSON Schema for each tool's arguments.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        $file = ['type' => 'string', 'description' => 'Path to the enrolments CSV file, as the server sees it.'];

        return [
            [
                'name' => 'preview_import',
                'description' => 'Shows what importing an enrolments CSV file would do, without changing anything: '
                    . 'counts per action, the rows to check (update, skip, conflict), the enrolments it would remove, '
                    . 'and paused removals. Returns a token that apply_import needs. Show the preview to a person '
                    . 'before applying.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['file' => $file],
                    'required' => ['file'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Writes an import that preview_import showed. Needs the token from preview_import for '
                    . 'the same file. Refuses if the file or the database changed since the preview, if the token is '
                    . 'older than its time limit, or if the preview was already applied.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => $file,
                        'token' => ['type' => 'string', 'description' => 'The token preview_import returned for this file.'],
                    ],
                    'required' => ['file', 'token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> the tool's result, sent to the agent as JSON
     * @throws ToolError for an unknown tool or bad arguments
     */
    public function call(string $name, array $arguments): array
    {
        return match ($name) {
            'preview_import' => $this->preview(self::text($arguments, 'file')),
            'apply_import' => $this->apply(self::text($arguments, 'file'), self::text($arguments, 'token')),
            default => throw new ToolError("Unknown tool: $name. Use preview_import or apply_import."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(string $file): array
    {
        $now = ($this->clock)();
        $result = $this->importer($now)->preview($file);
        $staging = $result->staging;
        $token = PreviewToken::issue($this->secret, $now->getTimestamp(), self::fileHash($file), $staging->fingerprint());

        return [
            'file' => $file,
            ...self::summary($staging),
            ...($result->tableExists ? [] : [
                'note' => 'The enrolments table does not exist yet, so every valid row is shown as new. '
                    . 'Run create-schema before applying.',
            ]),
            ...self::listedRows($staging),
            ...self::listedRemovals($staging),
            'token' => $token,
            'token_expires_at' => $now->modify("+{$this->tokenMinutes} minutes")->format(DATE_ATOM),
            'next_step' => 'Nothing was written. Show this preview to a person. To write it, call apply_import '
                . 'with the same file and this token.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function apply(string $file, string $tokenText): array
    {
        $now = ($this->clock)();
        $token = PreviewToken::read($this->secret, $tokenText, $now->getTimestamp(), $this->tokenMinutes * 60);

        if (isset($this->used[$tokenText])) {
            throw new ToolError('This preview was already applied. Call preview_import to import again.');
        }

        if (!hash_equals($token->fileHash, self::fileHash($file))) {
            throw new ToolError('The file changed since its preview (or is a different file), so nothing was applied. '
                . 'Call preview_import again.');
        }

        // Compared inside the lock, as for the API: if another import changed the database,
        // this import would do something the preview did not show.
        $result = $this->importer($now)->apply($file, beforeWrite: static function (Staging $staging) use ($token): void {
            if (!hash_equals($token->fingerprint, $staging->fingerprint())) {
                throw new ImportStoppedException(
                    'The database changed since this preview, so nothing was applied. Call preview_import again.',
                );
            }
        });
        $this->used[$tokenText] = true;
        $staging = $result->staging;

        return [
            'applied' => true,
            'file' => $file,
            ...self::summary($staging),
            ...self::listedRemovals($staging),
            'message' => 'Import applied.',
        ];
    }

    private function importer(DateTimeImmutable $now): Importer
    {
        return new Importer(($this->connect)(), $now, $this->lockWaitSeconds);
    }

    /**
     * @return array<string, mixed>
     */
    private static function summary(Staging $staging): array
    {
        $counts = $staging->actionCounts();

        return [
            'total_rows' => array_sum($counts),
            'counts' => $counts,
            'pauses' => array_map(
                static fn (Pause $pause): array => [
                    'course_code' => $pause->courseCode,
                    'email' => $pause->email,
                    // A messy file can pause a course for hundreds of lines; the first ones are enough to start.
                    'lines' => array_slice($pause->lines, 0, self::MAX_PAUSE_LINES),
                    'line_count' => count($pause->lines),
                    'message' => Explain::pause($pause),
                ],
                $staging->pauses(),
            ),
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, more_rows: int}
     */
    private static function listedRows(Staging $staging): array
    {
        $rows = [];
        $more = 0;

        foreach ($staging->rows() as $row) {
            if (!in_array($row->action, self::LISTED_ACTIONS, true)) {
                continue;
            }

            if (count($rows) === self::MAX_LISTED) {
                $more++;

                continue;
            }

            $rows[] = [
                'line' => $row->line,
                'file_line' => $row->fileLine,
                'action' => $row->action?->value,
                'reason' => $row->reason?->value,
                'details' => Explain::row($row),
            ];
        }

        return ['rows' => $rows, 'more_rows' => $more];
    }

    /**
     * @return array{removal_count: int, removals: list<array{email: string, course_code: string}>, more_removals: int}
     */
    private static function listedRemovals(Staging $staging): array
    {
        $count = $staging->removalCount();
        $removals = [];

        foreach ($staging->removals() as $removal) {
            if (count($removals) === self::MAX_LISTED) {
                break;
            }

            $removals[] = ['email' => $removal->email, 'course_code' => $removal->courseCode];
        }

        return ['removal_count' => $count, 'removals' => $removals, 'more_removals' => $count - count($removals)];
    }

    private static function fileHash(string $file): string
    {
        $hash = is_file($file) ? @hash_file('sha256', $file) : false;

        if ($hash === false) {
            throw new ToolError("File cannot be read: $file");
        }

        return $hash;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function text(array $arguments, string $name): string
    {
        $value = $arguments[$name] ?? null;

        if (!is_string($value) || $value === '') {
            throw new ToolError("The argument \"$name\" is required and must be text.");
        }

        return $value;
    }
}
