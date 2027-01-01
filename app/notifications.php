<?php
declare(strict_types=1);

/**
 * In-App Notifications Helper
 * Katunggan Cove Resort Management & Accounting System
 */

require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/application_settings.php';

/** Central notification retention policy, expressed in calendar days. */
function notifications_lifecycle_policy(): array
{
    return [
        'unread_days' => 3,
        'read_days' => 7,
    ];
}

/** Return local-time SQL cutoffs using the application's configured timezone. */
function notifications_lifecycle_cutoffs(PDO $pdo): array
{
    $zone = app_time_zone($pdo);
    $now = new DateTimeImmutable('now', $zone);
    $policy = notifications_lifecycle_policy();
    return [
        'unread' => $now->sub(new DateInterval('P' . $policy['unread_days'] . 'D'))->format('Y-m-d H:i:s'),
        'read' => $now->sub(new DateInterval('P' . $policy['read_days'] . 'D'))->format('Y-m-d H:i:s'),
    ];
}

/**
 * Active list rows include unread notifications within their creation window
 * and read notifications within their read-retention window. Legacy read rows
 * without read_at remain visible because their actual read time is unknown.
 */
function notifications_active_row_sql(): string
{
    return "((is_read = 0 AND created_at >= :unread_cutoff)
        OR (is_read = 1 AND (read_at IS NULL OR read_at >= :read_cutoff)))";
}

function notifications_create(
    PDO $pdo,
    ?string $targetRole,
    ?int $targetUserId,
    string $title,
    string $message,
    string $linkUrl
): int {
    $stmt = $pdo->prepare(
        "INSERT INTO app_notifications (target_role, target_user_id, title, message, link_url, is_read, created_at)
         VALUES (?, ?, ?, ?, ?, 0, NOW())"
    );
    $stmt->execute([
        $targetRole !== '' ? $targetRole : null,
        $targetUserId && $targetUserId > 0 ? $targetUserId : null,
        mb_substr($title, 0, 150),
        $message,
        $linkUrl
    ]);
    return (int)$pdo->lastInsertId();
}

function notifications_create_for_authorized_users(
    PDO $pdo,
    string $moduleName,
    string $permissionName,
    array $targetRoles,
    array $targetUserIds,
    array $excludedUserIds,
    string $title,
    string $message,
    string $linkUrl,
    bool $activeUsersOnly = false,
    bool $deduplicateByLink = false
): array {
    if (!function_exists('auth_user_has_permission')) {
        return [];
    }

    $roleNames = array_values(array_unique(array_filter(array_map('strval', $targetRoles))));
    $userIds = array_values(array_unique(array_filter(array_map('intval', $targetUserIds), static fn(int $id): bool => $id > 0)));
    $excluded = array_fill_keys(array_filter(array_map('intval', $excludedUserIds), static fn(int $id): bool => $id > 0), true);
    $conditions = [];
    $params = [];

    foreach ($roleNames as $index => $roleName) {
        $placeholder = ':notify_role_' . $index;
        $conditions[] = 'r.name = ' . $placeholder;
        $params[$placeholder] = $roleName;
    }
    foreach ($userIds as $index => $userId) {
        $placeholder = ':notify_user_' . $index;
        $conditions[] = 'u.id = ' . $placeholder;
        $params[$placeholder] = $userId;
    }
    if ($conditions === []) {
        return [];
    }

    $recipientStatusSql = $activeUsersOnly ? " AND u.status = 'Active'" : '';
    $recipients = $pdo->prepare(
        'SELECT u.id, u.role_id, r.name AS role_name
         FROM app_users u
         JOIN app_roles r ON r.id = u.role_id
         WHERE (' . implode(' OR ', $conditions) . ')' . $recipientStatusSql
    );
    $recipients->execute($params);
    $createdIds = [];
    foreach ($recipients->fetchAll(PDO::FETCH_ASSOC) as $recipient) {
        $recipientId = (int)$recipient['id'];
        if (isset($excluded[$recipientId]) || !auth_user_has_permission($pdo, $recipient, $moduleName, $permissionName)) {
            continue;
        }
        if ($deduplicateByLink) {
            $existing = $pdo->prepare('SELECT 1 FROM app_notifications WHERE target_user_id = ? AND title = ? AND link_url = ? LIMIT 1');
            $existing->execute([$recipientId, mb_substr($title, 0, 150), $linkUrl]);
            if ($existing->fetchColumn() !== false) {
                continue;
            }
        }
        $createdIds[] = notifications_create($pdo, null, $recipientId, $title, $message, $linkUrl);
    }

    return $createdIds;
}

/**
 * Creates a notification for a completed workflow event using the shared
 * notification store and the current permission assignments of each recipient.
 */
function notifications_create_workflow_event(
    PDO $pdo,
    string $moduleName,
    string $permissionName,
    array $targetRoles,
    array $targetUserIds,
    array $excludedUserIds,
    string $moduleOrTransaction,
    string $reference,
    string $submitter,
    string $submittedAt,
    string $actionRequired,
    string $linkUrl,
    bool $activeUsersOnly = true,
    bool $deduplicateByLink = false,
    ?string $titleOverride = null,
    string $additionalDetails = ''
): array {
    $type = trim($moduleOrTransaction) !== '' ? trim($moduleOrTransaction) : 'Record';
    $reference = trim($reference) !== '' ? trim($reference) : 'Unnumbered';
    $submitter = trim($submitter) !== '' ? trim($submitter) : 'System user';
    $submittedAt = trim($submittedAt) !== '' ? trim($submittedAt) : date('Y-m-d H:i:s');
    $actionRequired = trim($actionRequired) !== '' ? trim($actionRequired) : 'Review the submission.';
    $title = mb_substr($titleOverride !== null && trim($titleOverride) !== ''
        ? trim($titleOverride)
        : $type . ' ' . $reference . ' Requires Review', 0, 150);
    $message = sprintf(
        '%s %s was submitted by %s on %s. %s',
        $type,
        $reference,
        $submitter,
        $submittedAt,
        trim($actionRequired . ($additionalDetails !== '' ? ' ' . trim($additionalDetails) : ''))
    );

    return notifications_create_for_authorized_users(
        $pdo,
        $moduleName,
        $permissionName,
        $targetRoles,
        $targetUserIds,
        $excludedUserIds,
        $title,
        $message,
        $linkUrl,
        $activeUsersOnly,
        $deduplicateByLink
    );
}

function notifications_user_can_view_purchase_orders(PDO $pdo, ?int $userId): bool
{
    if (!$userId || $userId <= 0 || !function_exists('auth_user_has_permission')) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT u.id, u.role_id, r.name AS role_name
        FROM app_users u JOIN app_roles r ON r.id = u.role_id
        WHERE u.id = ? AND u.status = 'Active' LIMIT 1");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($user) && auth_user_has_permission($pdo, $user, 'Purchase & Payables', 'view');
}

function notifications_user_can_view_link(PDO $pdo, ?int $userId, ?string $linkUrl): bool
{
    if (!$userId || $userId <= 0 || !function_exists('auth_user_has_permission') || $linkUrl === null || $linkUrl === '') {
        return false;
    }
    $path = basename((string)(parse_url($linkUrl, PHP_URL_PATH) ?? ''));
    $query = (string)(parse_url($linkUrl, PHP_URL_QUERY) ?? '');
    parse_str($query, $queryParams);
    $module = null;
    if ($path === 'purchases.php' && isset($queryParams['view_po'])) {
        $module = 'Purchase & Payables';
    } elseif ($path === 'collections.php' && (isset($queryParams['report_id']) || isset($queryParams['focus_shift_report']))) {
        $module = 'Daily Sales / Shift Summary';
    }
    if ($module === null) {
        return true;
    }
    $stmt = $pdo->prepare("SELECT u.id, u.role_id, r.name AS role_name
        FROM app_users u JOIN app_roles r ON r.id = u.role_id
        WHERE u.id = ? AND u.status = 'Active' LIMIT 1");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user && $module === 'Daily Sales / Shift Summary') {
        $id = filter_var($queryParams['report_id'] ?? $queryParams['focus_shift_report'], FILTER_VALIDATE_INT);
        if (!$id) return false;
        $scope = auth_shift_access($pdo, $user)['scope'];
        $visible = $pdo->prepare("SELECT 1 FROM daily_sales_reports r WHERE r.id=? AND ($scope)");
        $visible->execute([$id]);
        return (bool)$visible->fetchColumn();
    }
    return is_array($user) && auth_user_has_permission($pdo, $user, $module, 'view');
}

function notifications_get_for_user(PDO $pdo, ?string $userRole, ?int $userId, int $limit = 15): array {
    $where = [];
    $params = [];

    if ($userId && $userId > 0) {
        $where[] = "(target_user_id = :user_id)";
        $params[':user_id'] = $userId;
    }

    if ($userRole && $userRole !== '') {
        $where[] = "(target_role = :role)";
        $params[':role'] = $userRole;
    }

    if (empty($where)) {
        return [];
    }

    $whereSql = implode(' OR ', $where);
    $cutoffs = notifications_lifecycle_cutoffs($pdo);
    $stmt = $pdo->prepare(
        "SELECT * FROM app_notifications
         WHERE ({$whereSql}) AND " . notifications_active_row_sql() . "
         ORDER BY is_read ASC, created_at DESC, id DESC
         LIMIT 500"
    );
    $stmt->execute($params + [':unread_cutoff' => $cutoffs['unread'], ':read_cutoff' => $cutoffs['read']]);
    $visible = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $notification) {
        if (notifications_user_can_view_link($pdo, $userId, (string)($notification['link_url'] ?? ''))) {
            $visible[] = $notification;
            if (count($visible) >= max(1, $limit)) break;
        }
    }
    return $visible;
}

function notifications_count_unread(PDO $pdo, ?string $userRole, ?int $userId): int {
    $where = [];
    $params = [];

    if ($userId && $userId > 0) {
        $where[] = "(target_user_id = :user_id)";
        $params[':user_id'] = $userId;
    }

    if ($userRole && $userRole !== '') {
        $where[] = "(target_role = :role)";
        $params[':role'] = $userRole;
    }

    if (empty($where)) {
        return 0;
    }

    $whereSql = implode(' OR ', $where);
    $cutoffs = notifications_lifecycle_cutoffs($pdo);
    $stmt = $pdo->prepare(
        "SELECT link_url FROM app_notifications
         WHERE is_read = 0 AND created_at >= :unread_cutoff AND ({$whereSql})"
    );
    $stmt->execute($params + [':unread_cutoff' => $cutoffs['unread']]);
    $count = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $linkUrl) {
        if (notifications_user_can_view_link($pdo, $userId, is_string($linkUrl) ? $linkUrl : null)) {
            $count++;
        }
    }
    return $count;
}

function notifications_mark_all_read(PDO $pdo, ?string $userRole, ?int $userId): void {
    if (!$userId || $userId <= 0) {
        return;
    }
    $cutoffs = notifications_lifecycle_cutoffs($pdo);
    $stmt = $pdo->prepare(
        "UPDATE app_notifications SET is_read = 1, read_at = NOW()
         WHERE is_read = 0 AND created_at >= :unread_cutoff AND target_user_id = :user_id"
    );
    $stmt->execute([':user_id' => $userId, ':unread_cutoff' => $cutoffs['unread']]);
}

function notifications_mark_one_read(PDO $pdo, int $notifId, ?string $userRole, ?int $userId): void {
    if ($notifId <= 0) {
        return;
    }

    if (!$userId || $userId <= 0) {
        return;
    }
    $cutoffs = notifications_lifecycle_cutoffs($pdo);
    $stmt = $pdo->prepare(
        "UPDATE app_notifications SET is_read = 1, read_at = NOW()
         WHERE id = :id AND target_user_id = :user_id AND is_read = 0 AND created_at >= :unread_cutoff"
    );
    $stmt->execute([':id' => $notifId, ':user_id' => $userId, ':unread_cutoff' => $cutoffs['unread']]);
}
