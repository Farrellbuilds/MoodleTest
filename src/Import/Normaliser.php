<?php

declare(strict_types=1);

namespace App\Import;

use Normalizer;

final class Normaliser
{
    /**
     * An NBSP looks like a normal space, so it is treated as one.
     */
    public static function spaces(string $value): string
    {
        return mb_trim(str_replace("\u{00A0}", ' ', $value));
    }

    public static function email(string $value): string
    {
        return mb_strtolower(self::spaces($value));
    }

    public static function courseCode(string $value): string
    {
        return mb_strtoupper(self::spaces($value));
    }

    /**
     * For values from a fixed list: role and status.
     */
    public static function keyword(string $value): string
    {
        return mb_strtolower(self::spaces($value));
    }

    public static function name(string $value): string
    {
        // Zero-width characters go first, because they can hide between two spaces.
        $value = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value);
        $value = preg_replace('/[ \t\x{00A0}]+/u', ' ', $value);
        $value = Normalizer::normalize(mb_trim($value), Normalizer::FORM_C);

        $isAllUpper = $value === mb_strtoupper($value);
        $isAllLower = $value === mb_strtolower($value);

        return $isAllUpper || $isAllLower ? mb_convert_case($value, MB_CASE_TITLE) : $value;
    }
}
