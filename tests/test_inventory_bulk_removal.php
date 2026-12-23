<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/inventory_catalog.php';

$passed = 0;
$failed = 0;

function inventoryRemovalCheck(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
}

$suffix = strtoupper(bin2hex(random_bytes(5)));
$pdo->beginTransaction();
try {
    $insertItem = $pdo->prepare(
        'INSERT INTO inventory_items (item_code, name, category, unit, active, created_at) VALUES (?, ?, ?, ?, 1, NOW())'
    );
    $insertItem->execute(['QA-BULK-HISTORY-' . $suffix, 'QA Bulk History ' . $suffix, 'QA', 'piece']);
    $historyItemId = (int)$pdo->lastInsertId();
    $insertItem->execute(['QA-BULK-CLEAN-' . $suffix, 'QA Bulk Clean ' . $suffix, 'QA', 'piece']);
    $cleanItemId = (int)$pdo->lastInsertId();

    $movement = $pdo->prepare(
        "INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, reason) VALUES (?, 'Opening Stock', 1, 'Bulk removal test')"
    );
    $movement->execute([$historyItemId]);

    $result = pi_delete_or_deactivate_inventory_items($pdo, [$historyItemId, $cleanItemId]);
    inventoryRemovalCheck(count($result['deleted']) === 1 && (int)$result['deleted'][0]['id'] === $cleanItemId, 'Items without history are permanently deleted');
    inventoryRemovalCheck(count($result['deactivated']) === 1 && (int)$result['deactivated'][0]['id'] === $historyItemId, 'Items with history are deactivated instead of deleted');

    $activeQuery = $pdo->prepare('SELECT active FROM inventory_items WHERE id = ?');
    $activeQuery->execute([$historyItemId]);
    inventoryRemovalCheck((int)$activeQuery->fetchColumn() === 0, 'Historical item remains in the catalog as inactive');

    $movementQuery = $pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE inventory_item_id = ?');
    $movementQuery->execute([$historyItemId]);
    inventoryRemovalCheck((int)$movementQuery->fetchColumn() === 1, 'Historical movement remains attached to the deactivated item');

    $cleanQuery = $pdo->prepare('SELECT COUNT(*) FROM inventory_items WHERE id = ?');
    $cleanQuery->execute([$cleanItemId]);
    inventoryRemovalCheck((int)$cleanQuery->fetchColumn() === 0, 'Deleted item is absent from the catalog');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo "\nInventory bulk removal results: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
