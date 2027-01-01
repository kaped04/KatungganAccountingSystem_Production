<?php

declare(strict_types=1);

const AUTH_PASSWORD_MIN_LENGTH = 8;
const AUTH_SECURITY_PIN_LENGTH = 4;
const AUTH_LEGACY_ADMIN_PIN_LENGTH = 8;
const AUTH_LEGACY_MANAGER_PIN_MIN_LENGTH = 6;
const AUTH_LEGACY_MANAGER_PIN_MAX_LENGTH = 12;

function auth_password_policy_error(string $password): ?string
{
    $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
    return $length < AUTH_PASSWORD_MIN_LENGTH
        ? 'Password must contain at least ' . AUTH_PASSWORD_MIN_LENGTH . ' characters.'
        : null;
}

function auth_security_pin_is_valid(string $pin): bool
{
    return preg_match('/\A[0-9]{' . AUTH_SECURITY_PIN_LENGTH . '}\z/', $pin) === 1;
}

/** Accept legacy PIN shapes only inside the authenticated PIN-change transition. */
function auth_legacy_security_pin_is_valid(string $pin, string $kind): bool
{
    if (!preg_match('/\A[0-9]+\z/', $pin)) return false;
    $length = strlen($pin);
    return match ($kind) {
        'admin' => $length === AUTH_LEGACY_ADMIN_PIN_LENGTH,
        'manager' => $length >= AUTH_LEGACY_MANAGER_PIN_MIN_LENGTH && $length <= AUTH_LEGACY_MANAGER_PIN_MAX_LENGTH,
        default => false,
    };
}
