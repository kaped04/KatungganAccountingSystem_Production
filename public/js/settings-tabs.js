document.addEventListener('DOMContentLoaded', function () {
    const navLinks = document.querySelectorAll('.settings-nav-sidebar .settings-nav-link[data-nav-target]');
    const sections = document.querySelectorAll('.settings-page-section');
    const scrollLinks = document.querySelectorAll('.js-scroll-link[data-section-target]');
    const contentArea = document.querySelector('.settings-content-area');
    const navSidebar = document.querySelector('.settings-nav-sidebar');

    if (!navLinks.length || !sections.length) return;

    function setActiveLink(targetId) {
        navLinks.forEach(function (link) {
            const isMatch = link.getAttribute('data-nav-target') === targetId;
            link.classList.toggle('active', isMatch);
            if (isMatch) {
                link.setAttribute('aria-current', 'page');
            } else {
                link.removeAttribute('aria-current');
            }
        });
    }

    function showSection(targetId, updateHistory = true) {
        const targetSection = document.getElementById(targetId);
        if (!targetSection) return;

        sections.forEach(function (section) {
            section.hidden = section !== targetSection;
        });
        setActiveLink(targetId);

        if (updateHistory && history.pushState) {
            history.pushState({ settingsSection: targetId }, '', '#' + targetId);
        }

        if (contentArea) contentArea.scrollTop = 0;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // Click handler for sidebar navigation links
    navLinks.forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            showSection(this.getAttribute('data-nav-target'), true);
        });
    });

    // Click handler for in-page jump links (e.g. from profile info to user accounts)
    scrollLinks.forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            showSection(this.getAttribute('data-section-target'), true);
        });
    });

    function hashTarget() {
        const hash = (window.location.hash || '').toLowerCase();
        const hashMap = {
            '#section-profile': 'section-profile',
            '#my-profile': 'section-profile',
            '#account': 'section-profile',
            '#tab-profile': 'section-profile',

            '#section-security': 'section-profile',
            '#security': 'section-profile',
            '#admin-pin-section': 'section-profile',
            '#account-security-pin': 'section-profile',
            '#tab-security': 'section-profile',

            '#section-users': 'section-users',
            '#user-accounts': 'section-users',
            '#user-accounts-section': 'section-users',
            '#users': 'section-users',
            '#tab-users': 'section-users',

            '#section-roles': 'section-roles',
            '#roles': 'section-roles',
            '#roles-permissions': 'section-roles',
            '#roles-permissions-section': 'section-roles',
            '#tab-roles': 'section-roles',

            '#section-backups': 'section-backups',
            '#database-backup': 'section-backups',
            '#database-backup-section': 'section-backups',
            '#backups': 'section-backups',
            '#tab-backups': 'section-backups',

            '#section-maintenance': 'section-maintenance',
            '#maintenance': 'section-maintenance',
            '#tab-maintenance': 'section-maintenance'
        };

        if (hashMap[hash]) return hashMap[hash];

        const params = new URLSearchParams(window.location.search);
        if (params.has('role')) return 'section-roles';
        if (params.has('download_backup_id')) return 'section-backups';

        const initialSection = document.body.getAttribute('data-initial-section');
        return initialSection || sections[0].id;
    }

    function syncSectionFromUrl() {
        showSection(hashTarget(), false);
    }

    window.addEventListener('popstate', syncSectionFromUrl);
    window.addEventListener('hashchange', syncSectionFromUrl);
    syncSectionFromUrl();

});

// Keep account menus independent from Settings tab navigation initialization.
// Some account-only Settings views have no role navigation, and must still bind.
document.addEventListener('DOMContentLoaded', function () {
    const closeDropdowns = () => {
        document.querySelectorAll('.user-action-dropdown').forEach(function (dropdown) {
            dropdown.classList.remove('open', 'dropup');
            const menu = dropdown.querySelector('.user-action-menu');
            if (menu) menu.hidden = true;
            dropdown.querySelector('.user-action-trigger')?.setAttribute('aria-expanded', 'false');
        });
    };

    document.addEventListener('click', function (event) {
        if (!(event.target instanceof Element)) return;
        const trigger = event.target.closest('.user-action-trigger');
        const action = event.target.closest('.user-action-item');
        if (action) {
            closeDropdowns();
            return;
        }
        if (!trigger) {
            closeDropdowns();
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const parent = trigger.closest('.user-action-dropdown');
        const menu = parent?.querySelector('.user-action-menu');
        const wasOpen = parent?.classList.contains('open') === true;
        closeDropdowns();
        if (!parent || !menu || wasOpen) return;

        const triggerRect = trigger.getBoundingClientRect();
        const menuHeight = 175;
        parent.classList.toggle('dropup', window.innerHeight - triggerRect.bottom < menuHeight && triggerRect.top > menuHeight);
        parent.classList.add('open');
        menu.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeDropdowns();
    });
});
