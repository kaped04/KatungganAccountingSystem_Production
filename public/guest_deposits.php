<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

auth_require_login($pdo);

// Standalone Guest Deposits has been unified into Collections & Revenue.
// Redirecting to Collections & Revenue page.
header('Location: collections.php');
exit;
