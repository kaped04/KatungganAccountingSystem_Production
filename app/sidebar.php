<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';

$currentPage = basename($_SERVER['PHP_SELF']);
$currentTab = str_replace('_', '-', trim((string)($_GET['tab'] ?? '')));
$sidebarUser = isset($pdo) ? auth_current_user($pdo) : null;
$sidebarGeneralSettings = isset($pdo) ? app_general_settings($pdo) : [];
$sidebarBusinessName = trim((string)($sidebarGeneralSettings['business_name'] ?? ''));
$sidebarSystemName = trim((string)($sidebarGeneralSettings['system_name'] ?? ''));
$sidebarIsItSuperAdmin = $sidebarUser !== null && auth_is_it_super_admin($pdo, $sidebarUser);
$sidebarIsManager = $sidebarUser !== null && auth_user_is_manager($sidebarUser);
$sidebarCanSaveAndQuit = $sidebarUser !== null && auth_can_save_and_quit($pdo, $sidebarUser);
$sidebarCanAccessSettings = $sidebarUser !== null
    && (
        auth_user_can($pdo, 'Settings', 'view')
        || auth_user_can($pdo, 'User Accounts', 'view')
        || auth_user_can($pdo, 'User Accounts', 'manage_permissions')
    );
$sidebarCanAccessBackups = $sidebarIsItSuperAdmin || $sidebarIsManager;

$icons = [
    'waves' => '<path d="M2 6c1.5 0 1.5 2 3 2s1.5-2 3-2 1.5 2 3 2 1.5-2 3-2 1.5 2 3 2 1.5-2 3-2"/><path d="M2 12c1.5 0 1.5 2 3 2s1.5-2 3-2 1.5 2 3 2 1.5-2 3-2 1.5 2 3 2 1.5-2 3-2"/><path d="M2 18c1.5 0 1.5 2 3 2s1.5-2 3-2 1.5 2 3 2 1.5-2 3-2 1.5 2 3 2 1.5-2 3-2"/>',
    'layout-dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    'wallet' => '<path d="M20 8V5a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v10a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V6"/><path d="M16 14h.01"/>',
    'shopping-cart' => '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2 3h2l2.4 12.4a2 2 0 0 0 2 1.6h9.8a2 2 0 0 0 2-1.6L22 8H5"/>',
    'package' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/><path d="m7.5 5.5 9 5"/>',
    'receipt' => '<path d="M4 3h16v18l-3-2-3 2-2-2-3 2-2-2-3 2V3Z"/><path d="M8 8h8M8 12h8M8 16h4"/>',
    'book-open' => '<path d="M12 7v14"/><path d="M3 18V5a2 2 0 0 1 2-2h3a4 4 0 0 1 4 4 4 4 0 0 1 4-4h3a2 2 0 0 1 2 2v13h-5a4 4 0 0 0-4 3 4 4 0 0 0-4-3H3Z"/>',
    'chart' => '<path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-5 5"/>',
    'file-chart' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6M8 17v-3m4 3v-6m4 6v-5"/>',
    'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
    'log-out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
];

$menuItems = [
    [
        'label' => 'Dashboard',
        'section' => 'General',
        'icon' => 'layout-dashboard',
        'url' => 'index.php',
        'file' => 'index.php',
        'module' => 'Dashboard',
        'permission' => 'view'
    ],
    [
        'label' => 'Collections & Revenue',
        'section' => 'Operations',
        'icon' => 'wallet',
        'url' => 'collections.php',
        'file' => 'collections.php',
        'module' => 'Collections & Revenue',
        'permission' => 'view',
        'alternate' => 'Daily Sales / Shift Summary'
    ],
    [
        'label' => 'Expenses',
        'section' => 'Operations',
        'icon' => 'receipt',
        'url' => 'expenses.php',
        'file' => 'expenses.php',
        'module' => 'Expenses',
        'permission' => 'view'
    ],
    [
        'label' => 'Purchase & Payables',
        'section' => 'Inventory & Purchasing',
        'icon' => 'shopping-cart',
        'url' => 'purchases.php',
        'file' => 'purchases.php',
        'module' => 'Purchase & Payables',
        'permission' => 'view'
    ],
    [
        'label' => 'Inventory',
        'section' => 'Inventory & Purchasing',
        'icon' => 'package',
        'url' => 'inventory.php',
        'file' => 'inventory.php',
        'module' => 'Inventory',
        'permission' => 'view'
    ],
    [
        'label' => 'Accounting',
        'section' => 'Accounting',
        'icon' => 'book-open',
        'url' => 'general_ledger.php?tab=general-ledger',
        'file' => 'general_ledger.php',
        'related_files' => ['general_ledger.php', 'chart_of_accounts.php'],
        'module' => 'General Ledger',
        'permission' => 'view',
        'alternate' => 'Chart of Accounts',
        'exclude_tabs' => ['financial-reports', 'posting-mappings']
    ],
    [
        'label' => 'Posting Mappings',
        'section' => 'Accounting',
        'icon' => 'settings',
        'url' => 'general_ledger.php?tab=posting-mappings',
        'file' => 'general_ledger.php',
        'module' => 'General Ledger',
        'permission' => 'manage_mappings',
        'active_tab' => 'posting-mappings',
    ],
    [
        'label' => 'Financial Reports',
        'section' => 'Accounting',
        'icon' => 'file-chart',
        'url' => 'general_ledger.php?tab=financial-reports',
        'file' => 'general_ledger.php',
        'module' => 'Financial Reports',
        'permission' => 'view',
        'active_tab' => 'financial-reports'
    ],
    [
        'section' => 'account_settings',
        'icon' => 'settings',
        'file' => 'settings.php',
    ],
];
?>

<script>
(function () {
    const settings = window.KatungganSettings = <?= json_encode([
        'systemName' => $sidebarSystemName,
        'businessName' => $sidebarBusinessName,
        'businessAddress' => (string)($sidebarGeneralSettings['business_address'] ?? ''),
        'businessContact' => (string)($sidebarGeneralSettings['business_contact'] ?? ''),
        'businessEmail' => (string)($sidebarGeneralSettings['business_email'] ?? ''),
        'currencyCode' => (string)($sidebarGeneralSettings['currency_code'] ?? ''),
        'currencySymbol' => (string)($sidebarGeneralSettings['currency_symbol'] ?? ''),
        'dateFormat' => (string)($sidebarGeneralSettings['date_format'] ?? ''),
        'timeZone' => (string)($sidebarGeneralSettings['time_zone'] ?? ''),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    settings.formatCurrency = (amount) => {
        if (amount === null || amount === '') return '—';
        const value = Number(amount);
        if (!Number.isFinite(value)) return '—';
        return (settings.currencySymbol || '') + value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };
    settings.formatDate = (input, includeTime = false) => {
        if (!input) return '—';
        const value = String(input);
        const dateOnly = value.match(/^(\d{4})-(\d{2})-(\d{2})$/);
        const localTimestamp = value.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/);
        let year, month, day, timeText = '';
        if (dateOnly) {
            [, year, month, day] = dateOnly;
        } else if (localTimestamp) {
            [, year, month, day] = localTimestamp;
            if (includeTime) {
                const hour24 = Number(localTimestamp[4]);
                const period = hour24 >= 12 ? 'PM' : 'AM';
                const hour12 = (hour24 % 12) || 12;
                timeText = `${String(hour12).padStart(2, '0')}:${localTimestamp[5]}:${localTimestamp[6] || '00'} ${period}`;
            }
        } else {
            const date = new Date(value.includes('T') ? value : value.replace(' ', 'T'));
            if (Number.isNaN(date.getTime())) return value;
            try {
                const parts = new Intl.DateTimeFormat('en-US', {
                    timeZone: settings.timeZone || 'UTC', year: 'numeric', month: '2-digit', day: '2-digit',
                    ...(includeTime ? { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true } : {})
                }).formatToParts(date);
                const part = (type) => parts.find((item) => item.type === type)?.value || '';
                year = part('year'); month = part('month'); day = part('day');
                const hour = part('hour'), minute = part('minute'), second = part('second'), period = part('dayPeriod');
                if (includeTime && hour) timeText = `${hour}:${minute}:${second} ${period}`;
            } catch (error) { return value; }
        }
        const order = { 'm-d-Y': [month, day, year], 'd-m-Y': [day, month, year], 'Y-m-d': [year, month, day], 'm/d/Y': [month, day, year], 'd/m/Y': [day, month, year] };
        const separator = String(settings.dateFormat || 'Y-m-d').includes('/') ? '/' : '-';
        const formatted = (order[settings.dateFormat] || order['Y-m-d']).join(separator);
        return timeText ? `${formatted} ${timeText}` : formatted;
    };
})();
(function () {
    var userId = <?= (int)($sidebarUser['id'] ?? 0) ?>;
    document.body.classList.add('sidebar-state-initializing');
    if (userId <= 0) return;
    try {
        if (window.localStorage.getItem('katunggan-sidebar-collapsed-' + userId) === 'true') {
            document.body.classList.add('sidebar-collapsed');
        }
    } catch (error) {
        // The sidebar can still initialize in its default expanded state when storage is unavailable.
    }
})();
</script>

<aside class="sidebar" id="appSidebar" aria-label="Primary navigation">
    <div class="sidebar-brand">
        <div class="sidebar-brand-copy">
            <div class="sidebar-logo">
                <img src="asset/logo/logo.png" alt="<?= htmlspecialchars($sidebarBusinessName, ENT_QUOTES, 'UTF-8') ?> logo">
            </div>

            <div class="sidebar-brand-text">
                <h2><?= htmlspecialchars($sidebarBusinessName !== '' ? $sidebarBusinessName : 'General Settings Required', ENT_QUOTES, 'UTF-8') ?></h2>
                <span><?= htmlspecialchars($sidebarSystemName !== '' ? $sidebarSystemName : 'System branding is not configured', ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>
        <button type="button" class="sidebar-toggle" id="sidebarToggle" data-user-id="<?= (int)($sidebarUser['id'] ?? 0) ?>" aria-label="Collapse navigation sidebar" aria-controls="appSidebar" aria-expanded="true">
            <svg class="sidebar-toggle-chevron" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path class="sidebar-chevron-expanded" d="m15 18-6-6 6-6" />
                <path class="sidebar-chevron-expanded" d="m21 18-6-6 6-6" />
                <path class="sidebar-chevron-collapsed" d="m9 18 6-6-6-6" />
                <path class="sidebar-chevron-collapsed" d="m3 18 6-6-6-6" />
            </svg>
            <svg class="sidebar-toggle-menu" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M4 6h16M4 12h16M4 18h16"></path>
            </svg>
            <svg class="sidebar-toggle-close" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="m18 6-12 12M6 6l12 12"></path>
            </svg>
        </button>
    </div>

    <nav class="sidebar-navigation" aria-label="Main navigation">
        <?php foreach ($menuItems as $item): ?>
            <?php
            $isAccountSettingsItem = ($item['section'] ?? '') === 'account_settings';
            if ($isAccountSettingsItem && $sidebarUser === null) continue;
            $canView = $isAccountSettingsItem || ($sidebarUser !== null && auth_user_can($pdo, $item['module'], $item['permission']));
            if (!$isAccountSettingsItem && !$canView && !empty($item['alternate']) && $sidebarUser !== null) {
                if (is_array($item['alternate'])) {
                    foreach ($item['alternate'] as $alt) {
                        if (auth_user_can($pdo, $alt, 'view')) {
                            $canView = true;
                            break;
                        }
                    }
                } else {
                    $canView = auth_user_can($pdo, $item['alternate'], 'view');
                }
            }
            if (!$canView) continue;
            if ($isAccountSettingsItem) {
                $item['label'] = $sidebarCanAccessSettings
                    ? ($sidebarIsItSuperAdmin ? 'IT Settings' : 'Settings')
                    : 'Account';
                $item['url'] = $sidebarCanAccessSettings ? 'settings.php' : 'settings.php#section-profile';
            }
            $isActive = !empty($item['related_files'])
                ? in_array($currentPage, $item['related_files'], true)
                : ($item['file'] !== '' && $currentPage === $item['file']);
            if (
                $isActive
                && $currentPage === 'general_ledger.php'
                && !empty($item['exclude_tabs'])
                && in_array($currentTab, $item['exclude_tabs'], true)
            ) {
                $isActive = false;
            }
            if (!empty($item['active_tab']) && $currentPage === 'general_ledger.php') {
                $isActive = $currentTab === $item['active_tab'];
            }
            ?>

            <a
                href="<?= htmlspecialchars($item['url']) ?>"
                class="sidebar-link <?= $isActive ? 'active' : '' ?>"
                title="<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>"
                <?= $item['url'] === '#' ? 'aria-disabled="true"' : '' ?>
            >
                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><?= $icons[$item['icon']] ?></svg>
                <span><?= htmlspecialchars($item['label']) ?></span>
            </a>
        <?php endforeach; ?>

    </nav>

    <div class="sidebar-footer">
        <?php if ($sidebarCanSaveAndQuit): ?>
        <button type="button" class="sidebar-link save-quit-link" id="openSaveQuitModal" title="Save &amp; Quit">
            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
            <span>Save &amp; Quit</span>
        </button>
        <?php endif; ?>
        <form method="post" action="logout.php" id="logoutForm">
            <input type="hidden" name="_auth_csrf" value="<?= htmlspecialchars(auth_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <?php if ($sidebarCanSaveAndQuit): ?><input type="hidden" id="saveQuitExitMarker" value="1"><?php endif; ?>
            <button type="submit" class="sidebar-link logout-link" title="Logout">
                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><?= $icons['log-out'] ?></svg>
                <span>Logout</span>
            </button>
        </form>
    </div>
</aside>
<button type="button" class="sidebar-backdrop" id="sidebarBackdrop" aria-label="Close navigation" hidden></button>

<?php if ($sidebarCanSaveAndQuit): ?>
<!-- Save & Quit / Logout Confirmation Modal -->
<div class="modal" id="saveQuitModal" role="dialog" aria-modal="true" aria-labelledby="saveQuitTitle" style="display:none;">
    <div class="modal-dialog sq-modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="saveQuitTitle">Save &amp; Quit</h2>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="modal-body" id="saveQuitBody">
            <input type="hidden" id="saveQuitCsrf" value="<?= htmlspecialchars(pi_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <div id="sqOptionsPanel">
                <div class="sq-choice-list">
                    <?php if ($sidebarCanSaveAndQuit): ?>
                    <button type="button" class="sq-choice sq-choice-primary" id="sqBackupQuit">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                        <span>Backup &amp; Quit</span>
                    </button>
                    <button type="button" class="sq-choice sq-choice-secondary" id="sqBackupOnly">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        <span>Backup Only</span>
                    </button>
                    <?php endif; ?>
                    <button type="button" class="sq-choice sq-choice-danger" id="sqQuitNoBackup">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>
                        <span>Quit Without Backup</span>
                    </button>
                    <button type="button" class="sq-cancel" data-close-modal>
                        Cancel
                    </button>
                </div>
            </div>
            <div id="sqProgressPanel" style="display:none; text-align:center; padding:24px 0;">
                <div class="sq-spinner" style="margin:0 auto 16px; width:40px; height:40px; border:3px solid #e2e8f0; border-top-color:#0369a1; border-radius:50%; animation:sqSpin 0.8s linear infinite;"></div>
                <p style="font-weight:600; font-size:15px; margin:0 0 6px;" id="sqProgressTitle">Creating Backup...</p>
                <p style="font-size:13px; color:#64748b; margin:0;" id="sqProgressDetail">Please wait while the database is being backed up.</p>
            </div>
            <div id="sqResultPanel" style="display:none; padding:8px 0;">
                <div id="sqResultContent"></div>
                <div style="display:flex; gap:8px; justify-content:flex-end; margin-top:16px;" id="sqResultActions"></div>
            </div>
        </div>
    </div>
</div>
<style>
@keyframes sqSpin { to { transform: rotate(360deg); } }
#saveQuitModal { background: rgba(15, 23, 42, .48); backdrop-filter: blur(5px); }
#saveQuitModal .sq-modal-dialog { width: min(100%, 440px); max-width: 440px; overflow: hidden; border: 1px solid #e2e8f0; border-radius: 14px; background: #fff; box-shadow: 0 22px 60px rgba(15, 23, 42, .24); }
#saveQuitModal .modal-header { align-items: center; padding: 18px 22px 14px; border-bottom: 1px solid #eef2f7; }
#saveQuitModal .modal-header h2 { margin: 0; color: #0f172a; font-size: 19px; font-weight: 700; }
#saveQuitModal .modal-body { padding: 18px 22px 16px; }
#saveQuitModal .sq-choice-list { display: flex; flex-direction: column; gap: 13px; }
#saveQuitModal .sq-choice { display: flex; width: 100%; min-height: 50px; align-items: center; justify-content: flex-start; gap: 12px; padding: 13px 16px; border: 1px solid transparent; border-radius: 11px; text-align: left; font: 600 14px/1.35 Poppins, 'Segoe UI', sans-serif; cursor: pointer; transition: background .15s ease, border-color .15s ease, transform .15s ease; }
#saveQuitModal .sq-choice svg { flex: 0 0 18px; }
#saveQuitModal .sq-choice:hover { transform: translateY(-1px); }
#saveQuitModal .sq-choice-primary { border-color: #0b2545; background: #0b2545; color: #fff; }
#saveQuitModal .sq-choice-primary:hover { background: #12365e; }
#saveQuitModal .sq-choice-secondary { border-color: #e2e8f0; background: #f8fafc; color: #334155; }
#saveQuitModal .sq-choice-secondary:hover { border-color: #cbd5e1; background: #f1f5f9; }
#saveQuitModal .sq-choice-danger { border-color: #fca5a5; background: #fef2f2; color: #b91c1c; }
#saveQuitModal .sq-choice-danger:hover { background: #fee2e2; }
#saveQuitModal .sq-cancel { align-self: center; margin-top: 1px; padding: 8px 16px; border: 0; background: transparent; color: #64748b; font: 500 13px Poppins, 'Segoe UI', sans-serif; cursor: pointer; }
#saveQuitModal .sq-cancel:hover { color: #334155; }
@media (max-width: 480px) { #saveQuitModal .modal-body { padding: 16px; } #saveQuitModal .modal-header { padding: 16px; } }
.save-quit-link { background: none; border: none; cursor: pointer; width: 100%; text-align: left; }
.save-quit-link svg { stroke: currentColor; fill: none; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
</style>
<script>
(function() {
    var sqModal = document.getElementById('saveQuitModal');
    var logoutForm = document.getElementById('logoutForm');
    var sqOptions = document.getElementById('sqOptionsPanel');
    var sqProgress = document.getElementById('sqProgressPanel');
    var sqResult = document.getElementById('sqResultPanel');
    var sqResultContent = document.getElementById('sqResultContent');
    var sqResultActions = document.getElementById('sqResultActions');

    function showModal() {
        if (!sqModal) return;
        sqOptions.style.display = '';
        sqProgress.style.display = 'none';
        sqResult.style.display = 'none';
        sqModal.style.display = 'flex';
        sqModal.classList.add('show');
        sqModal.setAttribute('aria-hidden', 'false');
    }
    function closeModal() {
        if (!sqModal) return;
        sqModal.classList.remove('show');
        sqModal.setAttribute('aria-hidden', 'true');
        sqModal.style.display = 'none';
    }
    function showProgress(title, detail) {
        sqOptions.style.display = 'none';
        sqResult.style.display = 'none';
        sqProgress.style.display = '';
        document.getElementById('sqProgressTitle').textContent = title;
        document.getElementById('sqProgressDetail').textContent = detail;
    }
    function showResult(html, actions) {
        sqOptions.style.display = 'none';
        sqProgress.style.display = 'none';
        sqResult.style.display = '';
        sqResultContent.innerHTML = html;
        sqResultActions.innerHTML = actions;
    }
    function doLogout() {
        if (!logoutForm) return;
        var saveQuitExitMarker = document.getElementById('saveQuitExitMarker');
        if (saveQuitExitMarker) saveQuitExitMarker.name = '_save_quit_exit';
        logoutForm.submit();
    }
    function runBackup(thenLogout) {
        showProgress(
            thenLogout ? 'Backing Up & Quitting...' : 'Creating Backup...',
            'Please wait while the database is being backed up. Do not close this window.'
        );
        var csrfInput = document.getElementById('saveQuitCsrf');
        var csrf = csrfInput ? csrfInput.value : '';
        var fd = new FormData();
        fd.append('action', 'ajax_backup');
        fd.append('_csrf', csrf);
        fetch('settings.php', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success) {
                    var sizeKb = data.file_size ? (data.file_size / 1024).toFixed(1) : '?';
                    var html = '<div style="background:#dcfce7; border:1.5px solid #22c55e; border-radius:10px; padding:14px 18px; color:#166534;">'
                        + '<strong style="font-size:15px;">✓ Backup Completed Successfully</strong>'
                        + '<div style="margin-top:8px; font-size:13px; color:#15803d;">'
                        + '<div>File: <strong>' + (data.file_name || 'backup.sql') + '</strong></div>'
                        + '<div>Size: ' + sizeKb + ' KB &middot; ' + (data.tables_count || '?') + ' tables &middot; ' + (data.records_count || '?') + ' records</div>'
                        + '</div></div>';
                    if (data.download_url) {
                        html += '<div style="margin-top:10px; font-size:12.5px; color:#475569;">Backup saved to server storage. <a href="' + data.download_url + '" style="color:#0369a1; text-decoration:underline;">Download a copy</a></div>';
                    }
                    var actions = '';
                    if (thenLogout) {
                        actions = '<button type="button" class="btn btn-primary" onclick="window.submitSaveQuitExit();">Quit Now</button>';
                    } else {
                        actions = '<button type="button" class="btn btn-secondary" onclick="document.getElementById(\'saveQuitModal\').style.display=\'none\';">Close</button>';
                    }
                    showResult(html, actions);
                    if (thenLogout) {
                        setTimeout(doLogout, 2000);
                    }
                } else {
                    var html = '<div style="background:#fee2e2; border:1.5px solid #ef4444; border-radius:10px; padding:14px 18px; color:#991b1b;">'
                        + '<strong style="font-size:15px;">✗ Backup Failed</strong>'
                        + '<div style="margin-top:8px; font-size:13px;">' + (data.error || 'An unknown error occurred.') + '</div>'
                        + '</div>';
                    var actions = '<button type="button" class="btn btn-secondary" onclick="document.getElementById(\'sqOptionsPanel\').style.display=\'\'; document.getElementById(\'sqResultPanel\').style.display=\'none\';">Try Again</button>'
                        + '<button type="button" class="btn btn-secondary" onclick="document.getElementById(\'saveQuitModal\').style.display=\'none\';">Close</button>';
                    showResult(html, actions);
                }
            })
            .catch(function(err) {
                var html = '<div style="background:#fee2e2; border:1.5px solid #ef4444; border-radius:10px; padding:14px 18px; color:#991b1b;">'
                    + '<strong>✗ Connection Error</strong>'
                    + '<div style="margin-top:6px; font-size:13px;">Unable to reach the server: ' + err.message + '</div></div>';
                var actions = '<button type="button" class="btn btn-secondary" onclick="document.getElementById(\'sqOptionsPanel\').style.display=\'\'; document.getElementById(\'sqResultPanel\').style.display=\'none\';">Try Again</button>';
                showResult(html, actions);
            });
    }

    document.getElementById('openSaveQuitModal')?.addEventListener('click', showModal);
    window.submitSaveQuitExit = doLogout;
    document.getElementById('sqBackupQuit')?.addEventListener('click', function() { runBackup(true); });
    document.getElementById('sqBackupOnly')?.addEventListener('click', function() { runBackup(false); });
    document.getElementById('sqQuitNoBackup')?.addEventListener('click', function() {
        showResult(
            '<div style="background:#fef3c7; border:1.5px solid #f59e0b; border-radius:10px; padding:14px 18px; color:#92400e;"><strong>Are you sure?</strong><div style="font-size:13px; margin-top:6px;">You will exit the system without creating a backup. Any recent changes will still be saved in the database, but no backup file will be created.</div></div>',
            '<button type="button" class="btn btn-secondary" onclick="document.getElementById(\'sqOptionsPanel\').style.display=\'\'; document.getElementById(\'sqResultPanel\').style.display=\'none\';">Go Back</button>'
            + '<button type="button" class="btn btn-primary" style="background:#dc2626; border-color:#dc2626;" onclick="window.submitSaveQuitExit();">Yes, Quit Without Backup</button>'
        );
    });

    sqModal?.addEventListener('click', function(e) { if (e.target === sqModal) closeModal(); });
    sqModal?.querySelectorAll('[data-close-modal]').forEach(function(btn) {
        btn.addEventListener('click', closeModal);
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && sqModal?.classList.contains('show')) closeModal();
    });
})();
</script>
<?php endif; ?>
<script src="js/system_messages.js?v=<?= filemtime(__DIR__ . '/../public/js/system_messages.js') ?>" defer></script>

<?php if ($sidebarUser !== null && !defined('APP_SESSION_IDLE_WARNING_RENDERED')): define('APP_SESSION_IDLE_WARNING_RENDERED', true); ?>
<div class="session-idle-overlay" id="sessionIdleWarning" role="dialog" aria-modal="true" aria-labelledby="sessionIdleTitle" aria-describedby="sessionIdleMessage" aria-hidden="true" hidden
     data-timeout-seconds="<?= AUTH_SESSION_IDLE_TIMEOUT_SECONDS ?>"
     data-warning-seconds="<?= AUTH_SESSION_WARNING_SECONDS ?>"
     data-remaining-seconds="<?= max(0, AUTH_SESSION_IDLE_TIMEOUT_SECONDS - max(0, time() - (int)($_SESSION['auth_last_activity_at'] ?? time()))) ?>">
    <div class="session-idle-dialog">
        <h2 id="sessionIdleTitle">Are you still there?</h2>
        <p id="sessionIdleMessage">Your session will expire due to inactivity. You will be automatically logged out in <strong id="sessionIdleCountdown"><?= AUTH_SESSION_WARNING_SECONDS ?> seconds</strong> because of inactivity.</p>
        <p class="session-idle-error" id="sessionIdleError" role="alert" hidden>We couldn’t refresh your session. Please try again.</p>
        <div class="session-idle-actions">
            <button type="button" class="btn btn-primary" id="sessionIdleStay">Stay signed in</button>
        </div>
    </div>
</div>
<script>
(function () {
    var dialog = document.getElementById('sessionIdleWarning');
    var logoutForm = document.getElementById('logoutForm');
    if (!dialog) return;

    var timeoutSeconds = Math.max(1, parseInt(dialog.dataset.timeoutSeconds || '900', 10));
    var warningSeconds = Math.min(timeoutSeconds, Math.max(1, parseInt(dialog.dataset.warningSeconds || '120', 10)));
    var remainingSeconds = Math.max(0, parseInt(dialog.dataset.remainingSeconds || String(timeoutSeconds), 10));
    var csrfField = logoutForm ? logoutForm.querySelector('input[name="_auth_csrf"]') : null;
    var stayButton = document.getElementById('sessionIdleStay');
    var countdown = document.getElementById('sessionIdleCountdown');
    var activityError = document.getElementById('sessionIdleError');
    var lastTick = performance.now();
    var lastPing = -Infinity;
    var pingPending = false;
    var retryAfterPending = false;
    var warningAcknowledgedUntilActivity = false;
    var signingOut = false;

    function showDialog() {
        if (!dialog.hidden) return;
        dialog.hidden = false;
        dialog.classList.add('is-visible');
        dialog.setAttribute('aria-hidden', 'false');
        if (stayButton) stayButton.focus();
    }

    function hideDialog() {
        dialog.classList.remove('is-visible');
        dialog.setAttribute('aria-hidden', 'true');
        dialog.hidden = true;
    }

    function renderCountdown() {
        if (!countdown) return;
        var shownSeconds = Math.max(0, Math.ceil(remainingSeconds));
        countdown.textContent = shownSeconds + ' second' + (shownSeconds === 1 ? '' : 's');
    }

    function goToLogin() {
        if (signingOut) return;
        signingOut = true;
        var form = document.createElement('form');
        form.method = 'post';
        form.action = 'logout.php';
        var field = document.createElement('input');
        field.type = 'hidden';
        field.name = '_auth_csrf';
        field.value = csrfField ? csrfField.value : '';
        form.appendChild(field);
        document.body.appendChild(form);
        form.submit();
    }

    function sendActivity(force) {
        force = Boolean(force);
        if (!csrfField || !csrfField.value) {
            if (activityError) activityError.hidden = false;
            if (stayButton) stayButton.disabled = false;
            return;
        }
        if (pingPending) {
            if (force) retryAfterPending = true;
            return;
        }
        var throttleMs = Math.min(30000, Math.max(1000, Math.floor(timeoutSeconds * 1000 / 3)));
        if (!force && performance.now() - lastPing < throttleMs) return;

        pingPending = true;
        lastPing = performance.now();
        if (activityError) activityError.hidden = true;
        var body = new URLSearchParams();
        body.set('_auth_csrf', csrfField.value);
        var requestController = new AbortController();
        var requestTimeout = window.setTimeout(function () {
            requestController.abort();
        }, 12000);

        fetch('session_activity.php', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            signal: requestController.signal,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body
        }).then(function (response) {
            if (response.status === 401) {
                var expiredError = new Error('Session expired');
                expiredError.sessionExpired = true;
                throw expiredError;
            }
            if (!response.ok) throw new Error('Unable to refresh session');
            return response.json();
        }).then(function (data) {
            if (!data.success) throw new Error('Unable to refresh session');
            remainingSeconds = Math.max(0, parseInt(data.remaining_seconds || String(timeoutSeconds), 10));
            lastTick = performance.now();
            warningAcknowledgedUntilActivity = false;
            hideDialog();
            renderCountdown();
        }).catch(function (error) {
            if (error && error.sessionExpired) {
                goToLogin();
                return;
            }
            if (activityError) activityError.hidden = false;
            if (stayButton) stayButton.disabled = false;
        }).finally(function () {
            window.clearTimeout(requestTimeout);
            pingPending = false;
            if (retryAfterPending) {
                retryAfterPending = false;
                sendActivity(true);
            }
        });
    }

    if (stayButton) stayButton.addEventListener('click', function () {
        warningAcknowledgedUntilActivity = true;
        stayButton.disabled = true;
        sendActivity(true);
    });


    ['pointerdown', 'keydown', 'wheel', 'touchstart', 'mousemove', 'scroll'].forEach(function (eventName) {
        document.addEventListener(eventName, function (event) {
            if (event.target && event.target.closest && event.target.closest('#sessionIdleStay')) return;
            warningAcknowledgedUntilActivity = false;
            sendActivity();
        }, { passive: eventName !== 'keydown' });
    });

    window.setInterval(function () {
        var now = performance.now();
        remainingSeconds -= Math.max(0, (now - lastTick) / 1000);
        lastTick = now;

        if (remainingSeconds <= warningSeconds && !warningAcknowledgedUntilActivity) showDialog();
        renderCountdown();

        if (remainingSeconds <= 0) {
            remainingSeconds = 0;
            goToLogin();
        }
    }, 250);
})();
</script>
<?php endif; ?>
