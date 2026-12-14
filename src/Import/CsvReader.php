<?php

declare(strict_types=1);

namespace App\Import;

use Generator;

/**
 * Reads a CSV file one row at a time, so large files do not fill the memory.
 */
final class CsvReader
{
    public const array REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    private const string UTF8_BOM = "\u{FEFF}";

    /** @var list<string> normalised column names, in file order */
    public readonly array $header;

    /** @var resource */
    private $handle;

    private int $size;

    /** The line of the file where the next record starts, as a text editor counts it. */
    private int $nextFileLine = 1;

    public function __construct(string $path)
    {
        if (!is_file($path)) {
            throw new ImportFileException("File not found: $path");
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ImportFileException("File cannot be read: $path");
        }

        $this->handle = $handle;
        $this->size = fstat($handle)['size'];
        $this->skipBom();
        $this->header = $this->readHeader();
    }

    /**
     * @return Generator<int, RawRow>
     */
    public function rows(): Generator
    {
        $line = 1;
        $fileLine = $this->nextFileLine;

        while (($fields = $this->readRecord("row $line")) !== null) {
            if (!self::isBlank($fields)) {
                yield new RawRow($line, $fileLine, $fields);
                $line++;
            }

            $fileLine = $this->nextFileLine;
        }
    }

    private function skipBom(): void
    {
        if (fread($this->handle, strlen(self::UTF8_BOM)) !== self::UTF8_BOM) {
            rewind($this->handle);
        }
    }

    /**
     * @return list<string>
     */
    private function readHeader(): array
    {
        do {
            $fields = $this->readRecord('header');

            if ($fields === null) {
                throw new ImportFileException('The file is empty.');
            }
        } while (self::isBlank($fields));

        $header = array_map(static fn (string $name): string => mb_strtolower(mb_trim($name)), $fields);

        // Columns without a name are extra columns, which are ignored.
        $named = array_filter($header, static fn (string $name): bool => $name !== '');
        $duplicates = array_unique(array_diff_key($named, array_unique($named)));

        if ($duplicates !== []) {
            throw new ImportFileException('duplicate column: ' . implode(', ', $duplicates));
        }

        $missing = array_diff(self::REQUIRED_COLUMNS, $header);

        if ($missing !== []) {
            throw new ImportFileException('missing column: ' . implode(', ', $missing));
        }

        return $header;
    }

    /**
     * @param string $where names the record in error messages
     * @return list<string>|null null at the end of the file
     */
    private function readRecord(string $where): ?array
    {
        $start = ftell($this->handle);
        $fields = fgetcsv($this->handle, escape: '');

        if ($fields === false) {
            return null;
        }

        if (ftell($this->handle) === $this->size && $this->hasOpenQuote($start)) {
            throw new ImportFileException("$where: a quote is opened but never closed");
        }

        // fgetcsv() returns [null] for an empty line.
        $fields = array_map(strval(...), $fields);

        if (!mb_check_encoding($fields, 'UTF-8')) {
            throw new ImportFileException("$where: the file is not UTF-8. Save it as \"CSV UTF-8\" and try again.");
        }

        if (str_contains(implode('', $fields), "\0")) {
            throw new ImportFileException("$where: the file contains a NUL byte, so it is not a text file");
        }

        // A quoted value can contain line breaks, so one record can cover several lines.
        $this->nextFileLine += 1 + substr_count(implode('', $fields), "\n");

        return $fields;
    }

    /**
     * fgetcsv() does not report a missing closing quote: it reads on to the end of the file.
     * To detect that, read the last record again with one extra line after it.
     * If the extra line becomes part of the record, the quote was never closed.
     */
    private function hasOpenQuote(int $start): bool
    {
        $copy = fopen('php://temp', 'w+b');
        fseek($this->handle, $start);
        stream_copy_to_stream($this->handle, $copy);
        fwrite($copy, "\nextra line");
        rewind($copy);
        fgetcsv($copy, escape: '');
        $extraLineIsSeparate = fgetcsv($copy, escape: '') !== false;
        fclose($copy);

        return !$extraLineIsSeparate;
    }

    /**
     * @param list<string> $fields
     */
    private static function isBlank(array $fields): bool
    {
        return count($fields) === 1 && mb_trim($fields[0]) === '';
    }
}
