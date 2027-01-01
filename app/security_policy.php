<?php

declare(strict_types=1);

const AUTH_PASSWORD_MIN_LENGTH = 8;
const AUTH_SECURITY_PIN_LENGTH = 4;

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
