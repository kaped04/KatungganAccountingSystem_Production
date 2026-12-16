<?php
/**
 * Katunggan Accounting Management System
 * Executive Dashboard
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

$authUser = auth_require_login($pdo);
auth_require_permission($pdo, 'Dashboard', 'view');

$roleName = (string)$authUser['role'];
$isAdmin = strcasecmp($roleName, 'Admin') === 0;
$isManager = strcasecmp($roleName, 'Manager') === 0;
$isStaff = strcasecmp($roleName, 'Staff') === 0;
$isAccounting = strcasecmp($roleName, 'Accounting') === 0;
$today = date('Y-m-d');
$selectedMonth = trim((string)($_GET['month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
    $selectedMonth = date('Y-m');
}
[$selectedYear, $selectedMonthNumber] = array_map('intval', explode('-', $selectedMonth));
if (!checkdate($selectedMonthNumber, 1, $selectedYear)) {
    $selectedMonth = date('Y-m');
    [$selectedYear, $selectedMonthNumber] = array_map('intval', explode('-', $selectedMonth));
}
$monthStart = sprintf('%04d-%02d-01', $selectedYear, $selectedMonthNumber);
$monthEnd = date('Y-m-t', strtotime($monthStart));
$displayMonth = date('F Y', strtotime($monthStart));
$canViewFinancial = !$isStaff && auth_user_can($pdo, 'Financial Reports', 'view');
$canViewInventory = auth_user_can($pdo, 'Inventory', 'view');
$canViewPurchases = auth_user_can($pdo, 'Purchase & Payables', 'view');
$canViewShifts = auth_user_can($pdo, 'Daily Sales / Shift Summary', 'view')
    || auth_user_can($pdo, 'Collections & Revenue', 'view');
$canReviewShifts = auth_user_can($pdo, 'Daily Sales / Shift Summary', 'check');
$canViewAudit = $isAdmin && (auth_user_can($pdo, 'Audit Log', 'view') || auth_user_can($pdo, 'Audit Log', 'view_audit_log'));
$canViewExpenseDashboard = $canViewFinancial && auth_user_can($pdo, 'Expenses', 'view');

// Operational counts are queried only for roles permitted to see those records.
$openShifts = 0;
$submittedShifts = 0;
$checkedShifts = 0;
$myShiftReports = [];
$checkedShiftReports = [];
$recentHandoverReports = [];
$totalAwaitingCash = 0.0;
$submittedShiftReports = [];

if ($isStaff && $canViewShifts) {
    $myShiftsStmt = $pdo->prepare(
        'SELECT business_date, shift, status FROM daily_sales_reports WHERE prepared_by = :username ORDER BY business_date DESC, id DESC LIMIT 5'
    );
    $myShiftsStmt->execute([':username' => $authUser['username']]);
    $myShiftReports = $myShiftsStmt->fetchAll(PDO::FETCH_ASSOC);
} elseif (($isAdmin || $isManager) && $canViewShifts) {
    $openShifts = (int)$pdo->query("SELECT COUNT(*) FROM daily_sales_reports WHERE status = 'Open'")->fetchColumn();
    $submittedShifts = (int)$pdo->query("SELECT COUNT(*) FROM daily_sales_reports WHERE status = 'Submitted'")->fetchColumn();
    $checkedShifts = (int)$pdo->query("SELECT COUNT(*) FROM daily_sales_reports WHERE status = 'Checked'")->fetchColumn();

    if ($isAdmin) {
        try {
            $checkedStmt = $pdo->query(
                "SELECT r.id, r.business_date, r.shift, r.prepared_by, r.checked_by, r.status,
                        COALESCE(r.cash_handover_amount, (
                            SELECT COALESCE(SUM(c.cash_amount), 0)
                            FROM collections c
                            WHERE c.daily_sales_report_id = r.id AND c.status = 'Posted'
                        )) AS cash_amount
                 FROM daily_sales_reports r
                 WHERE r.status = 'Checked'
                 ORDER BY r.business_date DESC, r.id DESC
                 LIMIT 5"
            );
            $checkedShiftReports = $checkedStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($checkedShiftReports as $csr) {
                $totalAwaitingCash += (float)($csr['cash_amount'] ?? 0);
            }

            if (empty($checkedShiftReports)) {
                $recentHandoverStmt = $pdo->query(
                    "SELECT r.id, r.business_date, r.shift, r.prepared_by, r.checked_by, r.cash_received_by, r.status,
                            COALESCE(r.cash_handover_amount, (
                                SELECT COALESCE(SUM(c.cash_amount), 0)
                                FROM collections c
                                WHERE c.daily_sales_report_id = r.id AND c.status = 'Posted'
                            )) AS cash_amount
                     FROM daily_sales_reports r
                     WHERE r.status = 'Cash Received'
                     ORDER BY r.business_date DESC, r.id DESC
                     LIMIT 5"
                );
                $recentHandoverReports = $recentHandoverStmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            error_log('Cash handover queue query error: ' . $e->getMessage());
        }
    }

    if ($isManager && $canReviewShifts) {
        try {
            $submittedStmt = $pdo->query(
                "SELECT r.id, r.business_date, r.shift, r.prepared_by, r.status,
                        COALESCE(r.cash_handover_amount, (
                            SELECT COALESCE(SUM(c.cash_amount), 0)
                            FROM collections c
                            WHERE c.daily_sales_report_id = r.id AND c.status = 'Posted'
                        )) AS cash_amount
                 FROM daily_sales_reports r
                 WHERE r.status = 'Submitted'
                 ORDER BY r.business_date DESC, r.id DESC
                 LIMIT 5"
            );
            $submittedShiftReports = $submittedStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('Shift review queue query error: ' . $e->getMessage());
        }
    }
}

$pendingPos = 0;
if ($canViewPurchases) {
    if ($isStaff) {
        $pendingPoStmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE created_by = :owner AND status NOT IN ('Fully Received', 'Received', 'Cancelled', 'Rejected')");
        $pendingPoStmt->execute([':owner' => $authUser['name']]);
        $pendingPos = (int)$pendingPoStmt->fetchColumn();
    } else {
        $pendingPos = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE status NOT IN ('Fully Received', 'Received', 'Cancelled', 'Rejected')")->fetchColumn();
    }
}

// Financial amounts are never queried unless the database-backed report permission allows them.
$todayRevenue = 0.0;
$revenueByCategory = [];
$expensesByCategory = [];
$expensesChartUnavailable = false;
$outstandingPayables = null;
if ($canViewFinancial) {
    $todayRevStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM collections WHERE transaction_date = ? AND status = 'Posted' AND revenue_category <> 'Guest Deposit' AND (room_transaction_type IS NULL OR room_transaction_type <> 'Guest Deposit')");
    $todayRevStmt->execute([$today]);
    $todayRevenue = (float)$todayRevStmt->fetchColumn();

    $revenueCategoryStmt = $pdo->prepare(
        "SELECT CASE
            WHEN LOWER(TRIM(cri.category)) IN ('others', 'other', 'corkage') THEN 'Others'
            WHEN LOWER(TRIM(cri.category)) IN ('pool f&b', 'pool & f&b', 'pool and f&b', 'pool towel', 'entrance') THEN 'Entrance'
            WHEN LOWER(TRIM(cri.category)) IN ('food', 'cafe', 'café', 'tab') THEN 'Café'
            WHEN LOWER(TRIM(cri.category)) IN ('beverage', 'souvenir') THEN 'Souvenir'
            WHEN LOWER(TRIM(cri.category)) IN ('transportation', 'transportation revenue', 'transpo', 'tour') THEN 'Tour'
            ELSE COALESCE(NULLIF(TRIM(cri.other_description), ''), cri.category)
         END AS category, SUM(cri.amount) AS total
         FROM collection_revenue_items cri
         JOIN collections c ON c.id = cri.collection_id
         WHERE c.status = 'Posted' AND cri.category <> 'Guest Deposit' AND (c.room_transaction_type IS NULL OR c.room_transaction_type <> 'Guest Deposit') AND c.transaction_date BETWEEN ? AND ?
         GROUP BY category ORDER BY total DESC, category"
    );
    $revenueCategoryStmt->execute([$monthStart, $monthEnd]);
    $revenueByCategory = $revenueCategoryStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($canViewExpenseDashboard) {
        try {
            $expenseCategoryStmt = $pdo->prepare(
                "SELECT classification, category, SUM(amount) AS total FROM expenses
                 WHERE status = 'Recorded' AND expense_date BETWEEN ? AND ?
                 GROUP BY classification, category ORDER BY total DESC, category"
            );
            $expenseCategoryStmt->execute([$monthStart, $monthEnd]);
            $expensesByCategory = $expenseCategoryStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            $expensesChartUnavailable = true;
        }
    }

    if ($canViewPurchases) {
        $payablesStmt = $pdo->query(
            "SELECT COALESCE(SUM(balance), 0) FROM (
                SELECT i.id, GREATEST(i.amount - COALESCE(SUM(p.amount), 0), 0) AS balance
                FROM supplier_invoices i LEFT JOIN supplier_payments p ON p.invoice_id = i.id
                WHERE i.status <> 'Paid' GROUP BY i.id, i.amount
            ) invoice_balances"
        );
        $outstandingPayables = (float)$payablesStmt->fetchColumn();
    }
}

// Low-stock data contains no costs or financial values.
$lowStockAlerts = [];
if ($canViewInventory) {
    $invAlertStmt = $pdo->query(
        "SELECT ii.id, ii.item_code, ii.name, ii.unit, ii.reorder_level,
            COALESCE(SUM(CASE
               WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment', 'Correction: Stock In') THEN sm.quantity_added
               WHEN sm.movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment', 'Correction: Stock Out') THEN -sm.quantity_removed
                WHEN sm.movement_type = 'Reversal' THEN sm.quantity_added - sm.quantity_removed
                ELSE 0 END), 0.000) AS current_stock
         FROM inventory_items ii LEFT JOIN stock_movements sm ON sm.inventory_item_id = ii.id
         WHERE ii.active = 1 GROUP BY ii.id HAVING current_stock <= ii.reorder_level
         ORDER BY current_stock ASC LIMIT 5"
    );
    $lowStockAlerts = $invAlertStmt->fetchAll(PDO::FETCH_ASSOC);
}

if (!function_exists('get_dashboard_category_color')) {
    function get_dashboard_category_color(string $category): string {
        static $assigned = [];
        static $fallbackColors = [
            '#2563EB', '#0D9488', '#7C3AED', '#EA580C', '#16A34A',
            '#D97706', '#9333EA', '#0891B2', '#DB2777', '#4F46E5',
            '#059669', '#CA8A04', '#E11D48', '#0284C7', '#65A30D',
            '#C026D3', '#0F766E', '#B45309', '#4338CA', '#BE185D',
            '#15803D', '#A21CAF', '#0369A1', '#64748B'
        ];
        $clean = trim($category);
        $map = [
            // Revenue categories - each assigned a distinct, vibrant color
            'Food' => '#2563EB',               // Royal Blue
            'Beverage' => '#0D9488',           // Teal
            'Room' => '#6366F1',               // Indigo
            'Room Accommodation' => '#7C3AED', // Vibrant Purple
            'Room Service' => '#0891B2',       // Cyan
            'Pool F&B' => '#15803D',           // Forest Green
            'Pool & F&B' => '#16A34A',         // Emerald Green
            'Pool Towel' => '#059669',         // Sea Green
            'Souvenir' => '#D97706',           // Amber
            'Café' => '#9333EA',               // Violet
            'Cafe' => '#9333EA',               // Violet
            'Entrance' => '#0284C7',           // Sky Blue
            'Transportation' => '#EA580C',     // Vivid Orange
            'Transpo' => '#EA580C',            // Vivid Orange
            'Tour' => '#0F766E',               // Deep Teal
            'Day Tour' => '#B45309',           // Warm Ochre
            'Cottage' => '#854D0E',            // Golden Bronze
            'Kayak' => '#0369A1',              // Ocean Blue
            'Event' => '#DB2777',              // Magenta Pink
            'Activity' => '#C026D3',           // Fuchsia
            'Others' => '#64748B',             // Slate
            'Other' => '#64748B',              // Slate

            // Expense COS categories (distinct colors)
            'Food Supplies and Ingredients' => '#2563EB',
            'Beverage Supplies' => '#0D9488',
            'Room Supplies and Guest Amenities' => '#7C3AED',
            'Café Supplies' => '#9333EA',
            'Cafe Supplies' => '#9333EA',
            'Souvenir Costs' => '#D97706',
            'Transportation and Tour Costs' => '#EA580C',
            'Pool and Recreation Supplies' => '#16A34A',
            'Event Supplies' => '#DB2777',
            'Miscellaneous Direct Service Cost' => '#64748B',

            // Expense OPEX categories (distinct colors)
            'Payroll' => '#4F46E5',
            'Electricity' => '#CA8A04',
            'Water' => '#0284C7',
            'Internet and Communications' => '#059669',
            'Fuel and Transportation' => '#E11D48',
            'Repairs and Maintenance' => '#B45309',
            'Marketing and Advertising' => '#C026D3',
            'Licenses and Taxes' => '#475569',
            'Office and Administrative Supplies' => '#64748B',
            'Miscellaneous Operating Expense' => '#94A3B8',
        ];

        if (isset($map[$clean])) {
            return $map[$clean];
        }
        foreach ($map as $key => $color) {
            if (strcasecmp($key, $clean) === 0) {
                return $color;
            }
        }
        if (!isset($assigned[$clean])) {
            $assigned[$clean] = $fallbackColors[count($assigned) % count($fallbackColors)];
        }
        return $assigned[$clean];
    }
}

if (!function_exists('doughnut_slice_path')) {
    function doughnut_slice_path(float $cx, float $cy, float $rOut, float $rIn, float $startAngle, float $endAngle): string {
        $angleDiff = $endAngle - $startAngle;
        if ($angleDiff >= 359.999) {
            // Full circle doughnut (100% single category)
            $midOutY1 = $cy - $rOut;
            $midOutY2 = $cy + $rOut;
            $midInY1 = $cy - $rIn;
            $midInY2 = $cy + $rIn;
            return sprintf(
                'M %F %F A %F %F 0 1 1 %F %F A %F %F 0 1 1 %F %F M %F %F A %F %F 0 1 0 %F %F A %F %F 0 1 0 %F %F Z',
                $cx, $midOutY1, $rOut, $rOut, $cx, $midOutY2, $rOut, $rOut, $cx, $midOutY1,
                $cx, $midInY1, $rIn, $rIn, $cx, $midInY2, $rIn, $rIn, $cx, $midInY1
            );
        }

        $startRad = deg2rad($startAngle - 90);
        $endRad = deg2rad($endAngle - 90);

        $x1Out = $cx + $rOut * cos($startRad);
        $y1Out = $cy + $rOut * sin($startRad);
        $x2Out = $cx + $rOut * cos($endRad);
        $y2Out = $cy + $rOut * sin($endRad);

        $x1In = $cx + $rIn * cos($startRad);
        $y1In = $cy + $rIn * sin($startRad);
        $x2In = $cx + $rIn * cos($endRad);
        $y2In = $cy + $rIn * sin($endRad);

        $largeArcFlag = ($angleDiff > 180.0) ? 1 : 0;

        return sprintf(
            'M %F %F A %F %F 0 %d 1 %F %F L %F %F A %F %F 0 %d 0 %F %F Z',
            $x1Out, $y1Out, $rOut, $rOut, $largeArcFlag, $x2Out, $y2Out,
            $x2In, $y2In, $rIn, $rIn, $largeArcFlag, $x1In, $y1In
        );
    }
}

$makeCategoryDoughnut = static function (array $rows, bool $includeClassification = false): array {
    $total = array_sum(array_map(static function ($row) {
        return max(0, (float) ($row['total'] ?? 0));
    }, $rows));

    $slices = [];
    if ($total <= 0) {
        return [
            'total' => 0.0,
            'slices' => [],
        ];
    }

    $cx = 110.0;
    $cy = 110.0;
    $rOut = 95.0;
    $rIn = 62.0;
    $currentAngle = 0.0;

    // Distinct high-contrast palette to ensure no two categories in the chart share a color
    $distinctPalette = [
        '#2563EB', '#0D9488', '#7C3AED', '#EA580C', '#16A34A',
        '#D97706', '#9333EA', '#0891B2', '#DB2777', '#4F46E5',
        '#059669', '#CA8A04', '#E11D48', '#0284C7', '#65A30D',
        '#C026D3', '#0F766E', '#B45309', '#4338CA', '#BE185D',
        '#15803D', '#A21CAF', '#0369A1', '#64748B'
    ];
    $usedColors = [];

    foreach ($rows as $index => $row) {
        $amount = max(0, (float) ($row['total'] ?? 0));
        if ($amount <= 0) continue;

        $rawCategory = (string) ($row['category'] ?? 'Others');
        $label = $rawCategory;
        if ($includeClassification && !empty($row['classification'])) {
            $label .= ' (' . $row['classification'] . ')';
        }

        $color = get_dashboard_category_color($rawCategory);

        // Guarantee that no two categories in the chart have the same color
        $normalizedColor = strtoupper(trim($color));
        if (in_array($normalizedColor, $usedColors, true)) {
            $replacement = null;
            foreach ($distinctPalette as $candidate) {
                if (!in_array(strtoupper($candidate), $usedColors, true)) {
                    $replacement = $candidate;
                    break;
                }
            }
            if (!$replacement) {
                // Procedural distinct color using golden angle hue distribution
                $hue = fmod(count($usedColors) * 137.508, 360.0);
                $replacement = sprintf('hsl(%.1f, 75%%, 45%%)', $hue);
            }
            $color = $replacement;
            $normalizedColor = strtoupper(trim($color));
        }
        $usedColors[] = $normalizedColor;

        $percent = ($amount / $total) * 100.0;
        $angleSpan = ($amount / $total) * 360.0;
        $startAngle = $currentAngle;
        $endAngle = $currentAngle + $angleSpan;
        $currentAngle = $endAngle;

        $path = doughnut_slice_path($cx, $cy, $rOut, $rIn, $startAngle, $endAngle);

        $slices[] = [
            'index' => $index,
            'category' => $rawCategory,
            'label' => $label,
            'amount' => $amount,
            'percent' => $percent,
            'color' => $color,
            'path' => $path,
            'startAngle' => $startAngle,
            'endAngle' => $endAngle
        ];
    }

    return [
        'total' => $total,
        'slices' => $slices,
    ];
};
$revenueCategoryPie = $canViewFinancial ? $makeCategoryDoughnut($revenueByCategory) : null;
$expenseCategoryPie = $canViewFinancial ? $makeCategoryDoughnut($expensesByCategory, true) : null;

function dashboard_audit_action_label(string $action): string
{
    if (preg_match('/^Password Reset by Admin for (.+)$/i', $action, $matches)) {
        return 'Administrator reset password for ' . trim($matches[1]);
    }
    if (preg_match('/^User Created:\s*(.+)$/i', $action, $matches)) {
        return 'User account created: ' . trim($matches[1]);
    }

    $knownActions = [
        'Temporary Password Updated' => 'Temporary password changed',
        'User Changed Personal Password' => 'Personal password changed',
    ];
    if (isset($knownActions[$action])) {
        return $knownActions[$action];
    }

    return ucwords(strtolower(str_replace('_', ' ', $action)));
}

function dashboard_audit_entity_label(string $entity): string
{
    $knownEntities = [
        'app_users' => 'User Account',
        'app_roles' => 'User Role',
        'app_role_permissions' => 'Role Permission',
        'app_security_settings' => 'Security Settings',
        'audit_log' => 'Audit Log',
        'chart_of_accounts' => 'Chart of Accounts',
        'journal_entries' => 'Journal Entry',
        'accounting_category_mappings' => 'Accounting Mapping',
        'database_backups' => 'Database Backup',
    ];

    if (isset($knownEntities[$entity])) {
        return $knownEntities[$entity];
    }

    return ucwords(strtolower(str_replace('_', ' ', $entity)));
}

function dashboard_audit_actor_label(string $actor): string
{
    if (preg_match('/^(.*?)\s*\[(Admin|Manager|Staff)\]$/i', $actor, $matches)) {
        $role = strtolower($matches[2]) === 'admin'
            ? 'Administrator'
            : ucfirst(strtolower($matches[2]));
        return trim($matches[1]) . ' · ' . $role;
    }

    return $actor;
}

// Audit activity is restricted to explicitly authorized users; Managers and Staff get no query.
$recentAudit = [];
if ($canViewAudit) {
    $auditStmt = $pdo->query("SELECT created_at, action, entity, actor FROM audit_log ORDER BY id DESC LIMIT 5");
    $recentAudit = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | Katunggan Accounting Management System</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css">
    <link rel="stylesheet" href="css/collections.css?v=20261111_04">
    <link rel="stylesheet" href="css/purchases.css">
    <link rel="stylesheet" href="css/dashboard.css?v=20261111_04">
</head>
<body>

<div class="page-layout">
    <?php require_once __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content">
        <?php require __DIR__ . '/../app/header.php'; ?>
        <header class="page-header">
            <div>
                <h1 class="page-title"><?= $isStaff ? 'Dashboard' : ($isManager ? 'Dashboard' : ($isAccounting ? 'Dashboard' : 'Dashboard')) ?></h1>
                <p class="page-description"><?= $isStaff ? 'Your shift status and permitted inventory tasks.' : ($isManager ? 'Shift review, purchase delivery, and inventory tasks.' : ($isAccounting ? 'Financial summaries based on your report access.' : 'Authorized resort operations and financial overview.')) ?></p>
            </div>
        </header>

        <div class="summary-grid">
            <?php if ($canViewFinancial): ?>
            <a href="collections.php" class="summary-card">
                <div class="summary-label">Today's Posted Collections</div>
                <div class="summary-value"><?= pi_money($todayRevenue) ?></div>
                <div class="summary-note">Operational collection total &middot; <?= pi_date(date('Y-m-d')) ?></div>
            </a>
            <?php endif; ?>
            <?php if (($isAdmin || $isManager) && $canViewShifts): ?>
            <a href="collections.php" class="summary-card">
                <div class="summary-label">Open Shift Reports</div>
                <div class="summary-value summary-value-info"><?= number_format($openShifts) ?></div>
                <div class="summary-note">Operational count</div>
            </a>
            <?php if ($canReviewShifts): ?>
            <a href="<?= ($isManager && $canReviewShifts) ? '#shift-review-queue' : 'collections.php' ?>" class="summary-card">
                <div class="summary-label">Submitted Shifts</div>
                <div class="summary-value summary-value-warning"><?= number_format($submittedShifts) ?></div>
                <div class="summary-note">Awaiting review</div>
            </a>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
            <a href="#cash-handover-queue" class="summary-card">
                <div class="summary-label">Checked Shifts</div>
                <div class="summary-value <?= $checkedShifts > 0 ? 'summary-value-warning' : 'summary-value-success' ?>"><?= number_format($checkedShifts) ?></div>
                <div class="summary-note">Awaiting cash handover</div>
            </a>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($canViewPurchases): ?>
            <a href="purchases.php?tab=pending" class="summary-card">
                <div class="summary-label">Pending Purchase Orders</div>
                <div class="summary-value summary-value-warning"><?= number_format($pendingPos) ?></div>
                <div class="summary-note">Awaiting delivery or receipt</div>
            </a>
            <?php endif; ?>
            <?php if ($canViewInventory): ?>
                <a href="#low-stock-panel" class="summary-card">
                    <div class="summary-label">Low Stock Alerts</div>
                    <div class="summary-value <?= count($lowStockAlerts) > 0 ? 'summary-value-danger' : 'summary-value-success' ?>"><?= number_format(count($lowStockAlerts)) ?></div>
                    <div class="summary-note">Items at or below minimum level</div>
                </a>
            <?php endif; ?>
        </div>

        <?php if ($canViewFinancial): ?>
        <form method="get" action="index.php" class="dashboard-period-filter" aria-label="Select financial summary month">
            <label for="dashboardMonth">Financial summary month:</label>
            <input type="month" id="dashboardMonth" name="month" value="<?= pi_h($selectedMonth) ?>" onchange="this.form.submit()">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
        </form>
        <div class="dashboard-category-charts">
            <section class="panel dashboard-chart-panel">
                <div class="panel-header">
                    <div class="panel-header-title-group">
                        <h2 class="panel-title">Revenue by Category</h2>
                        <p class="panel-subtitle">Posted operational collections &middot; <?= pi_h($displayMonth) ?></p>
                    </div>
                </div>
                <div class="dashboard-doughnut-layout">
                    <?php if (!$revenueCategoryPie || empty($revenueCategoryPie['slices'])): ?>
                        <div class="dashboard-chart-empty">
                            <svg class="dashboard-chart-empty-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"></circle>
                                <line x1="12" y1="8" x2="12" y2="12"></line>
                                <line x1="12" y1="16" x2="12.01" y2="16"></line>
                            </svg>
                            <span>No data available for this period.</span>
                        </div>
                    <?php else: ?>
                        <div class="dashboard-doughnut-wrapper" data-chart-id="revenueChart">
                            <svg class="dashboard-doughnut-svg"
                                 viewBox="0 0 220 220"
                                 width="220"
                                 height="220"
                                 role="img"
                                 aria-label="Revenue by category doughnut chart, total <?= pi_money($revenueCategoryPie['total']) ?>">
                                <g class="dashboard-doughnut-slices">
                                    <?php foreach ($revenueCategoryPie['slices'] as $slice): ?>
                                        <path class="dashboard-doughnut-segment"
                                              d="<?= $slice['path'] ?>"
                                              fill="<?= pi_h($slice['color']) ?>"
                                              data-index="<?= $slice['index'] ?>"
                                              data-category="<?= pi_h($slice['label']) ?>"
                                              data-amount="<?= pi_h(pi_money($slice['amount'])) ?>"
                                              data-percent="<?= number_format($slice['percent'], 1) ?>%"
                                              data-color="<?= pi_h($slice['color']) ?>"
                                              tabindex="0"
                                              role="button"
                                              aria-label="<?= pi_h($slice['label']) ?>: <?= number_format($slice['percent'], 1) ?>% (<?= pi_h(pi_money($slice['amount'])) ?>)">
                                        </path>
                                    <?php endforeach; ?>
                                </g>
                            </svg>
                            <div class="dashboard-doughnut-center" aria-hidden="true">
                                <span class="center-percent"></span>
                                <span class="center-label"></span>
                            </div>
                            <div class="dashboard-chart-tooltip" role="tooltip" aria-hidden="true">
                                <div class="tooltip-header">
                                    <span class="tooltip-swatch"></span>
                                    <span class="tooltip-title"></span>
                                </div>
                                <div class="tooltip-body">
                                    <span class="tooltip-amount"></span>
                                    <span class="tooltip-percent"></span>
                                </div>
                            </div>
                        </div>

                        <div class="dashboard-legend-col">
                            <ul class="dashboard-doughnut-legend" role="list" data-chart-id="revenueChart" aria-label="Revenue categories list, scroll down to see all">
                                <?php foreach ($revenueCategoryPie['slices'] as $slice): ?>
                                    <li class="dashboard-legend-row"
                                        data-index="<?= $slice['index'] ?>"
                                        data-category="<?= pi_h($slice['label']) ?>"
                                        data-amount="<?= pi_h(pi_money($slice['amount'])) ?>"
                                        data-percent="<?= number_format($slice['percent'], 1) ?>%"
                                        data-color="<?= pi_h($slice['color']) ?>"
                                        tabindex="0"
                                        role="button"
                                        aria-label="<?= pi_h($slice['label']) ?>: <?= number_format($slice['percent'], 1) ?>% (<?= pi_h(pi_money($slice['amount'])) ?>)">
                                        <span class="dashboard-legend-bar" style="background-color: <?= pi_h($slice['color']) ?>"></span>
                                        <span class="dashboard-legend-name" title="<?= pi_h($slice['label']) ?>"><?= pi_h($slice['label']) ?></span>
                                        <span class="dashboard-legend-amount"><?= pi_money($slice['amount']) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($canViewExpenseDashboard): ?>
            <section class="panel dashboard-chart-panel">
                <div class="panel-header">
                    <div class="panel-header-title-group">
                        <h2 class="panel-title">Expenses by Category</h2>
                        <p class="panel-subtitle">Recorded operational expenses &middot; <?= pi_h($displayMonth) ?></p>
                    </div>
                    <a href="expenses.php" class="btn btn-secondary btn-sm panel-header-action-btn">View in Expenses</a>
                </div>
                <div class="dashboard-doughnut-layout">
                    <?php if ($expensesChartUnavailable): ?>
                        <div class="dashboard-chart-empty">
                            <svg class="dashboard-chart-empty-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"></circle>
                                <line x1="12" y1="8" x2="12" y2="12"></line>
                                <line x1="12" y1="16" x2="12.01" y2="16"></line>
                            </svg>
                            <span>Expenses data is unavailable. Check that the Expenses migration is installed.</span>
                        </div>
                    <?php elseif (!$expenseCategoryPie || empty($expenseCategoryPie['slices'])): ?>
                        <div class="dashboard-chart-empty">
                            <svg class="dashboard-chart-empty-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"></circle>
                                <line x1="12" y1="8" x2="12" y2="12"></line>
                                <line x1="12" y1="16" x2="12.01" y2="16"></line>
                            </svg>
                            <span>No data available for this period.</span>
                        </div>
                    <?php else: ?>
                        <div class="dashboard-doughnut-wrapper" data-chart-id="expenseChart">
                            <svg class="dashboard-doughnut-svg"
                                 viewBox="0 0 220 220"
                                 width="220"
                                 height="220"
                                 role="img"
                                 aria-label="Expenses by category doughnut chart, total <?= pi_money($expenseCategoryPie['total']) ?>">
                                <g class="dashboard-doughnut-slices">
                                    <?php foreach ($expenseCategoryPie['slices'] as $slice): ?>
                                        <path class="dashboard-doughnut-segment"
                                              d="<?= $slice['path'] ?>"
                                              fill="<?= pi_h($slice['color']) ?>"
                                              data-index="<?= $slice['index'] ?>"
                                              data-category="<?= pi_h($slice['label']) ?>"
                                              data-amount="<?= pi_h(pi_money($slice['amount'])) ?>"
                                              data-percent="<?= number_format($slice['percent'], 1) ?>%"
                                              data-color="<?= pi_h($slice['color']) ?>"
                                              tabindex="0"
                                              role="button"
                                              aria-label="<?= pi_h($slice['label']) ?>: <?= number_format($slice['percent'], 1) ?>% (<?= pi_h(pi_money($slice['amount'])) ?>)">
                                        </path>
                                    <?php endforeach; ?>
                                </g>
                            </svg>
                            <div class="dashboard-doughnut-center" aria-hidden="true">
                                <span class="center-percent"></span>
                                <span class="center-label"></span>
                            </div>
                            <div class="dashboard-chart-tooltip" role="tooltip" aria-hidden="true">
                                <div class="tooltip-header">
                                    <span class="tooltip-swatch"></span>
                                    <span class="tooltip-title"></span>
                                </div>
                                <div class="tooltip-body">
                                    <span class="tooltip-amount"></span>
                                    <span class="tooltip-percent"></span>
                                </div>
                            </div>
                        </div>

                        <div class="dashboard-legend-col">
                            <ul class="dashboard-doughnut-legend" role="list" data-chart-id="expenseChart">
                                <?php foreach (array_slice($expenseCategoryPie['slices'], 0, 5) as $slice): ?>
                                    <li class="dashboard-legend-row"
                                        data-index="<?= $slice['index'] ?>"
                                        data-category="<?= pi_h($slice['label']) ?>"
                                        data-amount="<?= pi_h(pi_money($slice['amount'])) ?>"
                                        data-percent="<?= number_format($slice['percent'], 1) ?>%"
                                        data-color="<?= pi_h($slice['color']) ?>"
                                        tabindex="0"
                                        role="button"
                                        aria-label="<?= pi_h($slice['label']) ?>: <?= number_format($slice['percent'], 1) ?>% (<?= pi_h(pi_money($slice['amount'])) ?>)">
                                        <span class="dashboard-legend-bar" style="background-color: <?= pi_h($slice['color']) ?>"></span>
                                        <span class="dashboard-legend-name" title="<?= pi_h($slice['label']) ?>"><?= pi_h($slice['label']) ?></span>
                                        <span class="dashboard-legend-amount"><?= pi_money($slice['amount']) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if (count($expenseCategoryPie['slices']) > 5): ?>
                                <div class="dashboard-legend-footer">
                                    <span class="dashboard-legend-more-count">+<?= count($expenseCategoryPie['slices']) - 5 ?> more</span>
                                    <a href="expenses.php" class="dashboard-legend-more-btn" title="View all expense categories in Expenses">
                                        <span>View all in Expenses</span>
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"></polyline></svg>
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="dashboard-panels-grid">
            <?php if ($canViewInventory): ?>
            <section class="panel" id="low-stock-panel">
                <div class="panel-header">
                    <div>
                        <h2 class="panel-title">Low Stock Items</h2>
                        <p class="panel-subtitle">Items at or below minimum level</p>
                    </div>
                    <a href="inventory.php?status=Low+Stock" class="btn btn-secondary btn-sm">View All in Inventory</a>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Item Code</th>
                                <th>Item Name</th>
                                <th class="numeric">Stock</th>
                                <th class="numeric">Minimum Level</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($lowStockAlerts)): ?>
                                <tr><td colspan="4" class="empty-state">No low stock items currently detected.</td></tr>
                            <?php else: ?>
                                <?php foreach ($lowStockAlerts as $alert): ?>
                                    <tr class="low-stock-clickable-row" data-href="inventory.php?search=<?= urlencode($alert['item_code']) ?>" style="cursor: pointer;" title="Click to view <?= pi_h($alert['name']) ?> in Inventory">
                                        <td><strong><?= pi_h($alert['item_code']) ?></strong></td>
                                        <td><?= pi_h($alert['name']) ?></td>
                                        <td class="numeric dashboard-low-stock-quantity"><?= pi_qty($alert['current_stock'], $alert['unit']) ?></td>
                                        <td class="numeric"><?= pi_qty($alert['reorder_level'], $alert['unit']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($isStaff && $canViewShifts): ?>
            <section class="panel">
                <div class="panel-header">
                    <div>
                        <h2 class="panel-title">My Shift Summaries</h2>
                        <p class="panel-subtitle">Only reports prepared by your account</p>
                    </div>
                    <a href="collections.php" class="btn btn-secondary btn-sm">Open Collections</a>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr><th>Business Date</th><th>Shift</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                            <?php if (!$myShiftReports): ?>
                                <tr><td colspan="3" class="empty-state">No shift summaries have been created by your account.</td></tr>
                            <?php else: ?>
                                <?php foreach ($myShiftReports as $report): ?>
                                    <tr>
                                        <td><?= pi_date($report['business_date']) ?></td>
                                        <td><?= pi_h($report['shift']) ?></td>
                                        <td><?= pi_h($report['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php elseif ($isManager && $canViewShifts && $canReviewShifts): ?>
                <section class="panel" id="shift-review-queue">
                    <div class="panel-header">
                        <div>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <h2 class="panel-title" style="margin: 0;">Shift Review Queue</h2>
                                <?php if ($submittedShifts > 0): ?>
                                    <span class="status-pill status-cancelled" style="background: #fef3c7; color: #92400e; font-weight: 700;">
                                        <?= number_format($submittedShifts) ?> Awaiting Review
                                    </span>
                                <?php else: ?>
                                    <span class="status-pill status-posted" style="background: #dcfce7; color: #166534; font-weight: 600;">
                                        ✓ Up to Date
                                    </span>
                                <?php endif; ?>
                            </div>
                            <p class="panel-subtitle">Submitted operational summaries awaiting manager verification</p>
                        </div>
                        <a href="collections.php" class="btn btn-secondary btn-sm">All Shift Summaries</a>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Business Date</th>
                                    <th>Shift</th>
                                    <th>Prepared By</th>
                                    <th style="text-align: right;">Cash Total</th>
                                    <th style="text-align: right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($submittedShifts > 0 && !empty($submittedShiftReports)): ?>
                                    <?php foreach ($submittedShiftReports as $report): ?>
                                        <tr>
                                            <td><strong><?= pi_date($report['business_date']) ?></strong></td>
                                            <td><span class="status-pill status-other"><?= pi_h($report['shift']) ?></span></td>
                                            <td><?= pi_h($report['prepared_by'] ?: 'Staff') ?></td>
                                            <td style="text-align: right;"><strong style="color: #166534; font-size: 13.5px;"><?= pi_money($report['cash_amount']) ?></strong></td>
                                            <td style="text-align: right;">
                                                <a href="collections.php?report_id=<?= (int)$report['id'] ?>" class="btn btn-primary btn-sm" style="background: #174a83; border-color: #174a83; font-weight: 600; white-space: nowrap;">
                                                    Review Shift
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="empty-state" style="padding: 28px 16px; text-align: center;">
                                            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px;">
                                                <span style="display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 50%; background: #ecfdf5; color: #16a34a;">
                                                    <svg style="width: 20px; height: 20px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M20 6L9 17l-5-5"></path>
                                                    </svg>
                                                </span>
                                                <strong style="color: #0f172a; font-size: 13.5px;">No Shifts Awaiting Review</strong>
                                                <span style="color: #64748b; font-size: 12px; max-width: 320px;">
                                                    All staff shift summaries have been checked and verified.
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php elseif ($isAdmin && $canViewShifts): ?>
                <section class="panel" id="cash-handover-queue">
                    <div class="panel-header">
                        <div>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <h2 class="panel-title" style="margin: 0;">Cash Handover Queue</h2>
                                <?php if ($checkedShifts > 0): ?>
                                    <span class="status-pill status-cancelled" style="background: #fef3c7; color: #92400e; font-weight: 700;">
                                        <?= number_format($checkedShifts) ?> Awaiting Cash
                                    </span>
                                <?php else: ?>
                                    <span class="status-pill status-posted" style="background: #dcfce7; color: #166534; font-weight: 600;">
                                        ✓ Up to Date
                                    </span>
                                <?php endif; ?>
                            </div>
                            <p class="panel-subtitle">Checked summaries awaiting cash receipt</p>
                        </div>
                        <a href="collections.php" class="btn btn-secondary btn-sm">All Shift Summaries</a>
                    </div>

                    <?php if ($checkedShifts > 0): ?>
                        <div style="background: #fffbeb; border-bottom: 1px solid #fef3c7; padding: 10px 18px; display: flex; align-items: center; justify-content: space-between; gap: 12px; font-size: 13px;">
                            <div style="display: flex; align-items: center; gap: 8px; color: #92400e;">
                                <svg style="width: 17px; height: 17px; color: #d97706; flex-shrink: 0;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                                </svg>
                                <span><strong><?= number_format($checkedShifts) ?> shift summary<?= $checkedShifts > 1 ? 'ies' : '' ?></strong> verified by Manager, awaiting physical cash handover.</span>
                            </div>
                            <strong style="color: #166534; font-size: 14px; white-space: nowrap;">Total Cash: <?= pi_money($totalAwaitingCash) ?></strong>
                        </div>
                    <?php endif; ?>

                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Business Date</th>
                                    <th>Shift</th>
                                    <th>Verified By</th>
                                    <th style="text-align: right;">Cash Handover</th>
                                    <th style="text-align: right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($checkedShifts > 0 && !empty($checkedShiftReports)): ?>
                                    <?php foreach ($checkedShiftReports as $report): ?>
                                        <tr>
                                            <td>
                                                <strong><?= pi_date($report['business_date']) ?></strong>
                                            </td>
                                            <td>
                                                <span class="status-pill status-other"><?= pi_h($report['shift']) ?></span>
                                            </td>
                                            <td>
                                                <strong><?= pi_h($report['checked_by'] ?: 'Manager') ?></strong>
                                                <?php if (!empty($report['prepared_by'])): ?>
                                                    <br><small style="color: var(--muted);">Prep: <?= pi_h($report['prepared_by']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: right;">
                                                <strong style="color: #166534; font-size: 14px;"><?= pi_money($report['cash_amount']) ?></strong>
                                            </td>
                                            <td style="text-align: right;">
                                                <a href="collections.php?report_id=<?= (int)$report['id'] ?>" class="btn btn-primary btn-sm" style="background: #166534; border-color: #166534; font-weight: 600; white-space: nowrap;">
                                                    Confirm Cash
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php elseif (!empty($recentHandoverReports)): ?>
                                    <!-- When queue is clear, display recent handovers so admin has full visibility -->
                                    <?php foreach ($recentHandoverReports as $report): ?>
                                        <tr>
                                            <td>
                                                <strong><?= pi_date($report['business_date']) ?></strong>
                                            </td>
                                            <td>
                                                <span class="status-pill status-other"><?= pi_h($report['shift']) ?></span>
                                            </td>
                                            <td>
                                                <?= pi_h($report['checked_by'] ?: 'Manager') ?>
                                                <?php if (!empty($report['prepared_by'])): ?>
                                                    <br><small style="color: var(--muted);">Prep: <?= pi_h($report['prepared_by']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: right;">
                                                <strong style="color: #166534; font-size: 13.5px;"><?= pi_money($report['cash_amount']) ?></strong>
                                            </td>
                                            <td style="text-align: right;">
                                                <span class="status-pill status-posted" style="font-size: 11px;">✓ Received</span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="empty-state" style="padding: 28px 16px; text-align: center;">
                                            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px;">
                                                <span style="display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 50%; background: #ecfdf5; color: #16a34a;">
                                                    <svg style="width: 20px; height: 20px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M20 6L9 17l-5-5"></path>
                                                    </svg>
                                                </span>
                                                <strong style="color: #0f172a; font-size: 13.5px;">All Cash Handovers Up to Date</strong>
                                                <span style="color: #64748b; font-size: 12px; max-width: 320px;">
                                                    No checked shift summaries are awaiting cash confirmation.
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($canViewAudit): ?>
                <section class="panel">
                    <div class="panel-header">
                        <div>
                            <h2 class="panel-title">Recent System Activity</h2>
                            <p class="panel-subtitle">Latest audited transactions and system operations</p>
                        </div>
                        <a href="settings.php" class="btn btn-secondary btn-sm">View in Settings</a>
                    </div>
                    <div class="table-wrap"><table class="data-table">
                        <thead><tr><th>Timestamp</th><th>Action</th><th>Entity</th><th>Actor</th></tr></thead>
                        <tbody>
                        <?php if (!$recentAudit): ?>
                            <tr><td colspan="4" class="empty-state">No recent activity recorded.</td></tr>
                        <?php else: foreach ($recentAudit as $audit): ?>
                            <tr><td><small><?= pi_datetime($audit['created_at']) ?></small></td><td><strong><?= pi_h(dashboard_audit_action_label((string)$audit['action'])) ?></strong></td><td><span class="status-pill status-other"><?= pi_h(dashboard_audit_entity_label((string)$audit['entity'])) ?></span></td><td><?= pi_h(dashboard_audit_actor_label((string)$audit['actor'])) ?></td></tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>
            <?php endif; ?>
        </div>
    </main>
</div>

<script src="js/dashboard.js" defer></script>
</body>
</html>

