<?php
/**
 * Shared Accounting Navigation Slider
 * Katunggan Cove Resort Management & Accounting System
 */

$canViewGL = auth_user_can($pdo, 'General Ledger', 'view');
$canViewCOA = auth_user_can($pdo, 'Chart of Accounts', 'view');
$canViewReports = auth_user_can($pdo, 'Financial Reports', 'view');
$activeTab = $activeTab ?? 'general-ledger';
?>
<div class="accounting-slider-container">
    <div class="accounting-slider" role="tablist">
        <?php if ($canViewGL): ?>
            <a href="general_ledger.php?tab=general-ledger" class="accounting-slider-btn <?= $activeTab === 'general-ledger' || $activeTab === 'general_ledger' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                    <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                </svg>
                <span>General Ledger</span>
            </a>
        <?php endif; ?>

        <?php if ($canViewReports): ?>
            <a href="general_ledger.php?tab=financial-reports" class="accounting-slider-btn <?= $activeTab === 'financial-reports' || $activeTab === 'financial_reports' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                    <polyline points="10 9 9 9 8 9"></polyline>
                </svg>
                <span>Financial Reports</span>
            </a>
        <?php endif; ?>

        <?php if ($canViewCOA): ?>
            <a href="general_ledger.php?tab=chart-of-accounts" class="accounting-slider-btn <?= $activeTab === 'chart-of-accounts' || $activeTab === 'chart_of_accounts' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="18" y1="20" x2="18" y2="10"></line>
                    <line x1="12" y1="20" x2="12" y2="4"></line>
                    <line x1="6" y1="20" x2="6" y2="14"></line>
                </svg>
                <span>Chart of Accounts</span>
            </a>
        <?php endif; ?>
    </div>
</div>
