<?php

// Stub server. The file "mode" holds the status to answer ingest with; every
// request is logged so tests can see exactly what reached the wire.
$dir = getenv('STUB_DIR');
$mode = trim((string) @file_get_contents("{$dir}/mode")) ?: '202';
$raw = file_get_contents('php://input');
$path = strtok($_SERVER['REQUEST_URI'], '?');

file_put_contents("{$dir}/requests", json_encode([
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'encoding' => $_SERVER['HTTP_CONTENT_ENCODING'] ?? '',
    'type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'accept' => $_SERVER['HTTP_ACCEPT'] ?? '',
    'server' => $_SERVER['HTTP_X_WATCH_SERVER'] ?? '',
    'agent' => $_SERVER['HTTP_X_WATCH_AGENT_VERSION'] ?? '',
    'body' => str_starts_with($path, '/api/ingest') ? '' : $raw,
])."\n", FILE_APPEND);

if ($path === '/api/schedule-sync') {
    header('Content-Type: application/json');
    $tasks = json_decode($raw, true)['tasks'] ?? [];
    echo json_encode(['heartbeats' => array_combine(array_column($tasks, 'name'), array_map(fn ($i) => "ping{$i}", array_keys($tasks)))]);

    return;
}

if ($path === '/api/canaries') {
    $code = json_decode($raw, true)['code'] ?? '';
    http_response_code($code === 'GOOD-CODE' ? 200 : 422);
    header('Content-Type: application/json');
    echo json_encode($code === 'GOOD-CODE' ? [
        'canaries' => [
            ['kind' => 'web_token', 'name' => 'Backup API', 'note' => 'the production .env', 'env' => ['BACKUP_API_URL' => 'https://watch.test/c/abc', 'BACKUP_API_TOKEN' => 'tok123'], 'login' => null],
            ['kind' => 'login', 'name' => 'Backup admin', 'note' => "the users table\nEVIL", 'env' => [], 'login' => ['email' => 'backup.admin@shop.test', 'password' => 'pw-123']],
        ],
        'logins' => 'abcdefghijklmnop.0123456789abcdef0123456789abcdef',
    ] : ['message' => 'unknown code']);

    return;
}

if ($path === '/api/canary-hits') {
    http_response_code(202);

    return;
}

if ($path === '/api/inventory') {
    http_response_code((int) $mode);
    header('Content-Type: application/json');
    echo json_encode(['accepted' => (int) $mode === 202]);

    return;
}

if (str_starts_with($path, '/api/heartbeat/')) {
    http_response_code(200);

    return;
}

if ($path !== '/api/ingest') {
    echo 'outgoing ok';

    return;
}

// "split" answers 413 to any batch of more than one record, like a server whose size cap it exceeds.
if ($mode === 'split') {
    $mode = count(json_decode(gzdecode($raw) ?: $raw, true) ?: []) > 1 ? '413' : '202';
}
file_put_contents("{$dir}/hits", json_encode([$_SERVER['HTTP_AUTHORIZATION'] ?? '', $_SERVER['HTTP_CONTENT_ENCODING'] ?? '', $mode])."\n", FILE_APPEND);
if ((int) $mode === 429) {
    header('Retry-After: 1');
}
http_response_code((int) $mode);
if ((int) $mode === 202) {
    file_put_contents("{$dir}/accepted-".hrtime(true), gzdecode($raw) ?: $raw);
}
