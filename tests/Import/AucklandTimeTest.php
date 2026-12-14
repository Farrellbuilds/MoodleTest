<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\AucklandTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AucklandTimeTest extends TestCase
{
    #[DataProvider('times')]
    public function testConvertsToUtcOrRejects(string $input, ?string $expectedUtc): void
    {
        self::assertSame($expectedUtc, AucklandTime::toUtc($input)?->format('Y-m-d H:i:s e'));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function times(): iterable
    {
        yield 'summer' => ['2027-02-01T09:00:00', '2027-01-31 20:00:00 UTC'];
        yield 'winter' => ['2027-06-10T09:00:00', '2027-06-09 21:00:00 UTC'];
        yield 'without seconds' => ['2027-02-01T09:00', '2027-01-31 20:00:00 UTC'];

        yield 'clocks go forward: time does not exist' => ['2026-09-27T02:30:00', null];
        yield 'clocks go back: just before' => ['2027-04-04T01:59:59', '2027-04-03 12:59:59 UTC'];
        yield 'clocks go back: first repeated time' => ['2027-04-04T02:00:00', null];
        yield 'clocks go back: middle' => ['2027-04-04T02:30:00', null];
        yield 'clocks go back: last repeated time' => ['2027-04-04T02:59:59', null];
        yield 'clocks go back: just after' => ['2027-04-04T03:00:00', '2027-04-03 15:00:00 UTC'];

        yield 'offset picks the first 02:30' => ['2027-04-04T02:30+13:00', '2027-04-03 13:30:00 UTC'];
        yield 'offset picks the second 02:30' => ['2027-04-04T02:30+12:00', '2027-04-03 14:30:00 UTC'];
        yield 'summer offset in summer' => ['2027-01-10T09:00+13:00', '2027-01-09 20:00:00 UTC'];
        yield 'offset without colon' => ['2027-01-10T09:00:00+1300', '2027-01-09 20:00:00 UTC'];
        yield 'winter offset in winter' => ['2027-06-10T09:00+12:00', '2027-06-09 21:00:00 UTC'];
        yield 'summer offset in winter' => ['2027-06-10T09:00+13:00', null];
        yield 'time does not exist, +12:00' => ['2026-09-27T02:30+12:00', null];
        yield 'time does not exist, +13:00' => ['2026-09-27T02:30+13:00', null];
        yield 'Z is not an Auckland offset' => ['2027-06-10T21:00Z', null];

        yield 'day does not exist' => ['2027-02-30T09:00:00', null];
        yield 'day does not exist, with offset' => ['2027-02-30T09:00:00+13:00', null];
        yield 'date without time' => ['2027-02-01', null];
        yield 'other date order' => ['01/02/2027 09:00', null];
        yield 'not a date' => ['banana', null];
    }
}
