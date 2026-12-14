<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\CheckedRow;
use App\Import\CsvReader;
use App\Import\RawRow;
use App\Import\RowError;
use App\Import\RowValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private const array VALID = [
        'email' => 'jane@example.com',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'course_code' => 'MATH101',
        'role' => 'student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-11-01T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-01T08:00:00',
    ];

    public function testAcceptsAndCleansAValidRow(): void
    {
        $row = self::check([
            'email' => ' JANE@Example.com ',
            'first_name' => 'JANE',
            'course_code' => ' math101 ',
            'role' => 'Student',
            'status' => ' ACTIVE ',
        ]);

        self::assertTrue($row->isValid());
        self::assertSame(
            ['jane@example.com', 'Jane', 'Doe', 'MATH101', 'student', 'active'],
            [$row->email, $row->firstName, $row->lastName, $row->courseCode, $row->role, $row->status],
        );
        self::assertSame('2026-02-28T20:00:00+00:00', $row->startsAt?->format('c'));
    }

    public function testRemovesNbspAroundEveryValue(): void
    {
        $withNbsp = array_map(static fn (string $value): string => "\u{00A0}$value\u{00A0}", self::VALID);

        self::assertSame([], self::check($withNbsp)->errors);
    }

    public function testTurnsNbspInsideAValueIntoANormalSpace(): void
    {
        self::assertSame('MATH 101', self::check(['course_code' => "MATH\u{00A0}101"])->courseCode);
    }

    public function testAcceptsAnEndEqualToTheStart(): void
    {
        self::assertTrue(self::check(['ends_at' => self::VALID['starts_at']])->isValid());
    }

    /**
     * @param array<string, string> $changes
     * @param list<string> $expectedErrors
     */
    #[DataProvider('invalidRows')]
    public function testReportsEveryErrorMostImportantFirst(array $changes, array $expectedErrors): void
    {
        $errors = array_map(
            static fn (RowError $error): string => "{$error->reason->value}: $error->message",
            self::check($changes)->errors,
        );

        self::assertSame($expectedErrors, $errors);
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function invalidRows(): iterable
    {
        yield 'invalid email comes before bad date' => [
            ['email' => 'a b@example.com', 'starts_at' => 'banana'],
            [
                'invalid_email: email "a b@example.com" is not valid',
                'bad_date: starts_at "banana" is not a valid Auckland date and time',
            ],
        ];
        yield 'NBSP inside an email is not removed' => [
            ['email' => "jane\u{00A0}doe@example.com"],
            ['invalid_email: email "jane doe@example.com" is not valid'],
        ];
        yield 'missing field comes before invalid email' => [
            ['email' => 'a b@example.com', 'last_name' => ' '],
            ['missing_field: last_name is empty', 'invalid_email: email "a b@example.com" is not valid'],
        ];
        yield 'same reason: column order' => [
            ['status' => 'pending', 'first_name' => ''],
            ['missing_field: first_name is empty', 'missing_field: status "pending" is not one of active, suspended'],
        ];
        yield 'unknown role' => [
            ['role' => 'tutor'],
            ['missing_field: role "tutor" is not one of student, teacher, assistant'],
        ];
        yield 'end one second before start' => [
            ['starts_at' => '2026-03-01T09:00:01', 'ends_at' => '2026-03-01T09:00:00'],
            ['ends_before_start: ends_at is before starts_at'],
        ];
        yield 'source update more than 1 day ahead' => [
            ['source_updated_at' => '2026-12-16T12:00:01'],
            ['bad_date: source_updated_at "2026-12-16T12:00:01" is more than 1 day in the future'],
        ];
    }

    public function testAcceptsASourceUpdateUpToOneDayAhead(): void
    {
        self::assertTrue(self::check(['source_updated_at' => '2026-12-16T12:00:00'])->isValid());
    }

    public function testComparesEndAndStartInUtc(): void
    {
        // 02:10 after the clocks go back is later than 02:50 before they go back.
        $row = self::check(['starts_at' => '2027-04-04T02:50+13:00', 'ends_at' => '2027-04-04T02:10+12:00']);

        self::assertTrue($row->isValid());
    }

    public function testKeepsUsableValuesOfAnInvalidRow(): void
    {
        $row = self::check(['email' => 'anna@@example.com']);

        self::assertNull($row->email);
        self::assertSame('MATH101', $row->courseCode);
    }

    public function testTrustsNoValueWhenTheNumberOfValuesIsWrong(): void
    {
        $fields = [...array_values(self::VALID), 'extra'];
        $row = self::validator()->check(new RawRow(1, 1, $fields));

        self::assertSame('missing_field', $row->errors[0]->reason->value);
        self::assertSame('expected 9 values, found 10', $row->errors[0]->message);
        self::assertNull($row->courseCode);
    }

    #[TestWith(['jane+moodle@gmail.com'])]
    #[TestWith(["o'brien@example.com"])]
    #[TestWith(['first_last-1@sub.example.co.nz'])]
    public function testAcceptsEmail(string $email): void
    {
        self::assertSame($email, self::check(['email' => $email])->email);
    }

    #[TestWith(['john@example.com@example.com'])]
    #[TestWith(['a b@example.com'])]
    #[TestWith(['a..b@x.com'])]
    #[TestWith(['@example.com'])]
    #[TestWith(['user@'])]
    #[TestWith(['a@b'])]
    #[TestWith(['user@localhost'])]
    #[TestWith(['user@example..com'])]
    #[TestWith(['user@-example.com'])]
    #[TestWith(['josé@example.com'])]
    #[TestWith(['user@exämple.com'])]
    public function testRejectsEmail(string $email): void
    {
        self::assertSame('invalid_email', (self::check(['email' => $email])->errors[0] ?? null)?->reason->value);
    }

    /**
     * @param array<string, string> $changes
     */
    private static function check(array $changes): CheckedRow
    {
        return self::validator()->check(new RawRow(1, 1, array_values([...self::VALID, ...$changes])));
    }

    private static function validator(): RowValidator
    {
        return new RowValidator(CsvReader::REQUIRED_COLUMNS, new DateTimeImmutable('2026-12-15T12:00:00+13:00'));
    }
}
