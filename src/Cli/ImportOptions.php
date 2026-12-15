<?php

declare(strict_types=1);

namespace App\Cli;

/**
 * The options of "php bin/sync import".
 */
final readonly class ImportOptions
{
    public const string USAGE = 'Usage: php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects <csv>]';

    private const array FORMATS = ['json', 'text'];

    /** Options that take a value. The value comes after "=" or as the next argument. */
    private const array WITH_VALUE = ['file', 'format', 'rejects'];

    /**
     * @param string $format json or text
     * @param string|null $rejects where to write rejects.csv, or null for no file
     */
    public function __construct(
        public string $file,
        public bool $dryRun,
        public string $format,
        public ?string $rejects,
    ) {
    }

    /**
     * @param list<string> $arguments the arguments after "import"
     * @throws UsageException
     */
    public static function parse(array $arguments): self
    {
        $values = [];
        $dryRun = false;

        for ($i = 0; $i < count($arguments); $i++) {
            $argument = $arguments[$i];

            if (!str_starts_with($argument, '--')) {
                throw new UsageException("Unexpected argument: $argument");
            }

            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);

            if ($name === 'dry-run') {
                if ($value !== null) {
                    throw new UsageException('--dry-run takes no value.');
                }

                $dryRun = true;

                continue;
            }

            if (!in_array($name, self::WITH_VALUE, true)) {
                throw new UsageException("Unknown option: --$name");
            }

            if (array_key_exists($name, $values)) {
                throw new UsageException("--$name is given twice.");
            }

            // "--file x" form: the value is the next argument.
            if ($value === null && isset($arguments[$i + 1]) && !str_starts_with($arguments[$i + 1], '--')) {
                $value = $arguments[++$i];
            }

            if ($value === null || $value === '') {
                throw new UsageException("--$name needs a value.");
            }

            $values[$name] = $value;
        }

        if (!isset($values['file'])) {
            throw new UsageException('Missing --file.');
        }

        $format = $values['format'] ?? 'json';

        if (!in_array($format, self::FORMATS, true)) {
            throw new UsageException("Unknown format \"$format\". Use json or text.");
        }

        return new self($values['file'], $dryRun, $format, $values['rejects'] ?? null);
    }
}
