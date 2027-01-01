<?php
declare(strict_types=1);

/** Idempotent notification lifecycle cleanup. Run from Windows Task Scheduler. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be executed via the server command line (CLI).\n");
}

require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../notifications.php';

$lockName = 'katunggan_notifications_lifecycle_cleanup';
$lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$lock->execute([$lockName]);
if ((int)$lock->fetchColumn() !== 1) {
    echo '[' . date('Y-m-d H:i:s') . "] Cleanup skipped: another run holds the lock.\n";
    exit(0);
}

try {
    $cutoffs = notifications_lifecycle_cutoffs($pdo);
    $totalDeleted = 0;
    $pdo->beginTransaction();
    do {
        $delete = $pdo->prepare(
            "DELETE FROM app_notifications
             WHERE (is_read = 0 AND created_at < :unread_cutoff)
                OR (is_read = 1 AND read_at IS NOT NULL AND read_at < :read_cutoff)
             LIMIT 1000"
        );
        $delete->execute([
            ':unread_cutoff' => $cutoffs['unread'],
            ':read_cutoff' => $cutoffs['read'],
        ]);
        $deleted = $delete->rowCount();
        $totalDeleted += $deleted;
    } while ($deleted === 1000);
    $pdo->commit();

    echo '[' . date('Y-m-d H:i:s') . '] Expired notification rows removed: ' . $totalDeleted . ".\n";
    echo "Unread badge counts remain database-derived; no weekly counter records are stored or reset.\n";
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Notification lifecycle cleanup failed: ' . $error->getMessage());
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Cleanup failed: ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([$lockName]);
}
exit($exitCode ?? 0);
