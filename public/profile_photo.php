<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/profile_photos.php';

require_once __DIR__ . '/../app/database.php';

$authUser = auth_require_login($pdo);
$filename = $authUser['profile_photo_path'];
if (!is_string($filename) || !profile_photo_filename_is_valid($filename)) {
    http_response_code(404);
    exit;
}

$directory = realpath(profile_photo_storage_directory());
$path = realpath(profile_photo_storage_directory() . DIRECTORY_SEPARATOR . $filename);
if ($directory === false || $path === false || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$mime = match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
    'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
    default => null,
};
if ($mime === null) {
    http_response_code(404);
    exit;
}

$etag = '"' . hash('sha256', $filename) . '"';
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('ETag: ' . $etag);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Length: ' . (string)filesize($path));
readfile($path);
