<?php
/**
 * Katunggan Accounting Management System
 * Executive Dashboard
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/revenue_categories.php';

$authUser = auth_require_login($pdo);
auth_require_permission($pdo, 'Dashboard', 'view');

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
$canViewFinancial = auth_user_can($pdo, 'Financial Reports', 'view');
$canViewInventory = auth_user_can($pdo, 'Inventory', 'view');
$canViewPurchases = auth_user_can($pdo, 'Purchase & Payables', 'view');
$canViewPurchaseFinancials = auth_user_can($pdo, 'Financial Reports', 'view');
$canViewShifts = auth_user_can($pdo, 'Daily Sales / Shift Summary', 'view')
    || auth_user_can($pdo, 'Collections & Revenue', 'view');
$canReviewShifts = auth_user_can($pdo, 'Daily Sales / Shift Summary', 'check');
$canViewAudit = auth_user_can($pdo, 'Audit Log', 'view') || auth_user_can($pdo, 'Audit Log', 'view_audit_log');
$canViewExpenseDashboard = $canViewFinancial && auth_user_can($pdo, 'Expenses', 'view');
$isAdmin = strcasecmp((string)($authUser['role'] ?? ''), 'Admin') === 0;
$isManager = auth_user_is_manager($authUser);
$canViewCheckedDailySales = ($isAdmin || $isManager)
    && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'view');

// Operational counts are queried only for roles permitted to see those records.
$submittedShifts = 0;
$myShiftReports = [];
$submittedShiftReports = [];

if ($canViewShifts) {
    $myShiftsStmt = $pdo->prepare(
        "SELECT r.business_date, r.shift, r.status
         FROM daily_sales_reports r
         WHERE r.created_by_user_id = :user_id
           AND (r.status IN ('Open', 'Submitted', 'Submitted for Review', 'Returned for Correction')
                OR (r.status = 'Checked' AND r.verified_by_user_id IS NOT NULL AND r.verified_at IS NOT NULL))
         ORDER BY r.business_date DESC, r.id DESC LIMIT 5"
    );
    $myShiftsStmt->execute([
        ':user_id' => (int)$authUser['id'],
    ]);
    $myShiftReports = $myShiftsStmt->fetchAll(PDO::FETCH_ASSOC);
}

$checkedDailySales = [];
$checkedSalesToday = 0.0;
$selectedPeriodCheckedReports = 0;
$dailySalesRangeError = '';
$dailySalesPeriod = strtolower(trim((string)($_GET['daily_sales_period'] ?? 'weekly')));
if (!in_array($dailySalesPeriod, ['daily', 'weekly', 'monthly'], true)) {
    $dailySalesPeriod = 'weekly';
}
$dailySalesDate = trim((string)($_GET['daily_sales_date'] ?? $today));
$dailySalesWeekDate = trim((string)($_GET['daily_sales_week'] ?? $today));
$dailySalesMonth = trim((string)($_GET['daily_sales_month'] ?? date('Y-m')));
$isValidDashboardDate = static function (string $value): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $parsed !== false && $parsed->format('Y-m-d') === $value;
};
$dailySalesStart = $today;
$dailySalesEnd = $today;
if ($dailySalesPeriod === 'daily') {
    if (!$isValidDashboardDate($dailySalesDate)) {
        $dailySalesRangeError = 'Choose a valid date.';
        $dailySalesDate = $today;
    }
    $dailySalesStart = $dailySalesDate;
    $dailySalesEnd = $dailySalesDate;
} elseif ($dailySalesPeriod === 'weekly') {
    if (!$isValidDashboardDate($dailySalesWeekDate)) {
        $dailySalesRangeError = 'Choose a valid date for the week.';
        $dailySalesWeekDate = $today;
    }
    $dailySalesWeekAnchor = new DateTimeImmutable($dailySalesWeekDate);
    $dailySalesStart = $dailySalesWeekAnchor->modify('-' . ((int)$dailySalesWeekAnchor->format('N') - 1) . ' days')->format('Y-m-d');
    $dailySalesEnd = (new DateTimeImmutable($dailySalesStart))->modify('+6 days')->format('Y-m-d');
} else {
    if (!preg_match('/^\d{4}-\d{2}$/', $dailySalesMonth)) {
        $dailySalesRangeError = 'Choose a valid month.';
        $dailySalesMonth = date('Y-m');
    }
    [$dailySalesYear, $dailySalesMonthNumber] = array_map('intval', explode('-', $dailySalesMonth));
    if (!checkdate($dailySalesMonthNumber, 1, $dailySalesYear)) {
        $dailySalesRangeError = 'Choose a valid month.';
        $dailySalesMonth = date('Y-m');
        [$dailySalesYear, $dailySalesMonthNumber] = array_map('intval', explode('-', $dailySalesMonth));
    }
    $dailySalesStart = sprintf('%04d-%02d-01', $dailySalesYear, $dailySalesMonthNumber);
    $dailySalesEnd = date('Y-m-t', strtotime($dailySalesStart));
}

if ($canViewCheckedDailySales) {
    $dailySalesForDate = $pdo->prepare(
        "SELECT COALESCE(SUM(c.amount), 0) AS total_sales
         FROM daily_sales_reports r
         LEFT JOIN collections c ON c.daily_sales_report_id = r.id AND c.status = 'Posted'
         WHERE r.status = 'Checked' AND r.business_date = ?"
    );
    $dailySalesForDate->execute([$today]);
    $todaySalesRow = $dailySalesForDate->fetch(PDO::FETCH_ASSOC) ?: [];
    $checkedSalesToday = (float)($todaySalesRow['total_sales'] ?? 0);

    $dailySalesRangeStatement = $pdo->prepare(
        "SELECT r.business_date,
                COUNT(DISTINCT r.id) AS checked_reports,
                COALESCE(SUM(c.amount), 0) AS total_sales
         FROM daily_sales_reports r
         LEFT JOIN collections c ON c.daily_sales_report_id = r.id AND c.status = 'Posted'
         WHERE r.status = 'Checked' AND r.business_date BETWEEN ? AND ?
         GROUP BY r.business_date
         ORDER BY r.business_date"
    );
    $dailySalesRangeStatement->execute([$dailySalesStart, $dailySalesEnd]);
    $checkedDailySalesByDate = [];
    foreach ($dailySalesRangeStatement->fetchAll(PDO::FETCH_ASSOC) as $dailySalesRow) {
        $checkedDailySalesByDate[(string)$dailySalesRow['business_date']] = $dailySalesRow;
    }
    $dailySalesCursor = new DateTimeImmutable($dailySalesStart);
    $dailySalesRangeLast = new DateTimeImmutable($dailySalesEnd);
    while ($dailySalesCursor <= $dailySalesRangeLast) {
        $businessDate = $dailySalesCursor->format('Y-m-d');
        $checkedDailySales[] = $checkedDailySalesByDate[$businessDate] ?? [
            'business_date' => $businessDate,
            'checked_reports' => 0,
            'total_sales' => 0.0,
        ];
        $dailySalesCursor = $dailySalesCursor->modify('+1 day');
    }
    foreach ($checkedDailySales as $dailySalesRow) {
        $selectedPeriodCheckedReports += (int)$dailySalesRow['checked_reports'];
    }
}
if ($canReviewShifts) {
    $submittedStmt = $pdo->query(
        "SELECT r.id, r.business_date, r.shift, r.prepared_by, r.status,
                COALESCE(r.cash_handover_amount, (
                    SELECT COALESCE(SUM(c.cash_amount), 0)
                    FROM collections c
                    WHERE c.daily_sales_report_id = r.id AND c.status = 'Posted'
                )) AS cash_amount
         FROM daily_sales_reports r
         WHERE r.status IN ('Submitted for Review', 'Submitted')
           AND EXISTS (SELECT 1 FROM app_users pu JOIN app_roles pr ON pr.id=pu.role_id
                       WHERE (pu.id=r.created_by_user_id
                              OR (r.created_by_user_id IS NULL AND
                                  (pu.username=r.prepared_by OR pu.full_name=r.prepared_by)))
                         AND pr.name IN ('Staff', 'Receptionist', 'Encoder', 'Pantry'))
         ORDER BY r.business_date DESC, r.id DESC
         LIMIT 5"
    );
    $submittedShiftReports = $submittedStmt->fetchAll(PDO::FETCH_ASSOC);
    $submittedShifts = (int)$pdo->query(
        "SELECT COUNT(*) FROM daily_sales_reports r
         WHERE r.status IN ('Submitted for Review', 'Submitted')
           AND EXISTS (SELECT 1 FROM app_users pu JOIN app_roles pr ON pr.id=pu.role_id
                       WHERE (pu.id=r.created_by_user_id
                              OR (r.created_by_user_id IS NULL AND
                                  (pu.username=r.prepared_by OR pu.full_name=r.prepared_by)))
                         AND pr.name IN ('Staff', 'Receptionist', 'Encoder', 'Pantry'))"
    )->fetchColumn();
}

$pendingPos = 0;
if ($canViewPurchases) {
    if (!$canViewPurchaseFinancials) {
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
if ($canViewFinancial) {
    $todayRevStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM collections WHERE transaction_date = ? AND status = 'Posted' AND revenue_category <> 'Guest Deposit' AND (room_transaction_type IS NULL OR room_transaction_type <> 'Guest Deposit')");
    $todayRevStmt->execute([$today]);
    $todayRevenue = (float)$todayRevStmt->fetchColumn();

    $normalizedRevenueCategoryExpr = revenueCategorySqlExpression('cri.category');
    $dashboardRevenueCategoryExpr = "CASE
            WHEN {$normalizedRevenueCategoryExpr} = 'Others' THEN 'Others'
            ELSE COALESCE(NULLIF(TRIM(cri.other_description), ''), {$normalizedRevenueCategoryExpr})
         END";
    $revenueCategoryStmt = $pdo->prepare(
        "SELECT {$dashboardRevenueCategoryExpr} AS category, SUM(cri.amount) AS total
         FROM collection_revenue_items cri
         JOIN collections c ON c.id = cri.collection_id
         WHERE c.status = 'Posted' AND LOWER(TRIM(cri.category)) <> 'guest deposit' AND (c.room_transaction_type IS NULL OR c.room_transaction_type <> 'Guest Deposit') AND c.transaction_date BETWEEN ? AND ?
         GROUP BY {$dashboardRevenueCategoryExpr} ORDER BY total DESC, category"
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
    if (preg_match('/^(.*?)\s*\[(Admin|Manager|Staff|Receptionist|Encoder|Pantry)\]$/i', $actor, $matches)) {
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
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=20261223_01">
    <link rel="stylesheet" href="css/purchases.css?v=<?= filemtime(__DIR__ . '/css/purchases.css') ?>">
    <link rel="stylesheet" href="css/dashboard.css?v=20261227_daily_sales_03">
</head>
<body>

<div class="page-layout">
    <?php require_once __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content">
        <?php require __DIR__ . '/../app/header.php'; ?>
        <header class="page-header">
            <div>
                <h1 class="page-title">Dashboard</h1>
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
            <?php if ($canReviewShifts): ?>
            <a href="#shift-review-queue" class="summary-card">
                <div class="summary-label">Submitted Shifts</div>
                <div class="summary-value"><?= number_format($submittedShifts) ?></div>
                <div class="summary-note">Awaiting review</div>
            </a>
            <?php endif; ?>
            <?php if ($canViewPurchases): ?>
            <a href="purchases.php?tab=pending" class="summary-card">
                <div class="summary-label">Pending Purchase Orders</div>
                <div class="summary-value"><?= number_format($pendingPos) ?></div>
                <div class="summary-note">Awaiting delivery or receipt</div>
            </a>
            <?php endif; ?>
            <?php if ($canViewInventory): ?>
                <a href="#low-stock-panel" class="summary-card">
                    <div class="summary-label">Low Stock Alerts</div>
                    <div class="summary-value"><?= number_format(count($lowStockAlerts)) ?></div>
                </a>
            <?php endif; ?>
        </div>

        <?php if ($canViewCheckedDailySales): ?>
            <?php
            $dailySalesMaximum = 0.0;
            foreach ($checkedDailySales as $dailySalesRow) {
                $dailySalesMaximum = max($dailySalesMaximum, (float)$dailySalesRow['total_sales']);
            }
            $dailySalesPeriodLabel = match ($dailySalesPeriod) {
                'daily' => 'Daily',
                'monthly' => 'Monthly',
                default => 'Weekly',
            };
            ?>
            <section class="panel dashboard-daily-sales" aria-labelledby="dailySalesTitle">
                <div class="panel-header dashboard-daily-sales-header">
                    <div>
                        <h2 class="panel-title" id="dailySalesTitle">Daily Sales Report</h2>
                        <p class="dashboard-daily-sales-subtitle">Posted collection amounts from Checked Shift Reports, grouped by business date.</p>
                    </div>
                    <form method="get" action="index.php" class="dashboard-daily-sales-filter" aria-label="Filter daily sales period">
                        <label for="dailySalesPeriod">View</label>
                        <select id="dailySalesPeriod" name="daily_sales_period" onchange="this.form.submit()">
                            <option value="daily" <?= $dailySalesPeriod === 'daily' ? 'selected' : '' ?>>Daily</option>
                            <option value="weekly" <?= $dailySalesPeriod === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                            <option value="monthly" <?= $dailySalesPeriod === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                        </select>
                        <?php if ($dailySalesPeriod === 'daily'): ?>
                            <label for="dailySalesDate">Date</label>
                            <input type="date" id="dailySalesDate" name="daily_sales_date" value="<?= pi_h($dailySalesDate) ?>" required>
                        <?php elseif ($dailySalesPeriod === 'weekly'): ?>
                            <label for="dailySalesWeek">Week of</label>
                            <input type="date" id="dailySalesWeek" name="daily_sales_week" value="<?= pi_h($dailySalesWeekDate) ?>" required>
                        <?php else: ?>
                            <label for="dailySalesMonth">Month</label>
                            <input type="month" id="dailySalesMonth" name="daily_sales_month" value="<?= pi_h($dailySalesMonth) ?>" required>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                    </form>
                </div>
                <div class="dashboard-daily-sales-body">
                    <?php if ($dailySalesRangeError !== ''): ?>
                        <p class="dashboard-daily-sales-error" role="alert"><?= pi_h($dailySalesRangeError) ?></p>
                    <?php endif; ?>
                    <div class="dashboard-daily-sales-summary">
                        <div class="dashboard-daily-sales-stat">
                            <span>Today's Total Sales</span>
                            <strong><?= pi_money($checkedSalesToday) ?></strong>
                            <small><?= pi_date($today) ?></small>
                        </div>
                        <div class="dashboard-daily-sales-stat">
                            <span>Checked Shift Reports</span>
                            <strong><?= number_format($selectedPeriodCheckedReports) ?></strong>
                            <small><?= pi_h($dailySalesPeriodLabel) ?> selection</small>
                        </div>
                    </div>
                    <div class="dashboard-daily-sales-chart-heading">
                        <strong><?= pi_h($dailySalesPeriodLabel) ?> sales (&#8369;)</strong>
                        <span><?= pi_date($dailySalesStart) ?> &ndash; <?= pi_date($dailySalesEnd) ?></span>
                    </div>
                    <?php if (!$checkedDailySales): ?>
                        <div class="dashboard-daily-sales-empty">No Checked Shift Reports are available for this date range.</div>
                    <?php else: ?>
                        <?php
                        $dailySalesChartWidth = max(260, count($checkedDailySales) * 62 + 70);
                        $dailySalesBarMax = max(1.0, $dailySalesMaximum);
                        ?>
                        <div class="dashboard-daily-sales-chart-scroll" role="img" aria-label="Daily total sales from Checked Shift Reports for the selected business date range">
                            <div class="dashboard-daily-sales-chart" style="min-width: <?= (int)$dailySalesChartWidth ?>px;">
                                <div class="dashboard-daily-sales-y-axis" aria-hidden="true">
                                    <span><?= pi_money($dailySalesMaximum) ?></span>
                                    <span><?= pi_money($dailySalesMaximum / 2) ?></span>
                                    <span><?= pi_money(0) ?></span>
                                </div>
                                <div class="dashboard-daily-sales-plot">
                                    <div class="dashboard-daily-sales-gridlines" aria-hidden="true"><i></i><i></i><i></i></div>
                                    <div class="dashboard-daily-sales-bars">
                                        <?php foreach ($checkedDailySales as $dailySalesRow): ?>
                                            <?php
                                            $dailySalesValue = (float)$dailySalesRow['total_sales'];
                                            $dailySalesBarHeight = $dailySalesMaximum > 0
                                                ? max($dailySalesValue > 0 ? 2 : 0, ($dailySalesValue / $dailySalesBarMax) * 100)
                                                : 0;
                                            $dailySalesDateLabel = date('M j', strtotime((string)$dailySalesRow['business_date']));
                                            ?>
                                            <div class="dashboard-daily-sales-bar-column" title="<?= pi_h(pi_date((string)$dailySalesRow['business_date']) . ': ' . pi_money($dailySalesValue) . ' from ' . (int)$dailySalesRow['checked_reports'] . ' checked shift report(s)') ?>">
                                                <div class="dashboard-daily-sales-bar-area">
                                                    <div class="dashboard-daily-sales-bar" style="height: <?= pi_h((string)min(100, $dailySalesBarHeight)) ?>%;"></div>
                                                </div>
                                                <span class="dashboard-daily-sales-date"><?= pi_h($dailySalesDateLabel) ?></span>
                                                <small><?= number_format((int)$dailySalesRow['checked_reports']) ?> <?= (int)$dailySalesRow['checked_reports'] === 1 ? 'report' : 'reports' ?></small>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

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

            <?php if ($canViewShifts): ?>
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
                                        <td><?= pi_h(match ((string)$report['status']) {
                                            'Submitted for Review' => 'Submitted',
                                            'Returned for Correction' => 'Returned',
                                            default => (string)$report['status'],
                                        }) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($canReviewShifts): ?>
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
                                    <th>Cash Total</th>
                                    <th>Action</th>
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

