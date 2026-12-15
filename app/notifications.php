<?php
declare(strict_types=1);

/**
 * In-App Notifications Helper
 * Katunggan Cove Resort Management & Accounting System
 */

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
    $stmt = $pdo->prepare(
        "SELECT * FROM app_notifications
         WHERE ({$whereSql})
         ORDER BY is_read ASC, created_at DESC, id DESC
         LIMIT " . (int)$limit
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM app_notifications
         WHERE is_read = 0 AND ({$whereSql})"
    );
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function notifications_mark_all_read(PDO $pdo, ?string $userRole, ?int $userId): void {
    if ($userRole !== null && strcasecmp($userRole, 'Admin') === 0) {
        $stmt = $pdo->prepare(
            "UPDATE app_notifications SET is_read = 1
             WHERE is_read = 0 AND (target_role = 'Admin' OR target_user_id = :user_id OR (target_role IS NULL AND target_user_id IS NULL))"
        );
        $stmt->execute([':user_id' => $userId]);
        return;
    }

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

    $where[] = "(target_user_id IS NULL AND target_role IS NULL)";

    if (empty($where)) {
        return;
    }

    $whereSql = implode(' OR ', $where);
    $stmt = $pdo->prepare(
        "UPDATE app_notifications SET is_read = 1
         WHERE is_read = 0 AND ({$whereSql})"
    );
    $stmt->execute($params);
}

function notifications_mark_one_read(PDO $pdo, int $notifId, ?string $userRole, ?int $userId): void {
    if ($notifId <= 0) {
        return;
    }

    // Admin has universal permission to mark any notification read
    if ($userRole !== null && strcasecmp($userRole, 'Admin') === 0) {
        $stmt = $pdo->prepare("UPDATE app_notifications SET is_read = 1 WHERE id = :id");
        $stmt->execute([':id' => $notifId]);
        return;
    }

    $where = [];
    $params = [':id' => $notifId];

    if ($userId && $userId > 0) {
        $where[] = "(target_user_id = :user_id)";
        $params[':user_id'] = $userId;
    }

    if ($userRole && $userRole !== '') {
        $where[] = "(target_role = :role)";
        $params[':role'] = $userRole;
    }

    $where[] = "(target_user_id IS NULL AND target_role IS NULL)";

    if (empty($where)) {
        return;
    }

    $whereSql = implode(' OR ', $where);
    $stmt = $pdo->prepare(
        "UPDATE app_notifications SET is_read = 1
         WHERE id = :id AND ({$whereSql})"
    );
    $stmt->execute($params);
}
