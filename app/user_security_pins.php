<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';

function user_security_pin_audit(
    PDO $pdo,
    array $actor,
    string $action,
    int $targetUserId,
    string $result
): void {
    $stmt = $pdo->prepare("
        INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
        VALUES (?, ?, ?, 'app_user_security_pins', ?, ?, NOW())
    ");
    $details = json_encode(['result' => $result], JSON_THROW_ON_ERROR);
    $stmt->execute([
        (int)$actor['id'],
        substr((string)$actor['name'] . ' [' . (string)$actor['role'] . ']', 0, 100),
        substr($action, 0, 80),
        $targetUserId,
        $details,
    ]);
}

function user_security_pin_state(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare("
        SELECT must_change, failed_attempts, locked_until
        FROM app_user_security_pins
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $state = $stmt->fetch(PDO::FETCH_ASSOC);
    return $state ?: null;
}

function user_security_verify_pin(
    PDO $pdo,
    array $actor,
    string $pin,
    string $auditAction,
    bool $allowForcedChange = false
): bool {
    if (!auth_user_is_manager($actor)) {
        throw new RuntimeException('Only Manager accounts can use a Manager Security PIN.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    $verified = false;
    $failure = '';
    try {
        $stmt = $pdo->prepare("
            SELECT pin_hash, must_change, failed_attempts, locked_until
            FROM app_user_security_pins
            WHERE user_id = ?
            FOR UPDATE
        ");
        $stmt->execute([(int)$actor['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $failure = 'PIN is not provisioned.';
        } elseif (!empty($row['locked_until']) && strtotime((string)$row['locked_until']) > time()) {
            $failure = 'PIN verification is temporarily locked.';
        } elseif (!$allowForcedChange && !empty($row['must_change'])) {
            $failure = 'The initial Security PIN must be changed before protected actions are allowed.';
        } elseif ($pin !== '' && password_verify($pin, (string)$row['pin_hash'])) {
            $pdo->prepare("
                UPDATE app_user_security_pins
                SET failed_attempts = 0, locked_until = NULL
                WHERE user_id = ?
            ")->execute([(int)$actor['id']]);
            user_security_pin_audit($pdo, $actor, $auditAction, (int)$actor['id'], 'Success');
            $verified = true;
        } else {
            $attempts = (int)$row['failed_attempts'] + 1;
            $lockedUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;
            $pdo->prepare("
                UPDATE app_user_security_pins
                SET failed_attempts = ?, locked_until = ?
                WHERE user_id = ?
            ")->execute([$attempts, $lockedUntil, (int)$actor['id']]);
            $failure = $lockedUntil === null
                ? 'Security PIN verification failed.'
                : 'Too many incorrect Security PIN attempts. Verification is locked for 15 minutes.';
        }
        if (!$verified) {
            user_security_pin_audit($pdo, $actor, $auditAction, (int)$actor['id'], 'Failed');
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    if (!$verified && $failure !== '') {
        throw new RuntimeException($failure);
    }
    return $verified;
}

function user_security_change_own_pin(
    PDO $pdo,
    array $actor,
    string $currentPin,
    string $newPin,
    string $confirmation
): void {
    if (!preg_match('/\A[0-9]{6,12}\z/', $newPin) || $newPin !== $confirmation) {
        throw new RuntimeException('Enter matching Security PINs containing 6 to 12 digits.');
    }

    user_security_verify_pin($pdo, $actor, $currentPin, 'Manager Security PIN Verification', true);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT pin_hash FROM app_user_security_pins WHERE user_id = ? FOR UPDATE');
        $stmt->execute([(int)$actor['id']]);
        $currentHash = $stmt->fetchColumn();
        if (is_string($currentHash) && password_verify($newPin, $currentHash)) {
            throw new RuntimeException('The new Security PIN must differ from the current PIN.');
        }

        $pdo->prepare("
            UPDATE app_user_security_pins
            SET pin_hash = ?, must_change = 0, failed_attempts = 0,
                locked_until = NULL, updated_by = ?
            WHERE user_id = ?
        ")->execute([
            password_hash($newPin, PASSWORD_DEFAULT),
            (int)$actor['id'],
            (int)$actor['id'],
        ]);
        user_security_pin_audit($pdo, $actor, 'Manager Security PIN Changed', (int)$actor['id'], 'Success');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function user_security_provision_manager_pin(PDO $pdo, array $actor, int $targetUserId): string
{
    if (!auth_is_it_super_admin($pdo, $actor)) {
        throw new RuntimeException('Only the designated IT Super Admin can provision or recover Manager Security PINs.');
    }

    $stmt = $pdo->prepare("
        SELECT u.id FROM app_users u
        JOIN app_roles r ON r.id = u.role_id
        WHERE u.id = ? AND u.status = 'Active' AND r.name = 'Manager'
        LIMIT 1
    ");
    $stmt->execute([$targetUserId]);
    $targetUserId = (int)$stmt->fetchColumn();
    if ($targetUserId <= 0) {
        throw new RuntimeException('The selected active Manager account was not found.');
    }

    $temporaryPin = (string)random_int(10000000, 99999999);
    $pdo->prepare("
        INSERT INTO app_user_security_pins
            (user_id, pin_hash, must_change, failed_attempts, locked_until, updated_by)
        VALUES (?, ?, 1, 0, NULL, ?)
        ON DUPLICATE KEY UPDATE pin_hash = VALUES(pin_hash), must_change = 1,
            failed_attempts = 0, locked_until = NULL, updated_by = VALUES(updated_by)
    ")->execute([
        $targetUserId,
        password_hash($temporaryPin, PASSWORD_DEFAULT),
        (int)$actor['id'],
    ]);

    user_security_pin_audit($pdo, $actor, 'Manager Security PIN Provisioned or Recovered', $targetUserId, 'Success');
    return $temporaryPin;
}
