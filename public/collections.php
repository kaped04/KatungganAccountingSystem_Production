<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/notifications.php';
require_once __DIR__ . '/../app/revenue_categories.php';

$philippineTimezone = new DateTimeZone('Asia/Manila');
$philippineNow = new DateTimeImmutable('now', $philippineTimezone);
$philippineToday = $philippineNow->format('Y-m-d');

$authUser = auth_require_login($pdo);
$isBusinessAdmin = auth_is_designated_business_admin($pdo, $authUser);
$isManager = auth_user_is_manager($authUser);
$isAdmin = strcasecmp((string)($authUser['role'] ?? ''), 'Admin') === 0;
$isManagerOrBusinessAdmin = $isBusinessAdmin || $isManager;
$isShiftReviewer = $isManager || $isAdmin;
$canViewCollections = auth_user_can($pdo, 'Collections & Revenue', 'view');
$canViewShifts = auth_user_can($pdo, 'Daily Sales / Shift Summary', 'view');
if (!$canViewCollections && !$canViewShifts) {
    auth_deny_access($pdo, 'Access denied. You do not have permission to view collections or shift summaries.');
}
$isDailyRegisterPartial = ($_GET['register_partial'] ?? '') === '1';
$isRevenueChartsPartial = ($_GET['revenue_charts_partial'] ?? '') === '1';
if (($isDailyRegisterPartial || $isRevenueChartsPartial) && !$canViewCollections) {
    auth_deny_access($pdo, 'Access denied. You do not have permission to view collections.');
}
if ($isDailyRegisterPartial || $isRevenueChartsPartial) {
    ob_start();
}
$authCsrf = auth_csrf_token();
$ledgerNotice = (string)($_SESSION['collections_ledger_notice'] ?? '');
unset($_SESSION['collections_ledger_notice']);

/**
 * Validate one physical receipt control number.
 *
 * @return array{is_range: bool, numbers: string[], error: ?string}
 */
function parseControlNumberInput(string $input): array
{
    $trimmed = trim($input);
    if ($trimmed === '') {
        return ['is_range' => false, 'numbers' => [], 'error' => 'Control number is required.'];
    }

    if (preg_match('/[,;\/&|\s]/u', $trimmed)) {
        return ['is_range' => false, 'numbers' => [], 'error' => 'Enter only one control number for one receipt.'];
    }

    if (mb_strlen($trimmed, 'UTF-8') > 30) {
        return ['is_range' => false, 'numbers' => [], 'error' => 'Control number cannot exceed 30 characters.'];
    }

    if (preg_match('/[[:cntrl:]]/u', $trimmed)) {
        return ['is_range' => false, 'numbers' => [], 'error' => 'Control number contains unsupported characters.'];
    }

    return ['is_range' => false, 'numbers' => [$trimmed], 'error' => null];
}

if (isset($_GET['action']) && $_GET['action'] === 'check_control_number') {
    if (!$canViewCollections) {
        auth_deny_access($pdo, 'Access denied. You do not have permission to view collections.', true);
    }
    header('Content-Type: application/json; charset=UTF-8');
    $rawInput = trim((string)($_GET['control_number'] ?? ''));
    $controlNumbersJson = trim((string)($_GET['control_numbers'] ?? ''));
    $collectionIdToExclude = filter_var($_GET['collection_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $collectionDate = trim((string)($_GET['date'] ?? ''));

    if (($rawInput === '' && $controlNumbersJson === '') || !validDateValue($collectionDate)) {
        echo json_encode(['exists' => false]);
        exit;
    }

    $numbersToCheck = [];
    if ($controlNumbersJson !== '') {
        $decodedNumbers = json_decode($controlNumbersJson, true);
        if (is_array($decodedNumbers)) {
            $rawList = $decodedNumbers;
        } else {
            $rawList = array_filter(array_map('trim', explode(',', $controlNumbersJson)));
        }
        foreach ($rawList as $rawNumber) {
            $parsed = parseControlNumberInput(trim((string)$rawNumber));
            if ($parsed['error'] !== null) {
                echo json_encode(['exists' => false, 'error' => $parsed['error']]);
                exit;
            }
            $numbersToCheck[] = $parsed['numbers'][0];
        }
    } else {
        $parsedControlNumbers = parseControlNumberInput($rawInput);
        if ($parsedControlNumbers['error'] !== null) {
            echo json_encode(['exists' => false, 'error' => $parsedControlNumbers['error']]);
            exit;
        }
        $numbersToCheck = $parsedControlNumbers['numbers'];
    }

    $numbersToCheck = array_values(array_unique(array_filter($numbersToCheck)));
    if (empty($numbersToCheck)) {
        echo json_encode(['exists' => false]);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($numbersToCheck), '?'));
    $sql = "SELECT c.id, c.control_number, c.transaction_date
             FROM collections c
             WHERE c.transaction_date = ? AND c.control_number IN ($placeholders)";
    $params = array_merge([$collectionDate], $numbersToCheck);

    if ($collectionIdToExclude > 0) {
        $sql .= " AND c.id <> ?";
        $params[] = $collectionIdToExclude;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $duplicateRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $itemSql = "SELECT ri.collection_id AS id, ri.control_number, ri.transaction_date
                FROM collection_revenue_items ri
                WHERE ri.transaction_date = ? AND ri.control_number IN ($placeholders)";
    $itemParams = array_merge([$collectionDate], $numbersToCheck);
    if ($collectionIdToExclude > 0) {
        $itemSql .= " AND ri.collection_id <> ?";
        $itemParams[] = $collectionIdToExclude;
    }
    $itemStmt = $pdo->prepare($itemSql);
    $itemStmt->execute($itemParams);
    $duplicateRows = array_merge($duplicateRows, $itemStmt->fetchAll(PDO::FETCH_ASSOC));

    $duplicatesByNumber = [];
    foreach ($duplicateRows as $duplicateRow) {
        $duplicateNumber = trim((string)($duplicateRow['control_number'] ?? ''));
        if ($duplicateNumber !== '') {
            $duplicatesByNumber[mb_strtolower($duplicateNumber, 'UTF-8')] = $duplicateNumber;
        }
    }
    $duplicateNumbers = array_values($duplicatesByNumber);
    if ($duplicateNumbers) {
        $firstDuplicate = $duplicateNumbers[0];
        $duplicateMessage = count($duplicateNumbers) === 1
            ? "Control number already used. Enter a different number."
            : 'Duplicate control numbers: ' . implode(', ', $duplicateNumbers) . '. Enter different numbers.';
        echo json_encode([
            'exists' => true,
            'duplicate_number' => $firstDuplicate,
            'duplicate_numbers' => $duplicateNumbers,
            'message' => $duplicateMessage,
        ]);
    } else {
        echo json_encode(['exists' => false]);
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'get_deposit_details') {
    if (!$canViewCollections) {
        auth_deny_access($pdo, 'Access denied. You do not have permission to view guest deposit details.', true);
    }
    header('Content-Type: application/json; charset=UTF-8');
    $colId = filter_var($_GET['collection_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $depId = filter_var($_GET['deposit_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $controlNumber = trim((string)($_GET['control_number'] ?? ''));

    $deposit = null;
    if ($depId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id = ? LIMIT 1');
        $stmt->execute([$depId]);
        $deposit = $stmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($colId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE collection_id = ? LIMIT 1');
        $stmt->execute([$colId]);
        $deposit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$deposit && $controlNumber !== '') {
            $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE deposit_number = ? LIMIT 1');
            $stmt->execute([$controlNumber]);
            $deposit = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    } elseif ($controlNumber !== '') {
        $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE deposit_number = ? LIMIT 1');
        $stmt->execute([$controlNumber]);
        $deposit = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if ($deposit && !empty($deposit['collection_id'])) {
        $receiptVisibility = receiptSelectionVisibilityFilter($authUser, $isBusinessAdmin);
        if ($receiptVisibility['sql'] !== '') {
            $visibleDepositStatement = $pdo->prepare(
                'SELECT c.id FROM collections c LEFT JOIN daily_sales_reports r ON r.id=c.daily_sales_report_id WHERE c.id=:deposit_collection_id AND (' . $receiptVisibility['sql'] . ') LIMIT 1'
            );
            $visibleDepositStatement->execute(array_merge(
                [':deposit_collection_id' => (int)$deposit['collection_id']],
                $receiptVisibility['params']
            ));
            if (!$visibleDepositStatement->fetchColumn()) {
                $deposit = null;
            }
        }
    }

    if ($deposit) {
        echo json_encode(['success' => true, 'deposit' => $deposit]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Guest deposit record not found.']);
    }
    exit;
}

$successMessage = '';
$errorMessage = '';
$collections = [];
$shiftReports = [];
$myShiftReports = [];
$otherShiftReports = [];
$transactionsByReport = [];
$unlinkedCollections = [];
$customCategories = [];
$openAddModal = false;
$paperCategories = [
    'Café',
    'Beverage',
    'Pool F&B',
    'Souvenir',
    'Room',
    'Entrance',
    'Tour',
    'Event',
    'Tub',
    'Others'
];
$collectionDepartments = ['Kitchen', 'Bar', 'Housekeeping', 'Maintenance', 'Reception', 'Others'];
$editorRows = [];

$standardCategories = [
    'Café',
    'Beverage',
    'Pool F&B',
    'Souvenir',
    'Room',
    'Entrance',
    'Tour',
    'Event',
    'Tub'
];

$paymentColumns = [
    'cash_amount' => 'Cash',
    'card_amount' => 'Card',
    'online_amount' => 'Online'
];
$entryPaymentColumns = $paymentColumns;

function escapeHtml($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function canonicalCollectionDepartment(string $department): string
{
    return strcasecmp(trim($department), 'Front Desk') === 0 ? 'Reception' : $department;
}

function displayCollectionDepartment(string $department): string
{
    $department = canonicalCollectionDepartment($department);
    return $department === 'Kitchen' ? 'Pantry/Kitchen' : $department;
}

function formatAmount($value)
{
    return "\u{20B1}" . number_format((float) $value, 2);
}

function registerChartScale(array $rows): array
{
    $maxValue = max(array_map('floatval', array_column($rows, 'revenue_total')) ?: [0.0]);
    if ($maxValue <= 0) {
        return ['max_value' => 0.0, 'axis_max' => 1.0, 'ticks' => [0.0, 0.25, 0.5, 0.75, 1.0]];
    }

    $roughStep = $maxValue / 4;
    $magnitude = pow(10, floor(log10($roughStep)));
    $normalizedStep = $roughStep / $magnitude;
    $stepMultiplier = $normalizedStep <= 1
        ? 1
        : ($normalizedStep <= 2 ? 2 : ($normalizedStep <= 2.5 ? 2.5 : ($normalizedStep <= 5 ? 5 : 10)));
    $step = $magnitude * $stepMultiplier;
    $intervalCount = (int)floor($maxValue / $step) + 1;
    $axisMax = $step * $intervalCount;
    $ticks = [];
    for ($index = 0; $index <= $intervalCount; $index++) {
        $ticks[] = $step * $index;
    }

    return ['max_value' => $maxValue, 'axis_max' => $axisMax, 'ticks' => $ticks];
}

function formatRegisterChartValue(float $value): string
{
    $absoluteValue = abs($value);
    if ($absoluteValue >= 1000000000) {
        $scaledValue = $value / 1000000000;
        $suffix = 'b';
    } elseif ($absoluteValue >= 1000000) {
        $scaledValue = $value / 1000000;
        $suffix = 'm';
    } elseif ($absoluteValue >= 1000) {
        $scaledValue = $value / 1000;
        $suffix = 'k';
    } else {
        return "\u{20B1}" . number_format($value, $value === round($value) ? 0 : 2);
    }

    $decimals = abs($scaledValue - round($scaledValue)) < 0.00001 ? 0 : 1;
    return "\u{20B1}" . number_format($scaledValue, $decimals) . $suffix;
}

function renderRegisterRevenueChart(array $rows, string $labelKey, string $title, string $accessibleLabel): string
{
    ob_start();
    ?>
    <section class="register-chart-card">
        <div class="register-chart-heading">
            <h3><?= escapeHtml($title) ?></h3>
        </div>
        <?php if (!$rows): ?>
            <p class="empty-state">No revenue for this selection.</p>
        <?php else: ?>
            <?php $chartScale = registerChartScale($rows); ?>
            <div class="register-column-chart">
                <div class="register-column-axis" aria-hidden="true">
                    <?php foreach (array_reverse($chartScale['ticks']) as $tick): ?>
                        <span><?= escapeHtml(formatRegisterChartValue((float)$tick)) ?></span>
                    <?php endforeach; ?>
                </div>
                <div class="register-column-scroll">
                    <div class="register-column-plot" style="min-width: max(100%, <?= count($rows) * 72 ?>px);">
                        <div class="register-column-area">
                            <?php foreach ($chartScale['ticks'] as $tick): ?>
                                <?php $tickPosition = 100 - ($tick / $chartScale['axis_max'] * 100); ?>
                                <span class="register-column-gridline" style="top: <?= number_format($tickPosition, 2, '.', '') ?>%" aria-hidden="true"></span>
                            <?php endforeach; ?>
                            <div class="register-column-bars" role="list" aria-label="<?= escapeHtml($accessibleLabel) ?>"
                                style="grid-template-columns: repeat(<?= count($rows) ?>, minmax(64px, 1fr));">
                                <?php foreach ($rows as $row): ?>
                                    <?php
                                    $label = (string)($row[$labelKey] ?? '');
                                    $revenue = (float)$row['revenue_total'];
                                    $barHeight = min(100, max(0, $revenue / $chartScale['axis_max'] * 100));
                                    ?>
                                    <div class="register-column-item" role="listitem"
                                        aria-label="<?= escapeHtml($label . ': ' . formatAmount($revenue)) ?>">
                                        <strong class="register-column-value"
                                            style="bottom: calc(<?= number_format($barHeight, 2, '.', '') ?>% + 5px);"
                                            title="<?= escapeHtml(formatAmount($revenue)) ?>">
                                            <?= escapeHtml(formatRegisterChartValue($revenue)) ?>
                                        </strong>
                                        <span class="register-column-fill"
                                            style="height: <?= number_format($barHeight, 2, '.', '') ?>%;"
                                            aria-hidden="true"></span>
                                        <span class="register-column-label" title="<?= escapeHtml($label) ?>">
                                            <?= escapeHtml($label) ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </section>
    <?php
    return (string)ob_get_clean();
}

function validDateValue($date)
{
    if (!is_string($date) || $date === '') {
        return false;
    }

    $parsed = DateTime::createFromFormat('!Y-m-d', $date);

    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function isDuplicateReceiptNumberException(PDOException $exception): bool
{
    return (int)($exception->errorInfo[1] ?? 0) === 1062
        && preg_match(
            '/uq_(?:collections_date_control_number|cri_date_control_number|cri_report_control_number)/i',
            $exception->getMessage(),
        ) === 1;
}

function shiftReportIsOwnedByUser(array $report, array $user): bool
{
    $creatorId = (int)($report['created_by_user_id'] ?? 0);
    return $creatorId > 0 && $creatorId === (int)($user['id'] ?? 0);
}

function shiftReportVisibilityFilter(array $authUser, bool $isBusinessAdmin = false): array
{
    if (!auth_is_staff_role_name((string)($authUser['role'] ?? ''))) {
        return ['sql' => '1 = 1', 'params' => []];
    }

    return [
        'sql' => "(r.status NOT IN ('Open', 'Returned for Correction') OR r.created_by_user_id = :shift_report_owner_id)",
        'params' => [':shift_report_owner_id' => (int)($authUser['id'] ?? 0)],
    ];
}

function receiptSelectionVisibilityFilter(array $authUser, bool $isBusinessAdmin = false): array
{
    if (!auth_is_staff_role_name((string)($authUser['role'] ?? ''))) {
        return ['sql' => '1 = 1', 'params' => []];
    }

    return [
        'sql' => "(r.id IS NULL OR r.status NOT IN ('Open', 'Returned for Correction') OR r.created_by_user_id = :receipt_report_owner_id)",
        'params' => [':receipt_report_owner_id' => (int)($authUser['id'] ?? 0)],
    ];
}

function displayShiftReportStatus(string $status, string $role): string
{
    if ($status === 'Submitted for Review') {
        return 'Submitted';
    }
    if ($status === 'Returned for Correction') {
        return 'Returned';
    }
    if ($status === 'Cash Received') {
        return 'Checked';
    }
    return $status;
}

function collectionsAuditShiftWorkflow(PDO $pdo, array $user, int $reportId, string $action, array $details): void
{
    $statement = $pdo->prepare("
        INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
        VALUES (:user_id, :actor, :action, 'daily_sales_reports', :record_id, :details, NOW())
    ");
    $statement->execute([
        ':user_id' => (int)$user['id'],
        ':actor' => substr((string)$user['name'] . ' [' . (string)$user['role'] . ']', 0, 100),
        ':action' => substr($action, 0, 80),
        ':record_id' => $reportId,
        ':details' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);
}

/** Post collection journals after the report has reached its authorized review state. */
function collectionsPostCheckedReportDrafts(PDO $pdo, int $reportId, array $user): array
{
    $report = $pdo->prepare('SELECT status FROM daily_sales_reports WHERE id = ? FOR UPDATE');
    $report->execute([$reportId]);
    $reportStatus = $report->fetchColumn();
    if ($reportStatus !== 'Checked') {
        throw new RuntimeException('Collection journals can only be auto-posted after the shift report is checked.');
    }

    $drafts = $pdo->prepare("
        SELECT je.id
        FROM journal_entries je
        JOIN collections c ON c.id = je.source_id
        WHERE je.source_table = 'collections'
          AND je.status = 'Draft'
          AND c.daily_sales_report_id = ?
          AND c.status = 'Posted'
        ORDER BY je.id
        FOR UPDATE
    ");
    $drafts->execute([$reportId]);
    $posted = 0;
    $issues = [];

    foreach ($drafts->fetchAll(PDO::FETCH_COLUMN) as $draftId) {
        $entryId = (int)$draftId;
        $issue = gl_try_auto_post_source($pdo, $entryId, $user, false);
        if ($issue !== null) {
            $issues[] = 'Entry ' . $entryId . ': ' . $issue;
        } else {
            $posted++;
        }
    }

    return ['posted' => $posted, 'issues' => $issues];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['action'] ?? '') === 'receipt_selection_data') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!$canViewCollections) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have permission to view collections.']);
        exit;
    }

    $dateFilter = trim((string)($_GET['date'] ?? ''));
    $shiftFilter = trim((string)($_GET['shift'] ?? ''));
    $controlSearch = trim((string)($_GET['control_number'] ?? ''));
    if (($dateFilter !== '' && !validDateValue($dateFilter)) ||
        ($shiftFilter !== '' && !in_array($shiftFilter, ['Opening', 'Closing'], true)) ||
        strlen($controlSearch) > 50
    ) {
        http_response_code(400);
        echo json_encode(['error' => 'One or more receipt filters are invalid.']);
        exit;
    }

    $where = ["c.status = 'Posted'"];
    $params = [];
    if ($dateFilter !== '') {
        $where[] = 'c.transaction_date = :receipt_date';
        $params[':receipt_date'] = $dateFilter;
    }
    if ($shiftFilter !== '') {
        $where[] = 'r.shift = :receipt_shift';
        $params[':receipt_shift'] = $shiftFilter;
    }
    if ($controlSearch !== '') {
        $where[] = 'c.control_number LIKE :receipt_control_search';
        $params[':receipt_control_search'] = '%' . $controlSearch . '%';
    }

    $visibilityFilter = receiptSelectionVisibilityFilter($authUser, $isBusinessAdmin);
    if ($visibilityFilter['sql'] !== '') {
        $where[] = $visibilityFilter['sql'];
        $params += $visibilityFilter['params'];
    }
    $whereSql = implode(' AND ', $where);

    try {
        $summaryStatement = $pdo->prepare(
            "SELECT COUNT(*) AS matching_count, COALESCE(SUM(c.amount), 0.00) AS matching_total
             FROM collections c
             LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
             WHERE {$whereSql}"
        );
        $summaryStatement->execute($params);
        $summary = $summaryStatement->fetch(PDO::FETCH_ASSOC);

        $receiptItemCategoryExpr = revenueCategorySqlExpression('cri.category');
        $receiptLegacyCategoryExpr = revenueCategorySqlExpression('c.revenue_category');
        $receiptsStatement = $pdo->prepare(
            "SELECT c.id,
                    c.control_number,
                    c.transaction_date AS receipt_date,
                    r.shift,
                    (
                            SELECT GROUP_CONCAT(
                                DISTINCT CASE
                                    WHEN cri.category = 'Others'
                                         AND NULLIF(TRIM(cri.other_description), '') IS NOT NULL
                                    THEN CONCAT('Others: ', cri.other_description)
                                    ELSE {$receiptItemCategoryExpr}
                                END
                                ORDER BY cri.category
                                SEPARATOR ', '
                            )
                            FROM collection_revenue_items cri
                            WHERE cri.collection_id = c.id
                        ),
                        {$receiptLegacyCategoryExpr}
                    ) AS revenue_categories,
                    c.amount
             FROM collections c
             LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
             WHERE {$whereSql}
             ORDER BY c.transaction_date DESC, c.id DESC"
        );
        $receiptsStatement->execute($params);

        $receipts = [];
        foreach ($receiptsStatement->fetchAll(PDO::FETCH_ASSOC) as $receipt) {
            $receipts[] = [
                'id' => (int)$receipt['id'],
                'control_number' => (string)$receipt['control_number'],
                'date' => (string)$receipt['receipt_date'],
                'shift' => (string)($receipt['shift'] ?? ''),
                'department' => null,
                'revenue_categories' => (string)($receipt['revenue_categories'] ?? ''),
                'amount' => number_format((float)$receipt['amount'], 2, '.', ''),
            ];
        }

        echo json_encode([
            'matching_count' => (int)($summary['matching_count'] ?? 0),
            'matching_total' => number_format((float)($summary['matching_total'] ?? 0), 2, '.', ''),
            'receipts' => $receipts,
        ]);
    } catch (PDOException $exception) {
        error_log('Receipt selection query failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to load receipt selection data.']);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'receipt_selection_totals') {
    auth_verify_csrf();
    header('Content-Type: application/json; charset=UTF-8');
    if (!$canViewCollections) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have permission to view collections.']);
        exit;
    }

    $requestedIds = json_decode((string)($_POST['receipt_ids'] ?? ''), true);
    if (!is_array($requestedIds)) {
        http_response_code(400);
        echo json_encode(['error' => 'The selected receipt list is invalid.']);
        exit;
    }
    $selectedIdSet = [];
    foreach ($requestedIds as $requestedId) {
        $validId = filter_var($requestedId, FILTER_VALIDATE_INT);
        if ($validId === false || $validId < 1) {
            http_response_code(400);
            echo json_encode(['error' => 'The selected receipt list is invalid.']);
            exit;
        }
        $selectedIdSet[$validId] = true;
    }
    $selectedIds = array_keys($selectedIdSet);
    if ($selectedIds === []) {
        echo json_encode(['selected_count' => 0, 'selected_total' => '0.00', 'valid_ids' => []]);
        exit;
    }

    $idPlaceholders = [];
    $idParams = [];
    foreach ($selectedIds as $index => $selectedId) {
        $placeholder = ':receipt_id_' . $index;
        $idPlaceholders[] = $placeholder;
        $idParams[$placeholder] = $selectedId;
    }
    $where = [
        "c.status = 'Posted'",
        'c.id IN (' . implode(',', $idPlaceholders) . ')',
    ];
    $visibilityFilter = receiptSelectionVisibilityFilter($authUser, $isBusinessAdmin);
    if ($visibilityFilter['sql'] !== '') {
        $where[] = $visibilityFilter['sql'];
        $idParams += $visibilityFilter['params'];
    }
    $whereSql = implode(' AND ', $where);

    try {
        $validIdsStatement = $pdo->prepare(
            "SELECT c.id
             FROM collections c
             LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
             WHERE {$whereSql}"
        );
        $validIdsStatement->execute($idParams);
        $validIds = array_map('intval', $validIdsStatement->fetchAll(PDO::FETCH_COLUMN));

        if ($validIds === []) {
            echo json_encode(['selected_count' => 0, 'selected_total' => '0.00', 'valid_ids' => []]);
            exit;
        }

        $summaryStatement = $pdo->prepare(
            "SELECT COUNT(*) AS selected_count, COALESCE(SUM(c.amount), 0.00) AS selected_total
             FROM collections c
             LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
             WHERE {$whereSql}"
        );
        $summaryStatement->execute($idParams);
        $summary = $summaryStatement->fetch(PDO::FETCH_ASSOC);

        echo json_encode([
            'selected_count' => (int)($summary['selected_count'] ?? 0),
            'selected_total' => number_format((float)($summary['selected_total'] ?? 0), 2, '.', ''),
            'valid_ids' => $validIds,
        ]);
    } catch (PDOException $exception) {
        error_log('Selected receipt total query failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to calculate the selected receipt total.']);
    }
    exit;
}

$reportId = filter_input(
    $_SERVER['REQUEST_METHOD'] === 'POST' ? INPUT_POST : INPUT_GET,
    'report_id',
    FILTER_VALIDATE_INT
);
$editingCollectionId = filter_input(INPUT_GET, 'collection_id', FILTER_VALIDATE_INT);

if (!$reportId || $reportId < 1) {
    $reportId = null;
}
if (!$editingCollectionId || $editingCollectionId < 1) {
    $editingCollectionId = null;
}

$currentReport = null;

try {
    if ($reportId !== null) {
        $reportStatement = $pdo->prepare(
            "SELECT id, business_date, shift, prepared_by, created_by_user_id, submitted_at, checked_by,
                    verified_by_user_id, verified_at, cash_received_by, cash_received_at,
                    cash_handover_amount, remarks, status
             FROM daily_sales_reports
             WHERE id = :id
             LIMIT 1"
        );

        $reportStatement->execute([':id' => $reportId]);
        $currentReport = $reportStatement->fetch(PDO::FETCH_ASSOC);

        if (!$currentReport) {
            http_response_code(404);
            exit('The selected Daily Sales Report could not be found.');
        }
        $reportVisibility = shiftReportVisibilityFilter($authUser, $isBusinessAdmin);
        if ($reportVisibility['sql'] !== '') {
            $visibleReportStatement = $pdo->prepare(
                'SELECT r.id FROM daily_sales_reports r WHERE r.id = :visible_report_id AND (' . $reportVisibility['sql'] . ') LIMIT 1'
            );
            $visibleReportStatement->execute(array_merge(
                [':visible_report_id' => $reportId],
                $reportVisibility['params']
            ));
            if (!$visibleReportStatement->fetchColumn()) {
                http_response_code(404);
                exit('The selected Daily Sales Report could not be found.');
            }
        }
    }

    if (isset($_GET['edit']) && $_GET['edit'] === '1') {
        auth_require_permission($pdo, 'Collections & Revenue', 'edit');
        auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'edit');
        $isStaffReturnedReport = $currentReport !== null
            && $currentReport['status'] === 'Returned for Correction'
            && auth_is_staff_role_name((string)$authUser['role'])
            && shiftReportIsOwnedByUser($currentReport, $authUser);
        $canEditOwnOpenReport = $currentReport !== null
            && auth_is_staff_or_manager_role_name((string)$authUser['role'])
            && shiftReportIsOwnedByUser($currentReport, $authUser)
            && $currentReport['status'] === 'Open';
        if (!$canEditOwnOpenReport && !$isStaffReturnedReport) {
            http_response_code(409);
            exit('Only an Open shift report or your returned report can be edited.');
        }
        if ($editingCollectionId !== null) {
            $editCollectionStatement = $pdo->prepare(
                "SELECT id
                 FROM collections
                 WHERE id = :collection_id
                   AND daily_sales_report_id = :report_id
                   AND status = 'Posted'
                 LIMIT 1"
            );
            $editCollectionStatement->execute([
                ':collection_id' => $editingCollectionId,
                ':report_id' => $reportId,
            ]);
            if (!$editCollectionStatement->fetchColumn()) {
                http_response_code(404);
                exit('The selected receipt could not be found in this report.');
            }
        }
    }
    if (isset($_GET['add']) && $_GET['add'] === '1') {
        auth_require_permission($pdo, 'Collections & Revenue', 'add');
        if (!$isBusinessAdmin) {
            auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'add');
        }
    }

    $categoryStatement = $pdo->query(
        "SELECT DISTINCT revenue_category
         FROM collections
         WHERE revenue_category IS NOT NULL
           AND revenue_category <> ''
         ORDER BY revenue_category"
    );

    $savedCategories = $categoryStatement->fetchAll(PDO::FETCH_COLUMN);

    $legacyCategoryStatement = $pdo->query(
        "SELECT DISTINCT other_revenue_description
         FROM collections
         WHERE other_revenue_description IS NOT NULL
           AND other_revenue_description <> ''
         ORDER BY other_revenue_description"
    );

    $legacyCategories = $legacyCategoryStatement->fetchAll(PDO::FETCH_COLUMN);

    $excludedCategories = array_map('strtolower', $standardCategories);
    $excludedCategories = array_merge($excludedCategories, ['food', 'cafe', 'tab']);
    $excludedCategories[] = 'transpo';
    $excludedCategories[] = 'others';

    $customCategories = array_values(array_unique(array_filter(
        array_merge($savedCategories, $legacyCategories),
        function ($category) use ($excludedCategories) {
            $normalizedCategory = canonicalRevenueCategory(trim((string)$category));
            $normalizedKey = function_exists('mb_strtolower')
                ? mb_strtolower($normalizedCategory, 'UTF-8')
                : strtolower($normalizedCategory);
            return !in_array(
                $normalizedKey,
                $excludedCategories,
                true
            );
        }
    )));
} catch (PDOException $exception) {
    error_log('Collections initialization failed: ' . $exception->getMessage());
    $errorMessage = 'Unable to load revenue information.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    auth_verify_csrf();
    $postedAction = (string)($_POST['action'] ?? '');
    if ($postedAction === 'save_report') {
        $postedReportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
        if ($postedReportId && $isBusinessAdmin) {
            $checkReport = $pdo->prepare('SELECT prepared_by FROM daily_sales_reports WHERE id = ?');
            $checkReport->execute([$postedReportId]);
            $prepBy = (string)$checkReport->fetchColumn();
            if ($prepBy !== '' && $prepBy !== (string)$authUser['username']) {
                http_response_code(403);
                exit('Administrators cannot edit shift reports prepared by Staff. Reports must be prepared by Staff and checked by Manager.');
            }
        }
        $mode = $postedReportId ? 'edit' : 'add';
        auth_require_permission($pdo, 'Collections & Revenue', $mode);
        if (!$isBusinessAdmin) {
            if (!auth_is_staff_or_manager_role_name((string)$authUser['role'])) {
                http_response_code(403);
                exit('Only Staff and Managers can create or edit shift reports.');
            }
            auth_require_permission($pdo, 'Daily Sales / Shift Summary', $mode);
        }
    } elseif ($postedAction === 'create_shift') {
        auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'add');
        auth_require_permission($pdo, 'Collections & Revenue', 'add');
    } elseif ($postedAction === 'add_transaction') {
        if (!auth_is_staff_or_manager_role_name((string)$authUser['role'])) {
            http_response_code(403);
            exit('Only Staff and Managers can add collections to shift reports.');
        }
        auth_require_permission($pdo, 'Collections & Revenue', 'add');
        auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'edit');
    } elseif ($postedAction === 'submit_shift') {
        if (!auth_is_staff_role_name((string)$authUser['role'])) {
            http_response_code(403);
            exit('Only Staff may submit their shift summaries to the Manager.');
        }
        auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'submit');
    } elseif ($postedAction === 'submit_manager_shift') {
        if (!$isManager) {
            http_response_code(403);
            exit('Only a Manager can submit their own shift summary.');
        }
        auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'submit');
    } elseif ($postedAction === 'check_shift') {
        if (!$isShiftReviewer) {
            http_response_code(403);
            exit('Only an Admin or Manager can check open or submitted shift reports.');
        }
    } elseif ($postedAction === 'return_shift') {
        if (!$isShiftReviewer) {
            http_response_code(403);
            exit('Only an Admin or Manager can return open or submitted shift reports.');
        }
    } elseif ($postedAction === 'confirm_cash') {
        if (!$isManager) {
            http_response_code(403);
            exit('Only a Manager can record cash receipt for a checked shift report.');
        }
        auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'check');
    } elseif (in_array($postedAction, ['gd_service_earned', 'gd_cancel', 'gd_request_refund', 'gd_review_refund', 'gd_disburse_refund'], true)) {
        // Authorized within specific action blocks
    } elseif ($postedAction === 'mark_notifications_read') {
        if (isset($pdo) && $pdo instanceof PDO) {
            $headerUserRole = $_SESSION['user_role'] ?? null;
            $headerUserId = (int)($_SESSION['user_id'] ?? 0);
            notifications_mark_all_read($pdo, $headerUserRole, $headerUserId);
        }
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'collections.php'));
        exit;
    } else {
        http_response_code(400);
        exit('Unsupported collections action.');
    }
}

if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' &&
    in_array((string)($_POST['action'] ?? ''), ['submit_shift', 'submit_manager_shift', 'check_shift', 'return_shift', 'confirm_cash'], true)
) {
    $action = (string)$_POST['action'];
    $reportIdForAction = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$reportIdForAction || $reportIdForAction < 1) {
        http_response_code(400);
        exit('A valid shift report is required.');
    }
    if ($action === 'submit_shift' && !auth_is_staff_role_name((string)$authUser['role'])) {
        http_response_code(403);
        exit('Only Staff may submit their shift summaries to the Manager.');
    }
    if ($action === 'submit_manager_shift' && !$isManager) {
        http_response_code(403);
        exit('Only a Manager can submit their own shift summary.');
    }
    if (in_array($action, ['check_shift', 'return_shift'], true) && !$isShiftReviewer) {
        http_response_code(403);
        exit('Only an Admin or Manager can check or return open or submitted shift reports.');
    }
    if ($action === 'confirm_cash' && !$isManager) {
        http_response_code(403);
        exit('Only a Manager can record cash receipt for a checked shift report.');
    }

    $returnReason = trim((string)($_POST['return_reason'] ?? ''));
    if ($action === 'return_shift' && $returnReason === '') {
        http_response_code(400);
        exit('Enter a reason before returning the report.');
    }

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id, status, business_date, shift, prepared_by, created_by_user_id, checked_by, verified_by_user_id, verified_at, cash_received_by, cash_received_at, cash_handover_amount, remarks FROM daily_sales_reports WHERE id = ? FOR UPDATE');
        $lock->execute([$reportIdForAction]);
        $report = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$report) {
            throw new RuntimeException('The shift report could not be found.');
        }
        if (in_array($action, ['submit_shift', 'submit_manager_shift'], true) && !shiftReportIsOwnedByUser($report, $authUser)) {
            throw new RuntimeException('You can only submit your own shift reports.');
        }

        $preparerRole = null;
        if (in_array($action, ['check_shift', 'return_shift'], true) && $isShiftReviewer) {
            $preparerRoleStatement = $pdo->prepare("
                SELECT r.name
                FROM app_users u
                JOIN app_roles r ON r.id = u.role_id
                WHERE u.id = ?
                   OR u.username = ?
                   OR u.full_name = ?
                ORDER BY (u.id = ?) DESC
                LIMIT 1
            ");
            $preparerRoleStatement->execute([
                (int)($report['created_by_user_id'] ?? 0),
                (string)$report['prepared_by'],
                (string)$report['prepared_by'],
                (int)($report['created_by_user_id'] ?? 0),
            ]);
            $preparerRole = (string)$preparerRoleStatement->fetchColumn();
            if ($action === 'return_shift' && !$isAdmin && !auth_is_staff_role_name($preparerRole)) {
                throw new RuntimeException('Managers may return only Staff shift summaries for correction.');
            }
            if (
                $action === 'check_shift'
                && !$isAdmin
                && !auth_is_staff_role_name($preparerRole)
                && !(strcasecmp($preparerRole, 'Manager') === 0
                    && shiftReportIsOwnedByUser($report, $authUser))
            ) {
                throw new RuntimeException('Managers may verify Staff reports or finalize only their own shift summary.');
            }
        }

        // Look up prepared_by staff user id for direct notification
        $staffUserId = !empty($report['created_by_user_id'])
            ? (int)$report['created_by_user_id']
            : null;

        // Calculate shift total cash collections for cash handover
        $cashSumStmt = $pdo->prepare("SELECT COALESCE(SUM(cash_amount), 0) FROM collections WHERE daily_sales_report_id = ? AND status = 'Posted'");
        $cashSumStmt->execute([$reportIdForAction]);
        $shiftCashAmount = (float)$cashSumStmt->fetchColumn();

        if (in_array($action, ['submit_shift', 'submit_manager_shift'], true)) {
            if (!in_array($report['status'], ['Open', 'Returned for Correction'], true)) {
                throw new RuntimeException('Only an Open or returned shift report can be submitted.');
            }
            if ($action === 'submit_manager_shift' && $report['status'] !== 'Open') {
                throw new RuntimeException('Only an Open shift summary can be submitted for manager finalization.');
            }
            $wasReturned = $report['status'] === 'Returned for Correction'
                || strpos((string)($report['remarks'] ?? ''), '[Returned by ') !== false;
            $update = $pdo->prepare("UPDATE daily_sales_reports SET status='Submitted', submitted_at=NOW(), checked_by=NULL, verified_by_user_id=NULL, verified_at=NULL WHERE id=? AND status=?");
            $update->execute([$reportIdForAction, $report['status']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('The shift report could not be submitted. Reload and try again.');
            $isManagerSubmission = $action === 'submit_manager_shift';
            collectionsAuditShiftWorkflow(
                $pdo,
                $authUser,
                $reportIdForAction,
                $isManagerSubmission
                    ? 'Submit Manager Shift for Finalization'
                    : ($wasReturned ? 'Resubmit Shift Report for Manager Review' : 'Submit Shift Report'),
                [
                    'submitted_by' => $authUser['name'],
                    'submitted_by_username' => $authUser['username'],
                    'submitted_at' => date('Y-m-d H:i:s'),
                    'status' => 'Submitted',
                ]
            );

            $submissionActorRole = (string)($authUser['role'] ?? 'Staff');
            notifications_create_for_authorized_users(
                $pdo,
                'Daily Sales / Shift Summary',
                'view',
                ['Admin', 'Manager'],
                [],
                [(int)$authUser['id']],
                $isManagerSubmission
                    ? 'Manager Shift Summary Submitted for Finalization'
                    : ($wasReturned ? 'Shift Summary Resubmitted for Review' : 'New Shift Summary Submitted'),
                "{$submissionActorRole} {$authUser['name']} submitted the {$report['shift']} Shift Summary for {$report['business_date']} (Cash: ₱" . number_format($shiftCashAmount, 2) . "). Please review and accept the report.",
                "collections.php?report_id={$reportIdForAction}"
            );
        } elseif ($action === 'check_shift') {
            if (!in_array($report['status'], ['Open', 'Submitted for Review', 'Submitted'], true)) {
                throw new RuntimeException('Only an Open or submitted shift report can be checked.');
            }
            $update = $pdo->prepare("UPDATE daily_sales_reports SET status='Checked', checked_by=?, verified_by_user_id=?, verified_at=NOW(), cash_handover_amount=? WHERE id=? AND status=?");
            $update->execute([$authUser['name'], (int)$authUser['id'], $shiftCashAmount, $reportIdForAction, $report['status']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('The shift summary was already handled. Reload the report.');
            $isManagerOwnReport = strcasecmp($preparerRole ?? '', 'Manager') === 0
                && shiftReportIsOwnedByUser($report, $authUser);
            collectionsAuditShiftWorkflow($pdo, $authUser, $reportIdForAction, $isManagerOwnReport ? 'Finalize Manager Shift Summary' : 'Verify Staff Shift Summary', [
                'reviewed_by' => $authUser['name'],
                'verified_by' => $authUser['username'],
                'verified_at' => date('Y-m-d H:i:s'),
                'cash_amount' => $shiftCashAmount,
                'status' => 'Checked',
            ]);

            $verifierRole = (string)($authUser['role'] ?? 'Manager');
            $verificationTitle = $isManagerOwnReport ? 'Manager Shift Summary Finalized' : 'Staff Shift Summary Verified';
            $verificationMessage = $isManagerOwnReport
                ? "{$verifierRole} {$authUser['name']} finalized their {$report['shift']} Shift Summary for {$report['business_date']}."
                : "{$verifierRole} {$authUser['name']} verified the {$report['shift']} Shift Summary for {$report['business_date']}.";
            notifications_create_for_authorized_users(
                $pdo,
                'Daily Sales / Shift Summary',
                'view',
                [strcasecmp($verifierRole, 'Admin') === 0 ? 'Manager' : 'Admin'],
                $staffUserId ? [$staffUserId] : [],
                [(int)$authUser['id']],
                $verificationTitle,
                $verificationMessage,
                "collections.php?report_id={$reportIdForAction}"
            );

            $postingResult = collectionsPostCheckedReportDrafts($pdo, $reportIdForAction, $authUser);
            if ($postingResult['issues']) {
                $_SESSION['collections_ledger_notice'] = 'Shift verified. Some General Ledger drafts need attention: ' . implode(' | ', array_slice($postingResult['issues'], 0, 3));
            } elseif ($postingResult['posted'] > 0) {
                $_SESSION['collections_ledger_notice'] = 'Shift verified. General Ledger updated..';
            }
        } elseif ($action === 'confirm_cash') {
            $verifierRoleStatement = $pdo->prepare("SELECT verifier_role.name FROM app_users verifier_user JOIN app_roles verifier_role ON verifier_role.id=verifier_user.role_id WHERE verifier_user.id=? LIMIT 1");
            $verifierRoleStatement->execute([(int)($report['verified_by_user_id'] ?? 0)]);
            if ($report['status'] !== 'Checked' || empty($report['verified_at']) || strcasecmp((string)$verifierRoleStatement->fetchColumn(), 'Manager') !== 0) {
                throw new RuntimeException('Cash can only be recorded separately for a shift verified by a Manager.');
            }
            $update = $pdo->prepare("UPDATE daily_sales_reports SET cash_received_by=?, cash_handover_amount=?, cash_received_at=NOW() WHERE id=? AND status='Checked' AND cash_received_at IS NULL");
            $update->execute([$authUser['name'], $shiftCashAmount, $reportIdForAction]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Cash receipt was already recorded. Reload the report.');
            collectionsAuditShiftWorkflow($pdo, $authUser, $reportIdForAction, 'Record Shift Cash Receipt', [
                'received_by' => $authUser['name'],
                'received_at' => date('Y-m-d H:i:s'),
                'cash_amount' => $shiftCashAmount,
                'checked_by' => $report['checked_by'],
                'verified_by_user_id' => $report['verified_by_user_id'],
                'status' => 'Checked',
            ]);

            notifications_create_for_authorized_users(
                $pdo,
                'Daily Sales / Shift Summary',
                'view',
                ['Admin'],
                $staffUserId ? [$staffUserId] : [],
                [(int)$authUser['id']],
                'Cash Handover Received',
                "{$authUser['name']} recorded receipt of cash for the {$report['shift']} Shift on {$report['business_date']}.",
                "collections.php?report_id={$reportIdForAction}"
            );
        } else {
            // return_shift
            if (!in_array($report['status'], ['Open', 'Submitted for Review', 'Submitted'], true)) {
                throw new RuntimeException('Only an Open or submitted shift report can be returned.');
            }
            $auditReason = mb_substr($returnReason, 0, 1000);
            $updatedRemarks = trim((string)($report['remarks'] ?? ''));
            $returnNote = '[Returned by ' . $authUser['name'] . ': ' . $auditReason . ']';
            $updatedRemarks = $updatedRemarks === '' ? $returnNote : $updatedRemarks . "\n" . $returnNote;
            $update = $pdo->prepare("UPDATE daily_sales_reports SET status='Returned for Correction', checked_by=NULL, verified_by_user_id=NULL, verified_at=NULL, remarks=? WHERE id=? AND status=?");
            $update->execute([$updatedRemarks, $reportIdForAction, $report['status']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('The shift report could not be returned. Reload and try again.');
            collectionsAuditShiftWorkflow($pdo, $authUser, $reportIdForAction, 'Return Shift Report', [
                'returned_by' => $authUser['username'],
                'returned_at' => date('Y-m-d H:i:s'),
                'reason' => $auditReason,
                'status' => 'Returned for Correction',
            ]);

            notifications_create_for_authorized_users(
                $pdo,
                'Daily Sales / Shift Summary',
                'view',
                [],
                $staffUserId ? [$staffUserId] : [],
                [(int)$authUser['id']],
                'Shift Summary Returned for Correction',
                "{$authUser['role']} {$authUser['name']} returned your {$report['shift']} Shift Summary for {$report['business_date']}: {$auditReason}",
                "collections.php?report_id={$reportIdForAction}"
            );
        }

        $pdo->commit();
        $redirectParam = match($action) {
            'submit_shift' => '&submitted=1',
            'submit_manager_shift' => '&manager_submitted=1',
            'check_shift' => '&accepted=1',
            'confirm_cash' => '&confirmed=1',
            'return_shift' => '&returned=1',
            default => ''
        };
        header('Location: collections.php?report_id=' . (int)$reportIdForAction . $redirectParam);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['collections_action_error'] = $exception instanceof RuntimeException ? $exception->getMessage() : 'Unable to update the shift report.';
        header('Location: collections.php?report_id=' . (int)$reportIdForAction . '&action_failed=1');
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| GUEST DEPOSITS AND REFUND LIFECYCLE ACTIONS
|--------------------------------------------------------------------------
*/
if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' &&
    in_array((string)($_POST['action'] ?? ''), ['gd_service_earned', 'gd_cancel', 'gd_request_refund', 'gd_review_refund', 'gd_disburse_refund'], true)
) {
    $gdAction = (string)$_POST['action'];
    $postedReportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
    $depId = filter_var($_POST['deposit_id'] ?? null, FILTER_VALIDATE_INT);

    try {
        if (!$depId || $depId < 1) throw new RuntimeException('A valid guest deposit record is required.');

        if ($gdAction === 'gd_service_earned') {
            auth_require_permission($pdo, 'Collections & Revenue', 'edit');
            $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id = ? FOR UPDATE');
            $stmt->execute([$depId]);
            $dep = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dep) throw new RuntimeException('Guest deposit record not found.');
            if ($dep['status'] !== 'Active Deposit') throw new RuntimeException('Only an Active Deposit can be marked as Service Earned.');

            $earnedInput = filter_var($_POST['earned_amount'] ?? 0, FILTER_VALIDATE_FLOAT);
            $maxEarnable = round((float)$dep['amount_received'] - (float)$dep['refund_actual_amount'], 2);
            if (!$earnedInput || $earnedInput <= 0 || $earnedInput > $maxEarnable) {
                $earnedAmount = $maxEarnable;
            } else {
                $earnedAmount = round((float)$earnedInput, 2);
            }

            $pdo->beginTransaction();
            $newStatus = ($earnedAmount >= $maxEarnable) ? 'Earned' : 'Active Deposit';
            $upd = $pdo->prepare("UPDATE guest_deposits SET status = ?, service_earned_date = CURDATE(), service_earned_by = ? WHERE id = ?");
            $upd->execute([$newStatus, $authUser['name'], $depId]);

            $sourceKey = 'guest_deposit_earned:' . $depId . ':' . number_format($earnedAmount, 2, '.', '');
            $jeDraft = gl_create_source_draft($pdo, 'guest_deposits', $depId, date('Y-m-d'), 'Service Earned · Deposit ' . $dep['deposit_number'] . ' applied to Room Revenue', $authUser, $sourceKey);
            gl_try_auto_post_source($pdo, $jeDraft, $authUser);
            $pdo->commit();

            $_SESSION['collections_success_notice'] = 'Accommodation service delivered. ₱' . number_format($earnedAmount, 2) . ' of deposit ' . $dep['deposit_number'] . ' recognized as earned Room Revenue.';
        } elseif ($gdAction === 'gd_cancel') {
            auth_require_permission($pdo, 'Collections & Revenue', 'edit');
            $reason = trim((string)($_POST['cancellation_reason'] ?? ''));
            if ($reason === '') throw new RuntimeException('Cancellation reason is required.');
            $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id = ? FOR UPDATE');
            $stmt->execute([$depId]);
            $dep = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dep) throw new RuntimeException('Guest deposit record not found.');
            if ($dep['status'] !== 'Active Deposit') throw new RuntimeException('Only an Active Deposit can be cancelled.');

            $pdo->beginTransaction();
            $upd = $pdo->prepare("UPDATE guest_deposits SET status = 'Cancelled', cancellation_date = CURDATE(), cancelled_by = ?, cancellation_reason = ?, retained_amount = amount_received WHERE id = ?");
            $upd->execute([$authUser['name'], $reason, $depId]);
            $pdo->commit();

            $_SESSION['collections_success_notice'] = 'Reservation cancelled. Retained ₱' . number_format((float)$dep['amount_received'], 2) . ' under default non-refundable policy.';
        } elseif ($gdAction === 'gd_request_refund') {
            auth_require_permission($pdo, 'Collections & Revenue', 'add');
            $category = trim((string)($_POST['refund_category'] ?? ''));
            $reqAmount = filter_var($_POST['requested_amount'] ?? 0, FILTER_VALIDATE_FLOAT);
            $reason = trim((string)($_POST['refund_reason'] ?? ''));
            $notes = trim((string)($_POST['supporting_notes'] ?? ''));

            $allowedCats = [
                'Severe Weather / Resort Closure',
                'Medical Emergency',
                'Government Travel Ban / Natural Calamity',
                'Resort Operational Disruption',
                'Authorized Management Discretion'
            ];
            if (!in_array($category, $allowedCats, true)) throw new RuntimeException('Select a valid refund exception category.');
            if (!$reqAmount || $reqAmount <= 0) throw new RuntimeException('Requested refund amount must be greater than zero.');
            if ($reason === '') throw new RuntimeException('Refund reason is required.');

            $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id = ? FOR UPDATE');
            $stmt->execute([$depId]);
            $dep = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dep) throw new RuntimeException('Guest deposit not found.');

            $maxRefundable = (float)$dep['amount_received'] - (float)$dep['refund_actual_amount'];
            if ($reqAmount > $maxRefundable) throw new RuntimeException('Requested amount (₱' . number_format($reqAmount, 2) . ') exceeds available deposit balance (₱' . number_format($maxRefundable, 2) . ').');

            $pdo->beginTransaction();
            $upd = $pdo->prepare("
                UPDATE guest_deposits 
                SET refund_status = 'Pending Review',
                    refund_exception_category = ?,
                    refund_requested_amount = ?,
                    refund_reason = ?,
                    refund_supporting_notes = ?,
                    refund_requested_by = ?,
                    refund_requested_at = NOW()
                WHERE id = ?
            ");
            $upd->execute([$category, $reqAmount, $reason, $notes, $authUser['name'], $depId]);

            notifications_create($pdo, 'Manager', null, 'New Refund Exception Request', "Staff {$authUser['name']} requested a ₱" . number_format($reqAmount, 2) . " refund exception for Deposit {$dep['deposit_number']} ({$category}).", 'collections.php');
            notifications_create($pdo, 'Admin', null, 'New Refund Exception Request', "Staff {$authUser['name']} requested a ₱" . number_format($reqAmount, 2) . " refund exception for Deposit {$dep['deposit_number']} ({$category}).", 'collections.php');
            $pdo->commit();

            $_SESSION['collections_success_notice'] = 'Refund exception request submitted for Deposit ' . $dep['deposit_number'] . '. Awaiting Manager/Admin review.';
        } elseif ($gdAction === 'gd_review_refund') {
            if (!auth_user_can($pdo, 'Collections & Revenue', 'approve_refund') && !auth_user_can($pdo, 'Guest Deposits', 'approve_refund')) {
                http_response_code(403);
                exit('You do not have permission to review and approve refund exceptions.');
            }
            $decision = trim((string)($_POST['decision'] ?? ''));
            $reviewNotes = trim((string)($_POST['review_notes'] ?? ''));

            $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id = ? FOR UPDATE');
            $stmt->execute([$depId]);
            $dep = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dep) throw new RuntimeException('Guest deposit not found.');
            if ($dep['refund_status'] !== 'Pending Review') throw new RuntimeException('This refund request is not pending review.');

            $pdo->beginTransaction();
            if ($decision === 'Approve') {
                $approvedAmount = filter_var($_POST['approved_amount'] ?? $dep['refund_requested_amount'], FILTER_VALIDATE_FLOAT);
                $maxRefundable = (float)$dep['amount_received'] - (float)$dep['refund_actual_amount'];
                if (!$approvedAmount || $approvedAmount <= 0 || $approvedAmount > $maxRefundable) {
                    throw new RuntimeException('Approved amount must be between ₱0.01 and ₱' . number_format($maxRefundable, 2) . '.');
                }
                $upd = $pdo->prepare("
                    UPDATE guest_deposits
                    SET refund_status = 'Approved',
                        refund_approved_amount = ?,
                        refund_reviewed_by = ?,
                        refund_reviewed_at = NOW(),
                        refund_review_notes = ?
                    WHERE id = ?
                ");
                $upd->execute([$approvedAmount, $authUser['name'], $reviewNotes, $depId]);
                $pdo->commit();
                $_SESSION['collections_success_notice'] = 'Refund exception approved for ₱' . number_format($approvedAmount, 2) . '. Cash payout can now be disbursed.';
            } else {
                if ($reviewNotes === '') throw new RuntimeException('Rejection reason/notes are required.');
                $upd = $pdo->prepare("
                    UPDATE guest_deposits
                    SET refund_status = 'Rejected',
                        refund_approved_amount = 0.00,
                        refund_reviewed_by = ?,
                        refund_reviewed_at = NOW(),
                        refund_review_notes = ?
                    WHERE id = ?
                ");
                $upd->execute([$authUser['name'], $reviewNotes, $depId]);
                $pdo->commit();
                $_SESSION['collections_success_notice'] = 'Refund exception request rejected. Standard non-refundable policy remains in effect.';
            }
        } elseif ($gdAction === 'gd_disburse_refund') {
            if (!auth_user_can($pdo, 'Guest Deposits', 'record_payment')) {
                http_response_code(403);
                exit('You do not have permission to record and disburse refund payouts.');
            }
            $payoutAmount = filter_var($_POST['payout_amount'] ?? 0, FILTER_VALIDATE_FLOAT);
            $payoutMethod = trim((string)($_POST['payout_method'] ?? 'Cash'));
            $payoutRef = trim((string)($_POST['payout_reference'] ?? ''));

            $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id = ? FOR UPDATE');
            $stmt->execute([$depId]);
            $dep = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dep) throw new RuntimeException('Guest deposit not found.');
            if ($dep['refund_status'] !== 'Approved' && !($dep['refund_status'] === 'Partially Refunded' && (float)$dep['refund_approved_amount'] > (float)$dep['refund_actual_amount'])) {
                throw new RuntimeException('A refund must be Approved before payment can be disbursed.');
            }

            $maxDisbursable = (float)$dep['refund_approved_amount'] - (float)$dep['refund_actual_amount'];
            if ($payoutAmount <= 0 || $payoutAmount > $maxDisbursable) {
                throw new RuntimeException('Payout amount (₱' . number_format($payoutAmount, 2) . ') cannot exceed the approved remaining refund (₱' . number_format($maxDisbursable, 2) . ').');
            }

            $pdo->beginTransaction();
            $newActual = (float)$dep['refund_actual_amount'] + $payoutAmount;
            $isFull = ($newActual >= (float)$dep['amount_received']);

            $upd = $pdo->prepare("
                UPDATE guest_deposits
                SET refund_actual_amount = ?,
                    refund_status = ?,
                    status = CASE WHEN ? = 1 THEN 'Refunded' ELSE status END,
                    refund_paid_at = NOW(),
                    refund_paid_by = ?,
                    refund_payment_method = ?,
                    refund_payment_reference = ?
                WHERE id = ?
            ");
            $upd->execute([
                $newActual,
                $isFull ? 'Fully Refunded' : 'Partially Refunded',
                $isFull ? 1 : 0,
                $authUser['name'],
                $payoutMethod,
                $payoutRef,
                $depId
            ]);

            $sourceKey = 'guest_deposit_refund:' . $depId . ':' . number_format($payoutAmount, 2, '.', '');
            $jeDraft = gl_create_source_draft($pdo, 'guest_deposits', $depId, date('Y-m-d'), 'Deposit Refund · ' . $dep['deposit_number'] . ' · ' . $dep['guest_name'], $authUser, $sourceKey);
            gl_try_auto_post_source($pdo, $jeDraft, $authUser);
            $pdo->commit();

            $_SESSION['collections_success_notice'] = 'Refund payout of ₱' . number_format($payoutAmount, 2) . ' disbursed via ' . $payoutMethod . ' and recorded in General Ledger.';
        }

        header('Location: collections.php' . ($postedReportId ? '?report_id=' . (int)$postedReportId : ''));
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['collections_action_error'] = $exception instanceof RuntimeException ? $exception->getMessage() : 'Unable to complete guest deposit action.';
        header('Location: collections.php' . ($postedReportId ? '?report_id=' . (int)$postedReportId : ''));
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| SAVE A CATEGORY-ROW DAILY COLLECTIONS REPORT
|--------------------------------------------------------------------------
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'save_report'
) {
    $openAddModal = true;
    $businessDate = trim($_POST['business_date'] ?? '');
    $shift = trim($_POST['shift'] ?? '');
    $department = null;
    $controlNumberInput = trim((string)($_POST['control_number_input'] ?? ''));
    $submittedReceipts = $_POST['receipts'] ?? null;
    $submittedRows = $_POST['rows'] ?? null;

    // Support backward compatibility for legacy rows
    if ($submittedReceipts === null && is_array($submittedRows)) {
        $submittedReceipts = [];
        foreach ($submittedRows as $row) {
            if (!is_array($row)) continue;
            $ctrl = trim((string)($row['control_number'] ?? ''));
            $cat = trim((string)($row['category'] ?? ''));
            $cat = canonicalRevenueCategory($cat);
            $cash = trim((string)($row['cash_amount'] ?? '0'));
            $card = trim((string)($row['card_amount'] ?? '0'));
            $online = trim((string)($row['online_amount'] ?? '0'));
            $rem = trim((string)($row['remarks'] ?? ''));
            $tot = (float)$cash + (float)$card + (float)$online;
            if ($ctrl === '' && $cat === '' && $tot <= 0) continue;
            $submittedReceipts[] = [
                'control_number' => $ctrl,
                'items' => [
                    [
                        'category' => $cat,
                        'other_revenue_description' => trim((string)($row['other_revenue_description'] ?? '')),
                        'amount' => (string)$tot,
                    ]
                ],
                'cash_amount' => $cash,
                'card_amount' => $card,
                'online_amount' => $online,
                'remarks' => $rem,
            ];
        }
    }

    if (!is_array($submittedReceipts)) {
        $submittedReceipts = [];
        $errorMessage = 'The submitted receipt data is invalid.';
    }

    if ($errorMessage === '' && count($submittedReceipts) !== 1) {
        $errorMessage = 'Save one shift report entry at a time.';
    }

    if ($errorMessage === '' && !validDateValue($businessDate)) {
        $errorMessage = 'Please select a valid business date.';
    } elseif ($errorMessage === '' && !in_array($shift, ['Opening', 'Closing'], true)) {
        $errorMessage = 'Please select Opening or Closing.';
    }

    $normalizedReceipts = [];
    $seenControlNumbers = [];
    $allowedCategories = $paperCategories;

    foreach ($submittedReceipts as $recIndex => $recData) {
        if (!is_array($recData)) {
            $errorMessage = 'One or more receipt records are invalid.';
            break;
        }

        $controlNumber = trim((string)($recData['control_number'] ?? ''));
        $items = $recData['items'] ?? [];
        $remarks = trim((string)($recData['remarks'] ?? ''));
        if (strlen($remarks) > 1000) {
            $errorMessage = "Remarks cannot exceed 1,000 characters.";
            break;
        }

        // Validate category items
        if (!is_array($items) || empty($items)) {
            $errorMessage = 'Add at least one revenue category.';
            break;
        }

        $normalizedItems = [];
        $receiptTotal = 0.00;

        foreach ($items as $itemIndex => $itemInput) {
            if (!is_array($itemInput)) continue;
            $cat = trim((string)($itemInput['category'] ?? ''));
            $cat = canonicalRevenueCategory($cat);
            $otherDesc = trim((string)($itemInput['other_revenue_description'] ?? ''));
            $itemAmtStr = trim((string)($itemInput['amount'] ?? ''));
            $itemControlNumber = trim((string)($itemInput['control_number'] ?? ''));
            if ($itemControlNumber === '' && count($items) === 1) {
                $itemControlNumber = $controlNumber !== '' ? $controlNumber : $controlNumberInput;
            }

            if ($cat === '' && $itemAmtStr === '' && $itemControlNumber === '') {
                continue; // skip blank category lines
            }

            if ($cat === '') {
                $errorMessage = 'Please choose a revenue category for every category row.';
                break 2;
            }
            $itemControlValidation = parseControlNumberInput($itemControlNumber);
            if ($itemControlValidation['error'] !== null) {
                $errorMessage = $itemControlValidation['error'];
                break 2;
            }
            if (mb_strlen($itemControlNumber, 'UTF-8') > 30) {
                $errorMessage = 'Control number cannot exceed 30 characters.';
                break 2;
            }
            $itemControlKey = mb_strtolower($itemControlNumber, 'UTF-8');
            if (isset($seenControlNumbers[$itemControlKey])) {
                $errorMessage = "Control number \"{$itemControlNumber}\" is duplicated in this submission.";
                break 2;
            }
            $seenControlNumbers[$itemControlKey] = $itemControlNumber;
            if (!in_array($cat, $allowedCategories, true) && $cat !== 'Guest Deposit') {
                $errorMessage = "Invalid revenue category \"{$cat}\" in Receipt {$controlNumber}.";
                break 2;
            }
            if ($cat === 'Others' && $otherDesc === '') {
                $errorMessage = "Enter a description for the Others category in Receipt {$controlNumber}.";
                break 2;
            }
            if (strlen($otherDesc) > 255) {
                $errorMessage = "Other category description exceeds allowed length in Receipt {$controlNumber}.";
                break 2;
            }
            if ($cat === 'Others' && in_array(strtolower($otherDesc), array_map('strtolower', $standardCategories), true)) {
                $errorMessage = "That is already a standard category. Use its dedicated option instead (Receipt {$controlNumber}).";
                break 2;
            }

            if ($itemAmtStr === '') {
                $errorMessage = "Enter an amount for the {$cat} revenue category.";
                break 2;
            }

            if (
                !is_numeric($itemAmtStr) ||
                !is_finite((float)$itemAmtStr) ||
                (float)$itemAmtStr < 0 ||
                preg_match('/^\d+(?:\.\d{1,2})?$/', $itemAmtStr) !== 1 ||
                (float)$itemAmtStr > 9999999999.99
            ) {
                $errorMessage = "Category amounts in Receipt {$controlNumber} must be non-negative numbers with up to 2 decimal places.";
                break 2;
            }

            $itemAmt = round((float)$itemAmtStr, 2);
            $paymentInput = $itemInput['payments'] ?? null;
            $itemPayments = [];
            $itemPaymentTotal = 0.00;

            if (is_array($paymentInput)) {
                foreach (['Cash', 'Card', 'Online'] as $paymentMethod) {
                    $paymentRaw = trim((string)($paymentInput[$paymentMethod] ?? '0'));
                    if ($paymentRaw === '') $paymentRaw = '0';
                    if (
                        !is_numeric($paymentRaw) ||
                        !is_finite((float)$paymentRaw) ||
                        (float)$paymentRaw < 0 ||
                        preg_match('/^\d+(?:\.\d{1,2})?$/', $paymentRaw) !== 1 ||
                        (float)$paymentRaw > 9999999999.99
                    ) {
                        $errorMessage = "Payment allocations for {$cat} in Receipt {$controlNumber} must be non-negative with up to 2 decimal places.";
                        break 2;
                    }
                    $paymentAmount = round((float)$paymentRaw, 2);
                    $itemPayments[$paymentMethod] = $paymentAmount;
                    $itemPaymentTotal = round($itemPaymentTotal + $paymentAmount, 2);
                }
            } else {
                // Compatibility for legacy callers: accept one category only and derive its allocation from the old receipt-level fields.
                $legacyCash = round((float)($recData['cash_amount'] ?? 0), 2);
                $legacyCard = round((float)($recData['card_amount'] ?? 0), 2);
                $legacyOnline = round((float)($recData['online_amount'] ?? 0), 2);
                $legacyPaymentTotal = round($legacyCash + $legacyCard + $legacyOnline, 2);
                if (count($items) !== 1 || abs($legacyPaymentTotal - $itemAmt) > 0.009) {
                    $errorMessage = "Receipt {$controlNumber}: add payment allocations to every revenue category.";
                    break 2;
                }
                $itemPayments = [
                    'Cash' => $legacyCash,
                    'Card' => $legacyCard,
                    'Online' => $legacyOnline,
                ];
                $itemPaymentTotal = round(array_sum($itemPayments), 2);
            }

            if (abs($itemPaymentTotal - $itemAmt) > 0.009) {
                $errorMessage = "Receipt {$controlNumber}: payment allocations for {$cat} (₱" . number_format($itemPaymentTotal, 2) . ") must equal the category amount (₱" . number_format($itemAmt, 2) . ').';
                break 2;
            }

            $receiptTotal += $itemAmt;
            $normalizedItems[] = [
                'control_number' => $itemControlNumber,
                'category' => $cat,
                'other_description' => $cat === 'Others' ? $otherDesc : null,
                'amount' => $itemAmt,
                'payments' => $itemPayments,
            ];
        }

        if (empty($normalizedItems)) {
            $errorMessage = 'Enter at least one valid category, amount, and control number.';
            break;
        }

        $controlNumber = (string)$normalizedItems[0]['control_number'];

        $receiptTotal = round($receiptTotal, 2);
        if ($receiptTotal < 0 || $receiptTotal > 9999999999.99) {
            $errorMessage = "Receipt {$controlNumber} total must be non-negative.";
            break;
        }

        // Derive receipt totals from the per-category allocations.
        $cash = 0.00;
        $card = 0.00;
        $online = 0.00;
        foreach ($normalizedItems as $normalizedItem) {
            $cash = round($cash + (float)$normalizedItem['payments']['Cash'], 2);
            $card = round($card + (float)$normalizedItem['payments']['Card'], 2);
            $online = round($online + (float)$normalizedItem['payments']['Online'], 2);
        }
        $paymentTotal = round($cash + $card + $online, 2);

        if (abs($paymentTotal - $receiptTotal) > 0.009) {
            $errorMessage = "Receipt {$controlNumber}: total payment allocations (₱" . number_format($paymentTotal, 2) . ") must equal the transaction total (₱" . number_format($receiptTotal, 2) . ').';
            break;
        }

        $pm = 'Multiple';
        $positiveMethods = array_values(array_filter([
            'Cash' => $cash,
            'Card' => $card,
            'Online' => $online,
        ], static fn($amount) => $amount > 0));
        if (count($positiveMethods) === 1) {
            $pm = array_search($positiveMethods[0], [
                'Cash' => $cash,
                'Card' => $card,
                'Online' => $online,
            ], true) ?: 'Multiple';
        }

        $normalizedReceipts[] = [
            'control_number' => $controlNumber,
            'department' => $department,
            'items' => $normalizedItems,
            'total' => $receiptTotal,
            'cash_amount' => $cash,
            'card_amount' => $card,
            'online_amount' => $online,
            'payment_method' => $pm,
            'remarks' => $remarks !== '' ? $remarks : null,
        ];
    }

    if ($errorMessage === '' && empty($normalizedReceipts)) {
        $errorMessage = 'Enter at least one valid receipt before saving.';
    }

    if ($errorMessage === '') {
        try {
            $pdo->beginTransaction();

            if ($currentReport === null) {
                if ($isBusinessAdmin) {
                    $createReport = $pdo->prepare(
                        'INSERT INTO daily_sales_reports (business_date, shift, prepared_by, created_by_user_id, checked_by, cash_received_by, cash_received_at, remarks, status)
                         VALUES (:business_date, :shift, :prepared_by, :created_by_user_id, :checked_by, :cash_received_by, NOW(), NULL, :status)'
                    );
                    $createReport->execute([
                        ':business_date' => $businessDate,
                        ':shift' => $shift,
                        ':prepared_by' => $authUser['username'],
                        ':created_by_user_id' => (int)$authUser['id'],
                        ':checked_by' => 'Administrator (' . $authUser['name'] . ')',
                        ':cash_received_by' => $authUser['name'],
                        ':status' => 'Checked'
                    ]);
                    $savedReportId = (int) $pdo->lastInsertId();
                } else {
                    $createReport = $pdo->prepare(
                        'INSERT INTO daily_sales_reports (business_date, shift, prepared_by, created_by_user_id, remarks, status)
                         VALUES (:business_date, :shift, :prepared_by, :created_by_user_id, NULL, \'Open\')'
                    );
                    $createReport->execute([
                        ':business_date' => $businessDate,
                        ':shift' => $shift,
                        ':prepared_by' => $authUser['username'],
                        ':created_by_user_id' => (int)$authUser['id'],
                    ]);
                    $savedReportId = (int) $pdo->lastInsertId();
                }
            } else {
                $lockReport = $pdo->prepare(
                    'SELECT business_date, shift, status, prepared_by, created_by_user_id
                     FROM daily_sales_reports
                     WHERE id = :id
                     FOR UPDATE'
                );
                $lockReport->execute([':id' => $reportId]);
                $lockedReport = $lockReport->fetch(PDO::FETCH_ASSOC);

                if (!$lockedReport) {
                    throw new RuntimeException('Report could not be found.');
                }
                if ($isBusinessAdmin && !shiftReportIsOwnedByUser($lockedReport, $authUser)) {
                    throw new RuntimeException('Administrators cannot edit shift reports prepared by Staff.');
                }
                $isStaffCorrectionOwner = $lockedReport['status'] === 'Returned for Correction'
                    && auth_is_staff_role_name((string)$authUser['role'])
                    && shiftReportIsOwnedByUser($lockedReport, $authUser);
                if (
                    auth_is_staff_or_manager_role_name((string)$authUser['role'])
                    && !shiftReportIsOwnedByUser($lockedReport, $authUser)
                ) {
                    throw new RuntimeException('You can only edit your own shift reports.');
                }
                if (!$isBusinessAdmin && $lockedReport['status'] !== 'Open' && !$isStaffCorrectionOwner) {
                    throw new RuntimeException('Only Open reports or your returned report can be edited.');
                }
                $businessDate = $lockedReport['business_date'];
                if ($shift !== $lockedReport['shift']) {
                    $updateReportShift = $pdo->prepare(
                        'UPDATE daily_sales_reports SET shift = :shift WHERE id = :id AND status = :status'
                    );
                    $updateReportShift->execute([
                        ':shift' => $shift,
                        ':id' => $reportId,
                        ':status' => $lockedReport['status'],
                    ]);
                    if ($updateReportShift->rowCount() !== 1) {
                        throw new RuntimeException('The shift could not be updated. Reload the report and try again.');
                    }
                }
                $savedReportId = (int) $reportId;
            }

            $findDuplicateControl = $pdo->prepare(
                'SELECT id FROM collections
                 WHERE transaction_date = :receipt_date
                   AND control_number = :cn
                   AND id <> :ex_id
                 LIMIT 1'
            );
            $findDuplicateCategoryControl = $pdo->prepare(
                'SELECT collection_id FROM collection_revenue_items
                 WHERE transaction_date = :receipt_date
                   AND control_number = :cn
                   AND collection_id <> :ex_id
                 LIMIT 1'
            );

            // Map existing collections for this report by control number
            $existingCollectionsStmt = $pdo->prepare(
                'SELECT id, control_number FROM collections WHERE daily_sales_report_id = ?'
            );
            $existingCollectionsStmt->execute([$savedReportId]);
            $existingByControl = [];
            foreach ($existingCollectionsStmt->fetchAll(PDO::FETCH_ASSOC) as $ec) {
                $existingByControl[$ec['control_number']] = (int)$ec['id'];
            }

            $insertCollection = $pdo->prepare("
                INSERT INTO collections (
                    daily_sales_report_id, transaction_date, department, control_number, batch_reference,
                    revenue_category, other_revenue_description, amount,
                    cash_amount, card_amount, online_amount,
                    payment_method, remarks, entered_by, status
                ) VALUES (
                    :report_id, :transaction_date, :department, :control_number, :batch_reference,
                    :revenue_category, :other_description, :amount,
                    :cash_amount, :card_amount, :online_amount,
                    :payment_method, :remarks, :entered_by, 'Posted'
                )
            ");

            $updateCollection = $pdo->prepare("
                UPDATE collections
                SET transaction_date = :transaction_date,
                    department = :department,
                    control_number = :control_number,
                    batch_reference = COALESCE(:batch_reference, batch_reference),
                    revenue_category = :revenue_category,
                    other_revenue_description = :other_description,
                    amount = :amount,
                    cash_amount = :cash_amount,
                    card_amount = :card_amount,
                    online_amount = :online_amount,
                    payment_method = :payment_method,
                    remarks = :remarks,
                    entered_by = :entered_by
                WHERE id = :id AND daily_sales_report_id = :report_id
            ");

            $insertRevenueItem = $pdo->prepare("
                INSERT INTO collection_revenue_items (
                    collection_id, transaction_date, control_number, category, other_description, amount
                ) VALUES (
                    :col_id, :transaction_date, :control_number, :category, :other_desc, :amount
                )
            ");

            $deleteRevenueItems = $pdo->prepare("
                DELETE FROM collection_revenue_items WHERE collection_id = :col_id
            ");

            $updateJournalDraft = $pdo->prepare("
                UPDATE journal_entries
                SET entry_date = :entry_date, description = :description
                WHERE source_table = 'collections' AND source_id = :source_id AND status = 'Draft'
            ");
            $findPostedJournal = $pdo->prepare("
                SELECT id
                FROM journal_entries
                WHERE source_table = 'collections' AND source_id = ? AND status = 'Posted'
                LIMIT 1
                FOR UPDATE
            ");

            $ledgerDraftCreated = false;
            $hasBalanceDue = false;

            foreach ($normalizedReceipts as $rec) {
                if (round($rec['total'] - $rec['cash_amount'] - $rec['card_amount'] - $rec['online_amount'], 2) > 0) {
                    $hasBalanceDue = true;
                }
                $ctrl = $rec['control_number'];
                $existingId = $existingByControl[$ctrl] ?? 0;

                $findDuplicateControl->execute([
                    ':receipt_date' => $businessDate,
                    ':cn' => $ctrl,
                    ':ex_id' => $existingId,
                ]);
                if ($findDuplicateControl->fetchColumn()) {
                    throw new RuntimeException("Control number \"{$ctrl}\" is already used on {$businessDate}. Enter a different control number for this date.");
                }
                foreach ($rec['items'] as $categoryItem) {
                    $categoryControl = (string)$categoryItem['control_number'];
                    $findDuplicateControl->execute([
                        ':receipt_date' => $businessDate,
                        ':cn' => $categoryControl,
                        ':ex_id' => $existingId,
                    ]);
                    if ($findDuplicateControl->fetchColumn()) {
                        throw new RuntimeException("Control number \"{$categoryControl}\" is already used on {$businessDate}. Enter a different control number for this category.");
                    }
                    $findDuplicateCategoryControl->execute([
                        ':receipt_date' => $businessDate,
                        ':cn' => $categoryControl,
                        ':ex_id' => $existingId,
                    ]);
                    if ($findDuplicateCategoryControl->fetchColumn()) {
                        throw new RuntimeException("Control number \"{$categoryControl}\" is already used on {$businessDate}. Enter a different control number for this category.");
                    }
                }

                $primaryCat = count($rec['items']) === 1 ? $rec['items'][0]['category'] : 'Multiple';
                $primaryDesc = (count($rec['items']) === 1 && $rec['items'][0]['category'] === 'Others')
                    ? $rec['items'][0]['other_description']
                    : (count($rec['items']) > 1 ? implode(', ', array_unique(array_column($rec['items'], 'category'))) : null);

                $params = [
                    ':report_id' => $savedReportId,
                    ':transaction_date' => $businessDate,
                    ':department' => $rec['department'],
                    ':control_number' => $ctrl,
                    ':batch_reference' => null,
                    ':revenue_category' => $primaryCat,
                    ':other_description' => $primaryDesc,
                    ':amount' => number_format($rec['total'], 2, '.', ''),
                    ':cash_amount' => number_format($rec['cash_amount'], 2, '.', ''),
                    ':card_amount' => number_format($rec['card_amount'], 2, '.', ''),
                    ':online_amount' => number_format($rec['online_amount'], 2, '.', ''),
                    ':payment_method' => $rec['payment_method'],
                    ':remarks' => $rec['remarks'],
                    ':entered_by' => mb_substr($authUser['name'], 0, 50),
                ];

                $draftLabel = 'Collection ' . $ctrl . ' · ' . $primaryCat;

                if ($existingId > 0) {
                    $findPostedJournal->execute([$existingId]);
                    if ($findPostedJournal->fetchColumn()) {
                        throw new RuntimeException('This receipt already has a posted General Ledger entry and cannot be edited. Record a correcting transaction instead.');
                    }
                    $updateParams = $params;
                    $updateParams[':id'] = $existingId;
                    $updateCollection->execute($updateParams);
                    $targetColId = $existingId;

                    $updateJournalDraft->execute([
                        ':entry_date' => $businessDate,
                        ':description' => mb_substr($draftLabel, 0, 500),
                        ':source_id' => $existingId
                    ]);

                    $deleteRevenueItems->execute([':col_id' => $targetColId]);
                } else {
                    $insertCollection->execute($params);
                    $targetColId = (int)$pdo->lastInsertId();
                    gl_create_source_draft($pdo, 'collections', $targetColId, $businessDate, $draftLabel, $authUser);
                    $ledgerDraftCreated = true;
                }

                // Insert individual category breakdown items
                foreach ($rec['items'] as $item) {
                    $insertRevenueItem->execute([
                        ':col_id' => $targetColId,
                        ':transaction_date' => $businessDate,
                        ':control_number' => (string)$item['control_number'],
                        ':category' => $item['category'],
                        ':other_desc' => $item['other_description'],
                        ':amount' => number_format($item['amount'], 2, '.', ''),
                    ]);
                    $targetRevenueItemId = (int)$pdo->lastInsertId();

                    $insertAllocation = $pdo->prepare("
                        INSERT INTO collection_revenue_item_payments
                            (revenue_item_id, payment_method, amount)
                        VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE amount = VALUES(amount)
                    ");
                    foreach ($item['payments'] as $paymentMethod => $paymentAmount) {
                        if ((float)$paymentAmount > 0) {
                            $insertAllocation->execute([
                                $targetRevenueItemId,
                                $paymentMethod,
                                number_format((float)$paymentAmount, 2, '.', '')
                            ]);
                        }
                    }

                    // Handle guest deposit integration if category is Guest Deposit
                    if ($item['category'] === 'Guest Deposit') {
                        $chkDep = $pdo->prepare('SELECT id FROM guest_deposits WHERE collection_id = ? OR deposit_number = ? LIMIT 1');
                        $chkDep->execute([$targetColId, $ctrl]);
                        $existDepId = $chkDep->fetchColumn();
                        $pm = $rec['payment_method'] === 'Card' ? 'Card' : ($rec['payment_method'] === 'Online' ? 'Online' : 'Cash');

                        if ($existDepId) {
                            $pdo->prepare("
                                UPDATE guest_deposits 
                                SET collection_id = ?, deposit_number = ?, amount_received = ?, payment_date = ?, payment_method = ?, remarks = ?
                                WHERE id = ?
                            ")->execute([$targetColId, $ctrl, $item['amount'], $businessDate, $pm, $rec['remarks'], (int)$existDepId]);
                        } else {
                            $pdo->prepare("
                                INSERT INTO guest_deposits (
                                    collection_id, deposit_number, guest_name, accommodation_details,
                                    check_in_date, check_out_date, reservation_total, amount_received,
                                    payment_date, payment_method, payment_reference, status, is_non_refundable,
                                    recorded_by, remarks
                                ) VALUES (
                                    ?, ?, 'Resort Guest', 'Room Accommodation',
                                    ?, ?, ?, ?,
                                    ?, ?, ?, 'Active Deposit', 1,
                                    ?, ?
                                )
                            ")->execute([
                                $targetColId, $ctrl, $businessDate, $businessDate,
                                $item['amount'], $item['amount'], $businessDate, $pm, $ctrl,
                                $authUser['name'], $rec['remarks']
                            ]);
                        }
                    }
                }
            }

            $savedReportStatusStatement = $pdo->prepare('SELECT status FROM daily_sales_reports WHERE id = ?');
            $savedReportStatusStatement->execute([$savedReportId]);
            $savedReportStatus = (string)$savedReportStatusStatement->fetchColumn();
            $postingResult = ['posted' => 0, 'issues' => []];
            if ($savedReportStatus === 'Checked') {
                $postingResult = collectionsPostCheckedReportDrafts($pdo, $savedReportId, $authUser);
            }

           $pdo->commit();

            if ($postingResult['issues']) {
                $_SESSION['collections_ledger_notice'] = 'Receipt saved. General Ledger needs attention.';
            } elseif ($postingResult['posted'] > 0) {
                $_SESSION['collections_ledger_notice'] = 'Receipt saved. General Ledger posted.';
            } elseif ($ledgerDraftCreated && $hasBalanceDue) {
                $_SESSION['collections_ledger_notice'] = 'Receipt saved. Pending shift verification and balance reconciliation.';
            } elseif ($ledgerDraftCreated) {
                $_SESSION['collections_ledger_notice'] = 'Receipt saved. Pending shift verification.';
            }
            header('Location: collections.php?report_id=' . $savedReportId . '&saved=1');
            exit;
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Daily collection report save failed: ' . $exception->getMessage());
            $errorMessage = isDuplicateReceiptNumberException($exception)
                ? "That control number is already used on {$businessDate}. Enter a different control number for this date."
                : 'Unable to save the daily collection report. Please verify the entries and try again.';
        }
    }
}



/*
|--------------------------------------------------------------------------
| CREATE A DISTINCT SHIFT WITH ITS FIRST TRANSACTION
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'create_shift'
) {
    $openAddModal = true;
    if (!auth_is_staff_or_manager_role_name((string)$authUser['role'])) {
        http_response_code(403);
        exit('Only Staff and Managers can create shift reports.');
    }

    $businessDate = trim($_POST['business_date'] ?? '');
    $shift = trim($_POST['shift'] ?? '');
    $department = null;
    $transactionDate = trim($_POST['transaction_date'] ?? '');
    $controlNumber = trim($_POST['control_number'] ?? '');
    $revenueCategory = canonicalRevenueCategory(trim($_POST['revenue_category'] ?? ''));
    $otherDescription = trim($_POST['other_revenue_description'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');
    $amounts = [];
    $totalAmount = 0.00;

    if (!validDateValue($businessDate)) {
        $errorMessage = 'Please select a valid business date.';
    } elseif (!in_array($shift, ['Opening', 'Closing'], true)) {
        $errorMessage = 'Please select Opening or Closing.';
    } elseif (!validDateValue($transactionDate) || $transactionDate !== $businessDate) {
        $errorMessage = 'The transaction date must match the business date.';
    } elseif (parseControlNumberInput($controlNumber)['error'] !== null) {
        $errorMessage = parseControlNumberInput($controlNumber)['error'];
    } elseif (mb_strlen($controlNumber, 'UTF-8') > 30) {
        $errorMessage = 'Control number cannot exceed 30 characters.';
    } elseif (
        $revenueCategory === '' ||
        ($revenueCategory !== 'Others' &&
            !in_array($revenueCategory, $standardCategories, true) &&
            !in_array($revenueCategory, $customCategories, true))
    ) {
        $errorMessage = 'Please select a valid revenue category.';
    } elseif ($revenueCategory === 'Others' && $otherDescription === '') {
        $errorMessage = 'Please enter the new revenue category.';
    } elseif (strlen($otherDescription) > 255 || strlen($remarks) > 1000) {
        $errorMessage = 'The category description or remarks exceeds its allowed length.';
    }

    foreach ($paymentColumns as $column => $label) {
        $value = trim((string) ($_POST[$column] ?? '0'));
        if ($value === '') {
            $value = '0';
        }

        if (
            $errorMessage !== '' ||
            !is_numeric($value) ||
            !is_finite((float) $value) ||
            (float) $value < 0 ||
            preg_match('/^\d+(?:\.\d{1,2})?$/', $value) !== 1 ||
            (float) $value > 9999999999.99
        ) {
            if ($errorMessage === '') {
                $errorMessage = 'Payment amounts must be non-negative, have up to two decimal places, and fit the database amount limit.';
            }
            break;
        }

        $amounts[$column] = round((float) $value, 2);
        $totalAmount += $amounts[$column];
    }

    if ($errorMessage === '' && ($totalAmount <= 0 || $totalAmount > 9999999999.99)) {
        $errorMessage = 'The total must be greater than zero and cannot exceed ₱9,999,999,999.99.';
    }

    if (
        $errorMessage === '' &&
        $revenueCategory === 'Others' &&
        in_array(strtolower($otherDescription), array_map('strtolower', $standardCategories), true)
    ) {
        $errorMessage = 'That is already a standard category. Please select it from the dropdown.';
    }

    if ($errorMessage === '') {
        try {
            $pdo->beginTransaction();

            if ($isBusinessAdmin) {
                $createReport = $pdo->prepare(
                    'INSERT INTO daily_sales_reports (business_date, shift, prepared_by, created_by_user_id, checked_by, cash_received_by, cash_received_at, remarks, status)
                     VALUES (:business_date, :shift, :prepared_by, :created_by_user_id, :checked_by, :cash_received_by, NOW(), NULL, :status)'
                );
                $createReport->execute([
                    ':business_date' => $businessDate,
                    ':shift' => $shift,
                    ':prepared_by' => $authUser['username'],
                    ':created_by_user_id' => (int)$authUser['id'],
                    ':checked_by' => 'Administrator (' . $authUser['name'] . ')',
                    ':cash_received_by' => $authUser['name'],
                    ':status' => 'Checked'
                ]);
            } else {
                $createReport = $pdo->prepare(
                    'INSERT INTO daily_sales_reports (business_date, shift, prepared_by, created_by_user_id, remarks, status)
                     VALUES (:business_date, :shift, :prepared_by, :created_by_user_id, NULL, \'Open\')'
                );
                $createReport->execute([
                    ':business_date' => $businessDate,
                    ':shift' => $shift,
                    ':prepared_by' => $authUser['username'],
                    ':created_by_user_id' => (int)$authUser['id'],
                ]);
            }
            $newReportId = (int) $pdo->lastInsertId();

            $duplicateControl = $pdo->prepare(
                'SELECT COUNT(*) FROM collections
                 WHERE transaction_date = :transaction_date AND control_number = :control_number'
            );
            $duplicateControl->execute([
                ':transaction_date' => $transactionDate,
                ':control_number' => $controlNumber,
            ]);
            if ((int) $duplicateControl->fetchColumn() > 0) {
                throw new RuntimeException(
                    "Control number \"{$controlNumber}\" is already used on {$transactionDate}. Enter a different control number for this date."
                );
            }
            $insertCollection = $pdo->prepare(
                "INSERT INTO collections (
                    daily_sales_report_id, transaction_date, department, control_number,
                    revenue_category, room_transaction_type, other_revenue_description, amount,
                    cash_amount, card_amount, online_amount,
                    payment_method, remarks, entered_by
                ) VALUES (
                    :report_id, :transaction_date, :department, :control_number,
                    :revenue_category, :room_transaction_type, :other_description, :amount,
                    :cash_amount, :card_amount, :online_amount,
                    'Multiple', :remarks, :entered_by
                )"
            );
            $insertCollection->execute([
                ':report_id' => $newReportId,
                ':transaction_date' => $transactionDate,
                ':department' => $department,
                ':control_number' => $controlNumber,
                ':revenue_category' => $revenueCategory,
                ':room_transaction_type' => null,
                ':other_description' => $revenueCategory === 'Others' ? $otherDescription : null,
                ':amount' => number_format($totalAmount, 2, '.', ''),
                ':cash_amount' => number_format($amounts['cash_amount'], 2, '.', ''),
                ':card_amount' => number_format($amounts['card_amount'], 2, '.', ''),
                ':online_amount' => number_format($amounts['online_amount'], 2, '.', ''),
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':entered_by' => mb_substr($authUser['name'], 0, 50)
            ]);
            $newCollectionId = (int)$pdo->lastInsertId();
            $draftDesc = 'Collection ' . $controlNumber . ' · ' . $revenueCategory;
            gl_create_source_draft($pdo, 'collections', $newCollectionId, $transactionDate, $draftDesc, $authUser);

            if ($revenueCategory === 'Guest Deposit') {
                $pm = 'Cash';
                if ((float)$amounts['card_amount'] > 0) $pm = 'Card';
                elseif ((float)$amounts['online_amount'] > 0) $pm = 'Online';

                $gName = trim((string)($_POST['guest_name'] ?? 'Resort Guest')) ?: 'Resort Guest';
                $bRef = trim((string)($_POST['booking_reference'] ?? '')) ?: null;
                $accDet = trim((string)($_POST['accommodation_details'] ?? '')) ?: 'Room Accommodation';
                $chkIn = !empty($_POST['check_in_date']) ? $_POST['check_in_date'] : null;
                $chkOut = !empty($_POST['check_out_date']) ? $_POST['check_out_date'] : null;
                $resTot = !empty($_POST['reservation_total']) && (float)$_POST['reservation_total'] > 0 ? (float)$_POST['reservation_total'] : (float)$totalAmount;

                $insDep = $pdo->prepare("
                    INSERT INTO guest_deposits (
                        collection_id, deposit_number, booking_reference, guest_name,
                        accommodation_details, check_in_date, check_out_date,
                        reservation_total, amount_received, payment_date, payment_method, payment_reference,
                        status, is_non_refundable, recorded_by, remarks
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        'Active Deposit', 1, ?, ?
                    )
                ");
                $insDep->execute([
                    $newCollectionId, $controlNumber, $bRef, $gName,
                    $accDet, $chkIn ?: $transactionDate, $chkOut ?: $transactionDate,
                    $resTot, $totalAmount, $transactionDate, $pm, $controlNumber,
                    $authUser['name'], $remarks ?: null
                ]);
            }

            $reportStatusStatement = $pdo->prepare('SELECT status FROM daily_sales_reports WHERE id = ?');
            $reportStatusStatement->execute([$newReportId]);
            $newReportStatus = (string)$reportStatusStatement->fetchColumn();
            $postingResult = ['posted' => 0, 'issues' => []];
            if ($newReportStatus === 'Checked') {
                $postingResult = collectionsPostCheckedReportDrafts($pdo, $newReportId, $authUser);
            }

            $pdo->commit();
            if ($postingResult['issues']) {
                $_SESSION['collections_ledger_notice'] = 'Collection saved, but its General Ledger draft needs attention: ' . implode(' | ', array_slice($postingResult['issues'], 0, 3));
            } elseif ($postingResult['posted'] > 0) {
                $_SESSION['collections_ledger_notice'] = 'Collection saved and its General Ledger journal was posted automatically.';
            } else {
                $_SESSION['collections_ledger_notice'] = 'Collection saved. Mapped revenue is included provisionally in the P&L; its balanced General Ledger journal will post automatically after the shift is checked.';
            }
            header('Location: collections.php?report_id=' . $newReportId . '&created=1');
            exit;
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Shift and first collection creation failed: ' . $exception->getMessage());
            $errorMessage = isDuplicateReceiptNumberException($exception)
                ? "That control number is already used on {$transactionDate}. Enter a different control number for this date."
                : 'Unable to create the shift and first transaction. Please verify the details and try again.';
        }
    }
} elseif (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'add_transaction'
) {
    $openAddModal = true;

    $transactionDate = trim($_POST['transaction_date'] ?? '');
    $department = null;
    $controlNumber = trim($_POST['control_number'] ?? '');
    $revenueCategory = canonicalRevenueCategory(trim($_POST['revenue_category'] ?? ''));
    $otherDescription = trim($_POST['other_revenue_description'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');

    $amounts = [];
    $totalAmount = 0.00;

    foreach ($paymentColumns as $column => $label) {
        $rawAmount = trim((string)($_POST[$column] ?? '0'));

        if ($rawAmount === '') {
            $rawAmount = '0';
        }

        $amounts[$column] = $rawAmount;
    }

    if ($currentReport === null) {
        $errorMessage = 'Please open an Opening or Closing Daily Sales Report before adding a collection.';
    } elseif (
        !auth_is_staff_or_manager_role_name((string)$authUser['role'])
        || !shiftReportIsOwnedByUser($currentReport, $authUser)
    ) {
        $errorMessage = 'You can only add collections to your own shift reports.';
    } elseif (
        $currentReport['status'] !== 'Open' &&
        !(
            $currentReport['status'] === 'Returned for Correction' &&
            auth_is_staff_role_name((string)$authUser['role']) &&
            shiftReportIsOwnedByUser($currentReport, $authUser)
        )
    ) {
        $errorMessage = 'This Daily Sales Report is not open for new collections or corrections.';
    } elseif ($transactionDate !== $currentReport['business_date']) {
        $errorMessage = 'The transaction date must match the report business date.';
    }

    if ($errorMessage === '') {
        if (!validDateValue($transactionDate)) {
            $errorMessage = 'Please enter a valid transaction date.';
        } elseif (parseControlNumberInput($controlNumber)['error'] !== null) {
            $errorMessage = parseControlNumberInput($controlNumber)['error'];
        } elseif (mb_strlen($controlNumber, 'UTF-8') > 30) {
            $errorMessage = 'Control number cannot exceed 30 characters.';
        } elseif ($revenueCategory === '') {
            $errorMessage = 'Please select a revenue category.';
        } elseif (
            $revenueCategory !== 'Others' &&
            !in_array($revenueCategory, $standardCategories, true) &&
            !in_array($revenueCategory, $customCategories, true)
        ) {
            $errorMessage = 'Please select a valid revenue category.';
        } elseif (
            $revenueCategory === 'Others' &&
            $otherDescription === ''
        ) {
            $errorMessage = 'Please enter the new revenue category.';
        } elseif (strlen($otherDescription) > 255) {
            $errorMessage = 'The category description cannot exceed 255 characters.';
        } elseif (strlen($remarks) > 1000) {
            $errorMessage = 'Remarks cannot exceed 1,000 characters.';
        }
    }

    foreach ($amounts as $column => $value) {
        if ($errorMessage !== '') {
            break;
        }

        if (
            !is_numeric($value) ||
            !is_finite((float) $value) ||
            (float) $value < 0 ||
            preg_match('/^\d+(?:\.\d{1,2})?$/', $value) !== 1
        ) {
            $errorMessage = 'Payment amounts must be non-negative numbers with up to two decimal places.';
            break;
        }

        if ((float) $value > 9999999999.99) {
            $errorMessage = 'Each payment amount cannot exceed ₱9,999,999,999.99.';
            break;
        }

        $amounts[$column] = round((float) $value, 2);
        $totalAmount += $amounts[$column];
    }

    if ($errorMessage === '' && $totalAmount <= 0) {
        $errorMessage = 'Enter an amount in at least one payment method.';
    } elseif ($errorMessage === '' && $totalAmount > 9999999999.99) {
        $errorMessage = 'The transaction total cannot exceed ₱9,999,999,999.99.';
    }

    if ($errorMessage === '' && $revenueCategory === 'Others') {
        if (in_array(strtolower($otherDescription), array_map('strtolower', $standardCategories), true)) {
            $errorMessage = 'That is already a standard category. Please select it from the dropdown.';
        }
    }

    if ($errorMessage === '') {
        try {
            $pdo->beginTransaction();

            $lockedReportStatement = $pdo->prepare(
                "SELECT business_date, status, prepared_by, created_by_user_id
                 FROM daily_sales_reports
                 WHERE id = :id
                 FOR UPDATE"
            );

            $lockedReportStatement->execute([':id' => $reportId]);
            $lockedReport = $lockedReportStatement->fetch(PDO::FETCH_ASSOC);

            if ($lockedReport) {
                $currentReport['status'] = $lockedReport['status'];
            }

            $isStaffCorrectionOwner = $lockedReport
                && $lockedReport['status'] === 'Returned for Correction'
                && auth_is_staff_role_name((string)$authUser['role'])
                && shiftReportIsOwnedByUser($lockedReport, $authUser);
            if (
                !$lockedReport
                || !auth_is_staff_or_manager_role_name((string)$authUser['role'])
                || !shiftReportIsOwnedByUser($lockedReport, $authUser)
                || ($lockedReport['status'] !== 'Open' && !$isStaffCorrectionOwner)
            ) {
                throw new RuntimeException(
                    'This Daily Sales Report is no longer open for new collections or corrections.'
                );
            }

            if ($transactionDate !== $lockedReport['business_date']) {
                throw new RuntimeException(
                    'The transaction date must match the report business date.'
                );
            }

            $duplicateStatement = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM collections
                 WHERE transaction_date = :transaction_date
                   AND control_number = :control_number"
            );

            $duplicateStatement->execute([
                ':transaction_date' => $transactionDate,
                ':control_number' => $controlNumber
            ]);

            if ((int) $duplicateStatement->fetchColumn() > 0) {
                throw new RuntimeException(
                    "Control number \"{$controlNumber}\" is already used on {$transactionDate}. Enter a different control number for this date."
                );
            }
            $savedCategory = $revenueCategory;

            $savedOtherDescription = $revenueCategory === 'Others'
                ? $otherDescription
                : null;

            $insertStatement = $pdo->prepare(
                "INSERT INTO collections (
                    daily_sales_report_id,
                    transaction_date,
                    department,
                    control_number,
                    revenue_category,
                    other_revenue_description,
                    amount,
                    cash_amount,
                    card_amount,
                    online_amount,
                    payment_method,
                    remarks,
                    entered_by
                ) VALUES (
                    :report_id,
                    :transaction_date,
                    :department,
                    :control_number,
                    :revenue_category,
                    :other_description,
                    :amount,
                    :cash_amount,
                    :card_amount,
                    :online_amount,
                    'Multiple',
                    :remarks,
                    :entered_by
                )"
            );

            $insertStatement->execute([
                ':report_id' => $reportId,
                ':transaction_date' => $transactionDate,
                ':department' => $department,
                ':control_number' => $controlNumber,
                ':revenue_category' => $savedCategory,
                ':other_description' => $savedOtherDescription,
                ':amount' => number_format($totalAmount, 2, '.', ''),
                ':cash_amount' => number_format($amounts['cash_amount'], 2, '.', ''),
                ':card_amount' => number_format($amounts['card_amount'], 2, '.', ''),
                ':online_amount' => number_format($amounts['online_amount'], 2, '.', ''),
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':entered_by' => mb_substr($authUser['name'], 0, 50)
            ]);
            $newCollectionId = (int)$pdo->lastInsertId();
            gl_create_source_draft($pdo, 'collections', $newCollectionId, $transactionDate, 'Collection ' . $controlNumber . ' · ' . $savedCategory, $authUser);

            $pdo->commit();
            $_SESSION['collections_ledger_notice'] = 'Collection saved. Mapped revenue is included provisionally in the P&L; its balanced General Ledger journal will post automatically after the shift is checked.';
            header(
                'Location: collections.php?report_id='
                . (int) $reportId
                . '&saved=1'
            );
            exit;
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Collection insert failed: ' . $exception->getMessage());
            $errorMessage = isDuplicateReceiptNumberException($exception)
                ? "That control number is already used on {$transactionDate}. Enter a different control number for this date."
                : 'Unable to save the collection. Please check the information and try again.';
        }
    }
}

$actionSuccessModal = null;
$actionErrorModal = null;

if (isset($_SESSION['collections_action_error'])) {
    $actionErrorModal = $_SESSION['collections_action_error'];
    unset($_SESSION['collections_action_error']);
}

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $actionSuccessModal = [
        'title' => 'Report Saved Successfully',
        'message' => 'The collections report has been saved successfully.',
        'icon' => '✓',
        'color' => '#16a34a',
        'bg' => '#dcfce7'
    ];
} elseif (isset($_GET['created']) && $_GET['created'] === '1') {
    $successMessage = 'Shift report and first collection created successfully.';
    $actionSuccessModal = [
        'title' => 'Shift Created Successfully',
        'message' => 'The shift report and first collection have been created successfully.',
        'icon' => '✓',
        'color' => '#16a34a',
        'bg' => '#dcfce7'
    ];
} elseif (isset($_GET['submitted']) && $_GET['submitted'] === '1') {
    $successMessage = 'Shift report submitted for review.';
    $actionSuccessModal = [
        'title' => 'Submitted for Review',
        'message' => 'Shift report submitted successfully! The Manager has received a notification to check and verify the details.',
        'icon' => '✓',
        'color' => '#2563eb',
        'bg' => '#dbeafe'
    ];
} elseif (isset($_GET['manager_submitted']) && $_GET['manager_submitted'] === '1') {
    $actionSuccessModal = [
        'title' => 'Shift Submitted for Finalization',
        'message' => 'Your shift summary is ready for your verification. You can check and finalize it directly; it is not sent to Admin for approval.',
        'icon' => '✓',
        'color' => '#2563eb',
        'bg' => '#dbeafe'
    ];
} elseif (isset($_GET['accepted']) && $_GET['accepted'] === '1') {
    $actionSuccessModal = [
        'title' => 'Shift Report Verified',
        'message' => 'Shift Report checked. Cash handover recorded separately..',
        'icon' => '✓',
        'color' => '#16a34a',
        'bg' => '#dcfce7'
    ];
} elseif (isset($_GET['completed']) && $_GET['completed'] === '1') {
    $successMessage = 'Your shift summary is Checked.';
    $actionSuccessModal = [
        'title' => 'Shift Summary Completed',
        'message' => 'Your shift summary is now Checked. Cash receipt details are stored separately.',
        'icon' => '✓',
        'color' => '#16a34a',
        'bg' => '#dcfce7'
    ];
} elseif (isset($_GET['confirmed']) && $_GET['confirmed'] === '1') {
    $successMessage = 'Cash receipt recorded separately.';
    $actionSuccessModal = [
        'title' => 'Cash Receipt Recorded',
        'message' => 'The shift remains Checked; its cash receipt details were recorded separately.',
        'icon' => '✓',
        'color' => '#16a34a',
        'bg' => '#dcfce7'
    ];
} elseif (isset($_GET['returned']) && $_GET['returned'] === '1') {
    $successMessage = 'Shift report returned to staff.';
    $actionSuccessModal = [
        'title' => 'Report Returned to Staff',
        'message' => 'The shift summary was returned to staff with your remarks for correction.',
        'icon' => 'ℹ',
        'color' => '#92400e',
        'bg' => '#fef3c7'
    ];
}

if ($actionSuccessModal === null && (
    $successMessage !== ''
    || $ledgerNotice !== ''
)) {
    $actionSuccessModal = [
        'title' => 'Action Completed',
        'message' => '',
        'icon' => '✓',
        'color' => '#16a34a',
        'bg' => '#dcfce7'
    ];
}

$successModalMessages = [];
if ($successMessage !== '') {
    $successModalMessages[] = $successMessage;
} elseif ($actionSuccessModal !== null && $actionSuccessModal['message'] !== '') {
    $successModalMessages[] = $actionSuccessModal['message'];
}
if ($ledgerNotice !== '') {
    $successModalMessages[] = $ledgerNotice;
}
$successModalMessages = array_values(array_unique($successModalMessages));

$openAddModal = $openAddModal || (
    $currentReport !== null
    && (
        (
            auth_is_staff_or_manager_role_name((string)$authUser['role'])
            && shiftReportIsOwnedByUser($currentReport, $authUser)
            && $currentReport['status'] === 'Open'
        )
        || (
            $currentReport['status'] === 'Returned for Correction'
            && auth_is_staff_role_name((string)$authUser['role'])
            && shiftReportIsOwnedByUser($currentReport, $authUser)
        )
    )
    && ((isset($_GET['add']) && $_GET['add'] === '1') || (isset($_GET['edit']) && $_GET['edit'] === '1'))
);

/*
|--------------------------------------------------------------------------
| LOAD REVENUE RECORDS
|--------------------------------------------------------------------------
| Sidebar: all collections.
| Daily Sales Report: collections for that report only.
*/

try {
    $reportListSql = 'SELECT r.id, r.business_date, r.shift, r.prepared_by, r.created_by_user_id, r.created_at,
                             COALESCE(
                                 (SELECT encoder.full_name FROM app_users encoder WHERE encoder.id = r.created_by_user_id LIMIT 1),
                                 (SELECT encoder.full_name FROM app_users encoder WHERE encoder.username = r.prepared_by OR encoder.full_name = r.prepared_by LIMIT 1),
                                 r.prepared_by
                             ) AS prepared_by_name,
                              r.submitted_at,
                              (SELECT al.user_id
                               FROM audit_log al
                               WHERE al.entity = \'daily_sales_reports\'
                                 AND al.record_id = r.id
                                 AND al.action IN (
                                     \'Submit Shift Report\',
                                     \'Resubmit Shift Report for Manager Review\',
                                     \'Submit Manager Shift for Finalization\'
                                 )
                               ORDER BY al.created_at DESC, al.id DESC
                               LIMIT 1) AS submitted_by_user_id,
                              r.checked_by, r.verified_by_user_id,
                              COALESCE(
                              (
                                 SELECT COALESCE(
                                     NULLIF(submitter.full_name, \'\'),
                                     (
                                         SELECT NULLIF(submitter_by_username.full_name, \'\')
                                         FROM app_users submitter_by_username
                                          WHERE submitter_by_username.username = CASE
                                              WHEN JSON_VALID(al.details) THEN COALESCE(
                                                  JSON_UNQUOTE(JSON_EXTRACT(al.details, \'$.submitted_by_username\')),
                                                  JSON_UNQUOTE(JSON_EXTRACT(al.details, \'$.submitted_by\'))
                                              )
                                              ELSE NULL
                                          END
                                             OR submitter_by_username.full_name = CASE
                                                 WHEN JSON_VALID(al.details) THEN JSON_UNQUOTE(JSON_EXTRACT(al.details, \'$.submitted_by\'))
                                                 ELSE NULL
                                             END
                                         LIMIT 1
                                     ),
                                     NULLIF(SUBSTRING_INDEX(al.actor, \' [\', 1), \'\')
                                 )
                                 FROM audit_log al
                                 LEFT JOIN app_users submitter ON submitter.id = al.user_id
                                 WHERE al.entity = \'daily_sales_reports\'
                                   AND al.record_id = r.id
                                   AND al.action IN (
                                       \'Submit Shift Report\',
                                       \'Resubmit Shift Report for Manager Review\',
                                       \'Submit Manager Shift for Finalization\'
                                   )
                                 ORDER BY al.created_at DESC, al.id DESC
                                 LIMIT 1
                              ),
                              (SELECT NULLIF(TRIM(report_owner.full_name), \'\')
                               FROM app_users report_owner
                               WHERE report_owner.id = r.created_by_user_id
                               LIMIT 1),
                              (SELECT NULLIF(TRIM(report_preparer.full_name), \'\')
                               FROM app_users report_preparer
                               WHERE report_preparer.username = r.prepared_by
                                  OR report_preparer.full_name = r.prepared_by
                               LIMIT 1),
                              NULLIF(TRIM(r.prepared_by), \'\')
                              ) AS submitted_by_name,
                              (SELECT verifier.full_name FROM app_users verifier WHERE verifier.id = r.verified_by_user_id LIMIT 1) AS verified_by_name,
                              r.verified_at,
                              (SELECT al.user_id
                               FROM audit_log al
                               WHERE al.entity = \'daily_sales_reports\'
                                 AND al.record_id = r.id
                                 AND al.action = \'Return Shift Report\'
                               ORDER BY al.created_at DESC, al.id DESC
                               LIMIT 1) AS returned_by_user_id,
                              (SELECT return_user.full_name
                               FROM audit_log al
                               LEFT JOIN app_users return_user ON return_user.id = al.user_id
                               WHERE al.entity = \'daily_sales_reports\'
                                 AND al.record_id = r.id
                                 AND al.action = \'Return Shift Report\'
                               ORDER BY al.created_at DESC, al.id DESC
                               LIMIT 1) AS returned_by_name,
                              (SELECT al.created_at
                               FROM audit_log al
                               WHERE al.entity = \'daily_sales_reports\'
                                 AND al.record_id = r.id
                                 AND al.action = \'Return Shift Report\'
                               ORDER BY al.created_at DESC, al.id DESC
                               LIMIT 1) AS returned_at,
                             r.cash_received_by, r.cash_received_at, r.cash_handover_amount, r.remarks, r.status
                      FROM daily_sales_reports r';
    $reportListOrder = ' ORDER BY r.created_at DESC, r.id DESC';
    $reportVisibility = shiftReportVisibilityFilter($authUser, $isBusinessAdmin);
    if ($reportVisibility['sql'] !== '') {
        $reportListStatement = $pdo->prepare($reportListSql . ' WHERE ' . $reportVisibility['sql'] . $reportListOrder);
        $reportListStatement->execute($reportVisibility['params']);
    } else {
        $reportListStatement = $pdo->query($reportListSql . $reportListOrder);
    }
    $shiftReports = $reportListStatement->fetchAll(PDO::FETCH_ASSOC);
    $myShiftReports = array_values(array_filter(
        $shiftReports,
        static fn(array $report): bool => shiftReportIsOwnedByUser($report, $authUser)
    ));
    $otherShiftReports = array_values(array_filter(
        $shiftReports,
        static fn(array $report): bool => !shiftReportIsOwnedByUser($report, $authUser)
    ));
    $shiftStatusPriority = [
        'Returned for Correction' => 0,
        'Submitted for Review' => 1,
        'Submitted' => 1,
        'Open' => 2,
        'Checked' => 3,
        'Cash Received' => 3,
    ];
    usort($myShiftReports, static function (array $left, array $right) use ($shiftStatusPriority): int {
        $leftPriority = $shiftStatusPriority[$left['status']] ?? 4;
        $rightPriority = $shiftStatusPriority[$right['status']] ?? 4;
        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }
        return [(string)($right['created_at'] ?? ''), (int)$right['id']]
            <=> [(string)($left['created_at'] ?? ''), (int)$left['id']];
    });

    $collectionsSql = "SELECT
            c.id,
            c.daily_sales_report_id,
            c.transaction_date,
            c.department,
            c.control_number,
            c.revenue_category,
            c.room_transaction_type,
            c.other_revenue_description,
            c.amount,
            c.payment_method,
            c.cash_amount,
            c.card_amount,
            c.online_amount,
            c.remarks,
            c.status,
            r.business_date AS report_business_date,
            r.shift AS report_shift
         FROM collections c
         LEFT JOIN daily_sales_reports r
            ON r.id = c.daily_sales_report_id
         ";
    $collectionVisibility = receiptSelectionVisibilityFilter($authUser, $isBusinessAdmin);
    if ($collectionVisibility['sql'] !== '') {
        $collectionsSql .= ' WHERE ' . $collectionVisibility['sql'];
        $collectionsStatement = $pdo->prepare($collectionsSql . ' ORDER BY c.transaction_date DESC, c.id DESC');
        $collectionsStatement->execute($collectionVisibility['params']);
    } else {
        $collectionsStatement = $pdo->query($collectionsSql . ' ORDER BY c.transaction_date DESC, c.id DESC');
    }

    $collections = $collectionsStatement->fetchAll(PDO::FETCH_ASSOC);

    foreach ($collections as &$collection) {
        $paymentTotal =
            (float) $collection['cash_amount'] +
            (float) $collection['card_amount'] +
            (float) $collection['online_amount'];

        /*
         * Support old records whose payment breakdown columns are all zero.
         */
        if ($paymentTotal == 0.0 && (float) $collection['amount'] > 0) {
            $legacyPaymentColumn = [
                'Cash' => 'cash_amount',
                'Card' => 'card_amount',
                'Online' => 'online_amount'
            ][$collection['payment_method']] ?? null;

            if ($legacyPaymentColumn !== null) {
                $collection[$legacyPaymentColumn] = $collection['amount'];
            }
        }
    }

    unset($collection);

    foreach ($shiftReports as $report) {
        $transactionsByReport[(int) $report['id']] = [];
    }

    foreach ($collections as $collection) {
        $reportKey = $collection['daily_sales_report_id'] === null
            ? null
            : (int) $collection['daily_sales_report_id'];
        if ($reportKey === null || !isset($transactionsByReport[$reportKey])) {
            $unlinkedCollections[] = $collection;
        } else {
            $transactionsByReport[$reportKey][] = $collection;
        }
    }

    $guestDepositsByColId = [];
    $guestDepositsByDepNum = [];
    try {
        $allGdStmt = $pdo->query("SELECT * FROM guest_deposits ORDER BY id DESC");
        foreach ($allGdStmt->fetchAll(PDO::FETCH_ASSOC) as $gdRow) {
            if (!empty($gdRow['collection_id'])) {
                $guestDepositsByColId[(int)$gdRow['collection_id']] = $gdRow;
            }
            if (!empty($gdRow['deposit_number'])) {
                $guestDepositsByDepNum[$gdRow['deposit_number']] = $gdRow;
            }
        }
    } catch (Throwable $e) {
        error_log('Failed to load guest deposits: ' . $e->getMessage());
    }

    $allRevenueItems = [];
    try {
        $criStmt = $pdo->query("SELECT id, collection_id, transaction_date, control_number, category, other_description, amount FROM collection_revenue_items ORDER BY id ASC");
        foreach ($criStmt->fetchAll(PDO::FETCH_ASSOC) as $cri) {
            $cri['payments'] = [];
            $allRevenueItems[(int)$cri['collection_id']][] = $cri;
        }
        $paymentStmt = $pdo->query("SELECT p.revenue_item_id, p.payment_method, p.amount
                                    FROM collection_revenue_item_payments p
                                    JOIN collection_revenue_items ri ON ri.id=p.revenue_item_id
                                    ORDER BY p.revenue_item_id,p.payment_method");
        foreach ($paymentStmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
            foreach ($allRevenueItems as &$items) {
                foreach ($items as &$item) {
                    if ((int)$item['id'] === (int)$payment['revenue_item_id']) {
                        $item['payments'][$payment['payment_method']] = (float)$payment['amount'];
                    }
                }
                unset($item);
            }
            unset($items);
        }
    } catch (Throwable $e) {
        error_log('Failed to load collection revenue items: ' . $e->getMessage());
    }
} catch (PDOException $exception) {
    error_log('Collection retrieval failed: ' . $exception->getMessage());
    $errorMessage = 'Unable to retrieve saved collections.';
}

/*
|--------------------------------------------------------------------------
| SUMMARY TOTALS
|--------------------------------------------------------------------------
*/

$reportTotals = [];

foreach ($shiftReports as $report) {
    $reportIdForTotals = (int) $report['id'];
    $reportTotals[$reportIdForTotals] = [
        'amount' => 0.00,
        'cash_amount' => 0.00,
        'card_amount' => 0.00,
        'online_amount' => 0.00
    ];

    foreach ($transactionsByReport[$reportIdForTotals] ?? [] as $transaction) {
        if ($transaction['status'] !== 'Posted') {
            continue;
        }

        foreach ($reportTotals[$reportIdForTotals] as $column => $value) {
            $reportTotals[$reportIdForTotals][$column] += (float) $transaction[$column];
        }
    }
}

$defaultDate = $currentReport['business_date'] ?? $philippineToday;
$selectedReportId = $reportId !== null ? (int) $reportId : 0;
$registerDate = trim((string)($_GET['register_date'] ?? $philippineToday));
$revenueChartRange = trim((string)($_GET['revenue_chart_range'] ?? 'this_month'));
$revenueChartStart = trim((string)($_GET['revenue_chart_start'] ?? ''));
$revenueChartEnd = trim((string)($_GET['revenue_chart_end'] ?? ''));
$registerFilterRequested = count(array_intersect(
    ['register_date', 'register_department', 'register_shift', 'register_payment_status'],
    array_keys($_GET)
)) > 0;
$activeCollectionView = $canViewCollections && (
    $registerFilterRequested || ($_GET['collection_view'] ?? '') === 'daily-register'
) ? 'daily-register' : 'shift-reports';
$registerError = '';
$revenueChartError = '';
$today = $philippineNow->setTime(0, 0);
if (!in_array($revenueChartRange, ['today', 'this_week', 'this_month', 'custom_range'], true)) {
    $revenueChartError = 'Select a valid revenue chart date range.';
    $revenueChartRange = 'this_month';
}
switch ($revenueChartRange) {
    case 'today':
        $revenueChartStart = $today->format('Y-m-d');
        $revenueChartEnd = $revenueChartStart;
        break;
    case 'this_week':
        $revenueChartStart = $today->modify('monday this week')->format('Y-m-d');
        $revenueChartEnd = $today->modify('sunday this week')->format('Y-m-d');
        break;
    case 'this_month':
        $revenueChartStart = $today->modify('first day of this month')->format('Y-m-d');
        $revenueChartEnd = $today->modify('last day of this month')->format('Y-m-d');
        break;
    case 'custom_range':
        if (!validDateValue($revenueChartStart) || !validDateValue($revenueChartEnd)) {
            $revenueChartError = 'Select a valid start and end date for the custom range.';
            $revenueChartStart = $today->modify('first day of this month')->format('Y-m-d');
            $revenueChartEnd = $today->format('Y-m-d');
        } elseif ($revenueChartEnd < $revenueChartStart) {
            $revenueChartError = 'The custom range end date cannot be earlier than its start date.';
        }
        break;
}
$revenueChartCustomDatesValid = $revenueChartRange === 'custom_range'
    && validDateValue($revenueChartStart)
    && validDateValue($revenueChartEnd)
    && $revenueChartEnd >= $revenueChartStart;
if (!validDateValue($registerDate)) {
    $registerError = 'Select a valid date to view the Daily Collection Register.';
    $registerDate = $philippineToday;
}
$revenueChartPeriod = trim((string)($_GET['revenue_chart_period'] ?? 'monthly'));
if (!in_array($revenueChartPeriod, ['daily', 'monthly'], true)) {
    $revenueChartError = 'Select a valid revenue chart period.';
    $revenueChartPeriod = 'monthly';
}
$registerShift = trim((string)($_GET['register_shift'] ?? ''));
$registerPaymentStatus = trim((string)($_GET['register_payment_status'] ?? ''));
$registerRows = [];
$registerSummary = [
    'receipt_count' => 0,
    'revenue_total' => 0.0,
    'cash_total' => 0.0,
    'card_total' => 0.0,
    'online_total' => 0.0,
    'paid_total' => 0.0,
    'balance_total' => 0.0,
];
$revenueCategoryTotals = [];

$registerRevenueExpr = 'COALESCE((SELECT SUM(cri.amount) FROM collection_revenue_items cri WHERE cri.collection_id = c.id), c.amount)';
$registerPaidExpr = '(COALESCE(c.cash_amount, 0) + COALESCE(c.card_amount, 0) + COALESCE(c.online_amount, 0))';
$registerBalanceExpr = "({$registerRevenueExpr} - {$registerPaidExpr})";
$registerPaymentStatusExpr = "CASE WHEN {$registerPaidExpr} = 0 AND {$registerRevenueExpr} > 0 THEN 'Unpaid' WHEN {$registerPaidExpr} > 0 AND {$registerPaidExpr} < {$registerRevenueExpr} THEN 'Partially Paid' ELSE 'Paid' END";
$registerWhere = ["c.transaction_date = :register_date", "c.status = 'Posted'"];
$registerParams = [':register_date' => $registerDate];
$revenueChartWhere = ["c.status = 'Posted'"];
$revenueChartWhere[] = 'c.transaction_date BETWEEN :revenue_chart_start AND :revenue_chart_end';
$revenueChartParams = [
    ':revenue_chart_start' => $revenueChartStart,
    ':revenue_chart_end' => $revenueChartEnd,
];
$receiptVisibility = receiptSelectionVisibilityFilter($authUser, $isBusinessAdmin);
if ($receiptVisibility['sql'] !== '') {
    $registerWhere[] = $receiptVisibility['sql'];
    $registerParams += $receiptVisibility['params'];
    $revenueChartWhere[] = $receiptVisibility['sql'];
    $revenueChartParams += $receiptVisibility['params'];
}

if (!$isRevenueChartsPartial) {
try {
    if ($registerShift !== '') {
        if (in_array($registerShift, ['Opening', 'Closing'], true)) {
            $registerWhere[] = 'r.shift = :register_shift';
            $registerParams[':register_shift'] = $registerShift;
        } else {
            $registerError = 'The selected shift filter is not valid.';
            $registerShift = '';
        }
    }
    if ($registerPaymentStatus !== '') {
        if (in_array($registerPaymentStatus, ['Paid', 'Partially Paid', 'Unpaid'], true)) {
            $registerWhere[] = "{$registerPaymentStatusExpr} = :register_payment_status";
            $registerParams[':register_payment_status'] = $registerPaymentStatus;
        } else {
            $registerError = 'The selected payment status filter is not valid.';
            $registerPaymentStatus = '';
        }
    }

    $registerWhereSql = implode(' AND ', $registerWhere);
    $registerFromSql = ' FROM collections c LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id ';

    $registerRowsStatement = $pdo->prepare(
        "SELECT c.id, c.control_number, c.department, c.entered_by,
                c.revenue_category, c.other_revenue_description,
                COALESCE(r.shift, '') AS shift,
                {$registerRevenueExpr} AS revenue_total,
                COALESCE(c.cash_amount, 0) AS cash_amount,
                COALESCE(c.card_amount, 0) AS card_amount,
                COALESCE(c.online_amount, 0) AS online_amount,
                {$registerPaidExpr} AS paid_total,
                {$registerBalanceExpr} AS balance_due,
                {$registerPaymentStatusExpr} AS payment_status
         {$registerFromSql}
         WHERE {$registerWhereSql}
         ORDER BY CASE WHEN c.control_number REGEXP '^[0-9]+$' THEN 0 ELSE 1 END,
                  CASE WHEN c.control_number REGEXP '^[0-9]+$' THEN CAST(c.control_number AS DECIMAL(65,0)) END,
                  c.control_number"
    );
    $registerRowsStatement->execute($registerParams);
    $registerRows = $registerRowsStatement->fetchAll(PDO::FETCH_ASSOC);

    $registerSummaryStatement = $pdo->prepare(
        "SELECT COUNT(*) AS receipt_count,
                COALESCE(SUM({$registerRevenueExpr}), 0) AS revenue_total,
                COALESCE(SUM(COALESCE(c.cash_amount, 0)), 0) AS cash_total,
                COALESCE(SUM(COALESCE(c.card_amount, 0)), 0) AS card_total,
                COALESCE(SUM(COALESCE(c.online_amount, 0)), 0) AS online_total,
                COALESCE(SUM({$registerPaidExpr}), 0) AS paid_total,
                COALESCE(SUM({$registerBalanceExpr}), 0) AS balance_total
         {$registerFromSql}
         WHERE {$registerWhereSql}"
    );
    $registerSummaryStatement->execute($registerParams);
    $registerSummary = array_merge($registerSummary, $registerSummaryStatement->fetch(PDO::FETCH_ASSOC) ?: []);

} catch (PDOException $exception) {
    error_log('Daily collection register query failed: ' . $exception->getMessage());
    $registerError = 'Unable to load the Daily Collection Register.';
}
}

$revenueChartWhereSql = implode(' AND ', $revenueChartWhere);
$revenueChartFromSql = ' FROM collections c LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id ';
if (!$isDailyRegisterPartial && $revenueChartError === '') {
try {
    $itemCategoryExpr = revenueCategorySqlExpression('cri.category');
    $itemDisplayCategoryExpr = "CASE WHEN {$itemCategoryExpr} = 'Others' AND NULLIF(TRIM(cri.other_description), '') IS NOT NULL
                                     THEN CONCAT('Others: ', TRIM(cri.other_description)) ELSE {$itemCategoryExpr} END";
    $legacyCategoryExpr = revenueCategorySqlExpression('c.revenue_category');
    $legacyDisplayCategoryExpr = "CASE WHEN {$legacyCategoryExpr} = 'Others' AND NULLIF(TRIM(c.other_revenue_description), '') IS NOT NULL
                                       THEN CONCAT('Others: ', TRIM(c.other_revenue_description)) ELSE {$legacyCategoryExpr} END";
    $revenueCategoryExpr = "CASE WHEN cri.collection_id IS NULL
                                 THEN {$legacyDisplayCategoryExpr}
                                 ELSE {$itemDisplayCategoryExpr}
                            END";
    $revenueCategoryAmountExpr = 'CASE WHEN cri.collection_id IS NULL THEN c.amount ELSE cri.amount END';
    $revenueCategoryStatement = $pdo->prepare(
        "SELECT {$revenueCategoryExpr} AS category,
                SUM({$revenueCategoryAmountExpr}) AS revenue_total
         FROM collections c
         LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
         LEFT JOIN collection_revenue_items cri ON cri.collection_id = c.id
         WHERE {$revenueChartWhereSql}
         GROUP BY {$revenueCategoryExpr}
         ORDER BY category"
    );
    $revenueCategoryStatement->execute($revenueChartParams);
    $revenueCategoryTotals = $revenueCategoryStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $exception) {
    error_log('Revenue chart query failed: ' . $exception->getMessage());
    $revenueChartError = 'Unable to load revenue charts.';
}
}

$sortRegisterChartTotals = static function (array $totals, string $labelKey): array {
    usort($totals, static function (array $left, array $right) use ($labelKey): int {
        $revenueOrder = (float)$right['revenue_total'] <=> (float)$left['revenue_total'];
        return $revenueOrder !== 0
            ? $revenueOrder
            : strnatcasecmp((string)$left[$labelKey], (string)$right[$labelKey]);
    });
    return $totals;
};
$revenueCategoryTotals = $sortRegisterChartTotals($revenueCategoryTotals, 'category');

$postValues = $_POST;
$paperCategoryOptions = $paperCategories;

$editorReceipts = [];
$editorControlNumberInput = $_POST['control_number_input'] ?? '';

if (($_POST['action'] ?? '') === 'save_report' && is_array($_POST['receipts'] ?? null)) {
    foreach (array_slice($_POST['receipts'], 0, 1) as $postedReceipt) {
        if (!is_array($postedReceipt)) continue;
        $ctrl = trim((string)($postedReceipt['control_number'] ?? ''));
        $items = [];
        if (is_array($postedReceipt['items'] ?? null)) {
            foreach ($postedReceipt['items'] as $item) {
                if (!is_array($item)) continue;
                $postedPayments = is_array($item['payments'] ?? null) ? $item['payments'] : [];
                $items[] = [
                    'control_number' => trim((string)($item['control_number'] ?? '')),
                    'category' => trim((string)($item['category'] ?? '')),
                    'other_revenue_description' => trim((string)($item['other_revenue_description'] ?? '')),
                    'amount' => trim((string)($item['amount'] ?? '')),
                    'payments' => $postedPayments,
                ];
            }
        }
        if (empty($items)) {
            $items[] = ['category' => '', 'other_revenue_description' => '', 'amount' => ''];
        }
        $editorReceipts[] = [
            'control_number' => $ctrl,
            'items' => $items,
            'cash_amount' => trim((string)($postedReceipt['cash_amount'] ?? '')),
            'card_amount' => trim((string)($postedReceipt['card_amount'] ?? '')),
            'online_amount' => trim((string)($postedReceipt['online_amount'] ?? '')),
            'remarks' => trim((string)($postedReceipt['remarks'] ?? '')),
        ];
    }
} elseif ($currentReport !== null && $editingCollectionId !== null) {
    $existingTx = $transactionsByReport[$selectedReportId] ?? [];
    foreach ($existingTx as $transaction) {
        if ($transaction['status'] !== 'Posted' || (int)$transaction['id'] !== $editingCollectionId) continue;
        $ctrl = (string)$transaction['control_number'];
        $editorControlNumberInput = $ctrl;
        $items = [];
        if (!empty($allRevenueItems[(int)$transaction['id']])) {
            foreach ($allRevenueItems[(int)$transaction['id']] as $ri) {
                $categoryPayments = $ri['payments'] ?? [];
                $items[] = [
                    'control_number' => trim((string)($ri['control_number'] ?? '')) !== ''
                        ? (string)$ri['control_number']
                        : (count($items) === 0 ? $ctrl : ''),
                    'category' => canonicalRevenueCategory((string)$ri['category']),
                    'other_revenue_description' => $ri['other_description'] ?? '',
                    'amount' => number_format((float)$ri['amount'], 2, '.', ''),
                    'payments' => $categoryPayments,
                ];
            }
        } else {
            $cat = canonicalRevenueCategory((string)$transaction['revenue_category']);
            $items[] = [
                'category' => $cat,
                'other_revenue_description' => $transaction['other_revenue_description'] ?? '',
                'amount' => number_format((float)$transaction['amount'], 2, '.', ''),
                'payments' => [
                    'Cash' => (float)$transaction['cash_amount'],
                    'Card' => (float)$transaction['card_amount'],
                    'Online' => (float)$transaction['online_amount'],
                ],
            ];
        }
        $editorReceipts[] = [
            'id' => (int)$transaction['id'],
            'control_number' => $ctrl,
            'items' => $items,
            'cash_amount' => number_format((float)$transaction['cash_amount'], 2, '.', ''),
            'card_amount' => number_format((float)$transaction['card_amount'], 2, '.', ''),
            'online_amount' => number_format((float)$transaction['online_amount'], 2, '.', ''),
            'remarks' => $transaction['remarks'] ?? '',
        ];
    }
}

$editorBusinessDate = $_POST['business_date'] ?? $defaultDate;
$editorShift = $_POST['shift'] ?? ($currentReport['shift'] ?? '');
$dailyRegisterChartsMarkup = '';
if ($canViewCollections) {
    ob_start();
    ?>
    <section class="daily-register-charts-panel" id="dailyRegisterCharts"
        aria-label="Daily collection revenue charts">
        <?php if ($revenueChartError !== ''): ?>
            <p class="notice notice-error revenue-chart-error" role="alert"><?= escapeHtml($revenueChartError) ?></p>
        <?php endif; ?>
        <?= renderRegisterRevenueChart($revenueCategoryTotals, 'category', 'Revenue by Category', 'Revenue by category') ?>
    </section>
    <?php
    $dailyRegisterChartsMarkup = (string)ob_get_clean();
}
if ($isRevenueChartsPartial) {
    ob_end_clean();
    header('Content-Type: text/html; charset=UTF-8');
    echo $dailyRegisterChartsMarkup;
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Collections &amp; Revenue | Katunggan Accounting Management System</title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
</head>
<body class="collections-page">

<div class="page-layout">

    <?php require_once __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content">
        <?php require __DIR__ . '/../app/header.php'; ?>
        <header class="page-header">
            <div>
                <h1 class="page-title">Collections &amp; Revenue</h1>
                <p class="page-description">Enter and review shift revenue by category and payment method.</p>
            </div>
            <div class="header-actions">
                <?php if (
                    auth_user_can($pdo, 'Collections & Revenue', 'add')
                    && ($isBusinessAdmin || (
                        auth_is_staff_or_manager_role_name((string)$authUser['role'])
                        && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'add')
                    ))
                ): ?>
                    <button type="button" class="btn btn-primary" id="openAddCollectionModal"><?= $isBusinessAdmin ? '+ Add Revenue' : '+ Create Shift Report' ?></button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary" data-open-modal="reportsModal">Reports</button>
            </div>
        </header>

        <?php if ($errorMessage !== ''): ?>
            <div id="collectionsValidationError" data-message="<?= escapeHtml($errorMessage) ?>" hidden></div>
        <?php endif; ?>

        <nav class="collections-view-tabs" role="tablist" aria-label="Collections and revenue views">
            <button type="button" class="collections-view-tab <?= $activeCollectionView === 'shift-reports' ? 'active' : '' ?>" id="shiftReportsTab" role="tab"
                aria-controls="shiftReportsPanel" aria-selected="<?= $activeCollectionView === 'shift-reports' ? 'true' : 'false' ?>"
                tabindex="<?= $activeCollectionView === 'shift-reports' ? '0' : '-1' ?>" data-collection-tab="shift-reports">
                Shift Reports
            </button>
            <?php if ($canViewCollections): ?>
                <button type="button" class="collections-view-tab <?= $activeCollectionView === 'daily-register' ? 'active' : '' ?>" id="dailyRegisterTab" role="tab"
                    aria-controls="dailyRegisterPanel" aria-selected="<?= $activeCollectionView === 'daily-register' ? 'true' : 'false' ?>"
                    tabindex="<?= $activeCollectionView === 'daily-register' ? '0' : '-1' ?>" data-collection-tab="daily-register">
                    Daily Collection Register
                </button>
            <?php endif; ?>
        </nav>

        <section class="panel report-panel" id="shiftReportsPanel" role="tabpanel" aria-labelledby="shiftReportsTab"
            data-collection-tab-panel="shift-reports" aria-hidden="<?= $activeCollectionView === 'shift-reports' ? 'false' : 'true' ?>"
            <?= $activeCollectionView === 'shift-reports' ? '' : 'hidden' ?>>
            <section class="my-shift-reports" aria-labelledby="myShiftReportsTitle">
                <div class="my-shift-reports-heading">
                    <div>
                        <h2 id="myShiftReportsTitle">My Shift Reports</h2>
                        <p>Your reports, with returned and pending items first.</p>
                    </div>
                    <div class="my-shift-reports-controls" aria-label="My shift reports navigation">
                        <button type="button" class="my-shift-reports-arrow" id="myShiftReportsPrevious" aria-label="Previous shift reports" hidden>&lsaquo;</button>
                        <button type="button" class="my-shift-reports-arrow" id="myShiftReportsNext" aria-label="Next shift reports" hidden>&rsaquo;</button>
                    </div>
                </div>
                <?php if (!$myShiftReports): ?>
                    <p class="my-shift-reports-empty">You have no shift reports yet.</p>
                <?php else: ?>
                    <div class="my-shift-reports-track" id="myShiftReportsTrack" tabindex="0" aria-label="Your shift reports">
                        <?php foreach ($myShiftReports as $myReport): ?>
                            <?php
                            $myReportId = (int)$myReport['id'];
                            $myReportStatus = displayShiftReportStatus((string)$myReport['status'], (string)$authUser['role']);
                            $myReportStatusClass = match($myReportStatus) {
                                'Submitted' => 'status-report-submitted',
                                'Checked' => 'status-report-checked',
                                'Returned' => 'status-report-returned',
                                default => 'status-report-open'
                            };
                            $myReportSubmittedAt = trim((string)($myReport['submitted_at'] ?? ''));
                            ?>
                            <article class="my-shift-report-card" data-my-shift-report-id="<?= $myReportId ?>" data-date="<?= escapeHtml((string)$myReport['business_date']) ?>" data-shift="<?= escapeHtml((string)$myReport['shift']) ?>">
                                <div class="my-shift-report-card-top">
                                    <div>
                                        <div class="my-shift-report-date"><?= pi_date($myReport['business_date']) ?></div>
                                        <div class="my-shift-report-shift"><?= escapeHtml((string)$myReport['shift']) ?> Shift</div>
                                    </div>
                                    <span class="status-pill <?= $myReportStatusClass ?>"><?= escapeHtml($myReportStatus) ?></span>
                                </div>
                                <div class="my-shift-report-total-label">Total collected</div>
                                <div class="my-shift-report-total"><?= formatAmount($reportTotals[$myReportId]['amount'] ?? 0) ?></div>
                                <div class="my-shift-report-submitted">
                                    <span>Submitted</span>
                                    <?php if ($myReportSubmittedAt !== ''): ?>
                                        <time datetime="<?= escapeHtml(str_replace(' ', 'T', $myReportSubmittedAt)) ?>"><?= escapeHtml(date('M j, Y, g:i A', strtotime($myReportSubmittedAt))) ?></time>
                                    <?php else: ?>
                                        <span>Not submitted</span>
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="btn btn-secondary btn-sm my-shift-report-view" data-open-shift-modal="<?= $myReportId ?>">View details</button>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <div class="other-shift-reports-heading"><h2>Other Users' Shift Reports</h2></div>
            <div class="filters report-list-filters">
                <div class="filter-field">
                    <label for="reportDateFilter">Date</label>
                    <input type="date" id="reportDateFilter" value="<?= escapeHtml($defaultDate) ?>">
                </div>
                <div class="filter-field">
                    <label for="reportShiftFilter">Shift</label>
                    <select id="reportShiftFilter">
                        <option value="">All shifts</option>
                        <option value="Opening">Opening</option>
                        <option value="Closing">Closing</option>
                    </select>
                </div>
                <div class="filter-field">
                    <label for="reportStatusFilter">Report status</label>
                    <select id="reportStatusFilter">
                        <option value="">All status</option>
                        <?php if (auth_is_staff_or_manager_role_name((string)$authUser['role'])): ?>
                            <option value="Open">Open</option>
                        <?php endif; ?>
                        <?php if (!$isBusinessAdmin): ?>
                            <option value="Submitted">Submitted</option>
                        <?php endif; ?>
                        <option value="Checked">Checked</option>
                    </select>
                </div>
                <button type="button" class="btn btn-clear-filters" id="clearReportFilters">Clear filters</button>
                <button type="button" class="report-export-toggle report-today-download" id="reportToday" data-open-modal="reportsModal" aria-label="Generate today's revenue report" title="Generate today's revenue report">
                    <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                        <path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" />
                    </svg>
                </button>
            </div>

            <div class="table-wrap">
                <table class="data-table report-table" id="shiftReportsTable">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Shift</th>
                            <th>Status</th>
                            <th class="numeric">Total</th>
                            <th class="numeric">Cash</th>
                            <th class="numeric">Card</th>
                            <th class="numeric">Online</th>
                            <th class="submitted-by-header">Submitted By</th>
                            <th>Transactions</th>
                        </tr>
                    </thead>
                    <tbody id="shiftReportsBody">
                        <?php if (!$otherShiftReports): ?>
                            <tr class="empty-row"><td colspan="9" class="empty-state">No other users' shift reports found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($otherShiftReports as $report): ?>
                                <?php
                                $id = (int) $report['id'];
                                $totals = $reportTotals[$id];
                                $transactions = $transactionsByReport[$id] ?? [];
                                $initiallyExpanded = $selectedReportId === $id;
                                $displayReportStatus = displayShiftReportStatus((string)$report['status'], (string)$authUser['role']);
                                $submittedByName = trim((string)($report['submitted_by_name'] ?? ''));
                                $preparedByUserId = (int)($report['created_by_user_id'] ?? 0);
                                $submittedByUserId = (int)($report['submitted_by_user_id'] ?? 0);
                                if ($submittedByUserId <= 0) {
                                    $submittedByName = '';
                                }
                                $samePreparedAndSubmittedUser = $preparedByUserId > 0
                                    && $submittedByUserId > 0
                                    && $preparedByUserId === $submittedByUserId;
                                ?>
                                <tr class="report-row clickable-shift-row"
                                    data-report-row
                                    data-report-id="<?= $id ?>"
                                    data-date="<?= escapeHtml($report['business_date']) ?>"
                                    data-shift="<?= escapeHtml($report['shift']) ?>"
                                    data-status="<?= escapeHtml($displayReportStatus) ?>"
                                    tabindex="0"
                                    role="button"
                                    aria-haspopup="dialog"
                                    title="Click to view shift details and itemized transactions">
                                    <td><strong><?= pi_date($report['business_date']) ?></strong></td>
                                    <td><?= escapeHtml($report['shift']) ?></td>
                                    <td>
                                        <?php
                                        $reportStatusClass = match($displayReportStatus) {
                                            'Submitted' => 'status-report-submitted',
                                            'Checked' => 'status-report-checked',
                                            'Returned' => 'status-report-returned',
                                            default => 'status-report-open'
                                        };
                                        $reportStatusLabel = $displayReportStatus;
                                        ?>
                                        <span class="status-pill <?= $reportStatusClass ?>"><?= escapeHtml($reportStatusLabel) ?></span>
                                    </td>
                                    <td class="numeric"><?= formatAmount($totals['amount']) ?></td>
                                    <td class="numeric"><?= formatAmount($totals['cash_amount']) ?></td>
                                    <td class="numeric"><?= formatAmount($totals['card_amount']) ?></td>
                                    <td class="numeric"><?= formatAmount($totals['online_amount']) ?></td>
                                    
                                    <td class="submitted-by-cell">
                                        <?= escapeHtml((string)($report['prepared_by_name'] ?? $report['prepared_by'] ?? 'Unknown')) ?>
                                        <?php if (!$samePreparedAndSubmittedUser && $submittedByUserId > 0): ?>
                                            <br><?= escapeHtml($submittedByName !== '' ? $submittedByName : 'Unknown') ?>
                                        <?php endif; ?>
                                    </td>

                                    <td class="shift-report-view-cell">
                                        <button type="button" class="btn btn-secondary btn-sm open-shift-modal-btn"
                                            data-open-shift-modal="<?= $id ?>"
                                            title="Click to view details and transactions">
                                            View
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar" id="shiftPaginationBar" data-pagination-bar="">
                <div class="pagination-info" id="reportCount">
                    Showing <strong><?= count($otherShiftReports) > 0 ? '1' : '0' ?></strong><?= count($otherShiftReports) > 0 ? '&ndash;<strong>' . min(25, count($otherShiftReports)) . '</strong>' : '' ?> of <strong><?= number_format(count($otherShiftReports)) ?></strong> other users' shift reports
                </div>
                <nav class="pagination-controls" id="reportPagination" aria-label="Shift report navigation"></nav>
                <form method="GET" action="collections.php" class="pagination-size-form">
                    <label for="shiftPerPageSelect">Rows per page:</label>
                    <select id="shiftPerPageSelect" name="per_page" aria-label="Rows per page">
                        <option value="10">10</option>
                        <option value="25" selected>25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </form>
            </div>
        </section>

        <?php if ($shiftReports): ?>
            <?php foreach ($shiftReports as $report): ?>
                <?php
                $id = (int) $report['id'];
                $totals = $reportTotals[$id];
                $transactions = $transactionsByReport[$id] ?? [];
                $isReportOwner = shiftReportIsOwnedByUser($report, $authUser);
                $wasReturnedToStaff = strpos((string)($report['remarks'] ?? ''), '[Returned by ') !== false;
                $displayReportStatus = displayShiftReportStatus((string)$report['status'], (string)$authUser['role']);
                $submittedByName = trim((string)($report['submitted_by_name'] ?? ''));
                $preparedByUserId = (int)($report['created_by_user_id'] ?? 0);
                $submittedByUserId = (int)($report['submitted_by_user_id'] ?? 0);
                if ($submittedByUserId <= 0) {
                    $submittedByName = '';
                }
                $samePreparedAndSubmittedUser = $preparedByUserId > 0
                    && $submittedByUserId > 0
                    && $preparedByUserId === $submittedByUserId;
                $reportStatusClass = match($displayReportStatus) {
                    'Submitted' => 'status-report-submitted',
                    'Checked' => 'status-report-checked',
                    'Returned' => 'status-report-returned',
                    default => 'status-report-open'
                };
                $reportStatusLabel = $displayReportStatus;
                $returnRemarks = trim((string)($report['remarks'] ?? ''));
                if ($displayReportStatus === 'Returned' && preg_match('/^\[Returned by [^:]+:\s*(.*?)\]$/s', $returnRemarks, $returnRemarkMatch)) {
                    $returnRemarks = trim($returnRemarkMatch[1]);
                }
                ?>
                <div class="modal shift-detail-modal" id="shiftModal_<?= $id ?>" role="dialog" aria-modal="true" aria-labelledby="shiftModalTitle_<?= $id ?>" aria-hidden="true">
                    <div class="modal-dialog modal-wide">
                        <div class="modal-header">
                            <div class="shift-detail-heading" style="display: flex; flex-direction: column; align-items: flex-start; gap: 3px;">
                                <div style="display: flex; align-items: center; flex-wrap: wrap; gap: 10px;">
                                    <h2 id="shiftModalTitle_<?= $id ?>" style="font-family: 'Poppins', 'Segoe UI', sans-serif; font-size: 18px; font-weight: 700; color: var(--primary); margin: 0;"><?= escapeHtml($report['shift']) ?> Shift Details</h2>
                                </div>
                                <div style="color: #64748b; font-size: 12px; line-height: 1.4;"><?= pi_date($report['business_date']) ?></div>
                            </div>
                            <div class="shift-detail-header-actions" style="display: flex; align-items: center; gap: 8px;">
                                <?php if ($displayReportStatus === 'Returned'): ?>
                                    <span class="status-pill status-report-open" style="font-size: 11px; font-weight: 700; padding: 3px 9px;">Open</span>
                                <?php endif; ?>
                                <span class="status-pill <?= escapeHtml($reportStatusClass) ?>" style="font-size: 11px; font-weight: 700; padding: 3px 9px;"><?= escapeHtml($reportStatusLabel) ?></span>
                                <button type="button" class="modal-close" data-close-modal aria-label="Close">×</button>
                            </div>
                        </div>
                        <div class="modal-body">
                            <?php if ($displayReportStatus === 'Returned' && $returnRemarks !== ''): ?>
                                <div class="shift-return-note" role="note">
                                    <strong>Return remarks:</strong>
                                    <span><?= escapeHtml($returnRemarks) ?></span>
                                </div>
                            <?php endif; ?>
                            <div class="shift-detail-meta" aria-label="Shift report activity" style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px 18px; margin: 0 0 16px; padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; color: #334155; font-size: 12px; line-height: 1.45;">
                                <span><strong style="color: #64748b;">Prepared by</strong> <?= escapeHtml((string)($report['prepared_by_name'] ?? $report['prepared_by'] ?? 'Unknown')) ?></span>
                                <?php if (!$samePreparedAndSubmittedUser && ($submittedByName !== '' || !empty($report['submitted_at']))): ?>
                                    <span><strong style="color: #64748b;">Submitted by</strong> <?= escapeHtml($submittedByName !== '' ? $submittedByName : 'Unknown') ?><?php if (!empty($report['submitted_at'])): ?> · <time datetime="<?= escapeHtml(str_replace(' ', 'T', (string)$report['submitted_at'])) ?>"><?= escapeHtml(date('M j, Y, g:i A', strtotime((string)$report['submitted_at']))) ?></time><?php endif; ?></span>
                                <?php endif; ?>
                                <?php if ($displayReportStatus === 'Checked' && !empty($report['verified_at'])): ?>
                                    <span><strong style="color: #64748b;">Verified by</strong> <?= escapeHtml((string)($report['verified_by_name'] ?? $report['checked_by'] ?? 'Manager')) ?> · <time datetime="<?= escapeHtml(str_replace(' ', 'T', (string)$report['verified_at'])) ?>"><?= escapeHtml(date('M j, Y, g:i A', strtotime((string)$report['verified_at']))) ?></time></span>
                                <?php endif; ?>
                                <?php if ($report['status'] === 'Returned for Correction' && !empty($report['returned_at'])): ?>
                                    <span><strong style="color: #64748b;">Returned by</strong> <?= escapeHtml((string)($report['returned_by_name'] ?? 'Unknown')) ?> · <time datetime="<?= escapeHtml(str_replace(' ', 'T', (string)$report['returned_at'])) ?>"><?= escapeHtml(date('M j, Y, g:i A', strtotime((string)$report['returned_at']))) ?></time></span>
                                <?php endif; ?>
                            </div>

                            <div class="shift-metrics-grid">
                                <div class="shift-metric-card card-primary" style="padding: 12px 14px; background: #eff6ff; border: 1.5px solid #bfdbfe; border-radius: 8px;">
                                    <div class="metric-label" style="font-family: 'Poppins', 'Segoe UI', sans-serif; font-size: 11px; color: var(--muted); text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">Total Revenue</div>
                                    <div class="metric-value" style="font-size: 27px; font-weight: 700; color: var(--primary); margin-top: 4px; font-variant-numeric: tabular-nums;"><?= formatAmount($totals['amount']) ?></div>
                                </div>
                                <div class="shift-metric-card" style="padding: 12px 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;">
                                    <div class="metric-label" style="font-family: 'Poppins', 'Segoe UI', sans-serif; font-size: 11px; color: var(--muted); text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">Cash Handover</div>
                                    <div class="metric-value" style="font-size: 21px; font-weight: 700; color: #166534; margin-top: 4px; font-variant-numeric: tabular-nums;"><?= formatAmount($totals['cash_amount']) ?></div>
                                </div>
                                <div class="shift-metric-card" style="padding: 12px 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;">
                                    <div class="metric-label" style="font-family: 'Poppins', 'Segoe UI', sans-serif; font-size: 11px; color: var(--muted); text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">Card</div>
                                    <div class="metric-value" style="font-size: 21px; font-weight: 700; color: <?= (float)$totals['card_amount'] > 0 ? '#1e293b' : '#94a3b8' ?>; margin-top: 4px; font-variant-numeric: tabular-nums;"><?= formatAmount($totals['card_amount']) ?></div>
                                </div>
                                <div class="shift-metric-card" style="padding: 12px 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;">
                                    <div class="metric-label" style="font-family: 'Poppins', 'Segoe UI', sans-serif; font-size: 11px; color: var(--muted); text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">Online</div>
                                    <div class="metric-value" style="font-size: 21px; font-weight: 700; color: <?= (float)$totals['online_amount'] > 0 ? '#1e293b' : '#94a3b8' ?>; margin-top: 4px; font-variant-numeric: tabular-nums;"><?= formatAmount($totals['online_amount']) ?></div>
                                </div>
                            </div>

                            <div style="display: flex; align-items: center; gap: 8px; margin: 0 0 10px;">
                                <h3 style="font-size: 14px; font-weight: 600; color: var(--primary); margin: 0;">Itemized Shift Transactions</h3>
                                <span style="display: inline-flex; align-items: center; min-width: 22px; justify-content: center; padding: 2px 7px; border-radius: 999px; background: #e2e8f0; color: #475569; font-size: 11px; font-weight: 700; font-variant-numeric: tabular-nums;"><?= count($transactions) ?></span>
                            </div>
                            <?php if (!$transactions): ?>
                                <p class="empty-state">No transactions recorded for this shift.</p>
                            <?php else: ?>
                                <div class="table-wrap shift-transaction-table-wrap">
                                    <table class="data-table transaction-table shift-transaction-table">
                                        <thead>
                                            <tr>
                                                <th style="white-space: nowrap;">Control Number</th>
                                                <th class="shift-category-heading">Category</th>
                                                <th class="numeric shift-payment-amount">Cash</th>
                                                <th class="numeric shift-payment-amount">Card</th>
                                                <th class="numeric shift-payment-amount">Online</th>
                                                <th class="shift-actions-heading">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($transactions as $transaction): ?>
                                                <?php
                                                $txItems = $allRevenueItems[(int)$transaction['id']] ?? [];
                                                if (!$txItems) {
                                                    $txItems = [[
                                                        'control_number' => $transaction['control_number'],
                                                        'category' => $transaction['revenue_category'],
                                                        'other_description' => $transaction['other_revenue_description'] ?? '',
                                                        'amount' => $transaction['amount'],
                                                        'payments' => [
                                                            'Cash' => (float)$transaction['cash_amount'],
                                                            'Card' => (float)$transaction['card_amount'],
                                                            'Online' => (float)$transaction['online_amount'],
                                                        ],
                                                    ]];
                                                }
                                                $isDeposit = ($transaction['revenue_category'] === 'Guest Deposit') ||
                                                    ($transaction['revenue_category'] === 'Room' && ($transaction['room_transaction_type'] ?? '') === 'Guest Deposit');
                                                $gdRecord = $isDeposit ? ($guestDepositsByColId[(int)$transaction['id']] ?? ($guestDepositsByDepNum[$transaction['control_number']] ?? null)) : null;
                                                ?>
                                                <?php foreach ($txItems as $itemIndex => $item): ?>
                                                    <?php
                                                    $reportItemCategory = $item['category'] === 'Others'
                                                        ? ($item['other_description'] ?: 'Others')
                                                        : canonicalRevenueCategory((string)$item['category']);
                                                    $reportItemControlNumber = trim((string)($item['control_number'] ?? '')) ?: (string)$transaction['control_number'];
                                                    $itemPayments = $item['payments'] ?? [];
                                                    $itemCash = (float)($itemPayments['Cash'] ?? 0);
                                                    $itemCard = (float)($itemPayments['Card'] ?? 0);
                                                    $itemOnline = (float)($itemPayments['Online'] ?? 0);
                                                    if (count($txItems) === 1 && !$itemPayments) {
                                                        $itemCash = (float)$transaction['cash_amount'];
                                                        $itemCard = (float)$transaction['card_amount'];
                                                        $itemOnline = (float)$transaction['online_amount'];
                                                    }
                                                    $itemIsDeposit = $item['category'] === 'Guest Deposit' ||
                                                        ($transaction['revenue_category'] === 'Room' && ($transaction['room_transaction_type'] ?? '') === 'Guest Deposit');
                                                    ?>
                                                    <tr data-transaction-row
                                                        data-date="<?= escapeHtml($transaction['transaction_date']) ?>"
                                                        data-status="<?= escapeHtml($transaction['status']) ?>"
                                                        data-control-number="<?= escapeHtml($reportItemControlNumber) ?>"
                                                        data-category="<?= escapeHtml($reportItemCategory) ?>"
                                                        data-transaction-status="<?= escapeHtml($transaction['status']) ?>">
                                                        <td>
                                                            <span style="font-weight: 700; color: #0d3562;"><?= escapeHtml($reportItemControlNumber) ?></span>
                                                            <?php if ($itemIndex === 0 && !empty($transaction['batch_reference'])): ?>
                                                                <span class="batch-tag" title="Batch Reference: <?= escapeHtml($transaction['batch_reference']) ?>">Batch</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="shift-category-cell">
                                                            <strong><?= escapeHtml($reportItemCategory) ?></strong>
                                                            <span hidden data-revenue-report-item data-control-number="<?= escapeHtml($reportItemControlNumber) ?>" data-category="<?= escapeHtml($reportItemCategory) ?>" data-amount="<?= escapeHtml(number_format((float)$item['amount'], 2, '.', '')) ?>"></span>
                                                            <?php if ($itemIsDeposit): ?>
                                                                <span class="status-pill status-report-open" style="font-size: 11px; padding: 2px 7px; margin-left: 4px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;">Guest Deposit</span>
                                                            <?php endif; ?>
                                                            <?php if ($itemIndex === 0 && $gdRecord && !empty($gdRecord['guest_name'])): ?>
                                                                <div style="font-size: 11px; color: var(--muted); margin-top: 2px;"><?= escapeHtml($gdRecord['guest_name']) ?><?= !empty($gdRecord['accommodation_details']) ? ' · ' . escapeHtml($gdRecord['accommodation_details']) : '' ?></div>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="numeric shift-payment-amount" style="color: <?= $itemCash > 0 ? '#1e293b' : '#94a3b8' ?>;"><?= formatAmount($itemCash) ?></td>
                                                        <td class="numeric shift-payment-amount" style="color: <?= $itemCard > 0 ? '#1e293b' : '#94a3b8' ?>;"><?= formatAmount($itemCard) ?></td>
                                                        <td class="numeric shift-payment-amount" style="color: <?= $itemOnline > 0 ? '#1e293b' : '#94a3b8' ?>;"><?= formatAmount($itemOnline) ?></td>
                                                        <td class="shift-row-actions">
                                                            <div class="shift-row-actions-inner">
                                                            <?php if ($itemIsDeposit): ?>
                                                                <button type="button" class="btn btn-secondary btn-sm" onclick="openDepositDetailsModal(<?= escapeHtml(json_encode($gdRecord ?: ['collection_id' => $transaction['id'], 'deposit_number' => $reportItemControlNumber, 'amount_received' => $item['amount'], 'status' => 'Active Deposit'])) ?>, <?= (int)$id ?>)" style="padding: 4px 8px; font-size: 12px; font-weight: 600; white-space: nowrap; color: var(--primary);">Deposit &amp; Refund</button>
                                                            <?php endif; ?>
                                                            <?php if ($itemIndex === 0 && (
                                                                $report['status'] === 'Open' ||
                                                                (
                                                                    $report['status'] === 'Returned for Correction' &&
                                                                    auth_is_staff_role_name((string)$authUser['role']) &&
                                                                    $isReportOwner
                                                                )
                                                            ) && $transaction['status'] === 'Posted' && auth_user_can($pdo, 'Collections & Revenue', 'edit') && auth_is_staff_or_manager_role_name((string)$authUser['role']) && $isReportOwner): ?>
                                                                <a class="btn btn-primary btn-sm shift-transaction-edit-btn" href="collections.php?report_id=<?= $id ?>&amp;collection_id=<?= (int)$transaction['id'] ?>&amp;edit=1#reportEditor" aria-label="Edit receipt <?= escapeHtml($transaction['control_number']) ?>" title="Edit receipt <?= escapeHtml($transaction['control_number']) ?>">
                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg>
                                                                </a>
                                                            <?php else: ?>
                                                                <span style="color: #94a3b8;">—</span>
                                                            <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endforeach; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr style="background: #f8fafc; border-top: 1px solid #e2e8f0;">
                                                <th colspan="2" style="text-align: left;">Total</th>
                                                <td class="numeric shift-payment-amount"><?= formatAmount($totals['cash_amount']) ?></td>
                                                <td class="numeric shift-payment-amount"><?= formatAmount($totals['card_amount']) ?></td>
                                                <td class="numeric shift-payment-amount"><?= formatAmount($totals['online_amount']) ?></td>
                                                <td></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                                <?php
                                $transactionsWithRemarks = array_values(array_filter($transactions, static fn($transaction) => trim((string)($transaction['remarks'] ?? '')) !== ''));
                                ?>
                                <?php if ($transactionsWithRemarks): ?>
                                    <div class="shift-transaction-notes">
                                        <strong>Notes</strong>
                                        <div class="shift-transaction-notes-list">
                                            <?php foreach ($transactionsWithRemarks as $notedTransaction): ?>
                                                <div><span><?= escapeHtml((string)$notedTransaction['control_number']) ?></span><?= escapeHtml((string)$notedTransaction['remarks']) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>

                            <!-- Verification and Action Bar (Below Transactions) -->
                            <?php if ($displayReportStatus !== 'Checked' || ($report['status'] === 'Checked' && $isManager && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'check') && empty($report['cash_received_at']))): ?>
                            <div class="shift-footer-actions">
                                <?php if (in_array($report['status'], ['Submitted for Review', 'Submitted'], true)): ?>
                                <div class="shift-footer-status">
                                    <?php if (in_array($report['status'], ['Submitted for Review', 'Submitted'], true)): ?>
                                        <span class="status-pill status-report-submitted" style="font-size: 12px; font-weight: 600; padding: 5px 12px;">Submitted</span>
                                        <?php if (!empty($report['cash_received_at'])): ?>
                                            <span style="font-size: 12px; color: var(--muted);">Cash receipt recorded by <?= escapeHtml((string)($report['cash_received_by'] ?? '')) ?> on <?= escapeHtml((string)$report['cash_received_at']) ?></span>
                                        <?php else: ?>
                                            <span style="font-size: 12px; color: var(--muted);">Cash receipt not recorded</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <div class="shift-footer-controls">
                                    <?php if ($report['status'] === 'Open'): ?>
                                        <?php if (
                                            $isManager
                                            && $isReportOwner
                                            && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'submit')
                                        ): ?>
                                            <form method="post" action="collections.php" data-confirm-message="Submit your shift summary for your direct verification?">
                                                <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                                                <input type="hidden" name="action" value="submit_manager_shift">
                                                <input type="hidden" name="report_id" value="<?= $id ?>">
                                                <button type="submit" class="btn btn-primary btn-sm" style="font-weight: 600; padding: 6px 14px;">Submit</button>
                                            </form>
                                        <?php elseif (
                                            auth_is_staff_role_name((string)$authUser['role'])
                                            && $isReportOwner
                                            && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'submit')
                                        ): ?>
                                            <form method="post" action="collections.php" data-confirm-message="<?= escapeHtml(($wasReturnedToStaff ? 'Resubmit' : 'Submit') . ' this ' . (string)$report['shift'] . ' Shift Summary with ' . formatAmount($totals['amount']) . ' total collected (' . formatAmount($totals['cash_amount']) . ' cash, ' . formatAmount($totals['card_amount']) . ' card, ' . formatAmount($totals['online_amount']) . ' online) for Manager review?') ?>">
                                                <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                                                <input type="hidden" name="action" value="submit_shift">
                                                <input type="hidden" name="report_id" value="<?= $id ?>">
                                                <button type="submit" class="btn btn-primary btn-sm" style="font-weight: 600; padding: 6px 14px;"><?= $wasReturnedToStaff ? 'Resubmit for Review' : 'Submit' ?></button>
                                            </form>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <?php if (
                                        $report['status'] === 'Returned for Correction'
                                        && auth_is_staff_role_name((string)$authUser['role'])
                                        && $isReportOwner
                                        && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'submit')
                                    ): ?>
                                        <form method="post" action="collections.php" data-confirm-message="Resubmit the corrected shift summary for Manager review?">
                                            <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                                            <input type="hidden" name="action" value="submit_shift">
                                            <input type="hidden" name="report_id" value="<?= $id ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" style="font-weight: 600; padding: 6px 14px;">Resubmit for Review</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if (
                                        in_array($report['status'], ['Open', 'Submitted for Review', 'Submitted'], true)
                                        && $isShiftReviewer
                                        && (!$isReportOwner || $isAdmin)
                                    ): ?>
                                        <form method="post" action="collections.php" class="shift-return-form">
                                            <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                                            <input type="hidden" name="action" value="return_shift">
                                            <input type="hidden" name="report_id" value="<?= $id ?>">
                                            <input name="return_reason" type="text" maxlength="150" placeholder="Reason to return to staff..." required>
                                            <button type="submit" class="btn btn-secondary btn-sm">Return</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if (
                                        in_array($report['status'], ['Open', 'Submitted for Review', 'Submitted'], true)
                                        && $isShiftReviewer
                                    ): ?>
                                        <form class="shift-check-form" method="post" action="collections.php" data-confirm-message="Verify this shift summary?">
                                            <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                                            <input type="hidden" name="action" value="check_shift">
                                            <input type="hidden" name="report_id" value="<?= $id ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" style="font-weight: 600; padding: 6px 14px;"><?= $isReportOwner ? 'Check and Finalize Own Shift' : 'Verify' ?></button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if (
                                        $report['status'] === 'Checked'
                                        && $isManager
                                        && auth_user_can($pdo, 'Daily Sales / Shift Summary', 'check')
                                        && empty($report['cash_received_at'])
                                    ): ?>
                                        <form method="post" action="collections.php" data-confirm-message="<?= escapeHtml('Record receipt of ' . formatAmount($totals['cash_amount']) . ' cash for this previously reviewed shift?') ?>">
                                            <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                                            <input type="hidden" name="action" value="confirm_cash">
                                            <input type="hidden" name="report_id" value="<?= $id ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" style="background: #166534; border-color: #166534; font-weight: 600; padding: 6px 14px;">Record Cash Receipt</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($unlinkedCollections): ?>
            <section class="panel unlinked-panel" data-collection-tab-panel="shift-reports"
                aria-hidden="<?= $activeCollectionView === 'shift-reports' ? 'false' : 'true' ?>"
                <?= $activeCollectionView === 'shift-reports' ? '' : 'hidden' ?>>
                <div class="panel-header">
                    <div>
                        <h2 class="panel-title">Unlinked Legacy Transactions</h2>
                        <p class="panel-subtitle">Older collection records not linked to a shift report are preserved here.</p>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table transaction-table legacy-transaction-table">
                        <thead>
                            <tr>
                                <th>Date</th><th>Control Number</th><th>Category</th>
                                <th class="numeric">Cash</th><th class="numeric">Card</th>
                                <th class="numeric">Online</th>
                                <th class="numeric">Total</th><th>Remarks</th><th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($unlinkedCollections as $transaction): ?>
                                <?php
                                $legacyCategory = $transaction['revenue_category'] === 'Others'
                                    ? ($transaction['other_revenue_description'] ?: 'Others')
                                    : canonicalRevenueCategory((string)$transaction['revenue_category']);
                                ?>
                                <tr data-unlinked-row
                                    data-date="<?= escapeHtml($transaction['transaction_date']) ?>"
                                    data-status="<?= escapeHtml($transaction['status']) ?>"
                                    data-control-number="<?= escapeHtml($transaction['control_number']) ?>">
                                    <td><?= pi_date($transaction['transaction_date']) ?></td>
                                    <td>
                                        <span style="font-weight: 700; color: #0d3562;"><?= escapeHtml($transaction['control_number']) ?></span>
                                        <?php if (!empty($transaction['batch_reference'])): ?>
                                            <span class="batch-tag" title="Batch Reference: <?= escapeHtml($transaction['batch_reference']) ?>">Batch</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="legacy-category-cell">
                                        <?php
                                        $txItems = $allRevenueItems[(int)$transaction['id']] ?? [];
                                        if (count($txItems) > 1): ?>
                                            <div class="cat-breakdown-tags">
                                                <?php foreach ($txItems as $it): ?>
                                                                     <span class="cat-tag"><?= escapeHtml($it['category'] === 'Others' ? ($it['other_description'] ?: 'Others') : canonicalRevenueCategory((string)$it['category'])) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <?= escapeHtml($legacyCategory === 'Multiple' ? 'Revenue breakdown unavailable' : $legacyCategory) ?>
                                        <?php endif; ?>
                                         <?php foreach (($allRevenueItems[(int)$transaction['id']] ?? []) as $reportItem): ?>
                                             <?php
                                             $reportItemCategory = $reportItem['category'] === 'Others'
                                                 ? ($reportItem['other_description'] ?: 'Others')
                                                 : canonicalRevenueCategory((string)$reportItem['category']);
                                             $reportItemControlNumber = trim((string)($reportItem['control_number'] ?? '')) ?: (string)$transaction['control_number'];
                                             ?>
                                             <span hidden data-revenue-report-item data-control-number="<?= escapeHtml($reportItemControlNumber) ?>" data-category="<?= escapeHtml($reportItemCategory) ?>" data-amount="<?= escapeHtml(number_format((float)$reportItem['amount'], 2, '.', '')) ?>"></span>
                                         <?php endforeach; ?>
                                    </td>
                                    <td class="numeric"><?= formatAmount($transaction['cash_amount']) ?></td>
                                    <td class="numeric"><?= formatAmount($transaction['card_amount']) ?></td>
                                    <td class="numeric"><?= formatAmount($transaction['online_amount']) ?></td>
                                    <td class="numeric"><?= formatAmount($transaction['amount']) ?></td>
                                    <td><?= escapeHtml($transaction['remarks'] ?: '—') ?></td>
                                    <td><?= escapeHtml($transaction['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
        <?php if ($canViewCollections): ?>
            <section class="daily-register-view" id="dailyRegisterPanel" role="tabpanel" aria-labelledby="dailyRegisterTab"
                data-collection-tab-panel="daily-register" aria-hidden="<?= $activeCollectionView === 'daily-register' ? 'false' : 'true' ?>"
                <?= $activeCollectionView === 'daily-register' ? '' : 'hidden' ?>>
                <section class="panel revenue-charts-card" aria-label="Revenue charts">
                    <form method="get" action="collections.php" class="revenue-chart-filters" id="revenueChartFilters">
                        <input type="hidden" name="collection_view" value="daily-register">
                        <div class="revenue-chart-filter-row">
                            <div class="filter-field">
                                <label for="revenueChartRange">Date range</label>
                                <select id="revenueChartRange" name="revenue_chart_range">
                                    <option value="today" <?= $revenueChartRange === 'today' ? 'selected' : '' ?>>Today</option>
                                    <option value="this_week" <?= $revenueChartRange === 'this_week' ? 'selected' : '' ?>>This Week</option>
                                    <option value="this_month" <?= $revenueChartRange === 'this_month' ? 'selected' : '' ?>>This Month</option>
                                    <option value="custom_range" <?= $revenueChartRange === 'custom_range' ? 'selected' : '' ?>>Custom Range</option>
                                </select>
                            </div>
                            <div class="filter-field">
                                <label for="revenueChartPeriod">Revenue period</label>
                                <select id="revenueChartPeriod" name="revenue_chart_period">
                                    <option value="daily" <?= $revenueChartPeriod === 'daily' ? 'selected' : '' ?>>Daily</option>
                                    <option value="monthly" <?= $revenueChartPeriod === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                                </select>
                            </div>
                        </div>
                        <div class="revenue-chart-custom-row" id="revenueChartCustomRange"
                            <?= $revenueChartRange === 'custom_range' ? '' : 'hidden' ?>>
                            <div class="filter-field">
                                <label for="revenueChartStart">Start date</label>
                                <input type="date" id="revenueChartStart" name="revenue_chart_start"
                                    value="<?= escapeHtml($revenueChartStart) ?>" required
                                    <?= $revenueChartCustomDatesValid ? 'max="' . escapeHtml($revenueChartEnd) . '"' : '' ?>
                                    <?= $revenueChartRange === 'custom_range' ? '' : 'disabled' ?>>
                            </div>
                            <div class="filter-field">
                                <label for="revenueChartEnd">End date</label>
                                <input type="date" id="revenueChartEnd" name="revenue_chart_end"
                                    value="<?= escapeHtml($revenueChartEnd) ?>" required
                                    <?= $revenueChartCustomDatesValid ? 'min="' . escapeHtml($revenueChartStart) . '"' : '' ?>
                                    <?= $revenueChartRange === 'custom_range' ? '' : 'disabled' ?>>
                            </div>
                        </div>
                    </form>
                    <?= $dailyRegisterChartsMarkup ?>
                </section>
                <section class="panel daily-register-card" aria-label="Daily Collection Register">
                    <form method="get" action="collections.php" class="daily-register-filters">
                        <input type="hidden" name="collection_view" value="daily-register">
                        <div class="daily-register-filter-row">
    <div class="filter-field">
        <label for="registerDate">Date</label>
        <input type="date" id="registerDate" name="register_date" value="<?= escapeHtml($registerDate) ?>" required>
    </div>
    <div class="filter-field">
        <label for="registerShift">Shift</label>
        <select id="registerShift" name="register_shift">
            <option value="">All shifts</option>
            <option value="Opening" <?= $registerShift === 'Opening' ? 'selected' : '' ?>>Opening</option>
            <option value="Closing" <?= $registerShift === 'Closing' ? 'selected' : '' ?>>Closing</option>
        </select>
    </div>
                            <div class="filter-field">
                                <label for="registerPaymentStatus">Payment status</label>
                                <select id="registerPaymentStatus" name="register_payment_status">
                                    <option value="">All Status</option>
                                    <?php foreach (['Paid', 'Partially Paid', 'Unpaid'] as $paymentStatusOption): ?>
                                        <option value="<?= escapeHtml($paymentStatusOption) ?>" <?= $registerPaymentStatus === $paymentStatusOption ? 'selected' : '' ?>><?= escapeHtml($paymentStatusOption) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary">Apply filters</button>
                        </div>
                    </form>
                    <?php ob_start(); ?>
                    <div id="dailyRegisterSummary" class="daily-register-summary">
                    <?php if ($registerError !== ''): ?>
                        <div class="notice notice-error" role="alert"><?= escapeHtml($registerError) ?></div>
                    <?php endif; ?>
                    <div class="register-summary-grid">
                    <div class="register-summary-card register-summary-total"><span>Total Revenue</span><strong><?= formatAmount($registerSummary['revenue_total']) ?></strong></div>
                    <div class="register-summary-card"><span>Cash Received</span><strong><?= formatAmount($registerSummary['cash_total']) ?></strong></div>
                    <div class="register-summary-card"><span>Card Received</span><strong><?= formatAmount($registerSummary['card_total']) ?></strong></div>
                    <div class="register-summary-card"><span>Online Received</span><strong><?= formatAmount($registerSummary['online_total']) ?></strong></div>
                    <div class="register-summary-card"><span>Total Paid / Collected</span><strong><?= formatAmount($registerSummary['paid_total']) ?></strong></div>
                    <div class="register-summary-card register-summary-outstanding"><span>Outstanding Balance</span><strong><?= formatAmount($registerSummary['balance_total']) ?></strong></div>
                </div>
                    </div>
                    <?php $dailyRegisterSummaryMarkup = (string)ob_get_clean(); ?>
                    <?= $dailyRegisterSummaryMarkup ?>
                <?php ob_start(); ?>
                <div id="dailyRegisterResults" class="daily-register-results" aria-labelledby="dailyRegisterHeading">
                <div class="daily-register-header">
                    <h2 id="dailyRegisterHeading">Daily Register</h2>
                    <div class="report-export-menu-wrap daily-register-export-menu-wrap">
                        <button type="button" class="report-export-toggle daily-register-export-toggle" id="dailyRegisterExportToggle" aria-label="Export daily register" aria-haspopup="menu" aria-controls="dailyRegisterExportMenu" aria-expanded="false">
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                <path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" />
                            </svg>
                        </button>
                        <div class="report-export-menu daily-register-export-menu" id="dailyRegisterExportMenu" role="menu" aria-label="Daily register export options" hidden>
                            <button type="button" id="downloadDailyRegister" role="menuitem">Download PDF</button>
                            <button type="button" id="exportDailyRegisterExcel" role="menuitem">Export Excel (.xlsx)</button>
                        </div>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="data-table daily-register-table">
                        <thead>
                            <tr>
                                <th>Control Number</th>
                                <th>Revenue Breakdown</th>
                                <th>Shift</th>
                                <th class="numeric">Revenue Total</th>
                                <th class="numeric">Total Paid</th>
                                <th class="numeric">Balance Due</th>
                                <th>Payment Status</th>
                                <th>Encoded By</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$registerRows): ?>
                                <tr><td colspan="8" class="empty-state">No receipts found for the selected filters.</td></tr>
                            <?php else: ?>
                                <?php foreach ($registerRows as $registerRow): ?>
                                    <?php
                                    $registerItems = $allRevenueItems[(int)$registerRow['id']] ?? [];
                                    $registerStatusClass = $registerRow['payment_status'] === 'Paid'
                                        ? 'register-status-paid'
                                        : ($registerRow['payment_status'] === 'Partially Paid' ? 'register-status-partial' : 'register-status-unpaid');
                                    ?>
                                    <tr>
                                        <td><strong><?= escapeHtml($registerRow['control_number']) ?></strong></td>
                                        <td class="register-breakdown-cell">
                                            <ul class="register-breakdown-inline">
                                                <?php if ($registerItems): ?>
                                                    <?php foreach ($registerItems as $registerItem): ?>
                                                        <?php $registerItemControl = trim((string)($registerItem['control_number'] ?? '')) ?: (string)$registerRow['control_number']; ?>
                                                        <li><span><strong>#<?= escapeHtml($registerItemControl) ?></strong> · <?= escapeHtml($registerItem['category'] === 'Others' ? ($registerItem['other_description'] ?: 'Others') : canonicalRevenueCategory((string)$registerItem['category'])) ?></span><strong><?= formatAmount($registerItem['amount']) ?></strong></li>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <li><span><?= escapeHtml($registerRow['revenue_category'] === 'Others' ? ($registerRow['other_revenue_description'] ?: 'Others') : ($registerRow['revenue_category'] ? canonicalRevenueCategory((string)$registerRow['revenue_category']) : 'Legacy category details unavailable')) ?></span><strong><?= formatAmount($registerRow['revenue_total']) ?></strong></li>
                                                <?php endif; ?>
                                            </ul>
                                        </td>
                                        <td><?= escapeHtml($registerRow['shift'] ?: '—') ?></td>
                                        <td class="numeric"><?= formatAmount($registerRow['revenue_total']) ?></td>
                                        <td class="numeric"><?= formatAmount($registerRow['paid_total']) ?></td>
                                        <td class="numeric"><?= formatAmount($registerRow['balance_due']) ?></td>
                                        <td><span class="register-status <?= $registerStatusClass ?>"><?= escapeHtml($registerRow['payment_status']) ?></span></td>
                                        <td><?= escapeHtml($registerRow['entered_by'] ?: '—') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        </table>
                    </div>
                </div>
            <?php
            $dailyRegisterMarkup = ob_get_clean();
            if ($isDailyRegisterPartial) {
                ob_end_clean();
                header('Content-Type: text/html; charset=UTF-8');
                echo '<div id="dailyRegisterPartialResponse">';
                echo $dailyRegisterSummaryMarkup;
                echo $dailyRegisterMarkup;
                echo '</div>';
                exit;
            }
            echo $dailyRegisterMarkup;
            ?>
                </section>
            </section>
        <?php endif; ?>
    </main>
</div>

<div class="modal <?= $openAddModal ? 'show' : '' ?>" id="addCollectionModal" aria-hidden="<?= $openAddModal ? 'false' : 'true' ?>">
    <div class="modal-dialog modal-paper" id="reportEditor">
        <form method="POST" action="collections.php<?= $currentReport !== null ? '?report_id=' . (int) $currentReport['id'] . ($editingCollectionId !== null ? '&amp;collection_id=' . (int)$editingCollectionId : '') : '' ?>" id="addCollectionForm">
            <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
            <input type="hidden" name="action" value="save_report">
            <input type="hidden" name="report_id" id="selectedReportId" value="<?= $currentReport !== null ? (int) $currentReport['id'] : '' ?>">
            <input type="hidden" name="collection_id" id="selectedCollectionId" value="<?= $editingCollectionId !== null ? (int)$editingCollectionId : '' ?>">

            <div class="modal-header paper-report-heading">
                <?php if ($currentReport !== null && $editingCollectionId !== null): ?>
                    <button type="button" class="shift-editor-back-btn" data-return-shift-details="<?= (int)$currentReport['id'] ?>" aria-label="Back to Shift Details" title="Back to Shift Details">
                        <span aria-hidden="true">&#8592;</span>
                    </button>
                <?php endif; ?>
                <div>
                    <h2><?= $isBusinessAdmin ? 'Record Revenue &amp; Collections' : 'Daily Collections &amp; Revenue Report' ?></h2>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="paper-control-error" id="paperControlError" role="alert" style="display: none; background: #fee2e2; border: 1.5px solid #ef4444; color: #991b1b; padding: 10px 14px; border-radius: 8px; margin-bottom: 12px; font-size: 13px; font-weight: 500;"></div>
                <section class="receipt-info-section" aria-label="Receipt information">
                <div class="paper-report-meta">
                    <div class="form-field">
                        <label for="business_date">Date</label>
                        <input
                            type="date"
                            id="business_date"
                            name="business_date"
                            value="<?= escapeHtml($editorBusinessDate) ?>"
                            <?= $currentReport !== null ? 'readonly' : '' ?>
                            required>
                        <small class="field-validation-note" data-field-error="business_date" hidden></small>
                    </div>
                    <div class="form-field" id="shiftField">
                        <label for="shift">Shift</label>
                        <select id="shift" name="shift" required>
                            <option value="">Select shift</option>
                            <option value="Opening" <?= $editorShift === 'Opening' ? 'selected' : '' ?>>Opening</option>
                            <option value="Closing" <?= $editorShift === 'Closing' ? 'selected' : '' ?>>Closing</option>
                        </select>
                        <small class="field-validation-note" data-field-error="shift" hidden></small>
                    </div>
                    <input type="hidden" id="control_number_input" name="control_number_input" value="<?= escapeHtml($editorControlNumberInput) ?>">
                </div>
                </section>

                <div class="receipt-cards-container" id="receiptCardsContainer" data-categories="<?= escapeHtml(json_encode($paperCategoryOptions)) ?>">
                    <?php foreach ($editorReceipts as $recIndex => $receipt): ?>
                        <?php
                        $ctrl = $receipt['control_number'];
                        $items = $receipt['items'] ?? [];
                        $recSubtotal = 0.0;
                        foreach ($items as $it) {
                            $recSubtotal += (float)str_replace(',', '', (string)($it['amount'] ?? 0));
                        }
                        $cashVal = (float)str_replace(',', '', (string)($receipt['cash_amount'] ?? 0));
                        $cardVal = (float)str_replace(',', '', (string)($receipt['card_amount'] ?? 0));
                        $onlineVal = (float)str_replace(',', '', (string)($receipt['online_amount'] ?? 0));
                        $payTotal = $cashVal + $cardVal + $onlineVal;
                        $isBalanced = ($recSubtotal > 0 && abs($recSubtotal - $payTotal) < 0.009);
                        ?>
                        <div class="receipt-card" data-receipt-index="<?= $recIndex ?>" data-control-number="<?= escapeHtml($ctrl) ?>">
                            <div class="receipt-card-body">
                                <div class="receipt-items-container">
                                    <div class="receipt-items-toolbar">
                                        <div class="bulk-payment-control">
                                            <label for="bulkPaymentMethod<?= $recIndex ?>">Apply Payment Method to All</label>
                                            <select class="bulk-payment-method" id="bulkPaymentMethod<?= $recIndex ?>" aria-label="Payment method to apply to all revenue categories">
                                                <option value="Cash">Cash</option><option value="Card">Card</option><option value="Online">Online</option><option value="Mixed Payment">Mixed Payment</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="receipt-items-header">
                                        <span>Revenue Category</span>
                                        <span>Amount (₱)</span>
                                        <span>Control Number</span>
                                        <span class="payment-method-heading">Payment Method</span>
                                        <span></span>
                                    </div>
                                    <div class="receipt-items-list" data-items-for="<?= $recIndex ?>">
                                        <?php foreach ($items as $itemIndex => $item): ?>
                                            <div class="receipt-item-row" data-item-index="<?= $itemIndex ?>">
                                                <div class="category-select-wrap">
                                                    <select class="category-select" name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][category]" required>
                                                        <option value="">Choose category...</option>
                                                        <?php foreach ($paperCategoryOptions as $catOpt): ?>
                                                            <option value="<?= escapeHtml($catOpt) ?>" <?= $catOpt === $item['category'] ? 'selected' : '' ?>>
                                                                <?= escapeHtml($catOpt) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <div class="others-extra-wrap" style="<?= $item['category'] === 'Others' ? '' : 'display:none;' ?>">
                                                        <input type="text"
                                                               class="item-other-description"
                                                               name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][other_revenue_description]"
                                                               maxlength="255"
                                                               value="<?= escapeHtml($item['other_revenue_description'] ?? '') ?>"
                                                               placeholder="Enter your other revenue category..."
                                                               aria-label="Specify other revenue category"
                                                               <?= $item['category'] === 'Others' ? 'required' : 'hidden' ?>>
                                                    </div>
                                                    <small class="field-validation-note other-description-validation-note" hidden></small>
                                                    <small class="field-validation-note category-validation-note" hidden></small>
                                                </div>
                                                <div class="category-amount-wrap">
                                                    <div class="currency-input-prefix">
                                                        <span aria-hidden="true">₱</span>
                                                        <input type="text" inputmode="decimal" data-money-input
                                                               class="category-amount-input"
                                                               name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][amount]"
                                                               value="<?= escapeHtml($item['amount']) ?>"
                                                               placeholder="-"
                                                               required>
                                                    </div>
                                                    <small class="amount-validation-note" hidden>Enter an amount for this revenue category.</small>
                                                </div>
                                                <div class="category-control-number-wrap">
                                                    <input type="text" class="category-control-number" maxlength="30" autocomplete="off"
                                                           name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][control_number]"
                                                           value="<?= escapeHtml($item['control_number'] ?? '') ?>"
                                                           placeholder="-" aria-label="Control number for this revenue category" required>
                                                    <small class="field-validation-note control-number-validation-note" hidden></small>
                                                </div>
                                                <div class="category-payment-control">
                                                    <select class="category-payment-method" aria-label="Payment method for this revenue category">
                                                        <option value="Cash">Cash</option><option value="Card">Card</option><option value="Online">Online</option>
                                                    </select>
                                                    <div class="category-payment-allocation" aria-label="Payment allocation for this category" hidden>
                                                        <label>Cash <input type="text" inputmode="decimal" data-money-input class="category-payment-input" data-category-payment="Cash" name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][payments][Cash]" value="<?= escapeHtml(number_format((float)($item['payments']['Cash'] ?? 0), 2, '.', '')) ?>" placeholder="0.00"></label>
                                                        <label>Card <input type="text" inputmode="decimal" data-money-input class="category-payment-input" data-category-payment="Card" name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][payments][Card]" value="<?= escapeHtml(number_format((float)($item['payments']['Card'] ?? 0), 2, '.', '')) ?>" placeholder="0.00"></label>
                                                        <label>Online <input type="text" inputmode="decimal" data-money-input class="category-payment-input" data-category-payment="Online" name="receipts[<?= $recIndex ?>][items][<?= $itemIndex ?>][payments][Online]" value="<?= escapeHtml(number_format((float)($item['payments']['Online'] ?? 0), 2, '.', '')) ?>" placeholder="0.00"></label>
                                                    </div>
                                                </div>
                                                <div class="category-actions-wrap">
                                                    <button type="button" class="btn-remove-category" title="Remove Category" aria-label="Remove category" <?= count($items) <= 1 ? 'disabled' : '' ?>>&times;</button>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="receipt-items-footer">
                                        <button type="button" class="btn btn-secondary btn-sm btn-add-category" data-add-category-for="<?= $recIndex ?>">
                                            <span aria-hidden="true">+</span> Add Category
                                        </button>
                                    </div>
                                </div>

                                <input type="hidden" class="receipt-ctrl-hidden" name="receipts[<?= $recIndex ?>][control_number]" value="<?= escapeHtml($ctrl) ?>">
                                <div hidden>
                                    <input type="text" class="receipt-payment-input" data-pay-type="cash" name="receipts[<?= $recIndex ?>][cash_amount]" value="0.00" readonly>
                                    <input type="text" class="receipt-payment-input" data-pay-type="card" name="receipts[<?= $recIndex ?>][card_amount]" value="0.00" readonly>
                                    <input type="text" class="receipt-payment-input" data-pay-type="online" name="receipts[<?= $recIndex ?>][online_amount]" value="0.00" readonly>
                                </div>
                                <div class="receipt-remarks-section">
                                    <label for="receiptRemarks<?= $recIndex ?>">Remarks</label>
                                    <input type="text" id="receiptRemarks<?= $recIndex ?>" class="receipt-remarks-input" name="receipts[<?= $recIndex ?>][remarks]" maxlength="1000" value="<?= escapeHtml($receipt['remarks'] ?? '') ?>" placeholder="Remarks (optional)">
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Receipt Collection Summary -->
                <div class="batch-summary-bar" id="batchSummaryBar" hidden>
                    <div class="batch-summary-stat">
                        <span class="stat-label">Receipt Cash</span>
                        <strong class="stat-value" id="summaryCashTotal">₱0.00</strong>
                    </div>
                    <div class="batch-summary-stat">
                        <span class="stat-label">Receipt Card</span>
                        <strong class="stat-value" id="summaryCardTotal">₱0.00</strong>
                    </div>
                    <div class="batch-summary-stat">
                        <span class="stat-label">Receipt Online</span>
                        <strong class="stat-value" id="summaryOnlineTotal">₱0.00</strong>
                    </div>
                    <div class="batch-summary-stat highlight-total">
                        <span class="stat-label">Receipt Revenue Total</span>
                        <strong class="stat-value" id="summaryGrandTotal">₱0.00</strong>
                    </div>
                </div>

                <!-- Template for Dynamic Category Row -->
                <template id="receiptCategoryRowTemplate">
                    <div class="receipt-item-row" data-item-index="__ITEM_INDEX__">
                        <div class="category-select-wrap">
                            <select class="category-select" name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][category]" required>
                                <option value="">Choose category...</option>
                                <?php foreach ($paperCategoryOptions as $catOpt): ?>
                                    <option value="<?= escapeHtml($catOpt) ?>"><?= escapeHtml($catOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="others-extra-wrap" style="display:none;">
                                <input type="text"
                                       class="item-other-description"
                                       name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][other_revenue_description]"
                                       maxlength="255"
                                       placeholder="Enter your other revenue category..."
                                       aria-label="Specify other revenue category"
                                       hidden>
                            </div>
                            <small class="field-validation-note other-description-validation-note" hidden></small>
                            <small class="field-validation-note category-validation-note" hidden></small>
                        </div>
                        <div class="category-amount-wrap">
                            <div class="currency-input-prefix">
                                <span aria-hidden="true">₱</span>
                                <input type="text" inputmode="decimal" data-money-input
                                       class="category-amount-input"
                                       name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][amount]"
                                       value=""
                                       placeholder="-"
                                       required>
                            </div>
                            <small class="amount-validation-note" hidden>Enter an amount for this revenue category.</small>
                        </div>
                        <div class="category-control-number-wrap">
                            <input type="text" class="category-control-number" maxlength="30" autocomplete="off"
                                   name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][control_number]"
                                   value=""
                                   placeholder="CN" aria-label="Control number for this revenue category" required>
                            <small class="field-validation-note control-number-validation-note" hidden></small>
                        </div>
                        <div class="category-payment-control">
                            <select class="category-payment-method" aria-label="Payment method for this revenue category">
                                <option value="Cash">Cash</option><option value="Card">Card</option><option value="Online">Online</option>
                            </select>
                            <div class="category-payment-allocation" aria-label="Payment allocation for this category" hidden>
                                <label>Cash <input type="text" inputmode="decimal" data-money-input class="category-payment-input" data-category-payment="Cash" name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][payments][Cash]" value="0.00" placeholder="0.00"></label>
                                <label>Card <input type="text" inputmode="decimal" data-money-input class="category-payment-input" data-category-payment="Card" name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][payments][Card]" value="0.00" placeholder="0.00"></label>
                                <label>Online <input type="text" inputmode="decimal" data-money-input class="category-payment-input" data-category-payment="Online" name="receipts[__REC_INDEX__][items][__ITEM_INDEX__][payments][Online]" value="0.00" placeholder="0.00"></label>
                            </div>
                        </div>
                        <div class="category-actions-wrap">
                            <button type="button" class="btn-remove-category" title="Remove Category" aria-label="Remove category">&times;</button>
                        </div>
                    </div>
                </template>

                <!-- Template for Dynamic Receipt Card -->
                <template id="receiptCardTemplate">
                    <div class="receipt-card" data-receipt-index="__REC_INDEX__" data-control-number="__CTRL_NUM__">
                        <div class="receipt-card-body">
                            <div class="receipt-items-container">
                                <div class="receipt-items-toolbar">
                                    <div class="bulk-payment-control">
                                        <label>Apply Payment Method to All</label>
                                        <select class="bulk-payment-method" aria-label="Payment method to apply to all revenue categories">
                                            <option value="Cash">Cash</option><option value="Card">Card</option><option value="Online">Online</option><option value="Mixed Payment">Mixed Payment</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="receipt-items-header">
                                    <span>Revenue Category</span>
                                    <span>Amount (₱)</span>
                                    <span>Control Number</span>
                                    <span class="payment-method-heading">Payment Method</span>
                                    <span></span>
                                </div>
                                <div class="receipt-items-list" data-items-for="__REC_INDEX__">
                                    <!-- Items go here -->
                                </div>
                                <div class="receipt-items-footer">
                                    <button type="button" class="btn btn-secondary btn-sm btn-add-category" data-add-category-for="__REC_INDEX__">
                                        <span aria-hidden="true">+</span> Add Category
                                    </button>
                                </div>
                            </div>

                            <input type="hidden" class="receipt-ctrl-hidden" name="receipts[__REC_INDEX__][control_number]" value="__CTRL_NUM__">
                            <div hidden>
                                <input type="text" class="receipt-payment-input" data-pay-type="cash" name="receipts[__REC_INDEX__][cash_amount]" value="0.00" readonly>
                                <input type="text" class="receipt-payment-input" data-pay-type="card" name="receipts[__REC_INDEX__][card_amount]" value="0.00" readonly>
                                <input type="text" class="receipt-payment-input" data-pay-type="online" name="receipts[__REC_INDEX__][online_amount]" value="0.00" readonly>
                            </div>
                            <div class="receipt-remarks-section">
                                <label>Remarks</label>
                                <input type="text" class="receipt-remarks-input" name="receipts[__REC_INDEX__][remarks]" maxlength="1000" value="" placeholder="Remarks (optional)">
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            <div class="modal-footer paper-modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary"><?= $isBusinessAdmin ? 'Save Revenue' : 'Save Report' ?></button>
            </div>
        </form>
    </div>
</div>

<div class="modal" id="reportsModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <div class="modal-header">
            <div>
                <h2>Revenue Report</h2>
                <p>Filter the displayed revenue records by date and export or print the results.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>

        <div class="modal-body">
            <div class="report-filters">
                <div class="filter-field">
                    <label for="reportPeriodMode">Date filter</label>
                    <select id="reportPeriodMode">
                        <option value="range">Date range</option>
                        <option value="month">Month</option>
                    </select>
                </div>

                <div class="report-date-range" id="reportDateRangeFields">
                    <div class="filter-field">
                    <label for="reportDateFrom">Date from</label>
                    <input type="date" id="reportDateFrom">
                    </div>

                    <div class="filter-field">
                    <label for="reportDateTo">Date to</label>
                    <input type="date" id="reportDateTo">
                    </div>
                </div>

                <div class="filter-field" id="reportMonthField" hidden>
                    <label for="reportMonth">Month</label>
                    <input type="month" id="reportMonth">
                </div>

                <button type="button" class="btn btn-primary" id="generateReport">
                    Generate Report
                </button>

                <div class="report-export-menu-wrap">
                    <button type="button" class="report-export-toggle" id="reportExportToggle" aria-label="Download report" aria-haspopup="menu" aria-controls="reportExportMenu" aria-expanded="false" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                            <path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" />
                        </svg>
                    </button>
                    <div class="report-export-menu" id="reportExportMenu" role="menu" aria-label="Report export options" hidden>
                        <button type="button" id="printReport" role="menuitem" disabled>Download PDF</button>
                        <button type="button" id="exportExcel" role="menuitem" disabled>Export Excel (.xlsx)</button>
                    </div>
                </div>
            </div>

            <div class="report-generation-error" id="reportGenerationError" role="alert" hidden></div>
            <div id="reportOutput">
            <div class="report-summary">
                <div>
                    <div class="muted-text">Report Period</div>
                    <strong id="reportPeriod">All dates</strong>
                </div>
                <div>
                    <div class="muted-text">Transactions</div>
                    <strong id="reportTransactions">0</strong>
                </div>
            </div>

            <div class="table-wrap report-table-wrap">
                <table class="data-table" id="reportTable">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Control Number(s)</th>
                            <th>Description</th>
                            <th class="numeric">Cash</th>
                            <th class="numeric">Card</th>
                            <th class="numeric">Online</th>
                            <th class="numeric">Total</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody id="reportTableBody"></tbody>
                </table>
            </div>
            </div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>
                Close
            </button>
        </div>
    </div>
</div>

<!-- Modal: Inline Guest Deposit Details & Refund Management -->
<div class="modal" id="collectionDepositDetailModal" role="dialog" aria-modal="true" aria-hidden="true">
    <div class="modal-dialog modal-wide" style="max-width: 860px;">
        <div class="modal-header" style="padding: 20px 24px; border-bottom: 1.5px solid #e2e8f0;">
            <div>
                <h2 style="font-size: 21px; font-weight: 700; color: #1e293b; margin: 0 0 4px;">Guest Deposit &amp; Refund Management</h2>
                <p class="muted-text" style="font-size: 13px; color: #64748b; margin: 0;">Reservation intake, downpayment liability, stay completion, and refund exceptions.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>

        <div class="modal-body" style="padding: 22px 26px; max-height: calc(85vh - 130px); overflow-y: auto;">
            <!-- Deposit Overview Grid -->
            <div style="background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 18px 20px; margin-bottom: 20px;">
                <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0;">
                    <div>
                        <span style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">Deposit / Control No.</span>
                        <div style="font-size: 18px; font-weight: 800; color: #0d3562; margin-top: 2px;" id="gdmDepositNumber">—</div>
                    </div>
                    <div style="display: flex; gap: 8px; align-items: center;">
                        <span id="gdmStatusBadge" class="status-pill status-report-cash-received">Active Deposit</span>
                        <span id="gdmRefundBadge" class="status-pill status-report-open" style="display: none;">No Refund</span>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; font-size: 14px;">
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Workflow Classification:</span>
                        <strong style="color: #1e3a8a; font-size: 14px;">Room &middot; Guest Deposit (Advance)</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Guest Name:</span>
                        <strong style="color: #1e293b; font-size: 15px;" id="gdmGuestName">—</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Booking / Res Ref:</span>
                        <strong style="color: #1e293b; font-size: 15px;" id="gdmBookingRef">—</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Room / Cottage:</span>
                        <strong style="color: #1e293b; font-size: 15px;" id="gdmAccommodation">—</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Expected Stay Dates:</span>
                        <strong style="color: #1e293b; font-size: 15px;" id="gdmDates">—</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Total Reservation:</span>
                        <strong style="color: #1e293b; font-size: 15px;" id="gdmReservationTotal">₱0.00</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Deposit Received:</span>
                        <strong style="color: #166534; font-size: 16px;" id="gdmAmountReceived">₱0.00</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Remaining Balance:</span>
                        <strong style="color: #d97706; font-size: 15px;" id="gdmRemainingBalance">₱0.00</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Payment Status:</span>
                        <span class="status-pill status-report-open" id="gdmPaymentStatusBadge" style="display: inline-block; margin-top: 2px;">Unpaid</span>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Payment Method:</span>
                        <strong style="color: #1e293b; font-size: 15px;" id="gdmPaymentMethod">Cash</strong>
                    </div>
                    <div>
                        <span style="font-size: 12px; font-weight: 600; color: #64748b; display: block;">Disbursed Refund:</span>
                        <strong style="color: #991b1b; font-size: 15px;" id="gdmRefundedAmount">₱0.00</strong>
                    </div>
                </div>
            </div>

            <!-- Lifecycle Management Panels -->
            <div id="gdmActionSections">
                <!-- Panel A: Service Earned (Check-in Complete) -->
                <div id="gdmPanelServiceEarned" style="display: none; background: #f0fdf4; border: 1.5px solid #86efac; border-radius: 10px; padding: 16px 18px; margin-bottom: 16px;">
                    <div>
                        <h4 style="font-size: 15px; font-weight: 700; color: #166534; margin: 0 0 4px;">Accommodation Service Delivered</h4>
                        <p style="font-size: 13px; color: #15803d; margin: 0 0 10px;">The guest has checked in. This reclassifies the downpayment from liability (Account 2020) to earned Room Revenue (Account 4020).</p>
                    </div>
                    <form method="post" action="collections.php" style="display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap;" data-confirm-message="Apply this guest downpayment to earned Room Revenue (Account 4020)?">
                        <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                        <input type="hidden" name="action" value="gd_service_earned">
                        <input type="hidden" name="deposit_id" id="gdmSeDepositId" value="">
                        <input type="hidden" name="report_id" id="gdmSeReportId" value="">
                        <div style="flex: 1; min-width: 200px;">
                            <label style="font-size: 12px; font-weight: 600; color: #166534; display: block; margin-bottom: 3px;">Applicable Earned Amount (₱) *</label>
                            <input type="number" step="0.01" min="0.01" name="earned_amount" id="gdmSeEarnedAmount" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #86efac; border-radius: 8px; font-size: 14px; font-weight: 700; color: #166534;">
                        </div>
                        <button type="submit" class="btn btn-primary" style="background: #166534; border-color: #166534; min-height: 42px; font-weight: 600; padding: 8px 18px;">
                            ✓ Mark Service Delivered &amp; Earn Revenue
                        </button>
                    </form>
                </div>

                <!-- Panel B: Ordinary Cancellation (Default Non-Refundable Policy) -->
                <div id="gdmPanelCancel" style="display: none; background: #fffbeb; border: 1.5px solid #fde047; border-radius: 10px; padding: 16px 18px; margin-bottom: 16px;">
                    <h4 style="font-size: 15px; font-weight: 700; color: #854d0e; margin: 0 0 4px;">Ordinary Reservation Cancellation (Standard Non-Refundable Policy)</h4>
                    <p style="font-size: 13px; color: #92400e; margin: 0 0 10px;">Under resort policy, ordinary guest cancellations are strictly non-refundable. Funds are retained on record and zero cash movement occurs.</p>
                    <form method="post" action="collections.php" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;" data-confirm-message="Confirm cancellation of this reservation under standard non-refundable policy?">
                        <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                        <input type="hidden" name="action" value="gd_cancel">
                        <input type="hidden" name="deposit_id" id="gdmCancelDepositId" value="">
                        <input type="hidden" name="report_id" id="gdmCancelReportId" value="">
                        <input type="text" name="cancellation_reason" required placeholder="Reason for guest cancellation..." style="min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px; flex: 1; min-width: 260px;">
                        <button type="submit" class="btn btn-secondary" style="min-height: 42px; color: #991b1b; border-color: #fca5a5; font-weight: 600;">Cancel Reservation (Retain Deposit)</button>
                    </form>
                </div>

                <!-- Panel C: Request Emergency / Weather Refund Exception (Staff Submission) -->
                <div id="gdmPanelRequestRefund" style="display: none; background: #eff6ff; border: 1.5px solid #bfdbfe; border-radius: 10px; padding: 16px 18px; margin-bottom: 16px;">
                    <h4 style="font-size: 15px; font-weight: 700; color: #1e40af; margin: 0 0 4px;">Request Emergency / Weather Refund Exception</h4>
                    <p style="font-size: 13px; color: #1e3a8a; margin: 0 0 12px;">Staff can submit a formal refund request for management review (e.g. Typhoon warning, Coast Guard sea travel bans, or medical emergency).</p>
                    <form method="post" action="collections.php" style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                        <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                        <input type="hidden" name="action" value="gd_request_refund">
                        <input type="hidden" name="deposit_id" id="gdmReqDepositId" value="">
                        <input type="hidden" name="report_id" id="gdmReqReportId" value="">

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Exception Category *</label>
                            <select name="refund_category" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                                <option value="Severe Weather / Resort Closure">Severe Weather / Resort Closure</option>
                                <option value="Safety Concerns">Safety Concerns</option>
                                <option value="Resort-Initiated Cancellation">Resort-Initiated Cancellation</option>
                                <option value="Medical or Family Emergency">Medical or Family Emergency</option>
                                <option value="Other Approved Emergency">Other Approved Emergency</option>
                            </select>
                        </div>

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Requested Refund Amount (₱) *</label>
                            <input type="number" step="0.01" min="0.01" name="requested_amount" id="gdmReqAmountInput" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Reason &amp; Circumstances *</label>
                            <input type="text" name="refund_reason" required placeholder="Explain why an exception is requested (e.g. Typhoon Signal #2 port closure)..." style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Supporting Notes / Advisory Bulletin (Optional)</label>
                            <input type="text" name="supporting_notes" placeholder="PAGASA Bulletin #, Coast Guard Advisory, or Medical slip reference..." style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div style="grid-column: 1 / -1; display: flex; justify-content: flex-end;">
                            <button type="submit" class="btn btn-primary" style="min-height: 42px; font-weight: 600; padding: 8px 20px;">
                                Submit Exception Request for Review
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Panel D: Manager / Admin Review & Approval -->
                <div id="gdmPanelReviewRefund" style="display: none; background: #fdf4ff; border: 1.5px solid #f0abfc; border-radius: 10px; padding: 16px 18px; margin-bottom: 16px;">
                    <h4 style="font-size: 15px; font-weight: 700; color: #86198f; margin: 0 0 4px;">Manager / Admin Exception Authorization</h4>
                    <p style="font-size: 13px; color: #701a75; margin: 0 0 12px;">Review requested refund exception. <em>Important: Approval authorizes the payout on record; cash disbursement occurs in Step E below.</em></p>
                    
                    <div style="background: #fff; border: 1px solid #e9d5ff; border-radius: 8px; padding: 12px 14px; margin-bottom: 12px; font-size: 13px;">
                        <div>Requested by: <strong id="gdmRevRequester">—</strong> on <span id="gdmRevRequestedAt">—</span></div>
                        <div>Category: <strong id="gdmRevCategory">—</strong> &middot; Requested: <strong id="gdmRevAmount">₱0.00</strong></div>
                        <div style="margin-top: 4px; color: #475569;">Reason: <span id="gdmRevReason">—</span></div>
                    </div>

                    <?php if (auth_user_can($pdo, 'Guest Deposits', 'approve_refund') || auth_user_can($pdo, 'Collections & Revenue', 'approve_refund')): ?>
                    <form method="post" action="collections.php" style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                        <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                        <input type="hidden" name="action" value="gd_review_refund">
                        <input type="hidden" name="deposit_id" id="gdmRevDepositId" value="">
                        <input type="hidden" name="report_id" id="gdmRevReportId" value="">

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Review Decision *</label>
                            <select name="decision" id="gdmRevDecision" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                                <option value="Approve">✓ Approve Exception</option>
                                <option value="Reject">✕ Reject Exception</option>
                            </select>
                        </div>

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Approved Amount (₱) *</label>
                            <input type="number" step="0.01" min="0.01" name="approved_amount" id="gdmRevApprovedAmount" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Review Notes / Authorization Reason</label>
                            <input type="text" name="review_notes" placeholder="Enter review justification or rejection details..." style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div style="grid-column: 1 / -1; display: flex; justify-content: flex-end;">
                            <button type="submit" class="btn btn-primary" style="background: #86198f; border-color: #86198f; min-height: 42px; font-weight: 600; padding: 8px 20px;">
                                Save Review Decision
                            </button>
                        </div>
                    </form>
                    <?php else: ?>
                    <p style="font-size: 13px; color: #64748b; font-style: italic; margin: 0;">⏳ Waiting for an authorized Manager or Admin to review and authorize this refund exception.</p>
                    <?php endif; ?>
                </div>

                <!-- Panel E: Disburse Actual Cash / Bank Payout -->
                <div id="gdmPanelDisbursePayout" style="display: none; background: #f8fafc; border: 1.5px solid #94a3b8; border-radius: 10px; padding: 16px 18px; margin-bottom: 16px;">
                    <h4 style="font-size: 15px; font-weight: 700; color: #0f172a; margin: 0 0 4px;">Disburse Actual Refund Payout</h4>
                    <p style="font-size: 13px; color: #475569; margin: 0 0 12px;">This registers the actual payment handed to or transferred to the guest. Automatically records Dr 2020 (Guest Deposits) / Cr Cash/Bank in the General Ledger.</p>
                    
                    <?php if (auth_user_can($pdo, 'Guest Deposits', 'record_payment')): ?>
                    <form method="post" action="collections.php" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px;" data-confirm-message="Disburse this refund payout and create the General Ledger payment entry?">
                        <input type="hidden" name="_auth_csrf" value="<?= escapeHtml($authCsrf) ?>">
                        <input type="hidden" name="action" value="gd_disburse_refund">
                        <input type="hidden" name="deposit_id" id="gdmPayDepositId" value="">
                        <input type="hidden" name="report_id" id="gdmPayReportId" value="">

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Payout Amount (₱) *</label>
                            <input type="number" step="0.01" min="0.01" name="payout_amount" id="gdmPayAmount" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Payment Method *</label>
                            <select name="payout_method" required style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                                <option value="Cash">Cash</option>
                                <option value="GCash">GCash</option>
                            </select>
                        </div>

                        <div>
                            <label style="font-size: 13px; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">Reference # / Voucher</label>
                            <input type="text" name="payout_reference" placeholder="Check/Ref # or Voucher..." style="width: 100%; min-height: 42px; padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px;">
                        </div>

                        <div style="grid-column: 1 / -1; display: flex; justify-content: flex-end;">
                            <button type="submit" class="btn btn-primary" style="background: #0f172a; border-color: #0f172a; min-height: 42px; font-weight: 600; padding: 8px 20px;">
                                ✓ Disburse Payout &amp; Post to General Ledger
                            </button>
                        </div>
                    </form>
                    <?php else: ?>
                    <p style="font-size: 13px; color: #64748b; font-style: italic; margin: 0;">Manager or Administrator authorization required to record cash refund disbursement.</p>
                    <?php endif; ?>
                </div>

                <!-- Audit Log Section -->
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 16px; font-size: 12px; color: #64748b;">
                    <strong style="color: #334155; display: block; margin-bottom: 6px;">Lifecycle Audit Trail:</strong>
                    <div id="gdmAuditTrailDetails">No actions recorded yet.</div>
                </div>
            </div>
        </div>

        <div class="modal-footer" style="padding: 14px 24px; border-top: 1.5px solid #e2e8f0; display: flex; justify-content: flex-end;">
            <button type="button" class="btn btn-secondary" data-close-modal style="min-height: 42px; font-weight: 600; padding: 8px 20px;">Close</button>
        </div>
    </div>
</div>

<div class="modal shift-confirmation-modal" id="actionConfirmationModal" role="alertdialog" aria-modal="true"
    aria-labelledby="actionConfirmationTitle" aria-describedby="actionConfirmationMessage" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="actionConfirmationTitle">Confirm Action</h2>
                <p>Please review this action before continuing.</p>
            </div>
            <button type="button" class="modal-close" data-action-confirm-cancel aria-label="Cancel">×</button>
        </div>
        <div class="modal-body">
            <p id="actionConfirmationMessage"></p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-action-confirm-cancel>Cancel</button>
            <button type="button" class="btn btn-primary" id="actionConfirmationConfirm">Continue</button>
        </div>
    </div>
</div>

<?php if ($actionSuccessModal): ?>
<div class="modal show feedback-modal" id="feedbackSuccessModal" role="dialog" aria-modal="true"
    data-auto-dismiss-ms="3000" data-dismiss-fade-ms="600">
    <div class="modal-dialog" style="max-width: 520px; text-align: center; padding: 32px 28px; border-radius: 14px; background: #fff; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 8px 10px -6px rgba(0,0,0,0.1);">
        <div style="width: 58px; height: 58px; border-radius: 50%; background: <?= $actionSuccessModal['bg'] ?>; color: <?= $actionSuccessModal['color'] ?>; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px; font-size: 28px; font-weight: 700;">
            <?= $actionSuccessModal['icon'] ?>
        </div>
        <h3 style="font-size: 19px; font-weight: 700; color: #0f172a; margin: 0 0 8px;"><?= escapeHtml($actionSuccessModal['title']) ?></h3>
        <?php foreach ($successModalMessages as $messageIndex => $message): ?>
            <p role="status" style="color: #64748b; font-size: 14px; line-height: 1.5; margin: <?= $messageIndex === count($successModalMessages) - 1 ? '0' : '0 0 8px' ?>;"><?= escapeHtml($message) ?></p>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($actionErrorModal): ?>
<div class="modal show feedback-modal" id="feedbackErrorModal" role="dialog" aria-modal="true">
    <div class="modal-dialog" style="max-width: 440px; text-align: center; padding: 28px 24px; border-radius: 14px; background: #fff; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 8px 10px -6px rgba(0,0,0,0.1);">
        <div style="width: 58px; height: 58px; border-radius: 50%; background: #fee2e2; color: #dc2626; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px; font-size: 28px; font-weight: 700;">
            ✕
        </div>
        <h3 style="font-size: 19px; font-weight: 700; color: #991b1b; margin: 0 0 8px;">Action Could Not Be Completed</h3>
        <p style="color: #64748b; font-size: 14px; line-height: 1.5; margin: 0 0 22px;"><?= escapeHtml($actionErrorModal) ?></p>
        <button type="button" class="btn btn-secondary" data-close-modal onclick="var m = this.closest('.modal'); if (m) { m.classList.remove('show'); m.style.display='none'; } try { const u = new URL(window.location); ['saved','created','submitted','checked','confirmed','returned','action_error'].forEach(function(p){ u.searchParams.delete(p); }); window.history.replaceState({}, '', u.toString()); } catch(e){}" style="width: 100%; padding: 10px; font-weight: 600; border-radius: 8px; cursor: pointer;">Close</button>
    </div>
</div>
<?php endif; ?>

<script src="js/plain_report_print.js?v=20261227_standard01"></script>
<script src="js/report_export_menu.js?v=<?= filemtime(__DIR__ . '/js/report_export_menu.js') ?>" defer></script>
<script src="js/collections.js?v=<?= filemtime(__DIR__ . '/js/collections.js') ?>" defer></script>
</body>
</html>
