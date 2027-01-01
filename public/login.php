<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';

auth_send_no_store_headers();

$user = auth_current_user($pdo);
$loginBusinessName = app_general_setting($pdo, 'business_name');
$loginSystemName = app_general_setting($pdo, 'system_name');
$loginCurrencySymbol = app_currency_symbol($pdo);
if ($user !== null) {
    $target = auth_safe_redirect_target((string)($_GET['next'] ?? 'index.php'));
    header('Location: ' . auth_resolve_login_redirect($pdo, $target));
    exit;
}

$error = isset($_GET['session_expired']) ? 'Your session expired due to inactivity. Please sign in again.' : '';

$showForgotPassword = false;
$next = auth_safe_redirect_target((string)($_POST['next'] ?? $_GET['next'] ?? 'index.php'));
$csrf = auth_csrf_token();

$needsSetup = false;
try {
    $hasAdmin = (bool)$pdo->query(
        "SELECT 1 FROM app_users u
         JOIN app_roles r ON r.id = u.role_id
         WHERE r.name = 'Admin' AND u.status = 'Active'
         LIMIT 1"
    )->fetchColumn();
    if (!$hasAdmin) {
        $needsSetup = true;
    }
} catch (Throwable) {
    // Database tables might not be installed yet
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    auth_verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Please enter both your username and password.';
    } else {
        $authenticatedAccount = null;
        try {
            $pdo->beginTransaction();

            if (random_int(1, 128) === 1) {
                $pdo->exec("UPDATE app_users u
                    LEFT JOIN app_login_rate_limits rl ON rl.user_id = u.id AND rl.scope = 'username'
                    SET u.failed_login_attempts = 0,
                        u.locked_until = CASE WHEN u.locked_until IS NOT NULL AND u.locked_until <= NOW() THEN NULL ELSE u.locked_until END
                    WHERE (u.locked_until IS NOT NULL AND u.locked_until <= NOW())
                        OR (u.failed_login_attempts > 0
                            AND rl.window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                            AND (rl.locked_until IS NULL OR rl.locked_until < NOW()))");
                $pdo->exec('DELETE FROM app_login_rate_limits WHERE window_started_at < DATE_SUB(NOW(), INTERVAL 1 DAY) AND (locked_until IS NULL OR locked_until < NOW())');
            }

            $ipRateState = auth_login_rate_state($pdo, 'ip', auth_login_client_ip());
            if ($ipRateState['locked_seconds'] > 0) {
                password_verify($password, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012345');
                $pdo->commit();
                usleep(250000);
                $error = 'Too many sign-in attempts. Please try again later.';
            } else {
                $stmt = $pdo->prepare(
                    "SELECT u.id, u.username, u.full_name, u.password_hash, u.role_id, u.status,
                            u.failed_login_attempts, u.locked_until,
                            (u.locked_until IS NOT NULL AND u.locked_until > NOW()) AS is_locked,
                            TIMESTAMPDIFF(SECOND, NOW(), u.locked_until) AS seconds_remaining,
                            u.must_change_password, r.name AS role_name
                     FROM app_users u
                     JOIN app_roles r ON r.id = u.role_id
                     WHERE u.username = ?
                     LIMIT 1
                     FOR UPDATE"
                );
                $stmt->execute([$username]);
                $account = $stmt->fetch(PDO::FETCH_ASSOC);
                $usernameRateState = auth_login_rate_state(
                    $pdo,
                    'username',
                    strtolower($username),
                    $account ? (int)$account['id'] : null
                );

                $isLocked = $usernameRateState['locked_seconds'] > 0;
                if ($account && !empty($account['is_locked'])) {
                    $isLocked = true;
                } elseif ($account && $account['locked_until'] !== null) {
                    $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                        ->execute([(int)$account['id']]);
                    $account['failed_login_attempts'] = 0;
                    $account['locked_until'] = null;
                }

                if ($isLocked) {
                    password_verify($password, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012345');
                    $pdo->commit();
                    usleep(250000);
                    $showForgotPassword = true;
                    $error = 'Too many sign-in attempts. Please try again later.';
                } else {
                    $isPasswordValid = $account
                        ? password_verify($password, (string)$account['password_hash'])
                        : password_verify($password, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012345');

                    if ($account && $account['status'] === 'Active' && $isPasswordValid) {
                        $pdo->prepare('UPDATE app_login_rate_limits SET failed_attempts = 0, locked_until = NULL, window_started_at = NOW() WHERE scope = ? AND identifier_hash = ?')
                            ->execute(['username', $usernameRateState['hash']]);
                        $pdo->commit();
                        $authenticatedAccount = $account;
                    } else {
                        if ($account) {
                            $currentAttempts = max(
                                (int)($account['failed_login_attempts'] ?? 0),
                                (int)$usernameRateState['attempts']
                            );
                            $newAttempts = $currentAttempts + 1;
                            if ($newAttempts >= 3) {
                                $pdo->prepare('UPDATE app_users SET failed_login_attempts = ?, locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id = ?')
                                    ->execute([$newAttempts, (int)$account['id']]);
                            } else {
                                $pdo->prepare('UPDATE app_users SET failed_login_attempts = ? WHERE id = ?')
                                    ->execute([$newAttempts, (int)$account['id']]);
                            }
                        } else {
                            $currentAttempts = (int)$usernameRateState['attempts'];
                            $newAttempts = $currentAttempts + 1;
                        }

                        $attemptState = $usernameRateState;
                        $attemptState['attempts'] = $currentAttempts;
                        auth_login_rate_record_failure($pdo, 'username', $attemptState, 3, 900);
                        auth_login_rate_record_failure($pdo, 'ip', $ipRateState, 40, 300);
                        $pdo->commit();
                        usleep(250000);
                        $showForgotPassword = true;
                        if ($newAttempts >= 3) {
                            $error = 'Too many sign-in attempts. Please try again later.';
                        } else {
                            $error = 'Invalid username or password.';
                        }
                    }
                }
            }

        } catch (Throwable $exception) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            auth_clear_identity();
            error_log('Shared login failed: ' . $exception->getMessage());
            $error = 'Sign in is temporarily unavailable. Please try again.';
        }

        if (is_array($authenticatedAccount)) {
            auth_clear_identity();
            if (!session_regenerate_id(true)) {
                auth_clear_identity();
                $error = 'Sign in is temporarily unavailable. Please try again.';
            } else {
                try {
                    $pdo->prepare('UPDATE app_users SET last_login = NOW(), failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                        ->execute([(int)$authenticatedAccount['id']]);
                } catch (Throwable $loginStampError) {
                    error_log('Unable to update successful login timestamp: ' . $loginStampError->getMessage());
                }
                $_SESSION['auth_user_id'] = (int)$authenticatedAccount['id'];
                $_SESSION['auth_username'] = (string)$authenticatedAccount['username'];
                $_SESSION['user_id'] = (int)$authenticatedAccount['id'];
                $_SESSION['user_name'] = (string)$authenticatedAccount['full_name'];
                $_SESSION['user_role'] = (string)$authenticatedAccount['role_name'];
                $_SESSION['role_id'] = (int)$authenticatedAccount['role_id'];
                $_SESSION['must_change_password'] = !empty($authenticatedAccount['must_change_password']);
                $_SESSION['auth_pwd_token'] = substr(hash('sha256', (string)$authenticatedAccount['password_hash']), 0, 16);
                $_SESSION['auth_last_activity_at'] = time();
                $_SESSION['auth_login_at'] = date('Y-m-d H:i:s');
                unset($_SESSION['expenses_previous_identity'], $_SESSION['pi_user_name'], $_SESSION['pi_user_role']);

                if (!empty($authenticatedAccount['must_change_password'])) {
                    header('Location: change_password.php');
                    exit;
                }
                header('Location: ' . auth_resolve_login_redirect($pdo, $next));
                exit;
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= app_page_title($pdo, 'Login') ?></title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
    <link rel="stylesheet" href="css/auth.css?v=<?= filemtime(__DIR__ . '/css/auth.css') ?>">
</head>
<body class="auth-page auth-fullscreen-mode">
    <main class="auth-fullscreen-split">
        <!-- Left Section (50% Frame with Rounded Rectangle Gradient Illustration Panel) -->
        <div class="auth-brand-side">
            <section class="auth-brand-panel" aria-label="<?= htmlspecialchars(trim($loginBusinessName . ' ' . $loginSystemName), ENT_QUOTES, 'UTF-8') ?>">
            <div class="auth-brand-bg-pattern" aria-hidden="true"></div>
            <div class="auth-brand-glow-1" aria-hidden="true"></div>
            <div class="auth-brand-glow-2" aria-hidden="true"></div>

            <div class="auth-brand-content">
                <!-- Large Modern Accounting & Technology Dashboard Illustration -->
                <div class="auth-illustration-container">
                    <svg class="auth-accounting-illustration" viewBox="0 0 540 370" fill="none" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="<?= htmlspecialchars($loginSystemName, ENT_QUOTES, 'UTF-8') ?> dashboard illustration">
                        <defs>
                            <!-- Ambient Background Gradients -->
                            <linearGradient id="illBgGlow" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#38bdf8" stop-opacity="0.25"/>
                                <stop offset="50%" stop-color="#818cf8" stop-opacity="0.15"/>
                                <stop offset="100%" stop-color="#c084fc" stop-opacity="0.25"/>
                            </linearGradient>

                            <!-- Monitor Bezel & Stand Gradients -->
                            <linearGradient id="illMonBezel" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#334155"/>
                                <stop offset="100%" stop-color="#0f172a"/>
                            </linearGradient>

                            <linearGradient id="illMonScreen" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#0b1329"/>
                                <stop offset="50%" stop-color="#0f172a"/>
                                <stop offset="100%" stop-color="#141c38"/>
                            </linearGradient>

                            <linearGradient id="illStandGrad" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#64748b"/>
                                <stop offset="50%" stop-color="#475569"/>
                                <stop offset="100%" stop-color="#1e293b"/>
                            </linearGradient>

                            <linearGradient id="illBasePlate" x1="0%" y1="0%" x2="100%" y2="0%">
                                <stop offset="0%" stop-color="#334155"/>
                                <stop offset="50%" stop-color="#64748b"/>
                                <stop offset="100%" stop-color="#1e293b"/>
                            </linearGradient>

                            <!-- Charts & Metrics Gradients -->
                            <linearGradient id="illChartArea" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#38bdf8" stop-opacity="0.45"/>
                                <stop offset="70%" stop-color="#6366f1" stop-opacity="0.15"/>
                                <stop offset="100%" stop-color="#6366f1" stop-opacity="0.0"/>
                            </linearGradient>

                            <linearGradient id="illChartLine" x1="0%" y1="0%" x2="100%" y2="0%">
                                <stop offset="0%" stop-color="#38bdf8"/>
                                <stop offset="50%" stop-color="#818cf8"/>
                                <stop offset="100%" stop-color="#c084fc"/>
                            </linearGradient>

                            <linearGradient id="illBar1" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#38bdf8"/>
                                <stop offset="100%" stop-color="#0284c7"/>
                            </linearGradient>
                            <linearGradient id="illBar2" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#818cf8"/>
                                <stop offset="100%" stop-color="#4f46e5"/>
                            </linearGradient>
                            <linearGradient id="illBar3" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#c084fc"/>
                                <stop offset="100%" stop-color="#9333ea"/>
                            </linearGradient>
                            <linearGradient id="illBar4" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="#34d399"/>
                                <stop offset="100%" stop-color="#059669"/>
                            </linearGradient>

                            <!-- Glassmorphism Cards -->
                            <linearGradient id="illGlassCard" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#ffffff" stop-opacity="0.20"/>
                                <stop offset="100%" stop-color="#ffffff" stop-opacity="0.06"/>
                            </linearGradient>

                            <!-- Filters -->
                            <filter id="illSoftShadow" x="-20%" y="-20%" width="140%" height="140%">
                                <feDropShadow dx="0" dy="12" stdDeviation="16" flood-color="#000000" flood-opacity="0.45"/>
                            </filter>
                            <filter id="illCardShadow" x="-30%" y="-30%" width="160%" height="160%">
                                <feDropShadow dx="0" dy="8" stdDeviation="12" flood-color="#000000" flood-opacity="0.35"/>
                            </filter>
                            <filter id="illGlowFilter" x="-40%" y="-40%" width="180%" height="180%">
                                <feGaussianBlur stdDeviation="5" result="blur"/>
                                <feComposite in="SourceGraphic" in2="blur" operator="over"/>
                            </filter>
                        </defs>

                        <!-- Ambient Glow behind display -->
                        <ellipse cx="270" cy="180" rx="220" ry="120" fill="url(#illBgGlow)"/>

                        <!-- Desk Surface Reflection / Horizon Shadow -->
                        <ellipse cx="270" cy="336" rx="200" ry="16" fill="#030b1e" opacity="0.6" filter="blur(8px)"/>

                        <!-- MONITOR STAND & BASE -->
                        <path d="M256 260 L284 260 L288 322 L252 322 Z" fill="url(#illStandGrad)"/>
                        <ellipse cx="270" cy="324" rx="64" ry="12" fill="url(#illBasePlate)" filter="url(#illCardShadow)"/>
                        <ellipse cx="270" cy="323" rx="58" ry="9" fill="#1e293b"/>

                        <!-- Slim Ergonomic Keyboard -->
                        <g transform="translate(185, 330)">
                            <rect x="0" y="0" width="170" height="20" rx="5" fill="#1e293b" stroke="#334155" stroke-width="1"/>
                            <line x1="12" y1="6" x2="158" y2="6" stroke="#475569" stroke-width="2" stroke-linecap="round" stroke-dasharray="4 3"/>
                            <line x1="12" y1="12" x2="158" y2="12" stroke="#475569" stroke-width="2" stroke-linecap="round" stroke-dasharray="5 3"/>
                        </g>

                        <!-- Sleek Wireless Mouse -->
                        <g transform="translate(375, 332)">
                            <rect x="0" y="0" width="22" height="16" rx="8" fill="#1e293b" stroke="#334155" stroke-width="1"/>
                            <line x1="11" y1="2" x2="11" y2="7" stroke="#64748b" stroke-width="1"/>
                        </g>

                        <!-- MAIN MONITOR DISPLAY CASING -->
                        <rect x="75" y="24" width="390" height="246" rx="14" fill="url(#illMonBezel)" stroke="#475569" stroke-width="1.5" filter="url(#illSoftShadow)"/>
                        <!-- Inner Bezel & Screen Glass -->
                        <rect x="83" y="32" width="374" height="230" rx="9" fill="url(#illMonScreen)"/>

                        <!-- Screen Top Bar / Window Controls -->
                        <rect x="83" y="32" width="374" height="26" rx="9" fill="#0f172a" fill-opacity="0.8"/>
                        <circle cx="98" cy="45" r="3.5" fill="#ef4444"/>
                        <circle cx="109" cy="45" r="3.5" fill="#f59e0b"/>
                        <circle cx="120" cy="45" r="3.5" fill="#10b981"/>

                        <!-- Title Badge -->
                        <rect x="145" y="38" width="160" height="14" rx="4" fill="#1e293b"/>
                        <text x="155" y="48.5" fill="#94a3b8" font-size="8.5" font-family="'Poppins', sans-serif" font-weight="600"><?= htmlspecialchars($loginBusinessName, ENT_QUOTES, 'UTF-8') ?> LEDGER</text>

                        <!-- Live Status Pill -->
                        <rect x="400" y="39" width="46" height="13" rx="6.5" fill="#064e3b" stroke="#059669" stroke-width="0.7"/>
                        <circle cx="408" cy="45.5" r="2.5" fill="#34d399"/>
                        <text x="414" y="49" fill="#34d399" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="700">ONLINE</text>

                        <!-- SCREEN METRIC CARDS -->
                        <!-- Metric 1: Revenue -->
                        <g transform="translate(95, 66)">
                            <rect x="0" y="0" width="108" height="46" rx="6" fill="#1e293b" fill-opacity="0.75" stroke="#334155" stroke-width="0.8"/>
                            <text x="10" y="14" fill="#94a3b8" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">TOTAL REVENUE</text>
                            <text x="10" y="29" fill="#f8fafc" font-size="12" font-family="'Poppins', sans-serif" font-weight="700"><?= htmlspecialchars($loginCurrencySymbol, ENT_QUOTES, 'UTF-8') ?>2,845,900</text>
                            <rect x="10" y="34" width="34" height="8" rx="4" fill="#065f46"/>
                            <text x="14" y="40.5" fill="#34d399" font-size="6.5" font-family="'Poppins', sans-serif" font-weight="700">▲ +18.4%</text>
                        </g>

                        <!-- Metric 2: Operating Expenses -->
                        <g transform="translate(216, 66)">
                            <rect x="0" y="0" width="108" height="46" rx="6" fill="#1e293b" fill-opacity="0.75" stroke="#334155" stroke-width="0.8"/>
                            <text x="10" y="14" fill="#94a3b8" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">OPERATING EXPENSES</text>
                            <text x="10" y="29" fill="#f8fafc" font-size="12" font-family="'Poppins', sans-serif" font-weight="700"><?= htmlspecialchars($loginCurrencySymbol, ENT_QUOTES, 'UTF-8') ?>1,120,450</text>
                            <rect x="10" y="36" width="88" height="3.5" rx="1.75" fill="#0f172a"/>
                            <rect x="10" y="36" width="54" height="3.5" rx="1.75" fill="#818cf8"/>
                        </g>

                        <!-- Metric 3: Net Cash Balance -->
                        <g transform="translate(337, 66)">
                            <rect x="0" y="0" width="108" height="46" rx="6" fill="#1e293b" fill-opacity="0.75" stroke="#334155" stroke-width="0.8"/>
                            <text x="10" y="14" fill="#94a3b8" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">NET ASSETS</text>
                            <text x="10" y="29" fill="#38bdf8" font-size="12" font-family="'Poppins', sans-serif" font-weight="700"><?= htmlspecialchars($loginCurrencySymbol, ENT_QUOTES, 'UTF-8') ?>1,725,450</text>
                            <rect x="10" y="34" width="46" height="8" rx="4" fill="#0369a1" fill-opacity="0.5"/>
                            <text x="14" y="40.5" fill="#7dd3fc" font-size="6.5" font-family="'Poppins', sans-serif" font-weight="700">BALANCED</text>
                        </g>

                        <!-- SCREEN CHARTS: MAIN FINANCIAL AREA & TREND -->
                        <g transform="translate(95, 120)">
                            <rect x="0" y="0" width="236" height="74" rx="6" fill="#131e3a" fill-opacity="0.5" stroke="#1e293b" stroke-width="0.8"/>
                            <line x1="12" y1="18" x2="224" y2="18" stroke="#334155" stroke-width="0.7" stroke-dasharray="3 3"/>
                            <line x1="12" y1="36" x2="224" y2="36" stroke="#334155" stroke-width="0.7" stroke-dasharray="3 3"/>
                            <line x1="12" y1="54" x2="224" y2="54" stroke="#334155" stroke-width="0.7" stroke-dasharray="3 3"/>

                            <!-- Area Gradient Curve -->
                            <path d="M14 56 Q 45 48, 75 32 T 145 28 T 190 14 T 224 22 L 224 64 L 14 64 Z" fill="url(#illChartArea)"/>
                            <!-- Vibrant Line Curve -->
                            <path d="M14 56 Q 45 48, 75 32 T 145 28 T 190 14 T 224 22" fill="none" stroke="url(#illChartLine)" stroke-width="2.2" stroke-linecap="round"/>

                            <!-- Data Points -->
                            <circle cx="75" cy="32" r="3" fill="#38bdf8" stroke="#ffffff" stroke-width="1.2"/>
                            <circle cx="145" cy="28" r="3" fill="#818cf8" stroke="#ffffff" stroke-width="1.2"/>
                            <circle cx="190" cy="14" r="3.5" fill="#c084fc" stroke="#ffffff" stroke-width="1.5" filter="url(#illGlowFilter)"/>

                            <!-- Peak Tooltip Badge -->
                            <g transform="translate(162, 1)">
                                <rect x="0" y="0" width="56" height="11" rx="3" fill="#0f172a" stroke="#c084fc" stroke-width="0.7"/>
                                <text x="28" y="8" fill="#f8fafc" font-size="6.5" font-family="'Poppins', sans-serif" font-weight="700" text-anchor="middle"><?= htmlspecialchars($loginCurrencySymbol, ENT_QUOTES, 'UTF-8') ?>428.5k PEAK</text>
                            </g>
                        </g>

                        <!-- SCREEN CHARTS: MONTHLY BAR COMPARISON -->
                        <g transform="translate(337, 120)">
                            <rect x="0" y="0" width="108" height="74" rx="6" fill="#131e3a" fill-opacity="0.5" stroke="#1e293b" stroke-width="0.8"/>
                            <text x="10" y="14" fill="#94a3b8" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">INFLOW / OUTFLOW</text>

                            <rect x="18" y="38" width="12" height="26" rx="2" fill="url(#illBar1)"/>
                            <rect x="38" y="28" width="12" height="36" rx="2" fill="url(#illBar2)"/>
                            <rect x="58" y="22" width="12" height="42" rx="2" fill="url(#illBar3)"/>
                            <rect x="78" y="18" width="12" height="46" rx="2" fill="url(#illBar4)"/>

                            <line x1="12" y1="65" x2="96" y2="65" stroke="#334155" stroke-width="0.8"/>
                        </g>

                        <!-- SCREEN TRANSACTIONS: RECENT LEDGER ENTRIES -->
                        <g transform="translate(95, 202)">
                            <rect x="0" y="0" width="350" height="52" rx="6" fill="#1e293b" fill-opacity="0.65" stroke="#334155" stroke-width="0.8"/>
                            <!-- Row 1 -->
                            <text x="12" y="16" fill="#f1f5f9" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">Room Villa #108 Settlement</text>
                            <text x="195" y="16" fill="#94a3b8" font-size="7" font-family="'Poppins', sans-serif">Direct Payment</text>
                            <text x="260" y="16" fill="#34d399" font-size="8" font-family="'Poppins', sans-serif" font-weight="700">+<?= htmlspecialchars($loginCurrencySymbol, ENT_QUOTES, 'UTF-8') ?>24,500.00</text>
                            <rect x="310" y="8" width="30" height="11" rx="3" fill="#065f46"/>
                            <text x="325" y="16" fill="#34d399" font-size="6.5" font-family="'Poppins', sans-serif" font-weight="700" text-anchor="middle">POSTED</text>

                            <line x1="10" y1="25" x2="340" y2="25" stroke="#334155" stroke-width="0.6"/>

                            <!-- Row 2 -->
                            <text x="12" y="41" fill="#f1f5f9" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">PO-2026-081 Kitchen Produce</text>
                            <text x="195" y="41" fill="#94a3b8" font-size="7" font-family="'Poppins', sans-serif">Stock Received</text>
                            <text x="260" y="41" fill="#93c5fd" font-size="8" font-family="'Poppins', sans-serif" font-weight="700"><?= htmlspecialchars($loginCurrencySymbol, ENT_QUOTES, 'UTF-8') ?>18,240.00</text>
                            <rect x="310" y="33" width="30" height="11" rx="3" fill="#1e3a8a"/>
                            <text x="325" y="41" fill="#93c5fd" font-size="6.5" font-family="'Poppins', sans-serif" font-weight="700" text-anchor="middle">VERIFIED</text>
                        </g>

                        <!-- FLOATING GLASSMORPHIC BADGE (LEFT) - Double-Entry Ledger Verification -->
                        <g transform="translate(18, 140)" filter="url(#illCardShadow)">
                            <rect x="0" y="0" width="118" height="78" rx="12" fill="url(#illGlassCard)" stroke="#ffffff" stroke-opacity="0.35" stroke-width="1.2"/>
                            <circle cx="28" cy="28" r="14" fill="#0284c7" fill-opacity="0.35" stroke="#38bdf8" stroke-width="1"/>
                            <path d="M28 19 L35 22 V27 C35 31.5 32 35 28 36 C24 35 21 31.5 21 27 V22 Z" fill="#38bdf8"/>
                            <path d="M25 27 L27 29 L31 24" fill="none" stroke="#ffffff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>

                            <text x="48" y="24" fill="#ffffff" font-size="8" font-family="'Poppins', sans-serif" font-weight="700">AUDIT READY</text>
                            <text x="48" y="34" fill="#93c5fd" font-size="7" font-family="'Poppins', sans-serif">Double-Entry</text>

                            <rect x="12" y="48" width="94" height="18" rx="5" fill="#0f172a" fill-opacity="0.8"/>
                            <circle cx="22" cy="57" r="3" fill="#10b981"/>
                            <text x="30" y="60.5" fill="#f1f5f9" font-size="7.5" font-family="'Poppins', sans-serif" font-weight="600">100% Balanced</text>
                        </g>

                        <!-- FLOATING GLASSMORPHIC BADGE (RIGHT) - Financial Health / Donut Gauge -->
                        <g transform="translate(406, 92)" filter="url(#illCardShadow)">
                            <rect x="0" y="0" width="116" height="76" rx="12" fill="url(#illGlassCard)" stroke="#ffffff" stroke-opacity="0.35" stroke-width="1.2"/>

                            <g transform="translate(28, 30)">
                                <circle cx="0" cy="0" r="15" fill="none" stroke="#334155" stroke-width="4.5"/>
                                <circle cx="0" cy="0" r="15" fill="none" stroke="#818cf8" stroke-width="4.5" stroke-dasharray="60 100" stroke-dashoffset="0"/>
                                <circle cx="0" cy="0" r="15" fill="none" stroke="#38bdf8" stroke-width="4.5" stroke-dasharray="30 100" stroke-dashoffset="-60"/>
                                <text x="0" y="3" fill="#ffffff" font-size="8" font-family="'Poppins', sans-serif" font-weight="700" text-anchor="middle">98%</text>
                            </g>

                            <text x="52" y="26" fill="#ffffff" font-size="8" font-family="'Poppins', sans-serif" font-weight="700">SOLVENCY</text>
                            <text x="52" y="37" fill="#c084fc" font-size="7" font-family="'Poppins', sans-serif" font-weight="600">Optimal Ratio</text>

                            <rect x="12" y="50" width="92" height="16" rx="4" fill="#065f46" fill-opacity="0.7"/>
                            <text x="58" y="61" fill="#34d399" font-size="7" font-family="'Poppins', sans-serif" font-weight="700" text-anchor="middle">★ COMPLIANT</text>
                        </g>

                        <!-- Floating Glow Particles -->
                        <circle cx="80" cy="80" r="2" fill="#38bdf8" opacity="0.8" filter="url(#illGlowFilter)"/>
                        <circle cx="470" cy="230" r="2.5" fill="#c084fc" opacity="0.7" filter="url(#illGlowFilter)"/>
                        <circle cx="160" cy="300" r="1.5" fill="#818cf8" opacity="0.6"/>
                    </svg>
                </div>

                <div class="auth-brand-text">
                    <h1 class="auth-brand-title"><?= htmlspecialchars($loginBusinessName !== '' ? $loginBusinessName : 'General Settings Required', ENT_QUOTES, 'UTF-8') ?></h1>
                    <p class="auth-brand-subtitle"><?= htmlspecialchars($loginSystemName !== '' ? $loginSystemName : 'System branding is not configured', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </section>
    </div>

    <!-- Right Section (50% Clean White Form Panel) -->
        <section class="auth-form-panel" aria-labelledby="login-title">
            <div class="auth-form-inner">
                <!-- Resort Logo (Not too big) -->
                <div class="auth-form-logo">
                    <img src="asset/logo/logo.png" alt="<?= htmlspecialchars($loginBusinessName, ENT_QUOTES, 'UTF-8') ?> Logo">
                </div>

                <div class="auth-heading">
                    <h1 class="page-title" id="login-title">Login to your account</h1>
                    <p class="page-description">Use your assigned account to continue.</p>
                </div>

                <?php if ($needsSetup): ?>
                    <div class="notice notice-info auth-notice" role="status">
                        <svg class="notice-svg" viewBox="0 0 20 20" fill="currentColor" width="18" height="18" aria-hidden="true">
                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
                        </svg>
                        <div class="notice-body">
                            <strong>System Notice:</strong> No active administrator account was found. Please bootstrap the administrator account via the server CLI tool (<code>php app/cli_admin_recovery.php</code>).
                        </div>
                    </div>
                <?php endif; ?>

                <div class="notice notice-error auth-error auth-error-slot<?= $error === '' ? ' auth-error-empty' : '' ?>" role="alert">
                    <svg class="notice-svg" viewBox="0 0 20 20" fill="currentColor" width="18" height="18" aria-hidden="true">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                    </svg>
                    <span class="validation-note auth-error-text"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                </div>

                <form class="auth-form" method="post" action="login.php" autocomplete="on">
                    <input type="hidden" name="_auth_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="form-field">
                        <label for="username">Username</label>
                        <div class="input-container">
                            <span class="input-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                    <circle cx="12" cy="7" r="4"></circle>
                                </svg>
                            </span>
                            <input id="username" name="username" type="text" required maxlength="80" autocomplete="username" autofocus placeholder="Enter your username">
                        </div>
                    </div>

                    <div class="form-field">
                        <label for="password">Password</label>
                        <div class="input-container password-field-wrapper">
                            <span class="input-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                </svg>
                            </span>
                            <input id="password" name="password" type="password" required autocomplete="current-password" placeholder="Enter your password">
                            <button type="button" class="password-toggle-btn" id="togglePassword" aria-label="Show password" title="Show password">
                                <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <button class="btn btn-primary auth-submit" type="submit">
                        <span>Login</span>
                    </button>

                    <?php if ($showForgotPassword): ?>
                        <button type="button" class="forgot-password-link" id="forgotPasswordButton">
                            Forgot Password?
                        </button>
                    <?php endif; ?>
                </form>
            </div>
        </section>
    </main>

    <?php if ($showForgotPassword): ?>
        <div class="auth-popup-overlay" id="forgotPasswordModal" role="dialog" aria-modal="true" aria-labelledby="forgotPasswordTitle">
            <div class="auth-popup-dialog">
                <div class="auth-popup-icon" style="background:#eff6ff;color:#2563eb;box-shadow:0 0 0 8px #dbeafe;">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <path d="M9.09 9a3 3 0 115.83 1c0 2-3 2-3 4"></path>
                        <path d="M12 18h.01"></path>
                    </svg>
                </div>
                <h2 class="auth-popup-title" id="forgotPasswordTitle">Forgot your password?</h2>
                <p class="auth-popup-message">Please contact your Administrator to request a password reset. Only an Administrator can reset user passwords.</p>
                <div class="auth-popup-actions">
                    <button type="button" class="auth-popup-btn" id="forgotPasswordClose">OK</button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const authError = document.querySelector('.auth-error-slot:not(.auth-error-empty)');
            if (authError) {
                window.setTimeout(function () {
                    authError.classList.add('auth-error-dismissed');
                    authError.setAttribute('aria-hidden', 'true');
                }, 4000);
            }

            const toggleBtn = document.getElementById('togglePassword');
            const passwordInput = document.getElementById('password');
            if (!toggleBtn || !passwordInput) return;

            const eyeShow = toggleBtn.querySelector('.eye-show');
            const eyeHide = toggleBtn.querySelector('.eye-hide');

            toggleBtn.addEventListener('click', function () {
                const isPassword = passwordInput.getAttribute('type') === 'password';
                passwordInput.setAttribute('type', isPassword ? 'text' : 'password');
                toggleBtn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
                toggleBtn.setAttribute('title', isPassword ? 'Hide password' : 'Show password');
                if (eyeShow && eyeHide) {
                    eyeShow.style.display = isPassword ? 'none' : 'block';
                    eyeHide.style.display = isPassword ? 'block' : 'none';
                }
            });

            const forgotButton = document.getElementById('forgotPasswordButton');
            const forgotModal = document.getElementById('forgotPasswordModal');
            const forgotClose = document.getElementById('forgotPasswordClose');
            if (forgotButton && forgotModal && forgotClose) {
                const closeForgotModal = function () {
                    forgotModal.classList.remove('show');
                };
                forgotButton.addEventListener('click', function () {
                    forgotModal.classList.add('show');
                    forgotClose.focus();
                });
                forgotClose.addEventListener('click', closeForgotModal);
                forgotModal.addEventListener('click', function (event) {
                    if (event.target === forgotModal) closeForgotModal();
                });
                document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && forgotModal.classList.contains('show')) {
                        closeForgotModal();
                    }
                });
            }
        });
    </script>
    <script src="js/system_messages.js?v=<?= filemtime(__DIR__ . '/js/system_messages.js') ?>"></script>
</body>
</html>
