<?php
/**
 * Katunggan Accounting Management System
 * Executive Dashboard
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';

$authUser = auth_require_login($pdo);
auth_require_permission($pdo, 'Dashboard', 'view');

$canViewFinancial = auth_user_can($pdo, 'Financial Reports', 'view');
$canViewInventory = auth_user_can($pdo, 'Inventory', 'view');
$canViewPurchases = auth_user_can($pdo, 'Purchase & Payables', 'view');
$canViewPurchaseFinancials = auth_user_can($pdo, 'Financial Reports', 'view');
$summaryTimeZone = app_time_zone($pdo);
$currentDate = new DateTimeImmutable('now', $summaryTimeZone);
$today = $currentDate->format('Y-m-d');
$currentYear = (int)$currentDate->format('Y');
$requestedMonth = trim((string)($_GET['month'] ?? ''));
$requestedYear = trim((string)($_GET['year'] ?? ''));

// Accept existing month=YYYY-MM links as well as the separate month/year controls.
if (preg_match('/^(\d{4})-(\d{2})$/', $requestedMonth, $legacyMonthMatch)) {
    $selectedYear = (int)$legacyMonthMatch[1];
    $selectedMonthNumber = (int)$legacyMonthMatch[2];
} else {
    $selectedYear = preg_match('/^\d{4}$/', $requestedYear) ? (int)$requestedYear : $currentYear;
    $selectedMonthNumber = preg_match('/^\d{1,2}$/', $requestedMonth) ? (int)$requestedMonth : (int)$currentDate->format('n');
}
if ($selectedYear < 1000 || $selectedYear > 9999 || !checkdate($selectedMonthNumber, 1, $selectedYear)) {
    $selectedYear = $currentYear;
    $selectedMonthNumber = (int)$currentDate->format('n');
}
$selectedMonth = sprintf('%04d-%02d', $selectedYear, $selectedMonthNumber);
$monthStartDate = new DateTimeImmutable($selectedMonth . '-01', $summaryTimeZone);
$monthStart = $monthStartDate->format('Y-m-d');
$monthEnd = $monthStartDate->modify('last day of this month')->format('Y-m-d');
$displayMonth = $monthStartDate->format('F Y');

// Offer all years between stored journal activity and the configured current year.
// The year field remains editable, so future periods without transactions remain selectable.
$summaryYearBounds = ['first_date' => null, 'last_date' => null];
if ($canViewFinancial) {
    try {
        $summaryYearBounds = $pdo->query('SELECT MIN(entry_date) AS first_date, MAX(entry_date) AS last_date FROM journal_entries')->fetch(PDO::FETCH_ASSOC) ?: $summaryYearBounds;
    } catch (Throwable $ignored) {
        // The current and requested years remain available if historical data cannot be read.
    }
}
$summaryYears = [$currentYear, $selectedYear];
foreach (['first_date', 'last_date'] as $boundaryKey) {
    $boundaryValue = (string)($summaryYearBounds[$boundaryKey] ?? '');
    if (preg_match('/^(\d{4})-/', $boundaryValue, $boundaryMatch)) {
        $summaryYears[] = (int)$boundaryMatch[1];
    }
}
$summaryFirstYear = min($summaryYears);
$summaryLastYear = max($summaryYears);
$summaryYearOptions = range($summaryFirstYear, $summaryLastYear);
$shiftAccess = auth_shift_access($pdo, $authUser);
$isDesignatedItSuperAdmin = auth_is_it_super_admin($pdo, $authUser);
$showMyShifts = $shiftAccess['prepare'] || $isDesignatedItSuperAdmin;
$canViewExpenseDashboard = $canViewFinancial && auth_user_can($pdo, 'Expenses', 'view');
// Preparers use their existing report scope; the designated IT Super Admin
// sees only summaries created by that account on this dashboard.
$myShiftReports = [];

if ($showMyShifts) {
    if ($isDesignatedItSuperAdmin && !$shiftAccess['prepare']) {
        $myShiftsStmt = $pdo->prepare(
            'SELECT r.business_date, r.shift, r.status
             FROM daily_sales_reports r
             WHERE r.created_by_user_id = ?
             ORDER BY r.business_date DESC, r.id DESC LIMIT 5'
        );
        $myShiftsStmt->execute([(int)$authUser['id']]);
    } else {
        $myShiftsStmt = $pdo->prepare(
            "SELECT r.business_date, r.shift, r.status
             FROM daily_sales_reports r
             WHERE {$shiftAccess['scope']}
             ORDER BY r.business_date DESC, r.id DESC LIMIT 5"
        );
        $myShiftsStmt->execute();
    }
    $myShiftReports = $myShiftsStmt->fetchAll(PDO::FETCH_ASSOC);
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
    $posted = gl_report_entry_sql();
    $revenueFrom = " FROM journal_entry_lines l JOIN journal_entries je ON je.id=l.journal_entry_id
        JOIN chart_of_accounts a ON a.id=l.account_id
        WHERE {$posted} AND a.account_type='Revenue' AND a.report_group='Revenue'";
    $todayRevStmt = $pdo->prepare("SELECT COALESCE(SUM(l.credit_amount-l.debit_amount),0)
        {$revenueFrom} AND je.entry_date=?");
    $todayRevStmt->execute([$today]);
    $todayRevenue = (float)$todayRevStmt->fetchColumn();

    $revenueCategoryStmt = $pdo->prepare("SELECT COALESCE((
            SELECT m.transaction_category FROM accounting_category_mappings m
            WHERE m.module_name='Collections' AND m.account_role='REVENUE'
              AND m.account_id=a.id AND m.is_active=1 ORDER BY m.id LIMIT 1
        ),a.account_name) category,SUM(l.credit_amount-l.debit_amount) total
        {$revenueFrom} AND je.entry_date BETWEEN ? AND ?
        GROUP BY a.id,a.account_name ORDER BY total DESC,category");
    $revenueCategoryStmt->execute([$monthStart, $monthEnd]);
    $revenueByCategory = $revenueCategoryStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($canViewExpenseDashboard) {
        try {
            $expenseCategoryStmt = $pdo->prepare("SELECT a.report_group classification,a.account_name category,
                SUM(l.debit_amount-l.credit_amount) total FROM journal_entries je
                JOIN journal_entry_lines l ON l.journal_entry_id=je.id JOIN chart_of_accounts a ON a.id=l.account_id
                WHERE {$posted} AND a.account_type='Expense' AND a.report_group IN ('COS','OPEX')
                AND je.entry_date BETWEEN ? AND ?
                GROUP BY a.id,a.report_group,a.account_name ORDER BY total DESC,category");
            $expenseCategoryStmt->execute([$monthStart, $monthEnd]);
            $expensesByCategory = $expenseCategoryStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            $expensesChartUnavailable = true;
        }
    }

}

// Low-stock data contains no costs or financial values.
$lowStockAlerts = [];
$lowStockAlertCount = 0;
if ($canViewInventory) {
    $lowStockAlertCount = pi_inventory_metrics($pdo)['low_stock'];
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
            'Entrance' => '#0284C7',           // Sky Blue
            'Transportation' => '#EA580C',     // Vivid Orange
            'Transpo' => '#EA580C',            // Vivid Orange
            'Transpo and Tour' => '#0F766E',   // Deep Teal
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
    $total = round(array_sum(array_column($rows, 'total')), 2);
    $chartScale = array_sum(array_map(static function ($row) {
        return abs((float) ($row['total'] ?? 0));
    }, $rows));

    $slices = [];
    if ($chartScale <= 0) {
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
        $amount = (float) ($row['total'] ?? 0);
        if ($amount == 0) continue;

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

        $percent = ($amount / $chartScale) * 100.0;
        $angleSpan = (abs($amount) / $chartScale) * 360.0;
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

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= app_page_title($pdo, 'Dashboard') ?></title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
    <link rel="stylesheet" href="css/purchases.css?v=<?= filemtime(__DIR__ . '/css/purchases.css') ?>">
    <link rel="stylesheet" href="css/dashboard.css?v=<?= filemtime(__DIR__ . '/css/dashboard.css') ?>">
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
                <div class="summary-label">Today's Posted Revenue</div>
                <div class="summary-value"><?= pi_money($todayRevenue) ?></div>
                <div class="summary-note">Operational collection total &middot; <?= pi_date(date('Y-m-d')) ?></div>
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
                <a href="inventory.php?status=Low+Stock" class="summary-card">
                    <div class="summary-label">Low Stock Alerts</div>
                    <div class="summary-value"><?= number_format($lowStockAlertCount) ?></div>
                </a>
            <?php endif; ?>
        </div>

        <?php if ($canViewFinancial): ?>
        <form method="get" action="index.php" class="dashboard-period-filter" aria-label="Select financial summary month">
            <label for="dashboardMonth">Month:</label>
            <select id="dashboardMonth" name="month" onchange="this.form.submit()">
                <?php for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++): ?>
                    <option value="<?= $monthNumber ?>" <?= $selectedMonthNumber === $monthNumber ? 'selected' : '' ?>><?= pi_h($monthStartDate->setDate($selectedYear, $monthNumber, 1)->format('F')) ?></option>
                <?php endfor; ?>
            </select>
            <label for="dashboardYear">Year:</label>
            <input type="number" id="dashboardYear" name="year" min="1000" max="9999" step="1" list="financialSummaryYears" value="<?= $selectedYear ?>" onchange="this.form.submit()">
            <datalist id="financialSummaryYears">
                <?php foreach ($summaryYearOptions as $yearOption): ?>
                    <option value="<?= $yearOption ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
        </form>
        <div class="dashboard-category-charts">
            <section class="panel dashboard-chart-panel">
                <div class="panel-header">
                    <div class="panel-header-title-group">
                        <h2 class="panel-title">Revenue by Category</h2>
                        <p class="panel-subtitle">Posted revenue &middot; <?= pi_h($displayMonth) ?></p>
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
                        <p class="panel-subtitle">Posted expenses &middot; <?= pi_h($displayMonth) ?></p>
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

            <?php if ($showMyShifts): ?>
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
                                        <td><?= pi_h(shift_display_status($report['status'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>

        </div>
    </main>
</div>

<script src="js/dashboard.js" defer></script>
</body>
</html>

