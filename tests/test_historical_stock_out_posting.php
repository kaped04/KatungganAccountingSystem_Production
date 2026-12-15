<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/general_ledger.php';

$systemUser = [
    'id' => 1,
    'username' => 'admin',
    'name' => 'System Migration [Admin]',
    'role' => 'Admin',
    'role_id' => 1
];

echo "Marking historical pending stock-outs as exempt from Journal Entries...\n";
$processed = gl_process_historical_pending_stock_outs($pdo, $systemUser);
echo "Marked $processed historical stock-outs as exempt.\n";

// Verify no historical stock-outs remain pending General Ledger classification.
$stmt = $pdo->query("
    SELECT id, movement_type, total_cost, gl_status, department, journal_entry_id 
    FROM stock_movements 
    WHERE movement_type IN ('Stock Out', 'stock_out')
      AND (gl_status IS NULL OR gl_status IN ('Pending Classification', 'Pending'))
");
$unposted = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($unposted)) {
    echo "VERIFICATION PASSED: No stock-out movements remain pending or eligible for Journal Entries.\n";
} else {
    echo "WARNING: Still found stock-outs pending General Ledger classification:\n";
    print_r($unposted);
}
