<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'error' => 'Use an authenticated activity request.']);
    exit;
}

auth_require_login($pdo);
auth_verify_csrf();
$_SESSION['auth_last_activity_at'] = time();

$lastActivityAt = (int)($_SESSION['auth_last_activity_at'] ?? time());
$remainingSeconds = max(0, AUTH_SESSION_IDLE_TIMEOUT_SECONDS - max(0, time() - $lastActivityAt));
echo json_encode([
    'success' => true,
    'remaining_seconds' => $remainingSeconds,
    'warning_seconds' => AUTH_SESSION_WARNING_SECONDS,
]);
