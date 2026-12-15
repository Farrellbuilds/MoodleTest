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

        // The API's saved previews, so a page of rows can be read without checking the file again.
        // The CLI never uses these tables.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS imports (
                id         uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
                file_name  text        NOT NULL,
                header     jsonb       NOT NULL,
                counts     jsonb       NOT NULL,
                pauses     jsonb       NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                applied_at timestamptz
            )
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS import_rows (
                import_id  uuid    NOT NULL REFERENCES imports (id) ON DELETE CASCADE,
                line       integer NOT NULL,
                file_line  integer NOT NULL,
                action     text    NOT NULL,
                reason     text    NOT NULL,
                errors     jsonb   NOT NULL,
                raw_fields jsonb   NOT NULL,
                changes    jsonb   NOT NULL,
                PRIMARY KEY (import_id, line)
            )
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS import_removals (
                import_id   uuid NOT NULL REFERENCES imports (id) ON DELETE CASCADE,
                course_code text NOT NULL,
                email       text NOT NULL,
                PRIMARY KEY (import_id, course_code, email)
            )
            SQL);
    }
}
