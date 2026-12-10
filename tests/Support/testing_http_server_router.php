<?php

declare(strict_types=1);

/**
 * Isolated test HTTP router for multi-instance PHP built-in server concurrency & restart tests.
 * Forces every spawned server instance onto the isolated test database and in-memory drivers so
 * the development database is never touched.
 */
$testDatabase = getenv('TEST_DB_DATABASE') ?: 'goldshopmanagementsystem_test';

$forcedEnv = [
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'true',
    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('DB_PORT') ?: '3306',
    'DB_DATABASE' => $testDatabase,
    'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
    'DB_PASSWORD' => getenv('DB_PASSWORD') !== false ? (string) getenv('DB_PASSWORD') : '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
    'BCRYPT_ROUNDS' => '4',
    'RECOVERY_DURABLE_CAPTURE_ENABLED' => getenv('RECOVERY_DURABLE_SQLITE_PATH') ? 'true' : 'false',
];

foreach ($forcedEnv as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

header('X-Test-Server-Pid: '.getmypid());

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($uri === '/__test_health') {
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => true,
        'pid' => getmypid(),
        'db' => $testDatabase,
    ], JSON_THROW_ON_ERROR);

    return true;
}

$publicDir = realpath(__DIR__.'/../../public');
if ($publicDir !== false) {
    chdir($publicDir);
}

require __DIR__.'/../../public/index.php';
