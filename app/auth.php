<?php

declare(strict_types=1);

const AUTH_SESSION_IDLE_TIMEOUT_SECONDS = 900;
const AUTH_SESSION_WARNING_SECONDS = 120;

function auth_default_temporary_password(): string
{
    return rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
}

function auth_is_staff_role_name(string $roleName): bool
{
    return in_array(
        strtolower(trim($roleName)),
        ['staff', 'receptionist', 'encoder', 'pantry'],
        true
    );
}

function auth_is_staff_or_manager_role_name(string $roleName): bool
{
    return auth_is_staff_role_name($roleName) || strcasecmp(trim($roleName), 'Manager') === 0;
}

/**
 * Retrieve the security configuration array.
 */
function auth_security_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $configFile = __DIR__ . '/config.php';
    if (is_file($configFile)) {
        $loaded = require $configFile;
        if (is_array($loaded) && isset($loaded['security']) && is_array($loaded['security'])) {
            $config = $loaded['security'];
            return $config;
        }
    }

    $config = [
        'trusted_proxies' => [],
        'force_https' => false,
    ];
    return $config;
}

/**
 * Check if a client IP address matches an explicitly configured trusted proxy or CIDR range.
 */
function auth_ip_matches_trusted_proxy(string $clientIp, array $trustedProxies): bool
{
    $clientIp = trim($clientIp);
    if (!filter_var($clientIp, FILTER_VALIDATE_IP)) {
        return false;
    }

    $clientIsIpv6 = (bool)filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
    $clientPton = inet_pton($clientIp);

    foreach ($trustedProxies as $trusted) {
        $trusted = trim((string)$trusted);
        if ($trusted === '') {
            continue;
        }

        // 1. Exact IP match
        if ($clientIp === $trusted) {
            return true;
        }

        // 2. CIDR subnet match
        if (strpos($trusted, '/') !== false) {
            [$subnet, $maskStr] = explode('/', $trusted, 2);
            $subnet = trim($subnet);
            $mask = filter_var(trim($maskStr), FILTER_VALIDATE_INT);
            if ($mask === false) {
                continue;
            }

            if (!$clientIsIpv6 && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                if ($mask >= 0 && $mask <= 32) {
                    if ($mask === 0) {
                        return true;
                    }
                    $ipLong = ip2long($clientIp);
                    $subnetLong = ip2long($subnet);
                    $maskLong = ~((1 << (32 - $mask)) - 1);
                    if (($ipLong & $maskLong) === ($subnetLong & $maskLong)) {
                        return true;
                    }
                }
            } elseif ($clientIsIpv6 && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                if ($mask >= 0 && $mask <= 128) {
                    $subnetPton = inet_pton($subnet);
                    if ($subnetPton === false || $clientPton === false) {
                        continue;
                    }
                    $fullBytes = intdiv($mask, 8);
                    $remainingBits = $mask % 8;

                    if ($fullBytes > 0 && substr($clientPton, 0, $fullBytes) !== substr($subnetPton, 0, $fullBytes)) {
                        continue;
                    }
                    if ($remainingBits > 0) {
                        $clientByte = ord($clientPton[$fullBytes]);
                        $subnetByte = ord($subnetPton[$fullBytes]);
                        $bitmask = (0xFF << (8 - $remainingBits)) & 0xFF;
                        if (($clientByte & $bitmask) !== ($subnetByte & $bitmask)) {
                            continue;
                        }
                    }
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Determine whether the current request is over HTTPS.
 *
 * 1. Detects direct HTTPS connections via server indicators ($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'] == 443).
 * 2. Supports an explicitly configured FORCE_HTTPS setting (via config or environment).
 * 3. Supports reverse-proxy HTTPS detection using HTTP_X_FORWARDED_PROTO or HTTP_X_FORWARDED_SSL,
 *    but ONLY when REMOTE_ADDR matches an explicitly configured trusted proxy.
 * 4. Ignores forwarded HTTPS headers from untrusted clients.
 * 5. Never assumes that a proxy is trusted merely because its address is localhost.
 */
function auth_is_https(?array $securityConfig = null): bool
{
    // 1. Direct HTTPS connection indicators
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        return true;
    }

    // 2. Explicit FORCE_HTTPS setting (via environment or config)
    $envForce = getenv('FORCE_HTTPS');
    if ($envForce !== false && in_array(strtolower(trim($envForce)), ['1', 'true', 'on', 'yes'], true)) {
        return true;
    }

    $config = $securityConfig ?? auth_security_config();
    if (!empty($config['force_https'])) {
        return true;
    }

    // 3. Reverse-proxy forwarded headers (ONLY when REMOTE_ADDR matches an explicitly configured trusted proxy)
    $trustedProxies = (array)($config['trusted_proxies'] ?? []);
    if (!empty($trustedProxies)) {
        $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remoteAddr !== '' && auth_ip_matches_trusted_proxy($remoteAddr, $trustedProxies)) {
            // Check HTTP_X_FORWARDED_PROTO (e.g. 'https' or comma-separated 'https, ...')
            if (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
                $protos = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO']);
                $firstProto = strtolower(trim($protos[0] ?? ''));
                if ($firstProto === 'https') {
                    return true;
                }
            }
            // Check HTTP_X_FORWARDED_SSL (e.g. 'on')
            if (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower(trim((string)$_SERVER['HTTP_X_FORWARDED_SSL'])) === 'on') {
                return true;
            }
        }
    }

    return false;
}

/**
 * Check whether the current request host is a local development environment.
 */
function auth_is_localhost(): bool
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    return (bool)preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/i', $host);
}

/**
 * Guard against HTTPS redirect bypass from untrusted clients sending forged proxy headers.
 *
 * If an untrusted direct visitor accesses the application over plain HTTP on a production domain
 * and sends a forged X-Forwarded-Proto: https header, Apache's .htaccess rule (which allows
 * reverse proxies) will be bypassed. This function detects that condition and issues a 301
 * redirect to HTTPS, closing the bypass loophole without breaking reverse proxies or localhost.
 */
function auth_guard_https_redirect(?array $securityConfig = null, bool $exitOnRedirect = true): bool
{
    // Never enforce on local development environments (localhost, 127.0.0.1)
    if (auth_is_localhost()) {
        return false;
    }

    // If already verified as HTTPS (direct SSL, verified trusted proxy, or force_https), no redirect needed
    if (auth_is_https($securityConfig)) {
        return false;
    }

    // Detect if client sent forwarded proxy headers from an untrusted client
    $hasForwardedHeader = isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        || isset($_SERVER['HTTP_X_FORWARDED_SSL'])
        || isset($_SERVER['HTTP_X_FORWARDED_HOST'])
        || isset($_SERVER['HTTP_FORWARDED']);

    $config = $securityConfig ?? auth_security_config();
    $shouldRedirect = $hasForwardedHeader || !empty($config['force_https']);

    if ($shouldRedirect) {
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $cleanHost = preg_replace('/:\d+$/', '', $host);
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        if (!headers_sent()) {
            header('Location: https://' . $cleanHost . $uri, true, 301);
        }
        if ($exitOnRedirect) {
            exit;
        }
        return true;
    }

    return false;
}

/** Start the shared application session before any page output. */
function auth_start_session(): void
{
    auth_guard_https_redirect();

    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    // Keep session storage available beyond the application-enforced inactivity limit.
    ini_set('session.gc_maxlifetime', '3600');

    $https = auth_is_https();
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

auth_start_session();

/** Resolve a client address from REMOTE_ADDR, consulting forwarded data only for configured proxies. */
function auth_login_client_ip(): string
{
    $remoteAddress = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!filter_var($remoteAddress, FILTER_VALIDATE_IP)) {
        return 'unknown-client';
    }

    $trustedProxies = (array)(auth_security_config()['trusted_proxies'] ?? []);
    if (auth_ip_matches_trusted_proxy($remoteAddress, $trustedProxies)) {
        $forwardedFor = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwardedFor !== '') {
            foreach (array_reverse(array_map('trim', explode(',', $forwardedFor))) as $forwardedAddress) {
                if (filter_var($forwardedAddress, FILTER_VALIDATE_IP)) {
                    return $forwardedAddress;
                }
            }
        }
    }

    return $remoteAddress;
}

/** Create or lock persistent login-rate state. Call only from a database transaction. */
function auth_login_rate_state(PDO $pdo, string $scope, string $identifier, ?int $userId = null): array
{
    if (!in_array($scope, ['ip', 'username'], true)) {
        throw new InvalidArgumentException('Invalid login rate-limit scope.');
    }

    $identifierHash = hash('sha256', $scope . "\0" . $identifier);
    $insert = $pdo->prepare("INSERT INTO app_login_rate_limits (scope, identifier_hash, user_id, failed_attempts, window_started_at)
        VALUES (?, ?, ?, 0, NOW())
        ON DUPLICATE KEY UPDATE identifier_hash = VALUES(identifier_hash), user_id = COALESCE(VALUES(user_id), user_id)");
    $insert->execute([$scope, $identifierHash, $scope === 'username' ? $userId : null]);

    $select = $pdo->prepare('SELECT failed_attempts, window_started_at, locked_until, TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS seconds_remaining, TIMESTAMPDIFF(SECOND, window_started_at, NOW()) AS window_age_seconds FROM app_login_rate_limits WHERE scope = ? AND identifier_hash = ? FOR UPDATE');
    $select->execute([$scope, $identifierHash]);
    $state = $select->fetch(PDO::FETCH_ASSOC);
    if (!$state) {
        throw new RuntimeException('Unable to load login rate-limit state.');
    }

    if ((int)$state['window_age_seconds'] >= 900) {
        $pdo->prepare('UPDATE app_login_rate_limits SET failed_attempts = 0, window_started_at = NOW(), locked_until = NULL WHERE scope = ? AND identifier_hash = ?')
            ->execute([$scope, $identifierHash]);
        if ($scope === 'username' && $userId !== null) {
            $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0 WHERE id = ? AND (locked_until IS NULL OR locked_until <= NOW())')
                ->execute([$userId]);
        }
        return ['hash' => $identifierHash, 'attempts' => 0, 'locked_seconds' => 0];
    }

    return [
        'hash' => $identifierHash,
        'attempts' => (int)$state['failed_attempts'],
        'locked_seconds' => !empty($state['locked_until']) ? max(0, (int)$state['seconds_remaining']) : 0,
    ];
}

function auth_login_rate_record_failure(PDO $pdo, string $scope, array $state, int $maximumAttempts, int $lockSeconds): void
{
    $attempts = (int)$state['attempts'] + 1;
    $lockSeconds = max(1, min(86400, $lockSeconds));
    $lockedUntilSql = $attempts >= $maximumAttempts ? "DATE_ADD(NOW(), INTERVAL {$lockSeconds} SECOND)" : 'NULL';
    $pdo->prepare("UPDATE app_login_rate_limits SET failed_attempts = ?, locked_until = {$lockedUntilSql} WHERE scope = ? AND identifier_hash = ?")
        ->execute([$attempts, $scope, (string)$state['hash']]);
}

function auth_send_no_store_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
}

/** Remove identity keys from pre-shared-login sessions so they cannot authenticate. */
function auth_clear_identity(): void
{
    foreach ([
        'auth_user_id', 'auth_username', 'user_id', 'user_name', 'user_role', 'role_id',
        'pi_user_name', 'pi_user_role', 'expenses_previous_identity', 'auth_pwd_token', 'must_change_password',
        'auth_last_activity_at', 'auth_login_at',
    ] as $key) {
        unset($_SESSION[$key]);
    }
}

/** Completely invalidate an expired authenticated PHP session and its cookie. */
function auth_destroy_expired_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $cookie['path'] ?? '/',
            'domain' => $cookie['domain'] ?? '',
            'secure' => (bool)($cookie['secure'] ?? false),
            'httponly' => (bool)($cookie['httponly'] ?? true),
            'samesite' => $cookie['samesite'] ?? 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/** Load and validate the active user's identity and role without counting a request as activity. */
function auth_current_user(PDO $pdo, ?bool &$expiredDueToInactivity = null): ?array
{
    $expiredDueToInactivity = false;
    $userId = filter_var($_SESSION['auth_user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$userId || (int)($_SESSION['user_id'] ?? 0) !== (int)$userId) {
        auth_clear_identity();
        return null;
    }

    $requestStartedAt = time();
    $lastActivityAt = filter_var($_SESSION['auth_last_activity_at'] ?? null, FILTER_VALIDATE_INT);
    if ($lastActivityAt === false || $lastActivityAt > $requestStartedAt || ($requestStartedAt - $lastActivityAt) >= AUTH_SESSION_IDLE_TIMEOUT_SECONDS) {
        $expiredDueToInactivity = $lastActivityAt !== false
            && $lastActivityAt <= $requestStartedAt
            && ($requestStartedAt - $lastActivityAt) >= AUTH_SESSION_IDLE_TIMEOUT_SECONDS;
        auth_destroy_expired_session();
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT u.id, u.username, u.full_name, u.password_hash, u.role_id, u.status, u.must_change_password, r.name AS role_name
         FROM app_users u
         JOIN app_roles r ON r.id = u.role_id
         WHERE u.id = ? AND u.status = 'Active'
         LIMIT 1"
    );
    $stmt->execute([(int)$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        auth_clear_identity();
        return null;
    }

    // Invalidate session if user's password was changed or reset by admin after this session was created
    $expectedHashToken = substr(hash('sha256', (string)$user['password_hash']), 0, 16);
    if (isset($_SESSION['auth_pwd_token']) && !hash_equals($_SESSION['auth_pwd_token'], $expectedHashToken)) {
        auth_clear_identity();
        return null;
    }
    $_SESSION['auth_pwd_token'] = $expectedHashToken;

    // Never trust the role name or role ID retained in a session.
    $_SESSION['auth_user_id'] = (int)$user['id'];
    $_SESSION['auth_username'] = (string)$user['username'];
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_name'] = (string)$user['full_name'];
    $_SESSION['user_role'] = (string)$user['role_name'];
    $_SESSION['role_id'] = (int)$user['role_id'];
    $_SESSION['must_change_password'] = !empty($user['must_change_password']);

    return [
        'id' => (int)$user['id'],
        'user_id' => (int)$user['id'],
        'username' => (string)$user['username'],
        'name' => (string)$user['full_name'],
        'role' => (string)$user['role_name'],
        'role_id' => (int)$user['role_id'],
        'must_change_password' => !empty($user['must_change_password']),
    ];
}

function auth_request_expects_json(): bool
{
    if (isset($_GET['api'])) return true;
    if (in_array((string)($_GET['action'] ?? ''), ['check_control_number', 'get_deposit_details', 'receipt_selection_data', 'generate_voucher_reference'], true)) return true;
    if (in_array((string)($_POST['action'] ?? ''), ['receipt_selection_totals', 'ajax_backup'], true)) return true;
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') return true;
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
}

function auth_is_business_or_designated_it_admin(PDO $pdo, array $user): bool
{
    return auth_is_designated_business_admin($pdo, $user)
        || auth_user_is_designated_it_super_admin($pdo, $user);
}

function auth_user_is_manager(array $user): bool
{
    return strcasecmp((string)($user['role'] ?? ''), 'Manager') === 0;
}

/**
 * Check whether the account is the specifically designated business administrator.
 * A generic Admin role is not sufficient for Save & Quit authorization.
 */
function auth_is_designated_business_admin(PDO $pdo, array $user): bool
{
    if (strcasecmp((string)($user['role'] ?? ''), 'Admin') !== 0) {
        return false;
    }

    $stmt = $pdo->prepare("SELECT 1 FROM app_protected_accounts WHERE user_id = ? AND account_type = 'business_admin' LIMIT 1");
    $stmt->execute([(int)($user['id'] ?? 0)]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Save & Quit is controlled by the account's persisted Settings permission.
 */
function auth_can_save_and_quit(PDO $pdo, array $user): bool
{
    require_once __DIR__ . '/permissions.php';
    return auth_user_has_permission($pdo, $user, 'Settings', 'save_and_quit');
}

function auth_user_is_designated_it_super_admin(PDO $pdo, array $user): bool
{
    if (strcasecmp((string)($user['role'] ?? ''), 'IT Super Admin') !== 0) {
        return false;
    }

    $stmt = $pdo->prepare("
        SELECT 1
        FROM app_protected_accounts
        WHERE user_id = ? AND account_type = 'it_super_admin'
        LIMIT 1
    ");
    $stmt->execute([(int)$user['id']]);
    return $stmt->fetchColumn() !== false;
}

function auth_enforce_maintenance_mode(PDO $pdo, array $user): void
{
    $enabled = $pdo->query("
        SELECT setting_value
        FROM app_security_settings
        WHERE setting_key = 'maintenance_mode_enabled'
        LIMIT 1
    ")->fetchColumn();
    if ($enabled !== '1' || auth_user_is_designated_it_super_admin($pdo, $user)) {
        return;
    }

    http_response_code(503);
    header('Retry-After: 300');
    exit('The accounting system is temporarily unavailable for scheduled maintenance. Please try again later.');
}

function auth_safe_redirect_target(?string $target, string $fallback = 'index.php'): string
{
    $allowedFallbacks = ['index.php', 'collections.php', 'purchases.php', 'inventory.php', 'expenses.php', 'settings.php', 'change_password.php'];
    if (!in_array($fallback, $allowedFallbacks, true)) {
        $fallback = 'index.php';
    }
    if ($target === null || $target === '' || str_contains($target, "\r") || str_contains($target, "\n")) {
        return $fallback;
    }

    $parts = parse_url($target);
    $path = is_array($parts) ? (string)($parts['path'] ?? '') : '';
    $allowed = array_merge($allowedFallbacks, ['daily_sales_reports.php']);
    $publicDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR;
    if (
        $path === '' ||
        str_contains($path, '/') ||
        str_contains($path, '\\') ||
        !in_array($path, $allowed, true) ||
        in_array($path, ['login.php', 'logout.php'], true) ||
        !is_file($publicDir . $path)
    ) {
        return $fallback;
    }

    return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

function auth_require_login(PDO $pdo): array
{
    auth_send_no_store_headers();
    $expiredDueToInactivity = false;
    $user = auth_current_user($pdo, $expiredDueToInactivity);
    if ($user !== null) {
        // Enforce mandatory password change on first login / after reset
        if (!empty($user['must_change_password'])) {
            $currentScript = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
            if (!in_array($currentScript, ['change_password.php', 'logout.php'], true)) {
                if (auth_request_expects_json()) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode([
                        'error' => 'You must change your temporary password before accessing the system.',
                        'must_change_password' => true,
                    ]);
                    exit;
                }
                header('Location: change_password.php');
                exit;
            }
        }
        auth_enforce_maintenance_mode($pdo, $user);
        return $user;
    }

    if (auth_request_expects_json()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'error' => $expiredDueToInactivity
                ? 'Your session expired due to inactivity. Please sign in again.'
                : 'Please sign in to continue.',
            'session_expired' => $expiredDueToInactivity,
        ]);
        exit;
    }

    $next = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    if (!in_array($next, ['index.php', 'collections.php', 'purchases.php', 'inventory.php', 'expenses.php', 'settings.php'], true)) {
        $next = 'index.php';
    }
    $loginUrl = 'login.php?next=' . rawurlencode($next);
    if ($expiredDueToInactivity) {
        $loginUrl .= '&session_expired=1';
    }
    header('Location: ' . $loginUrl);
    exit;
}

function auth_csrf_token(): string
{
    if (empty($_SESSION['auth_csrf_token'])) {
        $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['auth_csrf_token'];
}

function auth_verify_csrf(): void
{
    $expected = (string)($_SESSION['auth_csrf_token'] ?? '');
    $submitted = (string)($_POST['_auth_csrf'] ?? '');
    if ($expected === '' || !hash_equals($expected, $submitted)) {
        http_response_code(403);
        exit('Security check failed. Reload the page and try again.');
    }
}

/** Check whether a temporary lockout timestamp is currently active. */
function auth_is_user_locked_out(?string $lockedUntil): bool
{
    if ($lockedUntil === null || trim($lockedUntil) === '') {
        return false;
    }
    $ts = strtotime($lockedUntil);
    return $ts !== false && $ts > time();
}

/** Return remaining lockout minutes (minimum 1 if locked, 0 if expired or not locked). */
function auth_lockout_remaining_minutes(?string $lockedUntil): int
{
    if (!auth_is_user_locked_out($lockedUntil)) {
        return 0;
    }
    $diffSeconds = strtotime((string)$lockedUntil) - time();
    return (int)max(1, (int)ceil($diffSeconds / 60));
}

