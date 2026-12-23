<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

$authUser = auth_require_login($pdo);
auth_require_permission($pdo, 'Purchase & Payables', 'view');

$source = (string)($_GET['source'] ?? '');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT)
    ?: filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($id === false || $id === null || $id < 1) {
    http_response_code(404);
    exit;
}

$attachmentQuery = match ($source) {
    'receipt' => 'SELECT invoice_attachment FROM stock_receipts WHERE id = ?',
    'supplier_invoice' => 'SELECT invoice_attachment FROM supplier_invoices WHERE id = ?',
    default => null,
};
if ($attachmentQuery === null) {
    http_response_code(404);
    exit;
}
if ($source === 'supplier_invoice'
    && (strcasecmp((string)$authUser['role'], 'Staff') === 0 || !auth_user_can($pdo, 'Financial Reports', 'view'))
) {
    http_response_code(403);
    exit;
}

$stmt = $pdo->prepare($attachmentQuery);
$stmt->execute([$id]);
$relativePath = $stmt->fetchColumn();
if (!is_string($relativePath) || $relativePath === '') {
    http_response_code(404);
    exit;
}

$attachment = pi_resolve_invoice_attachment($relativePath);
if ($attachment === null) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $attachment['mime']);
header('Content-Disposition: inline; filename="receipt-scan.' . $attachment['extension'] . '"');
header('Content-Length: ' . (string)$attachment['size']);
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
readfile($attachment['path']);
exit;
