<?php

declare(strict_types=1);

function pi_inventory_item_has_history(PDO $pdo, int $itemId): bool
{
    $historyTables = [
        'inventory_corrections',
        'purchase_order_items',
        'stock_movements',
        'stock_receipt_items',
    ];
    $optionalTable = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'stock_issue_items'"
    );
    $optionalTable->execute();
    if ((int)$optionalTable->fetchColumn() > 0) {
        $historyTables[] = 'stock_issue_items';
    }

    foreach ($historyTables as $table) {
        $query = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE inventory_item_id = ? LIMIT 1");
        $query->execute([$itemId]);
        if ($query->fetchColumn() !== false) {
            return true;
        }
    }
    return false;
}

function pi_delete_or_deactivate_inventory_items(PDO $pdo, array $itemIds): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Inventory bulk removal must run inside a database transaction.');
    }

    $itemIds = array_values(array_unique($itemIds));
    if (!$itemIds || count($itemIds) > 500) {
        throw new InvalidArgumentException('Select between 1 and 500 inventory items.');
    }

    $historyChecks = [
        'inventory_corrections' => 'inventory_item_id',
        'purchase_order_items' => 'inventory_item_id',
        'stock_movements' => 'inventory_item_id',
        'stock_receipt_items' => 'inventory_item_id',
    ];
    $hasStockIssueItems = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'stock_issue_items'"
    )->fetchColumn();
    if ((int)$hasStockIssueItems > 0) {
        $historyChecks['stock_issue_items'] = 'inventory_item_id';
    }
    $itemQuery = $pdo->prepare('SELECT id, item_code, name FROM inventory_items WHERE id = ? FOR UPDATE');
    $deleteQuery = $pdo->prepare('DELETE FROM inventory_items WHERE id = ?');
    $deactivateQuery = $pdo->prepare('UPDATE inventory_items SET active = 0 WHERE id = ?');
    $historyQueries = [];
    foreach ($historyChecks as $table => $column) {
        $historyQueries[] = $pdo->prepare("SELECT 1 FROM {$table} WHERE {$column} = ? LIMIT 1");
    }
    $deleted = [];
    $deactivated = [];

    foreach ($itemIds as $itemId) {
        if (filter_var($itemId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('One or more selected inventory items are invalid.');
        }

        $itemQuery->execute([(int)$itemId]);
        $item = $itemQuery->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            throw new RuntimeException('An inventory item selected for removal no longer exists. Refresh and try again.');
        }

        $hasHistory = false;
        foreach ($historyQueries as $historyQuery) {
            $historyQuery->execute([(int)$item['id']]);
            if ($historyQuery->fetchColumn() !== false) {
                $hasHistory = true;
                break;
            }
        }

        if ($hasHistory) {
            $deactivateQuery->execute([(int)$item['id']]);
            $deactivated[] = $item;
        } else {
            $deleteQuery->execute([(int)$item['id']]);
            $deleted[] = $item;
        }
    }

    return [
        'deleted' => $deleted,
        'deactivated' => $deactivated,
    ];
}
