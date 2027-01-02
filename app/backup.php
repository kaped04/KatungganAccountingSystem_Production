<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Database Backup, Verification, Automated Retention & Restore Engine
 *
 * Exclusively exports the Katunggan Accounting production database (`katunggan_accounting_production`).
 * Never interacts with or exports any external or FOS database.
 */

if (php_sapi_name() !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/purchase_inventory.php';

/**
 * Get or create the secure backup storage directory.
 * Includes .htaccess and index.html protection against direct web access.
 *
 * An explicit path can be provided in app/config.local.php or BACKUP_STORAGE_DIR.
 * Without one, storage is derived from the project and document-root locations.
 */
function backup_get_storage_dir(): string
{
    static $resolvedDir = null;
    if ($resolvedDir !== null) {
        return $resolvedDir;
    }

    $candidates = [];
    $config = $GLOBALS['config'] ?? [];
    $configuredDir = is_array($config) ? trim((string)($config['backup_storage_dir'] ?? '')) : '';

    // Backward-compatible constant override, followed by centralized local/environment configuration.
    if (defined('BACKUP_STORAGE_DIR') && is_string(BACKUP_STORAGE_DIR) && BACKUP_STORAGE_DIR !== '') {
        $candidates[] = BACKUP_STORAGE_DIR;
    } elseif ($configuredDir !== '') {
        $candidates[] = $configuredDir;
    }

    // Derive defaults from this installation instead of embedding a machine-specific path.
    if (empty($candidates)) {
        $projectRootPath = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
        $candidates[] = dirname($projectRootPath) . DIRECTORY_SEPARATOR . 'katunggan_secure_backups';
        if (isset($_SERVER['DOCUMENT_ROOT']) && trim((string)$_SERVER['DOCUMENT_ROOT']) !== '') {
            $candidates[] = dirname((string)$_SERVER['DOCUMENT_ROOT']) . DIRECTORY_SEPARATOR . 'katunggan_secure_backups';
        }
    }

    $documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
    $projectRoot = realpath(dirname(__DIR__));

    foreach (array_values(array_unique($candidates)) as $dir) {
        $candidatePath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dir);
        $resolvedCandidate = realpath($candidatePath);
        $normalizedCandidate = strtolower(rtrim($resolvedCandidate !== false ? $resolvedCandidate : $candidatePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
        $normalizedDocumentRoot = $documentRoot !== false
            ? strtolower(rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            : '';
        $normalizedProjectRoot = $projectRoot !== false
            ? strtolower(rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            : '';
        if (
            ($normalizedDocumentRoot !== '' && str_starts_with($normalizedCandidate, $normalizedDocumentRoot))
            || ($normalizedProjectRoot !== '' && str_starts_with($normalizedCandidate, $normalizedProjectRoot))
        ) {
            continue;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $freeSpace = is_dir($dir) ? @disk_free_space($dir) : false;
        if (is_dir($dir) && is_writable($dir) && $freeSpace !== false && $freeSpace > 0) {
            $resolvedDir = $dir;
            break;
        }
    }

    if ($resolvedDir === null) {
        throw new RuntimeException($configuredDir !== '' || defined('BACKUP_STORAGE_DIR')
            ? 'The configured backup directory is unavailable, inside the web root, or not writable. Check its path, permissions, and free space.'
            : 'No writable backup directory outside the web root is available. Configure backup_storage_dir in app/config.local.php or BACKUP_STORAGE_DIR in the server environment.');
    }

    // Ensure .htaccess protection exists
    $htaccess = $resolvedDir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents(
            $htaccess,
            "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
        );
    }

    // Ensure index.html protection exists
    $indexHtml = $resolvedDir . DIRECTORY_SEPARATOR . 'index.html';
    if (!is_file($indexHtml)) {
        @file_put_contents(
            $indexHtml,
            "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body><h1>Directory access is forbidden.</h1></body></html>\n"
        );
    }

    return $resolvedDir;
}

/**
 * Backup access follows the application role and permission configuration.
 * Admin and Manager roles are trusted business roles, the IT role must still
 * be explicitly designated, and other roles need an explicit backup view grant.
 */
function backup_user_can_access(PDO $pdo, array $user): bool
{
    $role = strtolower(trim((string)($user['role'] ?? $user['role_name'] ?? '')));
    if (in_array($role, ['admin', 'manager'], true)) {
        return true;
    }

    if (function_exists('auth_is_it_super_admin') && auth_is_it_super_admin($pdo, $user)) {
        return true;
    }

    return function_exists('auth_user_has_permission')
        && auth_user_has_permission($pdo, $user, 'Database Backup & Restore', 'view');
}

/**
 * Locate a backup file on disk safely across current, legacy, or Windows directories.
 * Sanitizes filename to prevent directory traversal.
 */
function backup_find_file(string $recordedPath, string $fileName): ?string
{
    $safeName = basename($fileName);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        return null;
    }

    // 1. Check recorded path directly if file exists
    if ($recordedPath !== '' && is_file($recordedPath)) {
        return $recordedPath;
    }

    // 2. Check current active backup storage directory
    $currentDir = backup_get_storage_dir();
    $inCurrent = $currentDir . DIRECTORY_SEPARATOR . $safeName;
    if (is_file($inCurrent)) {
        return $inCurrent;
    }

    // 3. Check legacy directory (storage/backups inside project)
    $legacyDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
    $inLegacy = $legacyDir . DIRECTORY_SEPARATOR . $safeName;
    if (is_file($inLegacy)) {
        return $inLegacy;
    }

    return null;
}

/**
 * Retrieve database backup history ordered by creation date descending.
 */
function backup_get_history(PDO $pdo, int $limit = 50): array
{
    $stmt = $pdo->prepare("SELECT * FROM database_backups ORDER BY created_at DESC, id DESC LIMIT :lim");
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Load backup configuration settings from app_security_settings.
 */
function backup_get_settings(PDO $pdo): array
{
    $defaults = [
        'auto_enabled'    => false,
        'schedule_time'   => '22:00',
        'retention_days'  => 30,
        'last_auto_date'  => '',
        'cron_token'      => '',
        'secondary_dir'   => '',
    ];

    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_security_settings WHERE setting_key LIKE 'backup_%'");
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        return [
            'auto_enabled'    => isset($rows['backup_auto_enabled']) ? ($rows['backup_auto_enabled'] === '1' || $rows['backup_auto_enabled'] === 'true') : $defaults['auto_enabled'],
            'schedule_time'   => !empty($rows['backup_schedule_time']) ? (string)$rows['backup_schedule_time'] : $defaults['schedule_time'],
            'retention_days'  => !empty($rows['backup_retention_days']) ? max(1, (int)$rows['backup_retention_days']) : $defaults['retention_days'],
            'last_auto_date'  => (string)($rows['backup_last_auto_date'] ?? ''),
            'cron_token'      => !empty($rows['backup_cron_token']) ? (string)$rows['backup_cron_token'] : $defaults['cron_token'],
            'secondary_dir'   => (string)($rows['backup_secondary_dir'] ?? ''),
        ];
    } catch (Throwable $error) {
        error_log('Unable to load backup settings; using fail-closed defaults: ' . $error->getMessage());
        return $defaults;
    }
}

/**
 * Update backup configuration settings in app_security_settings and log to audit_log.
 */
function backup_update_settings(PDO $pdo, array $newSettings, string $actor, ?int $userId = null): void
{
    $autoEnabled = !empty($newSettings['auto_enabled']) ? '1' : '0';
    $scheduleTime = trim((string)($newSettings['schedule_time'] ?? '22:00'));
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $scheduleTime)) {
        $scheduleTime = '22:00';
    }
    $retentionDays = max(1, min(365, (int)($newSettings['retention_days'] ?? 30)));

    $upsert = $pdo->prepare(
        "INSERT INTO app_security_settings (setting_key, setting_value)
         VALUES (:k, :v)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );

    $upsert->execute([':k' => 'backup_auto_enabled', ':v' => $autoEnabled]);
    $upsert->execute([':k' => 'backup_schedule_time', ':v' => $scheduleTime]);
    $upsert->execute([':k' => 'backup_retention_days', ':v' => (string)$retentionDays]);

    if (!empty($newSettings['cron_token'])) {
        $upsert->execute([':k' => 'backup_cron_token', ':v' => trim((string)$newSettings['cron_token'])]);
    }

    if (isset($newSettings['secondary_dir'])) {
        $upsert->execute([':k' => 'backup_secondary_dir', ':v' => trim((string)$newSettings['secondary_dir'])]);
    }

    pi_audit($pdo, 'Backup Settings Changed', 'app_security_settings', null, [
        'auto_enabled'   => $autoEnabled === '1',
        'schedule_time'  => $scheduleTime,
        'retention_days' => $retentionDays,
        'secondary_dir'  => $newSettings['secondary_dir'] ?? '',
    ], $actor);
}

/** Open the separately provisioned account; an application PDO may be used for export only. */
function backup_privileged_connection(?PDO $exportFallback = null): PDO
{
    $config = $GLOBALS['config'] ?? [];
    $database = is_array($config) && isset($config['backup_database']) && is_array($config['backup_database'])
        ? $config['backup_database'] : null;
    if ($database === null && $exportFallback instanceof PDO) {
        if ((string)$exportFallback->query('SELECT DATABASE()')->fetchColumn() !== 'katunggan_accounting_production') {
            throw new RuntimeException('Database exports are restricted to katunggan_accounting_production.');
        }
        return $exportFallback;
    }

    static $connection = null;
    if ($connection instanceof PDO) return $connection;

    $username = trim((string)($database['username'] ?? ''));
    $password = (string)($database['password'] ?? '');
    $name = (string)($database['name'] ?? '');
    if ($database === null || $username === '' || $password === ''
        || strcasecmp($username, 'root') === 0 || $name !== 'katunggan_accounting_production') {
        throw new RuntimeException('Dedicated backup and restore database credentials are not configured.');
    }

    $host = (string)($database['host'] ?? 'localhost');
    $port = (int)($database['port'] ?? 3306);
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    try {
        $connection = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $activeDatabase = (string)$connection->query('SELECT DATABASE()')->fetchColumn();
    } catch (PDOException $error) {
        $sqlState = preg_match('/^[0-9A-Z]{5}$/', (string)$error->getCode()) ? (string)$error->getCode() : 'unknown';
        error_log('Backup database connection failed (SQLSTATE ' . $sqlState . ').');
        throw new RuntimeException('The dedicated backup and restore database connection is unavailable.');
    }
    if ($activeDatabase !== 'katunggan_accounting_production') {
        $connection = null;
        throw new RuntimeException('Backup and restore are restricted to katunggan_accounting_production.');
    }
    return $connection;
}

/**
 * Generate a complete, verified SQL backup of the active accounting database.
 * Uses cursor-based streaming to minimize memory usage and prevent timeouts.
 */
function backup_write_all($fileHandle, string $contents): void
{
    $offset = 0;
    $length = strlen($contents);
    while ($offset < $length) {
        $written = @fwrite($fileHandle, substr($contents, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('The backup file could not be written completely. Check backup-directory permissions and available disk space.');
        }
        $offset += $written;
    }
}

function backup_create_sql_dump(PDO $pdo, string $type = 'Manual', string $actor = 'Admin', ?int $userId = null): array
{
    // Avoid execution timeout during export
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    // The configured application connection can export data using its existing SELECT access.
    // It is never used as the restore executor, which still requires the dedicated account.
    $backupPdo = backup_privileged_connection($pdo);
    $storageDir = backup_get_storage_dir();
    $timestamp = date('Y-m-d_His');
    $dbName = (string)$backupPdo->query('SELECT DATABASE()')->fetchColumn();
    if ($dbName !== 'katunggan_accounting_production') {
        throw new RuntimeException('Backups are restricted to katunggan_accounting_production.');
    }

    $databaseSlug = preg_replace('/[^A-Za-z0-9_-]+/', '_', $dbName) ?: 'database';
    $prefixMap = [
        'Manual'      => $databaseSlug . '_backup_',
        'Automatic'   => $databaseSlug . '_auto_',
        'Pre-Restore' => $databaseSlug . '_pre_restore_',
    ];
    $prefix = $prefixMap[$type] ?? ($databaseSlug . '_backup_');
    $fileName = sprintf('%s%s.sql', $prefix, $timestamp);
    $filePath = $storageDir . DIRECTORY_SEPARATOR . $fileName;

    // Use exclusive creation and a random suffix on collision so existing archives are never overwritten.
    $fileHandle = @fopen($filePath, 'xb');
    if (!$fileHandle) {
        $fileName = sprintf('%s%s_%s.sql', $prefix, $timestamp, bin2hex(random_bytes(4)));
        $filePath = $storageDir . DIRECTORY_SEPARATOR . $fileName;
        $fileHandle = @fopen($filePath, 'xb');
    }
    if (!$fileHandle) {
        throw new RuntimeException('Unable to create a new backup file in the configured backup directory. Check its permissions and available disk space.');
    }

    $tablesCount = 0;
    $totalRecords = 0;
    $tablesList = [];

    try {
        // SQL Header
        $header = "-- =====================================================================\n"
            . '-- ' . app_general_setting($pdo, 'business_name') . ' · ' . app_general_setting($pdo, 'system_name') . "\n"
            . "-- Complete Database Backup\n"
            . "-- Database: {$dbName}\n"
            . "-- Backup Type: {$type}\n"
            . "-- Export Date/Time: " . date('Y-m-d H:i:s') . ' (' . date_default_timezone_get() . ")\n"
            . "-- Generated by: {$actor}\n"
            . "-- Host: " . php_uname('n') . "\n"
            . "-- Server Version: " . $backupPdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n"
            . "-- =====================================================================\n\n"
            . "SET FOREIGN_KEY_CHECKS = 0;\n"
            . "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n"
            . "SET time_zone = \"+08:00\";\n"
            . "SET NAMES utf8mb4;\n\n";
        backup_write_all($fileHandle, $header);

        // Fetch all base tables in the active accounting database
        $tablesStmt = $backupPdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $rawTables = $tablesStmt->fetchAll(PDO::FETCH_NUM);

        foreach ($rawTables as $row) {
            $table = (string)$row[0];
            $tablesList[] = $table;
            $tablesCount++;

            // 1. Table structure
            $createTableStmt = $backupPdo->query("SHOW CREATE TABLE `{$table}`");
            $createTableRow = $createTableStmt->fetch(PDO::FETCH_ASSOC);
            $createTableSql = (string)($createTableRow['Create Table'] ?? '');

            $tableSection = "-- ---------------------------------------------------------------------\n"
                . "-- Table structure for table `{$table}`\n"
                . "-- ---------------------------------------------------------------------\n"
                . "DROP TABLE IF EXISTS `{$table}`;\n"
                . $createTableSql . ";\n\n";
            backup_write_all($fileHandle, $tableSection);

            // 2. Table records (chunked streaming to conserve memory)
            $countStmt = $backupPdo->query("SELECT COUNT(*) FROM `{$table}`");
            $tableRecordCount = (int)$countStmt->fetchColumn();

            if ($tableRecordCount > 0) {
                backup_write_all($fileHandle, "-- Dumping data for table `{$table}` ({$tableRecordCount} records)\n");

                $selectStmt = $backupPdo->query("SELECT * FROM `{$table}`");
                $buffer = [];
                $colCount = $selectStmt->columnCount();

                // Fetch column metadata for exact numeric/null quoting
                $columns = [];
                for ($i = 0; $i < $colCount; $i++) {
                    $meta = $selectStmt->getColumnMeta($i);
                    $columns[$i] = [
                        'name' => $meta['name'] ?? ('col_' . $i),
                        'native_type' => $meta['native_type'] ?? 'string',
                    ];
                }

                $columnListStr = implode(', ', array_map(static fn($c) => '`' . $c['name'] . '`', $columns));

                while ($dataRow = $selectStmt->fetch(PDO::FETCH_NUM)) {
                    $totalRecords++;
                    $values = [];
                    foreach ($dataRow as $colIdx => $val) {
                        if ($val === null) {
                            $values[] = 'NULL';
                        } elseif (is_int($val) || (is_string($val) && ctype_digit($val) && strlen($val) < 11)) {
                            $values[] = $val;
                        } elseif (is_float($val)) {
                            $values[] = number_format($val, 4, '.', '');
                        } else {
                            $values[] = $backupPdo->quote((string)$val);
                        }
                    }
                    $buffer[] = '(' . implode(', ', $values) . ')';

                    // Flush batch every 50 records
                    if (count($buffer) >= 50) {
                        $insertSql = "INSERT INTO `{$table}` ({$columnListStr}) VALUES\n" . implode(",\n", $buffer) . ";\n";
                        backup_write_all($fileHandle, $insertSql);
                        $buffer = [];
                    }
                }

                if (!empty($buffer)) {
                    $insertSql = "INSERT INTO `{$table}` ({$columnListStr}) VALUES\n" . implode(",\n", $buffer) . ";\n";
                    backup_write_all($fileHandle, $insertSql);
                    $buffer = [];
                }
                backup_write_all($fileHandle, "\n");
            }
        }

        // Check for Views (if any)
        $viewsStmt = $backupPdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'");
        $rawViews = $viewsStmt->fetchAll(PDO::FETCH_NUM);
        foreach ($rawViews as $vRow) {
            $viewName = (string)$vRow[0];
            $cvStmt = $backupPdo->query("SHOW CREATE VIEW `{$viewName}`");
            $cvRow = $cvStmt->fetch(PDO::FETCH_ASSOC);
            if (!empty($cvRow['Create View'])) {
                backup_write_all($fileHandle, "-- View structure for `{$viewName}`\nDROP VIEW IF EXISTS `{$viewName}`;\n" . $cvRow['Create View'] . ";\n\n");
            }
        }

        // Check for Triggers (if any)
        $triggersStmt = $backupPdo->query("SHOW TRIGGERS");
        $rawTriggers = $triggersStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rawTriggers as $tRow) {
            $tName = $tRow['Trigger'];
            $ctStmt = $backupPdo->query("SHOW CREATE TRIGGER `{$tName}`");
            $ctRow = $ctStmt->fetch(PDO::FETCH_ASSOC);
            if (!empty($ctRow['SQL Original Statement'])) {
                backup_write_all($fileHandle, "-- Trigger `{$tName}`\n" . $ctRow['SQL Original Statement'] . ";\n\n");
            }
        }

        // Integrity Trailer
        $footer = "SET FOREIGN_KEY_CHECKS = 1;\n\n"
            . "-- =====================================================================\n"
            . "-- KATUNGGAN_BACKUP_COMPLETED_SUCCESSFULLY: tables={$tablesCount}, records={$totalRecords}\n"
            . "-- Timestamp: " . date('Y-m-d H:i:s') . "\n"
            . "-- =====================================================================\n";
        backup_write_all($fileHandle, $footer);
        if (!fflush($fileHandle)) {
            throw new RuntimeException('The backup file could not be flushed to disk. Check available disk space and storage health.');
        }
        fclose($fileHandle);
        $fileHandle = null;

        // Verify the created file
        clearstatcache(true, $filePath);
        $fileSize = (int)filesize($filePath);
        $sha256 = hash_file('sha256', $filePath);

        if ($fileSize <= 0 || !is_string($sha256)) {
            throw new RuntimeException('Generated backup file is empty (0 bytes).');
        }

        // Verify trailer signature
        $verification = backup_verify_file($filePath, $dbName, $sha256);
        if (!$verification['valid']) {
            throw new RuntimeException('Backup verification failed: ' . $verification['reason']);
        }

        // Record in database_backups table
        $ins = $pdo->prepare(
            "INSERT INTO database_backups (
                backup_type, file_name, database_name, file_path, file_size, sha256, status, error_details,
                tables_count, records_count, created_by, created_at, verified_at
            ) VALUES (
                :type, :name, :database_name, :path, :size, :sha256, 'Successful', NULL,
                :tables, :records, :actor, NOW(), NOW()
            )"
        );
        $ins->execute([
            ':type'    => $type,
            ':name'    => $fileName,
            ':database_name' => $dbName,
            ':path'    => $filePath,
            ':size'    => $fileSize,
            ':sha256'  => $sha256,
            ':tables'  => $tablesCount,
            ':records' => $totalRecords,
            ':actor'   => $actor,
        ]);
        $backupId = (int)$pdo->lastInsertId();

        // Enforce retention policy (strictly manages Automatic backups)
        backup_enforce_retention($pdo);

        // Copy to secondary backup directory if configured
        $secondaryWarning = null;
        $settings = backup_get_settings($pdo);
        $secondaryDir = trim((string)($settings['secondary_dir'] ?? ''));
        if ($secondaryDir !== '') {
            try {
                if (!is_dir($secondaryDir)) {
                    @mkdir($secondaryDir, 0750, true);
                }
                if (is_dir($secondaryDir) && is_writable($secondaryDir)) {
                    $secTarget = rtrim($secondaryDir, '/\\') . DIRECTORY_SEPARATOR . $fileName;
                    if (!@copy($filePath, $secTarget)) {
                        $secondaryWarning = "Primary backup saved successfully, but copying to secondary directory failed: {$secondaryDir}";
                    }
                } else {
                    $secondaryWarning = "Primary backup saved successfully, but secondary directory is not writable: {$secondaryDir}";
                }
            } catch (Throwable $secEx) {
                $secondaryWarning = "Primary backup saved successfully, but secondary copy error occurred: " . $secEx->getMessage();
            }
            if ($secondaryWarning !== null) {
                pi_audit($pdo, 'Backup Secondary Copy Warning', 'database_backups', $backupId, [
                    'warning' => $secondaryWarning,
                    'file'    => $fileName,
                ], $actor);
            }
        }

        // Audit log
        pi_audit($pdo, "{$type} Backup Created", 'database_backups', $backupId, [
            'file_name'         => $fileName,
            'file_size'         => $fileSize,
            'tables_count'      => $tablesCount,
            'records_count'     => $totalRecords,
            'secondary_warning' => $secondaryWarning,
        ], $actor);

        return [
            'success'           => true,
            'id'                => $backupId,
            'file_name'         => $fileName,
            'file_path'         => $filePath,
            'file_size'         => $fileSize,
            'tables_count'      => $tablesCount,
            'records_count'     => $totalRecords,
            'secondary_warning' => $secondaryWarning,
        ];
    } catch (Throwable $e) {
        if (is_resource($fileHandle)) {
            fclose($fileHandle);
        }

        // Record failure in database_backups
        try {
            $errIns = $pdo->prepare(
                "INSERT INTO database_backups (
                    backup_type, file_name, database_name, file_path, file_size, status, error_details,
                    tables_count, records_count, created_by, created_at
                ) VALUES (
                    :type, :name, :database_name, :path, 0, 'Failed', :error, 0, 0, :actor, NOW()
                )"
            );
            $errIns->execute([
                ':type'  => $type,
                ':name'  => $fileName,
                ':database_name' => $dbName,
                ':path'  => $filePath,
                ':error' => mb_substr($e->getMessage(), 0, 1000),
                ':actor' => $actor,
            ]);
        } catch (Throwable) {
            // Ignore database failure during logging
        }

        pi_audit($pdo, "{$type} Backup Failed", 'database_backups', null, [
            'error' => $e->getMessage(),
        ], $actor);

        return [
            'success' => false,
            'error'   => $e->getMessage(),
        ];
    }
}

/**
 * Verify integrity of a backup file on disk.
 */
function backup_verify_file(string $filePath, ?string $expectedDatabase = null, ?string $expectedSha256 = null): array
{
    if (!is_file($filePath)) {
        return ['valid' => false, 'reason' => 'File does not exist on disk.'];
    }

    $size = (int)filesize($filePath);
    if ($size <= 0) {
        return ['valid' => false, 'reason' => 'File size is 0 bytes.'];
    }

    $fp = fopen($filePath, 'rb');
    if (!$fp) {
        return ['valid' => false, 'reason' => 'Unable to read backup file.'];
    }
    $header = fread($fp, 4096);
    fclose($fp);
    if (!is_string($header) || !preg_match('/^-- Database: ([A-Za-z0-9_]+)$/m', $header, $databaseMatch)) {
        return ['valid' => false, 'reason' => 'Missing production database identity in backup header.'];
    }
    $databaseName = $databaseMatch[1];
    if (
        $databaseName !== 'katunggan_accounting_production'
        || ($expectedDatabase !== null && $databaseName !== $expectedDatabase)
    ) {
        return ['valid' => false, 'reason' => 'Backup does not identify the designated production database.'];
    }

    // Inspect tail of file for integrity trailer
    $fp = fopen($filePath, 'rb');
    if (!$fp) {
        return ['valid' => false, 'reason' => 'Unable to read backup file.'];
    }

    $seekOffset = max(0, $size - 1024);
    fseek($fp, $seekOffset);
    $tail = fread($fp, 1024);
    fclose($fp);

    if (!str_contains($tail, 'KATUNGGAN_BACKUP_COMPLETED_SUCCESSFULLY')) {
        return ['valid' => false, 'reason' => 'Missing valid completion signature. File may be truncated or corrupted.'];
    }

    $actualSha256 = hash_file('sha256', $filePath);
    if (!is_string($actualSha256)) {
        return ['valid' => false, 'reason' => 'Unable to calculate backup integrity hash.'];
    }
    if (
        $expectedSha256 !== null
        && (!preg_match('/\A[a-f0-9]{64}\z/i', $expectedSha256) || !hash_equals(strtolower($expectedSha256), $actualSha256))
    ) {
        return ['valid' => false, 'reason' => 'Backup integrity hash does not match the recorded file.'];
    }

    return [
        'valid' => true,
        'size' => $size,
        'database_name' => $databaseName,
        'sha256' => $actualSha256,
        'reason' => 'Valid production backup archive.',
    ];
}

function backup_backfill_legacy_metadata(PDO $pdo): array
{
    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($dbName !== 'katunggan_accounting_production') {
        throw new RuntimeException('Backup verification metadata may only be updated in katunggan_accounting_production.');
    }

    $rows = $pdo->query("
        SELECT id, file_name, file_path
        FROM database_backups
        WHERE status = 'Successful' AND (database_name IS NULL OR sha256 IS NULL)
        ORDER BY id
    ")->fetchAll(PDO::FETCH_ASSOC);
    $verified = 0;
    $unverified = [];
    $update = $pdo->prepare("
        UPDATE database_backups
        SET database_name = ?, sha256 = ?, verified_at = NOW()
        WHERE id = ? AND status = 'Successful'
    ");

    foreach ($rows as $row) {
        $path = backup_find_file((string)$row['file_path'], (string)$row['file_name']);
        $result = $path !== null ? backup_verify_file($path) : ['valid' => false, 'reason' => 'Backup file is missing.'];
        if (empty($result['valid'])) {
            $unverified[] = [
                'id' => (int)$row['id'],
                'file_name' => (string)$row['file_name'],
                'reason' => (string)$result['reason'],
            ];
            continue;
        }
        $update->execute([
            (string)$result['database_name'],
            (string)$result['sha256'],
            (int)$row['id'],
        ]);
        $verified++;
    }

    return ['verified' => $verified, 'unverified' => $unverified];
}

/**
 * Enforce retention policy.
 * Retains the latest 30 daily automatic backups.
 * NEVER deletes Manual or Pre-Restore backups.
 * NEVER deletes the single available automatic backup or latest successful backup.
 */
function backup_enforce_retention(PDO $pdo): array
{
    $settings = backup_get_settings($pdo);
    $retentionDays = max(1, (int)$settings['retention_days']);

    // 1. Retention policy applies EXCLUSIVELY to Automatic daily backups.
    // Manual backups and Pre-Restore backups are permanent snapshots and never auto-purged.
    $totalAutoCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM database_backups WHERE status = 'Successful' AND backup_type = 'Automatic'"
    )->fetchColumn();

    if ($totalAutoCount <= 1) {
        return ['purged' => 0, 'reason' => 'Preserved single available automatic backup.'];
    }

    // 2. Query automatic backups older than the retention threshold
    $stmt = $pdo->prepare(
        "SELECT id, file_name, file_path, created_at 
         FROM database_backups 
         WHERE status = 'Successful' 
           AND backup_type = 'Automatic'
           AND created_at < DATE_SUB(NOW(), INTERVAL :days DAY)
         ORDER BY created_at ASC"
    );
    $stmt->execute([':days' => $retentionDays]);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $purged = 0;
    foreach ($candidates as $cand) {
        // Verify that a newer successful automatic backup exists before deleting this candidate
        $newerCheck = $pdo->prepare(
            "SELECT COUNT(*) FROM database_backups 
             WHERE status = 'Successful' AND backup_type = 'Automatic' AND created_at > :created_at"
        );
        $newerCheck->execute([':created_at' => $cand['created_at']]);
        $newerCount = (int)$newerCheck->fetchColumn();

        if ($newerCount >= 1) {
            $filePath = backup_find_file((string)$cand['file_path'], (string)$cand['file_name']);
            if ($filePath && is_file($filePath)) {
                @unlink($filePath);
            }
            $pdo->prepare("DELETE FROM database_backups WHERE id = ?")->execute([(int)$cand['id']]);
            $purged++;

            pi_audit($pdo, 'Automatic Backup Purged via Retention', 'database_backups', (int)$cand['id'], [
                'file_name' => $cand['file_name'],
                'age_days'  => $retentionDays,
            ], 'System (Retention Policy)');
        }
    }

    return ['purged' => $purged];
}

/**
 * Execute the automated cron backup.
 * Checks schedule time, prevents duplicate runs on the same day, and updates tracking.
 */
function backup_run_scheduled_cron(PDO $pdo, bool $force = false): array
{
    $settings = backup_get_settings($pdo);

    if (!$force && !$settings['auto_enabled']) {
        return [
            'status'  => 'skipped',
            'message' => 'Automatic daily backup is currently disabled in Settings.',
        ];
    }

    $today = date('Y-m-d');
    if (!$force && $settings['last_auto_date'] === $today) {
        return [
            'status'  => 'skipped',
            'message' => 'Automatic daily backup for today has already completed successfully. Duplicate execution prevented.',
        ];
    }

    // Execute backup
    $result = backup_create_sql_dump($pdo, 'Automatic', 'System (Automated Daily Task)');

    if ($result['success']) {
        // Record today's date to prevent duplicate automatic backups
        $upd = $pdo->prepare(
            "INSERT INTO app_security_settings (setting_key, setting_value)
             VALUES ('backup_last_auto_date', :today)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $upd->execute([':today' => $today]);

        return [
            'status'        => 'success',
            'file_name'     => $result['file_name'],
            'file_size'     => $result['file_size'],
            'tables_count'  => $result['tables_count'],
            'records_count' => $result['records_count'],
            'message'       => 'Automatic daily backup completed successfully.',
        ];
    }

    return [
        'status'  => 'failed',
        'error'   => $result['error'] ?? 'Unknown backup failure.',
        'message' => 'Automatic daily backup failed.',
    ];
}

/**
 * Restore an SQL backup to the Katunggan Accounting database.
 * Strictly verifies Admin password, performs a pre-restore safety snapshot,
 * validates SQL file contents, and executes restoration.
 */
function backup_assert_security_compatible_restore(PDO $pdo, string $sqlContent): void
{
    $currentIt = $pdo->query("
        SELECT u.id, u.username, u.role_id
        FROM app_protected_accounts p
        JOIN app_users u ON u.id = p.user_id
        JOIN app_roles r ON r.id = u.role_id
        WHERE p.account_type = 'it_super_admin' AND r.name = 'IT Super Admin'
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);
    if (!$currentIt) {
        throw new RuntimeException('The designated IT Super Admin account is not configured in the live database.');
    }

    $hasProtectedTables = false;
    $hasPinTable = false;
    $hasBackupMetadataSchema = false;
    $hasCurrentItUser = false;
    $hasCurrentItDesignation = false;
    $userIdPattern = preg_quote((string)$currentIt['id'], '/');
    $roleIdPattern = preg_quote((string)$currentIt['role_id'], '/');
    $usernamePattern = preg_quote($pdo->quote((string)$currentIt['username']), '/');

    foreach (backup_split_sql_queries($sqlContent) as $query) {
        $query = trim($query);
        if (stripos($query, 'CREATE TABLE `app_protected_accounts`') === 0) {
            $hasProtectedTables = true;
        } elseif (stripos($query, 'CREATE TABLE `app_user_security_pins`') === 0) {
            $hasPinTable = true;
        } elseif (stripos($query, 'CREATE TABLE `database_backups`') === 0) {
            $hasBackupMetadataSchema = strpos($query, '`database_name`') !== false
                && strpos($query, '`sha256`') !== false;
        } elseif (stripos($query, 'INSERT INTO `app_users`') === 0) {
            $hasCurrentItUser = $hasCurrentItUser || preg_match(
                '/\(\s*' . $userIdPattern . '\s*,\s*\'(?:\\\\.|[^\'])*\'\s*,\s*'
                    . $usernamePattern . '\s*,\s*\'(?:\\\\.|[^\'])*\'\s*,\s*'
                    . $roleIdPattern . '\s*,/s',
                $query
            ) === 1;
        } elseif (stripos($query, 'INSERT INTO `app_protected_accounts`') === 0) {
            $compactQuery = preg_replace('/\s+/', '', $query) ?? $query;
            $hasCurrentItDesignation = $hasCurrentItDesignation
                || strpos($compactQuery, '(' . (string)$currentIt['id'] . ',' . $pdo->quote('it_super_admin') . ',') !== false;
        }
    }

    if (
        !$hasProtectedTables
        || !$hasPinTable
        || !$hasBackupMetadataSchema
        || !$hasCurrentItUser
        || !$hasCurrentItDesignation
    ) {
        throw new RuntimeException(
            'Restore rejected: this archive predates or omits the active security hierarchy. '
            . 'Select a verified backup that includes the current IT account and protected security tables.'
        );
    }
}

function backup_restore_sql(PDO $pdo, string $filePath, string $adminPassword, array $user, bool $skipPasswordCheck = false, ?PDO $targetPdo = null, bool $pinVerified = false, ?array $backupRecord = null): array
{
    // 1. Role verification
    $userRole = (string)($user['role'] ?? $user['role_name'] ?? '');
    $userName = (string)($user['full_name'] ?? $user['name'] ?? $user['username'] ?? 'Admin');
    $hasBackupAccess = backup_user_can_access($pdo, $user);
    $isManager = auth_user_is_manager($user);
    $isItSuperAdmin = function_exists('auth_is_it_super_admin') && auth_is_it_super_admin($pdo, $user);
    if (!$hasBackupAccess || ($isManager && !$isItSuperAdmin && !$pinVerified)) {
        throw new RuntimeException('Access denied. You do not have permission to restore a database backup.');
    }
    if ($targetPdo === null && (string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'katunggan_accounting_production') {
        throw new RuntimeException('Live restoration is restricted to katunggan_accounting_production.');
    }
    if ($backupRecord === null || (string)($backupRecord['database_name'] ?? '') !== 'katunggan_accounting_production') {
        throw new RuntimeException('Restoration requires a registered backup verified for katunggan_accounting_production.');
    }

    // 2. Password verification
    $userId = (int)($user['id'] ?? 0);
    if (!$skipPasswordCheck) {
        $pwdStmt = $pdo->prepare("SELECT password_hash FROM app_users WHERE id = ? LIMIT 1");
        $pwdStmt->execute([$userId]);
        $pwdHash = (string)$pwdStmt->fetchColumn();

        if ($pwdHash === '' || !password_verify($adminPassword, $pwdHash)) {
            pi_audit($pdo, 'Restore Denied: Password Mismatch', 'database_backups', null, [
                'attempted_by' => $user['username'] ?? 'Unknown',
            ], "{$userName} [{$userRole}]");

            throw new RuntimeException('Admin password verification failed. Please enter your correct login password to confirm restoration.');
        }
    }

    // 3. File verification
    $resolvedPath = backup_find_file($filePath, basename($filePath));
    if (!$resolvedPath || !is_file($resolvedPath)) {
        throw new RuntimeException('Selected backup file could not be found on the server.');
    }
    $filePath = $resolvedPath;

    $verification = backup_verify_file(
        $filePath,
        (string)$backupRecord['database_name'],
        (string)($backupRecord['sha256'] ?? '')
    );
    if (!$verification['valid']) {
        throw new RuntimeException('The backup file is invalid: ' . $verification['reason']);
    }

    $execPdo = $targetPdo ?? backup_privileged_connection();

    // 4. PRE-RESTORE SAFETY BACKUP
    // Automatically capture a complete snapshot of current database state before modifying anything!
    if ($targetPdo === null) {
        $preRestoreResult = backup_create_sql_dump($pdo, 'Pre-Restore', "Safety Snapshot before Restore by {$userName} [{$userRole}]", $userId);
        if (!$preRestoreResult['success']) {
            throw new RuntimeException('Safety pre-restore backup snapshot could not be created: ' . ($preRestoreResult['error'] ?? 'Unknown error') . '. Live restoration halted.');
        }
    } else {
        $preRestoreResult = ['file_name' => 'test_snapshot_skipped', 'success' => true];
    }

    // 5. Execute SQL restoration statements safely
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }

    $sqlContent = file_get_contents($filePath);
    if ($sqlContent === false || trim($sqlContent) === '') {
        throw new RuntimeException('Unable to read SQL backup file contents.');
    }

    // Block any attempt to touch databases outside katunggan_accounting_production
    if (preg_match('/\b(CREATE\s+DATABASE|DROP\s+DATABASE|USE\s+[`\w]+)/i', $sqlContent, $matches)) {
        throw new RuntimeException('Restoration rejected: The SQL backup file contains unauthorized database selection statements (' . htmlspecialchars($matches[0]) . ').');
    }

    if ($targetPdo === null) {
        backup_assert_security_compatible_restore($pdo, $sqlContent);
    }

    try {
        $execPdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        $execPdo->exec('SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";');
        $execPdo->exec('SET NAMES utf8mb4;');

        // Execute queries using multi-query or parsed statement runner
        $queries = backup_split_sql_queries($sqlContent);
        $executed = 0;

        foreach ($queries as $query) {
            $trimmed = trim($query);
            if ($trimmed === '') continue;
            $execPdo->exec($trimmed);
            $executed++;
        }

        $execPdo->exec('SET FOREIGN_KEY_CHECKS = 1;');

        // 6. Verify restoration integrity
        $testUsers = (int)$execPdo->query("SELECT COUNT(*) FROM app_users")->fetchColumn();
        if ($testUsers <= 0) {
            throw new RuntimeException('Restoration verification warning: Restored database contains 0 active user accounts.');
        }

        pi_audit($pdo, 'Restore Completed', 'database_backups', null, [
            'restored_file'      => basename($filePath),
            'pre_restore_backup' => $preRestoreResult['file_name'] ?? 'Unknown',
            'queries_executed'   => $executed,
        ], "{$userName} [{$userRole}]");

        return [
            'success'            => true,
            'pre_restore_backup' => $preRestoreResult['file_name'] ?? '',
            'queries_executed'   => $executed,
            'message'            => 'Database restored successfully. A safety backup (' . ($preRestoreResult['file_name'] ?? '') . ') was created before restoration.',
        ];
    } catch (Throwable $e) {
        try {
            $execPdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
        } catch (Throwable) {}

        pi_audit($pdo, 'Restore Failed', 'database_backups', null, [
            'error'              => $e->getMessage(),
            'restored_file'      => basename($filePath),
            'pre_restore_backup' => $preRestoreResult['file_name'] ?? 'Unknown',
        ], "{$userName} [{$userRole}]");

        throw new RuntimeException('Database restoration encountered an error: ' . $e->getMessage() . '. You can revert to your pre-restore safety backup: ' . ($preRestoreResult['file_name'] ?? ''));
    }
}

/**
 * Split SQL dump into individual executable statements, respecting comments and strings.
 */
function backup_split_sql_queries(string $sql): array
{
    $queries = [];
    $len = strlen($sql);
    $inString = false;
    $stringChar = '';
    $inLineComment = false;
    $inBlockComment = false;
    $current = '';

    for ($i = 0; $i < $len; $i++) {
        $char = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        // Handle line comment
        if (!$inString && !$inBlockComment && ($char === '-' && $next === '-')) {
            $inLineComment = true;
        }
        if ($inLineComment) {
            if ($char === "\n") {
                $inLineComment = false;
            }
            continue;
        }

        // Handle block comment
        if (!$inString && !$inLineComment && ($char === '/' && $next === '*')) {
            $inBlockComment = true;
            $i++;
            continue;
        }
        if ($inBlockComment) {
            if ($char === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        // Handle strings
        if (($char === "'" || $char === '"' || $char === '`') && ($i === 0 || $sql[$i - 1] !== '\\')) {
            if (!$inString) {
                $inString = true;
                $stringChar = $char;
            } elseif ($char === $stringChar) {
                $inString = false;
            }
        }

        // Check statement delimiter
        if ($char === ';' && !$inString) {
            $trimmed = trim($current);
            if ($trimmed !== '') {
                $queries[] = $trimmed;
            }
            $current = '';
            continue;
        }

        $current .= $char;
    }

    $trimmed = trim($current);
    if ($trimmed !== '') {
        $queries[] = $trimmed;
    }

    return $queries;
}

/**
 * Format bytes into human-readable representation.
 */
function backup_format_size(int|float $bytes): string
{
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
}
