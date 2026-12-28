<?php
// GET /health (izleme; nginx'te girişsiz tek yol). Kontroller: Wholex replica'sına SELECT 1 (~2 sn), invoicer DB'si
// (SQLite, yazılabilir). Sağlıklı: 200 "healthy invoicer"; değilse 503 "FAIL <neden>". Ayrıntı yalnızca loga.
require __DIR__ . '/lib.php';
require __DIR__ . '/store.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function healthFail(string $cause, string $detail): never {
    error_log("invoicer: health: $cause: $detail");
    http_response_code(503);
    exit("FAIL $cause");
}

try {
    [$pdo] = wholexConnect(2);
    $pdo->query('SELECT 1');
} catch (Throwable $e) {
    healthFail('db', $e->getMessage());
}

try {
    store()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $dir = dirname((string)($config['store'] ?? '/data/invoicer.sqlite'));
    if (!is_writable($dir)) {
        throw new RuntimeException("$dir yazılamıyor");
    }
} catch (Throwable $e) {
    healthFail('store', $e->getMessage());
}

echo 'healthy invoicer';
