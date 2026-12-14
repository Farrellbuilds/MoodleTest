<?php

declare(strict_types=1);

header('Content-Type: application/json');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $path === '/health') {
    echo json_encode(['status' => 'ok']);
    return;
}

http_response_code(404);
echo json_encode(['error' => 'Not found']);
