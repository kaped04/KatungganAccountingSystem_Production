document.addEventListener('DOMContentLoaded', function () {
    const navLinks = document.querySelectorAll('.settings-nav-sidebar .settings-nav-link[data-nav-target]');
    const sections = document.querySelectorAll('.settings-page-section');
    const scrollLinks = document.querySelectorAll('.js-scroll-link[data-section-target]');
    const contentArea = document.querySelector('.settings-content-area');
    const navSidebar = document.querySelector('.settings-nav-sidebar');

    if (!navLinks.length || !sections.length) return;

    let isUserClickScrolling = false;
    let scrollTimeout = null;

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

    function scrollToSection(targetId, updateUrl = true) {
        const targetSection = document.getElementById(targetId);
        if (!targetSection) return;

        isUserClickScrolling = true;
        setActiveLink(targetId);

        if (updateUrl && history.replaceState) {
            history.replaceState(null, '', '#' + targetId);
        }

        if (contentArea && window.getComputedStyle(contentArea).overflowY === 'auto') {
            const containerRect = contentArea.getBoundingClientRect();
            const targetRect = targetSection.getBoundingClientRect();
            const currentScrollTop = contentArea.scrollTop;
            const targetOffsetTop = targetRect.top - containerRect.top + currentScrollTop;

            contentArea.scrollTo({
                top: Math.max(0, targetOffsetTop - 12),
                behavior: 'smooth'
            });
        } else {
            targetSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        clearTimeout(scrollTimeout);
        scrollTimeout = setTimeout(function () {
            isUserClickScrolling = false;
        }, 700);
    }

    // Click handler for sidebar navigation links
    navLinks.forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            const targetId = this.getAttribute('data-nav-target');
            if (targetId) {
                scrollToSection(targetId, true);
            }
        });
    });

    // Click handler for in-page jump links (e.g. from profile info to user accounts)
    scrollLinks.forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            const targetId = this.getAttribute('data-section-target');
            if (targetId) {
                scrollToSection(targetId, true);
            }
        });
    });

    // Scrollspy: update active sidebar pill on scroll
    function onScrollSpy() {
        if (isUserClickScrolling) return;

        // Desktop layout where contentArea is the scrolling container
        if (contentArea && window.getComputedStyle(contentArea).overflowY === 'auto') {
            const containerRect = contentArea.getBoundingClientRect();
            const scrollRemaining = contentArea.scrollHeight - contentArea.scrollTop - contentArea.clientHeight;

            // If user scrolled near the bottom of the container, activate the last visible section
            if (scrollRemaining <= 45) {
                const lastSection = sections[sections.length - 1];
                if (lastSection) {
                    setActiveLink(lastSection.id);
                    return;
                }
            }

            // Threshold: section top is at or above 90px from container top
            const threshold = containerRect.top + 90;
            let currentSectionId = null;

            sections.forEach(function (sec) {
                const rect = sec.getBoundingClientRect();
                if (rect.top <= threshold) {
                    currentSectionId = sec.id;
                }
            });

            if (!currentSectionId && sections.length > 0) {
                currentSectionId = sections[0].id;
            }

            if (currentSectionId) {
                setActiveLink(currentSectionId);
            }
            return;
        }

        // Mobile fallback where window is the scrolling container
        const viewportHeight = window.innerHeight;
        const scrollY = window.scrollY || window.pageYOffset;
        const totalHeight = document.documentElement.scrollHeight;

        if (scrollY + viewportHeight >= totalHeight - 45) {
            const lastSection = sections[sections.length - 1];
            if (lastSection) {
                setActiveLink(lastSection.id);
                return;
            }
        }

        const offset = 140;
        let currentSectionId = null;

        sections.forEach(function (sec) {
            const rect = sec.getBoundingClientRect();
            if (rect.top <= offset) {
                currentSectionId = sec.id;
            }
        });

        if (!currentSectionId && sections.length > 0) {
            currentSectionId = sections[0].id;
        }

        if (currentSectionId) {
            setActiveLink(currentSectionId);
        }
    }

    let ticking = false;
    function handleScroll() {
        if (!ticking) {
            window.requestAnimationFrame(function () {
                onScrollSpy();
                ticking = false;
            });
            ticking = true;
        }
    }

    if (contentArea) {
        contentArea.addEventListener('scroll', handleScroll, { passive: true });
    }
    window.addEventListener('scroll', handleScroll, { passive: true });

    // Allow scrolling anywhere over the stationary sidebar to scroll the right content
    if (navSidebar && contentArea) {
        navSidebar.addEventListener('wheel', function (e) {
            contentArea.scrollTop += e.deltaY;
        }, { passive: true });
    }

    // Handle initial hash or query parameter on page load
    function handleInitialPosition() {
        const hash = (window.location.hash || '').toLowerCase();
        const hashMap = {
            '#section-profile': 'section-profile',
            '#my-profile': 'section-profile',
            '#profile-photo': 'section-profile',
            '#tab-profile': 'section-profile',

            '#section-security': 'section-security',
            '#security': 'section-security',
            '#admin-pin-section': 'section-security',
            '#tab-security': 'section-security',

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

        if (hashMap[hash]) {
            setTimeout(function () {
                scrollToSection(hashMap[hash], false);
            }, 100);
            return;
        }

        const params = new URLSearchParams(window.location.search);
        if (params.has('role')) {
            setTimeout(function () {
                scrollToSection('section-roles', false);
            }, 100);
            return;
        }
        if (params.has('download_backup_id')) {
            setTimeout(function () {
                scrollToSection('section-backups', false);
            }, 100);
            return;
        }

        const initialSection = document.body.getAttribute('data-initial-section');
        if (initialSection && document.getElementById(initialSection)) {
            setTimeout(function () {
                scrollToSection(initialSection, false);
            }, 100);
            return;
        }

        onScrollSpy();
    }

    // Dropdown menu handler for User Accounts Options
    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('.user-action-trigger');
        const allDropdowns = document.querySelectorAll('.user-action-dropdown');

        if (trigger) {
            e.preventDefault();
            e.stopPropagation();
            const parent = trigger.closest('.user-action-dropdown');
            const menu = parent ? parent.querySelector('.user-action-menu') : null;
            const isOpen = parent && parent.classList.contains('open');

            allDropdowns.forEach(function (d) {
                d.classList.remove('open', 'dropup');
                const m = d.querySelector('.user-action-menu');
                if (m) m.hidden = true;
                const t = d.querySelector('.user-action-trigger');
                if (t) t.setAttribute('aria-expanded', 'false');
            });

            if (!isOpen && parent && menu) {
                // If near bottom of viewport or content area, open upward (dropup)
                const triggerRect = trigger.getBoundingClientRect();
                const viewportHeight = window.innerHeight;
                const menuHeight = 175;

                if (viewportHeight - triggerRect.bottom < menuHeight && triggerRect.top > menuHeight) {
                    parent.classList.add('dropup');
                } else {
                    parent.classList.remove('dropup');
                }

                parent.classList.add('open');
                menu.hidden = false;
                trigger.setAttribute('aria-expanded', 'true');
            }
            return;
        }

        // If clicked on an action item inside menu, close dropdown
        if (e.target.closest('.user-action-item')) {
            allDropdowns.forEach(function (d) {
                d.classList.remove('open', 'dropup');
                const m = d.querySelector('.user-action-menu');
                if (m) m.hidden = true;
                const t = d.querySelector('.user-action-trigger');
                if (t) t.setAttribute('aria-expanded', 'false');
            });
            return;
        }

        // Click outside closes all dropdowns
        allDropdowns.forEach(function (d) {
            d.classList.remove('open', 'dropup');
            const m = d.querySelector('.user-action-menu');
            if (m) m.hidden = true;
            const t = d.querySelector('.user-action-trigger');
            if (t) t.setAttribute('aria-expanded', 'false');
        });
    });

    handleInitialPosition();
});
