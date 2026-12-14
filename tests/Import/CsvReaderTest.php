<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\CsvReader;
use App\Import\ImportFileException;
use App\Import\RawRow;
use App\Import\RowValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private const string HEADER =
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';

    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'csv');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testNormalisesHeaderNamesAndRemovesTheBom(): void
    {
        $header = str_replace('email', "\u{FEFF}\" EMAIL \"", self::HEADER);

        self::assertSame('email', $this->reader("$header\n")->header[0]);
    }

    #[DataProvider('badFiles')]
    public function testStopsTheWholeFile(string $content, string $message): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage($message);

        $this->rows($content);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badFiles(): iterable
    {
        $header = self::HEADER;

        yield 'empty file' => ['', 'The file is empty.'];
        yield 'renamed column' => [str_replace('email', 'e-mail', $header), 'missing column: email'];
        yield 'required column without a name' => [str_replace('role', '', $header), 'missing column: role'];
        yield 'duplicate column' => ["$header, Email ", 'duplicate column: email'];
        yield 'open quote' => ["$header\na,b\njane,\"Moved\nbob,c\n", 'row 2: a quote is opened but never closed'];
        yield 'open quote at the very end' => ["$header\njane,\"", 'row 1: a quote is opened but never closed'];
        yield 'not UTF-8' => ["$header\na,b\njane,Jos\xE9\n", 'row 2: the file is not UTF-8'];
        yield 'NUL byte' => ["$header\njane,Jo\0se\n", 'row 1: the file contains a NUL byte'];
    }

    public function testStopsWhenTheFileDoesNotExist(): void
    {
        $this->expectException(ImportFileException::class);
        $this->expectExceptionMessage('File not found: /no/such/file.csv');

        new CsvReader('/no/such/file.csv');
    }

    #[DataProvider('closedQuotes')]
    public function testAcceptsAClosedQuoteInTheLastRow(string $lastRow, string $lastValue): void
    {
        $rows = $this->rows(self::HEADER . "\n$lastRow");

        self::assertSame(['jane', $lastValue], $rows[0]->fields);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function closedQuotes(): iterable
    {
        yield 'comma in quotes' => ["jane,\"campus B, confirm\"\r\n", 'campus B, confirm'];
        yield 'no line break at the end' => ['jane,"campus B"', 'campus B'];
        yield 'quote character in quotes' => ["jane,\"the \"\"B\"\" campus\"\n", 'the "B" campus'];
        yield 'quote character without quotes' => ["jane,a 6\" ruler\n", 'a 6" ruler'];
    }

    public function testCountsRowsAndFileLinesSeparately(): void
    {
        $rows = $this->rows(self::HEADER . "\r\njane,\"two\r\nlines\"\r\n\r\n   \r\nbob,x\r\namy,y\r\n");

        self::assertSame(
            [[1, 2, 'jane'], [2, 6, 'bob'], [3, 7, 'amy']],
            array_map(static fn (RawRow $row): array => [$row->line, $row->fileLine, $row->fields[0]], $rows),
        );
    }

    public function testIgnoresExtraColumnsWithoutAName(): void
    {
        $reader = $this->reader(
            self::HEADER . ",,\n"
            . 'jane@example.com,Jane,Doe,MATH101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,'
            . "2026-02-11T08:00:00,,extra,text\n",
        );
        $validator = new RowValidator($reader->header, new DateTimeImmutable('2026-12-15'));
        $row = $validator->check(iterator_to_array($reader->rows(), false)[0]);

        self::assertSame([], $row->errors);
        self::assertSame('jane@example.com', $row->email);
    }

    public function testCountsEveryFileLineBeforeTheFirstRow(): void
    {
        // Line 1 is blank, and the header covers lines 2 and 3.
        $rows = $this->rows("\n" . self::HEADER . ",\"two\nlines\"\njane,x\n");

        self::assertSame([1, 4], [$rows[0]->line, $rows[0]->fileLine]);
    }

    public function testKeepsALineWithOnlyCommasAsARow(): void
    {
        $rows = $this->rows(self::HEADER . "\njane,x\n,,,,,,,,,\nbob,x\n");

        self::assertSame(
            [[1, 'jane'], [2, ''], [3, 'bob']],
            array_map(static fn (RawRow $row): array => [$row->line, $row->fields[0]], $rows),
        );
    }

    private function reader(string $content): CsvReader
    {
        file_put_contents($this->path, $content);

        return new CsvReader($this->path);
    }

    /**
     * @return list<RawRow>
     */
    private function rows(string $content): array
    {
        return iterator_to_array($this->reader($content)->rows(), false);
    }
}
