<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Reads optional settings from the environment.
 */
final class Env
{
    /**
     * @param array<string, string> $env
     * @param int $default used when the setting is missing or empty
     * @throws RuntimeException when the value is not a whole number of 1 or more
     */
    public static function positiveInt(array $env, string $key, int $default): int
    {
        $value = $env[$key] ?? '';

        if ($value === '') {
            return $default;
        }

        if (!ctype_digit($value) || (int) $value < 1) {
            throw new RuntimeException("$key must be a whole number, 1 or more. Found: $value");
        }

        return (int) $value;
    }
}
