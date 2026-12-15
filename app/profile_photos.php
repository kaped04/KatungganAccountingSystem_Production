<?php

declare(strict_types=1);

const PROFILE_PHOTO_MAX_BYTES = 10 * 1024 * 1024;
const PROFILE_PHOTO_MAX_DIMENSION = 512;
const PROFILE_PHOTO_MAX_PIXELS = 16000000;

function profile_photo_storage_directory(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'profile_photos';
}

function profile_photo_filename_is_valid(string $filename): bool
{
    return (bool)preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/', $filename);
}

function profile_photo_url(?string $filename): ?string
{
    if ($filename === null || !profile_photo_filename_is_valid($filename)) {
        return null;
    }

    $version = substr(hash('sha256', $filename), 0, 16);
    return 'profile_photo.php?v=' . rawurlencode($version);
}

function profile_photo_initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$parts) {
        return 'U';
    }

    $initials = mb_substr($parts[0], 0, 1);
    if (count($parts) > 1) {
        $initials .= mb_substr($parts[count($parts) - 1], 0, 1);
    }
    return mb_strtoupper($initials, 'UTF-8');
}

/** Validate an uploaded image and save a small, re-encoded profile copy. */
function profile_photo_save_upload(array $upload): string
{
    if (!isset($upload['error']) || !is_int($upload['error'])) {
        throw new RuntimeException('Choose a valid image file to upload.');
    }
    if ($upload['error'] !== UPLOAD_ERR_OK) {
        $message = match ($upload['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The selected image exceeds the 10 MB upload limit.',
            UPLOAD_ERR_NO_FILE => 'Choose an image file to upload.',
            default => 'The image could not be uploaded. Please try again.',
        };
        throw new RuntimeException($message);
    }

    $temporaryPath = $upload['tmp_name'] ?? '';
    if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('The uploaded file could not be verified. Please choose it again.');
    }

    $fileSize = filesize($temporaryPath);
    if ($fileSize === false || $fileSize < 1 || $fileSize > PROFILE_PHOTO_MAX_BYTES) {
        throw new RuntimeException('Profile photos must be smaller than 10 MB.');
    }

    $originalName = is_string($upload['name'] ?? null) ? $upload['name'] : '';
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $extensionMime = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];
    if (!isset($extensionMime[$extension])) {
        throw new RuntimeException('Accepted formats are JPG, PNG, and WebP.');
    }

    $imageInfo = @getimagesize($temporaryPath);
    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = $fileInfo->file($temporaryPath);
    if (!is_array($imageInfo) || !isset($imageInfo['mime']) || $imageInfo['mime'] !== $extensionMime[$extension] || $detectedMime !== $extensionMime[$extension]) {
        throw new RuntimeException('The selected file is not a valid JPG, PNG, or WebP image.');
    }

    $width = (int)$imageInfo[0];
    $height = (int)$imageInfo[1];
    if ($width < 1 || $height < 1 || ($width * $height) > PROFILE_PHOTO_MAX_PIXELS) {
        throw new RuntimeException('The image dimensions are too large to use as a profile photo.');
    }

    $decoder = match ($detectedMime) {
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png' => 'imagecreatefrompng',
        'image/webp' => 'imagecreatefromwebp',
        default => '',
    };
    if ($decoder === '' || !function_exists($decoder)) {
        throw new RuntimeException('This server cannot process that image format. Please use JPG, PNG, or WebP.');
    }

    $source = @$decoder($temporaryPath);
    if ($source === false) {
        throw new RuntimeException('The selected image could not be decoded. Please use a valid JPG, PNG, or WebP file.');
    }

    $scale = min(1, PROFILE_PHOTO_MAX_DIMENSION / max($width, $height));
    $targetWidth = max(1, (int)round($width * $scale));
    $targetHeight = max(1, (int)round($height * $scale));
    $resized = imagecreatetruecolor($targetWidth, $targetHeight);
    if ($resized === false) {
        imagedestroy($source);
        throw new RuntimeException('The image could not be prepared. Please try a smaller image.');
    }

    if ($detectedMime !== 'image/jpeg') {
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
        imagefilledrectangle($resized, 0, 0, $targetWidth, $targetHeight, $transparent);
    } else {
        $white = imagecolorallocate($resized, 255, 255, 255);
        imagefilledrectangle($resized, 0, 0, $targetWidth, $targetHeight, $white);
    }
    imagecopyresampled($resized, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
    imagedestroy($source);

    $outputExtension = match ($detectedMime) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    };
    $encoder = match ($detectedMime) {
        'image/jpeg' => static fn($image, $path) => imagejpeg($image, $path, 86),
        'image/png' => static fn($image, $path) => imagepng($image, $path, 6),
        'image/webp' => static fn($image, $path) => function_exists('imagewebp') && imagewebp($image, $path, 84),
    };
    $filename = bin2hex(random_bytes(24)) . '.' . $outputExtension;
    $directory = profile_photo_storage_directory();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        imagedestroy($resized);
        throw new RuntimeException('Profile photo storage is unavailable. Please contact an administrator.');
    }

    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    $saved = false;
    try {
        $saved = $encoder($resized, $destination);
        if (!$saved) {
            throw new RuntimeException('The image could not be saved. Please try again.');
        }
        @chmod($destination, 0600);
    } catch (Throwable $error) {
        if (is_file($destination)) {
            @unlink($destination);
        }
        throw $error;
    } finally {
        imagedestroy($resized);
    }

    return $filename;
}

function profile_photo_delete_file(?string $filename): void
{
    if ($filename === null || !profile_photo_filename_is_valid($filename)) {
        return;
    }

    $path = profile_photo_storage_directory() . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path)) {
        @unlink($path);
    }
}
