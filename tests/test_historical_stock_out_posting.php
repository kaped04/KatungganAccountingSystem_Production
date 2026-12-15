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

echo "Processing historical unposted stock movements...\n";
$processed = gl_process_historical_pending_stock_outs($pdo, $systemUser);
echo "Successfully processed $processed historical movements.\n";

// Verify all movements are now Posted or Not Applicable
$stmt = $pdo->query("
    SELECT id, movement_type, total_cost, gl_status, department, journal_entry_id 
    FROM stock_movements 
    WHERE movement_type IN ('Stock Out', 'stock_out') AND (gl_status IS NULL OR gl_status = 'Pending Classification' OR gl_status = 'Pending')
");
$unposted = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($unposted)) {
    echo "VERIFICATION PASSED: No remaining pending or unposted stock-out movements.\n";
} else {
    echo "WARNING: Still found unposted movements:\n";
    print_r($unposted);
}
