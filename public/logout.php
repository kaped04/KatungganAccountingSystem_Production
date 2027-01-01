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
        exit('You do not have permission to use Save & Quit.');
    }
}

auth_verify_csrf();
auth_destroy_expired_session();
header('Location: login.php');
exit;
