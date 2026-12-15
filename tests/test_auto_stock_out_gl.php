<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

$failures = 0;
function stock_out_test_assert(bool $condition, string $message): void
{
    global $failures;
    echo ($condition ? "[PASS] " : "[FAIL] ") . $message . PHP_EOL;
    if (!$condition) $failures++;
}

$actor = [
    'id' => 1,
    'username' => 'testadmin',
    'name' => 'Automated Test Runner',
    'role' => 'Admin',
    'role_id' => 1,
];

$pdo->beginTransaction();
try {
    $itemCode = 'TEST-' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 8));
    $itemInsert = $pdo->prepare("
        INSERT INTO inventory_items
            (item_code, name, category, unit, weighted_average_cost, active, created_at, updated_at)
        VALUES (?, 'Stock-out journal exclusion test', 'Test', 'pcs', 10.00, 1, NOW(), NOW())
    ");
    $itemInsert->execute([$itemCode]);
    $itemId = (int)$pdo->lastInsertId();

    pi_record_stock_movement(
        $pdo,
        $itemId,
        'Stock In',
        5.0,
        0.0,
        'Test setup',
        null,
        null,
        null,
        'Automated Test Runner',
        null,
        'Kitchen',
        10.0,
        50.0
    );
    $movementId = pi_record_stock_movement(
        $pdo,
        $itemId,
        'stock_out',
        0.0,
        1.0,
        'Test stock out',
        null,
        null,
        null,
        'Automated Test Runner',
        null,
        'Kitchen',
        10.0,
        10.0,
        'Posted',
        21
    );

    $movementQuery = $pdo->prepare('SELECT gl_status, expense_account_id, journal_entry_id FROM stock_movements WHERE id=?');
    $movementQuery->execute([$movementId]);
    $movement = $movementQuery->fetch(PDO::FETCH_ASSOC);
    stock_out_test_assert(
        $movement['gl_status'] === 'Exempt'
        && $movement['expense_account_id'] === null
        && $movement['journal_entry_id'] === null,
        'Stock-out movements are exempt regardless of caller-supplied GL values'
    );

    stock_out_test_assert(
        gl_auto_post_stock_movement($pdo, $movementId, $actor) === null,
        'Legacy automatic stock-out posting creates no journal entry'
    );

    $entryCount = $pdo->prepare("SELECT COUNT(*) FROM journal_entries WHERE source_table='stock_movements' AND source_id=?");
    $entryCount->execute([$movementId]);
    stock_out_test_assert((int)$entryCount->fetchColumn() === 0, 'No journal entry is created for the stock-out movement');

    $draftBlocked = false;
    try {
        gl_create_source_draft($pdo, 'stock_movements', $movementId, date('Y-m-d'), 'Test stock out', $actor);
    } catch (RuntimeException $e) {
        $draftBlocked = true;
    }
    stock_out_test_assert($draftBlocked, 'Stock-out movements cannot create journal drafts');

    $pdo->prepare("UPDATE stock_movements SET gl_status='Pending Classification' WHERE id=?")->execute([$movementId]);
    gl_process_historical_pending_stock_outs($pdo, $actor);
    $movementQuery->execute([$movementId]);
    stock_out_test_assert(
        $movementQuery->fetchColumn() === 'Exempt',
        'Historical pending stock-outs are marked exempt instead of posted'
    );

    $draftInsert = $pdo->prepare("
        INSERT INTO journal_entries
            (entry_number,entry_date,description,source_module,source_table,source_id,source_key,status,created_by)
        VALUES (?,?,?,?,?,?,?,'Draft',?)
    ");
    $draftInsert->execute([
        'TEST-STOCK-OUT-' . $movementId,
        date('Y-m-d'),
        'Test legacy stock-out draft',
        'Inventory',
        'stock_movements',
        $movementId,
        'test_stock_out:' . $movementId,
        'Automated Test Runner',
    ]);
    $draftId = (int)$pdo->lastInsertId();
    $postingBlocked = false;
    try {
        gl_post_source_entry($pdo, $draftId, $actor, false);
    } catch (RuntimeException $e) {
        $postingBlocked = true;
    }
    stock_out_test_assert($postingBlocked, 'A legacy stock-out draft cannot be posted');

    $journalPage = file_get_contents(__DIR__ . '/../public/general_ledger.php');
    stock_out_test_assert(
        strpos($journalPage, "stock_out.movement_type IN ('Stock Out', 'stock_out')") !== false
        && strpos($journalPage, "stock_out_entry.source_table = 'stock_movements'") !== false,
        'Journal Entries list and export filter stock-outs and their reversals'
    );
} catch (Throwable $e) {
    stock_out_test_assert(false, 'Stock-out exclusion test threw: ' . $e->getMessage());
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}

exit($failures === 0 ? 0 : 1);
