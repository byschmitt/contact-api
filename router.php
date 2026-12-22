<?php
declare(strict_types=1);

require __DIR__ . '/src/http.php';
require __DIR__ . '/src/storage.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if ($path === '/' || $path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    echo str_replace('data-mode="demo"', 'data-mode="api"', file_get_contents(__DIR__ . '/public/index.html'));
    return;
}
if (is_string($path) && preg_match('~^/(?:assets/[a-zA-Z0-9.-]+|app\.js|style\.css)$~D', $path)) {
    return false;
}
if (!in_array($path, ['/api/contacts', '/api/health'], true)) {
    respond(404, ['error' => 'not_found']);
}
$allowed = $path === '/api/health' ? 'GET' : 'POST';
if ($method !== $allowed) {
    header("Allow: $allowed");
    respond(405, ['error' => 'method_not_allowed']);
}

try {
    if ($path === '/api/health') {
        connectDb()->query('SELECT id FROM contacts LIMIT 0');
        respond(200, ['status' => 'ok']);
    }
    [$key, $fields] = readContact();
    [$status, $result] = saveContact(connectDb(), $key, $fields, $_SERVER['REMOTE_ADDR']);
    if ($status === 429) {
        header('Retry-After: ' . $result['retry_after']);
    }
    respond($status, $result);
} catch (Throwable $error) {
    error_log('Contact API: ' . get_class($error) . ' [' . $error->getCode() . ']');
    respond(503, ['error' => 'service_unavailable']);
}
