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
$username = (string)($db['username'] ?? 'root');
$password = (string)($db['password'] ?? '');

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
    error_log('Database connection failed: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit('Database connection failed. Please check your configuration.');
}

require_once __DIR__ . '/application_settings.php';
app_apply_time_zone($pdo);
