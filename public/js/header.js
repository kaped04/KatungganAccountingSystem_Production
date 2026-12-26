document.addEventListener('DOMContentLoaded', function () {
    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebar = document.getElementById('appSidebar');
    const sidebarBackdrop = document.getElementById('sidebarBackdrop');
    const sidebarToggleHome = sidebarToggle?.parentElement;
    const mobileToggleSlot = document.getElementById('sidebarToggleMobileSlot');
    const mobileSidebarQuery = window.matchMedia('(max-width: 1024px)');
    const sidebarUserId = sidebarToggle?.dataset.userId;
    const sidebarStorageKey = sidebarUserId ? 'katunggan-sidebar-collapsed-' + sidebarUserId : null;

    function readDesktopSidebarPreference() {
        if (!sidebarStorageKey) return false;
        try {
            return window.localStorage.getItem(sidebarStorageKey) === 'true';
        } catch (error) {
            console.warn('Unable to read the saved sidebar preference.', error);
            return false;
        }
    }

    function applyDesktopSidebarPreference(collapsed, persist) {
        document.body.classList.toggle('sidebar-collapsed', collapsed);
        sidebarToggle?.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        sidebarToggle?.setAttribute('aria-label', collapsed ? 'Expand navigation sidebar' : 'Collapse navigation sidebar');
        if (persist && sidebarStorageKey) {
            try {
                window.localStorage.setItem(sidebarStorageKey, collapsed ? 'true' : 'false');
            } catch (error) {
                console.warn('Unable to save the sidebar preference.', error);
            }
        }
    }

    if (sidebarToggle && sidebar && sidebarBackdrop) {
        function positionSidebarToggle(isMobile) {
            const target = isMobile ? mobileToggleSlot : sidebarToggleHome;
            if (target && sidebarToggle.parentElement !== target) {
                target.appendChild(sidebarToggle);
            }
        }

        function setSidebarOpen(open, returnFocus) {
            const shouldOpen = open && mobileSidebarQuery.matches;
            sidebar.classList.toggle('is-open', shouldOpen);
            sidebarBackdrop.hidden = !shouldOpen;
            sidebarToggle.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
            sidebarToggle.setAttribute('aria-label', shouldOpen ? 'Close navigation menu' : 'Open navigation menu');
            document.body.classList.toggle('sidebar-open', shouldOpen);

            if (shouldOpen) {
                const firstLink = sidebar.querySelector('.sidebar-link');
                if (firstLink) firstLink.focus();
            } else if (returnFocus) {
                sidebarToggle.focus();
            }
        }

        positionSidebarToggle(mobileSidebarQuery.matches);
        if (mobileSidebarQuery.matches) {
            setSidebarOpen(false);
        } else {
            applyDesktopSidebarPreference(readDesktopSidebarPreference(), false);
        }

        sidebarToggle.addEventListener('click', function () {
            if (mobileSidebarQuery.matches) {
                setSidebarOpen(sidebarToggle.getAttribute('aria-expanded') !== 'true');
                return;
            }
            applyDesktopSidebarPreference(!document.body.classList.contains('sidebar-collapsed'), true);
        });
        sidebarBackdrop.addEventListener('click', function () {
            setSidebarOpen(false, true);
        });
        sidebar.addEventListener('click', function (event) {
            if (event.target instanceof Element && event.target.closest('a.sidebar-link')) {
                setSidebarOpen(false);
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && sidebarToggle.getAttribute('aria-expanded') === 'true') {
                setSidebarOpen(false, true);
            }
        });
        const handleBreakpointChange = function (event) {
            setSidebarOpen(false);
            positionSidebarToggle(event.matches);
            if (event.matches) {
                document.body.classList.remove('sidebar-collapsed');
            } else {
                applyDesktopSidebarPreference(readDesktopSidebarPreference(), false);
            }
        };
        if (typeof mobileSidebarQuery.addEventListener === 'function') {
            mobileSidebarQuery.addEventListener('change', handleBreakpointChange);
        } else {
            mobileSidebarQuery.addListener(handleBreakpointChange);
        }
    }
    document.body.classList.remove('sidebar-state-initializing');

    const toggle = document.getElementById('sharedNotificationsToggle');
    const panel = document.getElementById('sharedNotificationsPanel');
    const wrapper = toggle?.closest('.shared-notifications');
    document.querySelectorAll('[data-shared-profile-photo]').forEach(function (image) {
        image.addEventListener('error', function () {
            image.hidden = true;
            const initials = image.parentElement?.querySelector('[data-shared-profile-initials]');
            if (initials) initials.hidden = false;
        }, { once: true });
    });
    if (!toggle || !panel || !wrapper) return;

    function setOpen(open) {
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    toggle.addEventListener('click', function () {
        setOpen(panel.hidden);
    });

    document.addEventListener('click', function (event) {
        if (!wrapper.contains(event.target)) setOpen(false);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') setOpen(false);
    });

    function decrementBadge() {
        const badge = wrapper.querySelector('.shared-notifications-badge');
        if (badge) {
            const raw = badge.textContent.replace('+', '').trim();
            let count = parseInt(raw, 10);
            if (!isNaN(count) && count > 1) {
                badge.textContent = (count - 1) > 9 ? '9+' : (count - 1);
            } else {
                badge.remove();
            }
        }
        const headerTitle = panel.querySelector('.shared-notifications-header h3');
        if (headerTitle) {
            const match = headerTitle.textContent.match(/\((\d+)\)/);
            if (match) {
                let c = parseInt(match[1], 10);
                if (c > 1) {
                    headerTitle.textContent = headerTitle.textContent.replace(/\(\d+\)/, '(' + (c - 1) + ')');
                } else {
                    headerTitle.textContent = headerTitle.textContent.replace(/\(\d+\)/, '(0)');
                    const markBtn = panel.querySelector('#sharedMarkAllReadForm');
                    if (markBtn) markBtn.remove();
                }
            }
        }
    }

    function markNotificationItemAsRead(item) {
        if (!item || !item.classList.contains('unread')) return;
        item.classList.remove('unread');
        decrementBadge();
        const notifId = item.getAttribute('data-notif-id');
        if (notifId) {
            const url = 'notification_action.php?read_id=' + encodeURIComponent(notifId) + '&ajax=1';
            if (navigator.sendBeacon) {
                navigator.sendBeacon(url);
            } else {
                fetch(url, { method: 'GET', keepalive: true }).catch(function () {});
            }
        }
    }

    // Handle clicking individual notification items
    panel.querySelectorAll('.notification-item').forEach(function (item) {
        item.addEventListener('click', function () {
            markNotificationItemAsRead(item);
        });
        item.addEventListener('auxclick', function () {
            // Catches middle-click or right-click to open in new tab
            markNotificationItemAsRead(item);
        });
    });

    // Handle "Mark read" button via AJAX
    const markAllForm = panel.querySelector('#sharedMarkAllReadForm');
    if (markAllForm) {
        markAllForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const formData = new FormData(markAllForm);
            formData.append('ajax', '1');

            fetch('notification_action.php', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).catch(function () {});

            panel.querySelectorAll('.notification-item.unread').forEach(function (item) {
                item.classList.remove('unread');
            });
            const badge = wrapper.querySelector('.shared-notifications-badge');
            if (badge) badge.remove();

            const headerTitle = panel.querySelector('.shared-notifications-header h3');
            if (headerTitle) {
                headerTitle.textContent = headerTitle.textContent.replace(/\(\d+\)/, '(0)');
            }
            markAllForm.remove();
        });
    }
});
