<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/notifications.php';

$authUser = auth_require_login($pdo);

$userRole = $_SESSION['user_role'] ?? null;
$userId = (int)($_SESSION['user_id'] ?? 0);

$redirect = (string)($_POST['redirect'] ?? $_GET['redirect'] ?? 'index.php');
// Sanitize redirect target to ensure it is relative and local
if ($redirect === '' || str_starts_with($redirect, '//') || preg_match('/^[a-z]+:\/\//i', $redirect)) {
    $redirect = 'index.php';
}

$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
$isAjax = isset($_REQUEST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));

if ($action === 'refresh') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'error' => 'Use GET to refresh notifications.']);
        exit;
    }
    $notifications = array_map(static function (array $notification): array {
        return [
            'id' => (int)$notification['id'],
            'title' => (string)$notification['title'],
            'message' => (string)$notification['message'],
            'link_url' => (string)($notification['link_url'] ?? 'index.php'),
            'is_read' => (int)$notification['is_read'],
            'created_at' => (string)$notification['created_at'],
        ];
    }, notifications_get_for_user($pdo, $userRole, $userId, 15));
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, private');
    echo json_encode([
        'success' => true,
        'unread_count' => notifications_count_unread($pdo, $userRole, $userId),
        'notifications' => $notifications,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($action === 'mark_all_read') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$isAjax) {
        auth_verify_csrf();
    }
    notifications_mark_all_read($pdo, $userRole, $userId);
} elseif (isset($_GET['read_id']) || isset($_POST['read_id'])) {
    $readId = filter_var($_GET['read_id'] ?? $_POST['read_id'], FILTER_VALIDATE_INT);
    if ($readId && $readId > 0) {
        notifications_mark_one_read($pdo, (int)$readId, $userRole, $userId);
    }
} elseif ($action === 'mark_one_read' && (isset($_POST['notif_id']) || isset($_GET['notif_id']))) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$isAjax) {
        auth_verify_csrf();
    }
    $readId = filter_var($_POST['notif_id'] ?? $_GET['notif_id'], FILTER_VALIDATE_INT);
    if ($readId && $readId > 0) {
        notifications_mark_one_read($pdo, (int)$readId, $userRole, $userId);
    }
}

if ($isAjax) {
    header('Content-Type: application/json');
    $remaining = notifications_count_unread($pdo, $userRole, $userId);
    echo json_encode(['success' => true, 'unread_count' => $remaining]);
    exit;
}

header('Location: ' . $redirect);
exit;
