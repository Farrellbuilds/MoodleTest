<?php

declare(strict_types=1);

use App\Api\Api;
use App\Api\Response;
use App\Database\Connection;
use App\Database\DatabaseConfig;
use App\Env;
use App\Import\Importer;

require __DIR__ . '/../vendor/autoload.php';

$env = getenv();

try {
    $api = new Api(
        Connection::open(DatabaseConfig::fromEnv($env)),
        __DIR__ . '/../var/uploads',
        Env::positiveInt($env, 'PREVIEW_KEEP_HOURS', Api::DEFAULT_KEEP_HOURS),
        Env::positiveInt($env, 'IMPORT_LOCK_WAIT_SECONDS', Importer::DEFAULT_LOCK_WAIT_SECONDS),
    );
    $response = $api->handle(
        $_SERVER['REQUEST_METHOD'],
        (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
        $_GET,
        $_FILES,
    );
} catch (Throwable $e) {
    // Only setting up can fail here, for example when the database is down.
    $response = Response::error(500, $e instanceof PDOException ? 'Database error: ' . $e->getMessage() : $e->getMessage());
}

$response->send();
