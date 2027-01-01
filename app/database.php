<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Database Connection & PDO Bootstrap
 */

$config = require __DIR__ . '/config.php';

if (!is_array($config) || !isset($config['database']) || !is_array($config['database'])) {
    error_log('Database configuration error: missing or invalid database settings array.');
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit('Database configuration error. Please verify your application configuration.');
}

$db = $config['database'];

$host = (string)($db['host'] ?? 'localhost');
$port = (int)($db['port'] ?? 3306);
$name = (string)($db['name'] ?? '');
$charset = (string)($db['charset'] ?? 'utf8mb4');
$username = trim((string)($db['username'] ?? ''));
$password = (string)($db['password'] ?? '');

if ($username === '' || $password === '' || strcasecmp($username, 'root') === 0) {
    error_log('Database configuration rejected: explicit credentials for a dedicated non-root application account are required.');
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit('Database configuration error. Configure dedicated non-root credentials in the server environment or app/config.local.php.');
}

if ($name !== 'katunggan_accounting_production') {
    error_log('Database configuration rejected: only katunggan_accounting_production is allowed.');
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit('Database configuration error. The application is restricted to the production database.');
}

$dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";

try {
    $pdo = new PDO(
        $dsn,
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    $sqlState = preg_match('/^[0-9A-Z]{5}$/', (string)$e->getCode()) ? (string)$e->getCode() : 'unknown';
    error_log('Database connection failed (SQLSTATE ' . $sqlState . ').');
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit('Database connection failed. Verify the configured database account and server availability.');
}

require_once __DIR__ . '/application_settings.php';
app_apply_time_zone($pdo);
