<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\Normaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NormaliserTest extends TestCase
{
    #[DataProvider('names')]
    public function testCleansNames(string $input, string $expected): void
    {
        self::assertSame($expected, Normaliser::name($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'outer spaces' => ['  Jane ', 'Jane'];
        yield 'run of spaces, tab and NBSP' => ["Mary \t\u{00A0} Ann", 'Mary Ann'];
        yield 'zero-width characters' => ["\u{FEFF}Ja\u{200B}ne \u{200D} Doe", 'Jane Doe'];
        yield 'nothing visible' => [" \u{200B}\u{00A0}", ''];
        yield 'accent as a separate character' => ["Jose\u{0301}", "Jos\u{00E9}"];
        yield 'all upper' => ['JOHN', 'John'];
        yield 'all upper with hyphen' => ['MARY-JANE', 'Mary-Jane'];
        yield 'all upper with accent' => ['ÉMILE', 'Émile'];
        yield 'all lower' => ['jane', 'Jane'];
        yield 'mixed case McDonald' => ['McDonald', 'McDonald'];
        yield 'mixed case DeShawn' => ['DeShawn', 'DeShawn'];
        yield 'mixed case van der Berg' => ['van der Berg', 'van der Berg'];
        yield 'apostrophe' => ["O'Brien", "O'Brien"];
        yield 'known limitation: lower van der berg' => ['van der berg', 'Van Der Berg'];
        yield 'known limitation: upper MCDONALD' => ['MCDONALD', 'Mcdonald'];
        yield 'known limitation: upper O\'BRIEN' => ["O'BRIEN", "O'brien"];
    }

    public function testTrimsAndLowercasesEmailsOnly(): void
    {
        self::assertSame('jane.doe+moodle@gmail.com', Normaliser::email(' Jane.Doe+Moodle@GMAIL.com '));
    }

    #[TestWith(['MATH101'])]
    #[TestWith(['math101'])]
    #[TestWith([' MATH101 '])]
    #[TestWith(["MATH101\u{00A0}"])]
    public function testTreatsDifferentTypingAsTheSameCourse(string $input): void
    {
        self::assertSame('MATH101', Normaliser::courseCode($input));
    }
}
