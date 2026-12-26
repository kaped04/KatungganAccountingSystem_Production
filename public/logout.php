<?php
require_once __DIR__ . '/../app/auth.php';

auth_send_no_store_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the sign-out button to end your session.');
}

if (array_key_exists('_save_quit_exit', $_POST)) {
    require_once __DIR__ . '/../app/database.php';
    $logoutUser = auth_require_login($pdo);
    if (!auth_can_save_and_quit($pdo, $logoutUser)) {
        http_response_code(403);
        exit('Access denied. Save & Quit is restricted to Liza and Tin.');
    }
}

auth_verify_csrf();
$_SESSION = [];
$cookie = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => $cookie['path'] ?? '/',
    'domain' => $cookie['domain'] ?? '',
    'secure' => (bool)($cookie['secure'] ?? false),
    'httponly' => (bool)($cookie['httponly'] ?? true),
    'samesite' => $cookie['samesite'] ?? 'Lax',
]);
session_destroy();
header('Location: login.php');
exit;
