<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Application & Database Configuration Adapter
 *
 * Priority order:
 * 1. Untracked local override file (app/config.local.php) - used on Hostinger / production
 * 2. Environment variables (DB_HOST, DB_USER, DB_PASS, DB_PORT, TRUSTED_PROXIES, FORCE_HTTPS)
 * 3. No implicit database credentials; DB_USER and DB_PASS must be configured
 */

$localConfigFile = __DIR__ . '/config.local.php';
$localConfig = [];
if (is_file($localConfigFile)) {
    $loaded = require $localConfigFile;
    if (is_array($loaded)) {
        $localConfig = $loaded;
    }
}

// Database configuration
$databaseConfig = (isset($localConfig['database']) && is_array($localConfig['database']))
    ? $localConfig['database']
    : [
        'host'     => getenv('DB_HOST') ?: 'localhost',
        'port'     => (int)(getenv('DB_PORT') ?: 3306),
        'name'       => 'katunggan_accounting_production',
        'username' => getenv('DB_USER') !== false ? trim((string)getenv('DB_USER')) : '',
        'password' => getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '',
        'charset'  => 'utf8mb4',
    ];
$databaseConfig['charset'] = 'utf8mb4';

// Optional credentials used only by database backup and restore operations.
$backupDatabaseConfig = isset($localConfig['backup_database']) && is_array($localConfig['backup_database'])
    ? $localConfig['backup_database']
    : null;
if ($backupDatabaseConfig === null) {
    $backupUser = getenv('BACKUP_DB_USER');
    $backupPassword = getenv('BACKUP_DB_PASS');
    if ($backupUser !== false || $backupPassword !== false) {
        $backupDatabaseConfig = [
            'host' => getenv('BACKUP_DB_HOST') ?: (string)($databaseConfig['host'] ?? 'localhost'),
            'port' => (int)(getenv('BACKUP_DB_PORT') ?: (int)($databaseConfig['port'] ?? 3306)),
            'name' => 'katunggan_accounting_production',
            'username' => $backupUser !== false ? trim((string)$backupUser) : '',
            'password' => $backupPassword !== false ? (string)$backupPassword : '',
            'charset' => 'utf8mb4',
        ];
    }
}

// Local backup storage is environment-specific and must remain outside the web root.
$backupStorageDir = isset($localConfig['backup_storage_dir']) && is_string($localConfig['backup_storage_dir'])
    ? trim($localConfig['backup_storage_dir']) : '';
if ($backupStorageDir === '') {
    $backupStorageDir = trim((string)(getenv('BACKUP_STORAGE_DIR') ?: ''));
}

// Trusted reverse proxies: Default to empty list [] (never automatically trust localhost)
$trustedProxies = [];
if (isset($localConfig['security']['trusted_proxies']) && is_array($localConfig['security']['trusted_proxies'])) {
    $trustedProxies = array_values(array_filter(array_map('trim', $localConfig['security']['trusted_proxies'])));
} else {
    $envProxies = getenv('TRUSTED_PROXIES');
    if ($envProxies !== false && trim($envProxies) !== '') {
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', $envProxies))));
    }
}

// Force HTTPS setting: Default to false (allows local HTTP development)
$forceHttps = false;
if (isset($localConfig['security']['force_https'])) {
    $forceHttps = (bool)$localConfig['security']['force_https'];
} else {
    $envForce = getenv('FORCE_HTTPS');
    if ($envForce !== false) {
        $forceHttps = in_array(strtolower(trim($envForce)), ['1', 'true', 'on', 'yes'], true);
    }
}

return [
    'database' => $databaseConfig,
    'backup_database' => $backupDatabaseConfig,
    'backup_storage_dir' => $backupStorageDir,
    'security' => [
        'trusted_proxies' => $trustedProxies,
        'force_https'     => $forceHttps,
    ],
];

