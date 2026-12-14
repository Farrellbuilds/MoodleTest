<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public string $port,
        public string $user,
        public string $password,
        public string $name,
    ) {
    }

    /**
     * @param array<string, string> $env
     */
    public static function fromEnv(array $env): self
    {
        return new self(
            host: self::required($env, 'DB_HOST'),
            port: self::required($env, 'DB_PORT'),
            user: self::required($env, 'DB_USER'),
            password: self::required($env, 'DB_PASSWORD'),
            name: self::required($env, 'DB_NAME'),
        );
    }

    /**
     * @param array<string, string> $env
     */
    private static function required(array $env, string $key): string
    {
        $value = $env[$key] ?? '';

        if ($value === '') {
            throw new RuntimeException("Missing environment variable: $key");
        }

        return $value;
    }
}
