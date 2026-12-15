<?php

declare(strict_types=1);

/**
 * Applies one file in its own process, so a test can run two imports at the same time.
 * Prints each notice, then "action / reason" for every row.
 *
 * Usage: php tests/Fixtures/apply.php <csv>
 */

use App\Database\Connection;
use App\Database\DatabaseConfig;
use App\Import\Importer;

require __DIR__ . '/../../vendor/autoload.php';

$importer = new Importer(
    Connection::open(DatabaseConfig::fromEnv(getenv())),
    new DateTimeImmutable('2026-12-15'),
    lockWaitSeconds: 10,
);

$result = $importer->apply($argv[1], static function (string $message): void {
    echo $message, "\n";
});

foreach ($result->staging->rows() as $row) {
    echo "{$row->action?->value} / {$row->reason?->value}\n";
}
