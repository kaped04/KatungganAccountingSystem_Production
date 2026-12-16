<?php
require_once __DIR__ . '/../app/auth.php';

auth_send_no_store_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the sign-out button to end your session.');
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
