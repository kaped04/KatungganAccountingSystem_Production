<?php
/**
 * Shared Accounting Navigation Slider
 * Katunggan Cove Resort Management & Accounting System
 */

$canViewGL = auth_user_can($pdo, 'General Ledger', 'view');
$canViewCOA = auth_user_can($pdo, 'Chart of Accounts', 'view');

$activeTab = $activeTab ?? 'general-ledger';
?>

<div class="accounting-slider-container">
    <nav class="accounting-slider" aria-label="Accounting navigation">

        <?php if ($canViewGL): ?>
            <a href="general_ledger.php?tab=general-ledger"
               class="accounting-slider-btn <?= in_array($activeTab, ['general-ledger', 'general_ledger'], true) ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                    <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                </svg>
                <span>General Ledger</span>
            </a>
        <?php endif; ?>

        <?php if ($canViewCOA): ?>
            <a href="general_ledger.php?tab=chart-of-accounts"
               class="accounting-slider-btn <?= in_array($activeTab, ['chart-of-accounts', 'chart_of_accounts'], true) ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="18" y1="20" x2="18" y2="10"></line>
                    <line x1="12" y1="20" x2="12" y2="4"></line>
                    <line x1="6" y1="20" x2="6" y2="14"></line>
                </svg>
                <span>Chart of Accounts</span>
            </a>
        <?php endif; ?>

    </nav>
</div>