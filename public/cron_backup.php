<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Web-Accessible Cron Endpoint for Automatic Daily Database Backup
 *
 * Designed for Hostinger URL Cron Jobs or Web-Triggered Tasks.
 * Requires secret security token matching app_security_settings.backup_cron_token.
 *
 * Example Hostinger URL Cron:
 * curl -s "https://yourdomain.com/cron_backup.php?token=YOUR_CRON_TOKEN"
 */

header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/backup.php';

$settings = backup_get_settings($pdo);
$expectedToken = $settings['cron_token'] ?? '';
$submittedToken = (string)($_GET['token'] ?? $_POST['token'] ?? '');

if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error'   => 'Access denied: invalid or missing cron security token.',
    ], JSON_PRETTY_PRINT);
    exit;
}

try {
    $result = backup_run_scheduled_cron($pdo);
    http_response_code($result['status'] === 'failed' ? 500 : 200);
    echo json_encode([
        'success'   => $result['status'] !== 'failed',
        'timestamp' => date('Y-m-d H:i:s'),
        'details'   => $result,
    ], JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success'   => false,
        'timestamp' => date('Y-m-d H:i:s'),
        'error'     => $e->getMessage(),
    ], JSON_PRETTY_PRINT);
}
