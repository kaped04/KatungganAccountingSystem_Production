<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';

function user_security_pin_audit(
    PDO $pdo,
    array $actor,
    string $action,
    int $targetUserId,
    string $result,
    string $entity = 'app_user_security_pins'
): void {
    $stmt = $pdo->prepare("
        INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW())
    ");
    $details = json_encode(['result' => $result], JSON_THROW_ON_ERROR);
    $stmt->execute([
        (int)$actor['id'],
        substr((string)$actor['name'] . ' [' . (string)$actor['role'] . ']', 0, 100),
        substr($action, 0, 80),
        $entity,
        $targetUserId,
        $details,
    ]);
}

function user_security_pin_state(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare("
        SELECT pin_hash, must_change, failed_attempts, locked_until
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
    if (!auth_user_is_manager($actor) && !auth_is_it_super_admin($pdo, $actor)) {
        throw new RuntimeException('This account is not authorized to use a personal Security PIN.');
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
        } elseif (($allowForcedChange && !auth_security_pin_is_valid($pin) && !auth_legacy_security_pin_is_valid($pin, 'manager'))
            || (!$allowForcedChange && !auth_security_pin_is_valid($pin))) {
            if (auth_legacy_security_pin_is_valid($pin, 'manager') && password_verify($pin, (string)$row['pin_hash'])) {
                $pdo->prepare('UPDATE app_user_security_pins SET must_change = 1 WHERE user_id = ?')->execute([(int)$actor['id']]);
                user_security_pin_audit($pdo, $actor, 'Legacy Personal Security PIN Change Required', (int)$actor['id'], 'Required');
                $failure = 'Your existing Security PIN must be changed to exactly 4 digits before this action.';
            } else {
                $attempts = (int)$row['failed_attempts'] + 1;
                $lockedUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;
                $pdo->prepare('UPDATE app_user_security_pins SET failed_attempts = ?, locked_until = ? WHERE user_id = ?')
                    ->execute([$attempts, $lockedUntil, (int)$actor['id']]);
                $failure = $lockedUntil === null
                    ? ($allowForcedChange ? 'Enter your current Security PIN to continue.' : 'Enter exactly 4 digits for your Security PIN.')
                    : 'Too many incorrect Security PIN attempts. Verification is locked for 15 minutes.';
            }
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

/** Verify the shared Admin PIN with persistent throttling and legacy-PIN transition enforcement. */
function user_security_verify_admin_pin(PDO $pdo, array $actor, string $pin, string $auditAction): bool
{
    $userId = (int)($actor['id'] ?? 0);
    if ($userId < 1) throw new RuntimeException('Your account could not be verified. Please sign in again.');
    $pdo->beginTransaction();
    try {
        $rate = auth_login_rate_state($pdo, 'username', 'admin-security-pin', null);
        if ((int)$rate['locked_seconds'] > 0) {
            user_security_pin_audit($pdo, $actor, $auditAction, $userId, 'Locked', 'app_security_settings');
            $pdo->commit();
            throw new RuntimeException('Security PIN verification is locked. Please try again after the lockout expires.');
        }
        $stmt = $pdo->prepare("SELECT setting_value FROM app_security_settings WHERE setting_key = 'admin_pin_hash' LIMIT 1");
        $stmt->execute();
        $hash = (string)$stmt->fetchColumn();
        $mustChangeStmt = $pdo->prepare("SELECT setting_value FROM app_security_settings WHERE setting_key = 'admin_pin_must_change' LIMIT 1");
        $mustChangeStmt->execute();
        $mustChange = (string)$mustChangeStmt->fetchColumn() === '1';
        if ($hash === '' || $mustChange) {
            user_security_pin_audit($pdo, $actor, $auditAction, $userId, $hash === '' ? 'Not Configured' : 'Change Required', 'app_security_settings');
            $pdo->commit();
            throw new RuntimeException($mustChange
                ? 'The Admin Security PIN must be changed to exactly 4 digits before protected actions are allowed.'
                : 'Admin Security PIN has not been configured.');
        }
        if (auth_security_pin_is_valid($pin) && password_verify($pin, $hash)) {
            $pdo->prepare("DELETE FROM app_login_rate_limits WHERE scope = 'username' AND identifier_hash = ?")->execute([(string)$rate['hash']]);
            user_security_pin_audit($pdo, $actor, $auditAction, $userId, 'Success', 'app_security_settings');
            $pdo->commit();
            return true;
        }
        if (auth_legacy_security_pin_is_valid($pin, 'admin') && password_verify($pin, $hash)) {
            $pdo->prepare("INSERT INTO app_security_settings (setting_key, setting_value) VALUES ('admin_pin_must_change', '1') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
            user_security_pin_audit($pdo, $actor, 'Legacy Admin Security PIN Change Required', $userId, 'Required', 'app_security_settings');
            $pdo->commit();
            throw new RuntimeException('The Admin Security PIN must be changed to exactly 4 digits before protected actions are allowed.');
        }
        auth_login_rate_record_failure($pdo, 'username', $rate, 5, 900);
        user_security_pin_audit($pdo, $actor, $auditAction, $userId, 'Failed', 'app_security_settings');
        $pdo->commit();
        throw new RuntimeException('Admin Security PIN verification failed.');
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Verify the current account's registered PIN for an authorized sensitive action. */
function user_security_verify_account_pin(
    PDO $pdo,
    array $actor,
    string $pin,
    string $auditAction
): bool {
    if (auth_user_is_manager($actor)) {
        return user_security_verify_pin($pdo, $actor, $pin, $auditAction);
    }
    $userId = (int)($actor['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('Your account could not be verified. Please sign in again.');
    }
    if (!auth_security_pin_is_valid($pin)) {
        throw new RuntimeException('Enter your registered 4-digit Security PIN.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    $failure = '';
    try {
        $stmt = $pdo->prepare('SELECT pin_hash, must_change, failed_attempts, locked_until
            FROM app_user_security_pins WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $failure = 'A personal Security PIN has not been provisioned for your account. Contact your IT Administrator.';
        } elseif (!empty($row['locked_until']) && strtotime((string)$row['locked_until']) > time()) {
            $failure = 'Security PIN verification is temporarily locked. Please try again later.';
        } elseif (!empty($row['must_change'])) {
            $failure = 'Change your one-time Security PIN before authorizing permission changes.';
        } elseif (password_verify($pin, (string)$row['pin_hash'])) {
            $pdo->prepare('UPDATE app_user_security_pins SET failed_attempts = 0, locked_until = NULL WHERE user_id = ?')
                ->execute([$userId]);
            user_security_pin_audit($pdo, $actor, $auditAction, $userId, 'Success');
        } else {
            $attempts = (int)$row['failed_attempts'] + 1;
            $lockedUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;
            $pdo->prepare('UPDATE app_user_security_pins SET failed_attempts = ?, locked_until = ? WHERE user_id = ?')
                ->execute([$attempts, $lockedUntil, $userId]);
            $failure = $lockedUntil === null
                ? 'Security PIN verification failed.'
                : 'Too many incorrect Security PIN attempts. Verification is locked for 15 minutes.';
        }
        if ($failure !== '') user_security_pin_audit($pdo, $actor, $auditAction, $userId, 'Failed');
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }

    if ($failure !== '') throw new RuntimeException($failure);
    return true;
}

function user_security_change_own_pin(
    PDO $pdo,
    array $actor,
    string $currentPin,
    string $newPin,
    string $confirmation
): void {
    user_security_change_personal_pin($pdo, $actor, $currentPin, $newPin, $confirmation);
}

/** Set a missing personal PIN or verify and replace an existing one for an authorized account. */
function user_security_change_personal_pin(
    PDO $pdo,
    array $actor,
    string $currentPin,
    string $newPin,
    string $confirmation
): void {
    if (!auth_user_is_manager($actor) && !auth_is_it_super_admin($pdo, $actor)) {
        throw new RuntimeException('This account is not authorized to set or change a personal Security PIN.');
    }
    if (!auth_security_pin_is_valid($newPin) || $newPin !== $confirmation) {
        throw new RuntimeException('Enter matching Security PINs containing exactly 4 digits.');
    }

    $userId = (int)($actor['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('Your account could not be verified. Please sign in again.');
    }
    $state = user_security_pin_state($pdo, $userId);
    $existingHash = is_array($state) ? (string)($state['pin_hash'] ?? '') : '';
    if ($state === null) {
        if (trim($currentPin) !== '') {
            throw new RuntimeException('No current Security PIN is configured. Leave the current PIN blank to set your first PIN.');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO app_user_security_pins
                (user_id, pin_hash, must_change, failed_attempts, locked_until, updated_by)
                VALUES (?, ?, 0, 0, NULL, ?)")->execute([
                    $userId,
                    password_hash($newPin, PASSWORD_DEFAULT),
                    $userId,
                ]);
            user_security_pin_audit($pdo, $actor, 'Personal Security PIN Set', $userId, 'Success');
            $pdo->commit();
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException && (string)$error->getCode() === '23000') {
                throw new RuntimeException('A Security PIN was configured at the same time. Reload this page and verify your current PIN before changing it.');
            }
            throw $error;
        }
    }
    if ($existingHash === '') {
        throw new RuntimeException('The stored Security PIN record is incomplete. Contact the IT Administrator for recovery.');
    }

    user_security_verify_pin($pdo, $actor, $currentPin, 'Personal Security PIN Verification', true);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT pin_hash FROM app_user_security_pins WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $currentHash = $stmt->fetchColumn();
        if (!is_string($currentHash) || !hash_equals($existingHash, $currentHash)) {
            throw new RuntimeException('The Security PIN changed while this form was open. Reload and try again.');
        }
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
            $userId,
            $userId,
        ]);
        user_security_pin_audit($pdo, $actor, 'Personal Security PIN Changed', $userId, 'Success');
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

    $temporaryPin = (string)random_int(1000, 9999);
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
