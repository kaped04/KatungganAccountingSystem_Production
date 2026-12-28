<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Command-Line Cron Runner for Automatic Daily Database Backup
 *
 * Designed for Hostinger Cron Jobs and Server-Side CLI Execution:
 * e.g., Hostinger Cron Command:
 * /usr/bin/php /home/u123456789/domains/yourdomain.com/public_html/app/cron/backup.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("This script can only be executed via the server command line (CLI).\n");
}

require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../backup.php';

echo "[" . date('Y-m-d H:i:s') . "] Starting " . app_general_setting($pdo, 'system_name') . " automatic database backup...\n";

try {
    $result = backup_run_scheduled_cron($pdo);
    echo "[" . date('Y-m-d H:i:s') . "] Status: " . ($result['status'] ?? 'unknown') . "\n";
    echo "[" . date('Y-m-d H:i:s') . "] Message: " . ($result['message'] ?? 'No message') . "\n";
    if (!empty($result['file_name'])) {
        echo "[" . date('Y-m-d H:i:s') . "] File: " . $result['file_name'] . " (" . backup_format_size($result['file_size'] ?? 0) . ")\n";
    }
    if (!empty($result['error'])) {
        echo "[" . date('Y-m-d H:i:s') . "] Error Details: " . $result['error'] . "\n";
        exit(1);
    }
    exit(0);
} catch (Throwable $e) {
    echo "[" . date('Y-m-d H:i:s') . "] Fatal Error: " . $e->getMessage() . "\n";
    exit(1);
}
