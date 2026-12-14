<?php

declare(strict_types=1);

namespace App\Import;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

final class AucklandTime
{
    private const string PATTERN = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})(?:(:\d{2})(?:\.(\d{1,6}))?)?(Z|[+-]\d{2}:?\d{2})?$/';
    private const string LOCAL_FORMAT = 'Y-m-d\TH:i:s.u';

    /**
     * @return DateTimeImmutable|null the time in UTC, or null when it is not one exact moment in Auckland
     */
    public static function toUtc(string $value): ?DateTimeImmutable
    {
        if (preg_match(self::PATTERN, $value, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        // PostgreSQL stores 6 digits after the dot, so ".5" becomes ".500000".
        $local = $parts[1] . ($parts[2] ?? ':00') . '.' . str_pad($parts[3] ?? '', 6, '0');
        $time = $parts[4] === null
            ? self::withoutOffset($local)
            : self::withOffset($local, $parts[4]);

        return $time?->setTimezone(new DateTimeZone('UTC'));
    }

    private static function withoutOffset(string $local): ?DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat('!' . self::LOCAL_FORMAT, $local, self::zone());

        // PHP moves a time that does not exist (clocks go forward, or 30 February) to one that does.
        if ($time === false || $time->format(self::LOCAL_FORMAT) !== $local) {
            return null;
        }

        // When clocks go back, the same local time happens twice, one hour apart.
        // PHP picks the second one, so look for the same local time one hour earlier.
        $happensTwice = $time->sub(new DateInterval('PT1H'))->format(self::LOCAL_FORMAT) === $local;

        return $happensTwice ? null : $time;
    }

    private static function withOffset(string $local, string $offset): ?DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat('!' . self::LOCAL_FORMAT . 'P', $local . $offset);

        if ($time === false) {
            return null;
        }

        // The offset is right only if Auckland's clocks showed this local time at that moment.
        return $time->setTimezone(self::zone())->format(self::LOCAL_FORMAT) === $local ? $time : null;
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone('Pacific/Auckland');
    }
}
