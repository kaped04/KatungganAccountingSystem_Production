<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Application & Database Configuration Adapter
 *
 * Priority order:
 * 1. Untracked local override file (app/config.local.php) - used on Hostinger / production
 * 2. Environment variables (DB_HOST, DB_NAME, DB_USER, DB_PASS, DB_PORT, TRUSTED_PROXIES, FORCE_HTTPS)
 * 3. Default local XAMPP development settings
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
        'username' => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '',
        'charset'  => 'utf8mb4',
    ];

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
    'security' => [
        'trusted_proxies' => $trustedProxies,
        'force_https'     => $forceHttps,
    ],
];

