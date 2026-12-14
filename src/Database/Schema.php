<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

final class Schema
{
    public static function create(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                email             text        NOT NULL,
                first_name        text        NOT NULL,
                last_name         text        NOT NULL,
                course_code       text        NOT NULL,
                role              text        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at         timestamptz NOT NULL,
                ends_at           timestamptz NOT NULL,
                status            text        NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at timestamptz NOT NULL,
                created_at        timestamptz NOT NULL DEFAULT now(),
                updated_at        timestamptz NOT NULL DEFAULT now(),
                UNIQUE (email, course_code)
            )
            SQL);
    }
}
