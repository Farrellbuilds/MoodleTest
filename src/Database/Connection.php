<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

final class Connection
{
    public static function open(DatabaseConfig $config): PDO
    {
        $pdo = new PDO(
            "pgsql:host={$config->host};port={$config->port};dbname={$config->name}",
            $config->user,
            $config->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        // Show stored times in UTC, whatever the server's own setting is.
        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
