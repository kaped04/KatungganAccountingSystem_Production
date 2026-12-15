<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

$stmt = $pdo->query("SELECT id FROM purchase_orders WHERE status NOT IN ('Cancelled', 'Closed', 'Completed', 'Rejected')");
$pos = $stmt->fetchAll(PDO::FETCH_COLUMN);

echo "Syncing " . count($pos) . " open purchase orders...\n";
$syncedCount = 0;
foreach ($pos as $poId) {
    $beforeStmt = $pdo->prepare("SELECT status FROM purchase_orders WHERE id = ?");
    $beforeStmt->execute([$poId]);
    $before = $beforeStmt->fetchColumn();

    $new = pi_update_po_status($pdo, (int)$poId);
    if ($before !== $new) {
        echo "PO #{$poId}: {$before} => {$new}\n";
        $syncedCount++;
    }
}
echo "Synced {$syncedCount} purchase orders successfully.\n";
