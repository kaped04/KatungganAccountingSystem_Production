/**
 * Katunggan Accounting Management System
 * Executive Dashboard Interactive Doughnut Charts
 */
document.addEventListener('DOMContentLoaded', function () {
    const panels = document.querySelectorAll('.dashboard-chart-panel');

    panels.forEach(function (panel) {
        const svg = panel.querySelector('.dashboard-doughnut-svg');
        const tooltip = panel.querySelector('.dashboard-chart-tooltip');
        const segments = panel.querySelectorAll('.dashboard-doughnut-segment');
        const legendRows = panel.querySelectorAll('.dashboard-legend-row');
        const wrapper = panel.querySelector('.dashboard-doughnut-wrapper');
        const centerEl = panel.querySelector('.dashboard-doughnut-center');

        if (!svg || !tooltip || !wrapper) return;

        const titleEl = tooltip.querySelector('.tooltip-title');
        const swatchEl = tooltip.querySelector('.tooltip-swatch');
        const amountEl = tooltip.querySelector('.tooltip-amount');
        const percentEl = tooltip.querySelector('.tooltip-percent');
        const centerPercentEl = centerEl?.querySelector('.center-percent');
        const centerLabelEl = centerEl?.querySelector('.center-label');

        function showTooltip(data, clientX, clientY) {
            if (titleEl) titleEl.textContent = data.category || '';
            if (swatchEl) swatchEl.style.backgroundColor = data.color || '#2563EB';
            if (amountEl) amountEl.textContent = data.amount || '';
            if (percentEl) percentEl.textContent = data.percent || '';

            tooltip.classList.add('is-visible');
            tooltip.setAttribute('aria-hidden', 'false');

            positionTooltip(clientX, clientY);
        }

        function positionTooltip(clientX, clientY) {
            const wrapRect = wrapper.getBoundingClientRect();
            const tipWidth = tooltip.offsetWidth || 160;
            const tipHeight = tooltip.offsetHeight || 52;

            let x, y;

            if (typeof clientX === 'number' && typeof clientY === 'number') {
                // Position relative to cursor within the wrapper
                x = clientX - wrapRect.left + 12;
                y = clientY - wrapRect.top - tipHeight - 10;
            } else {
                // Centered above the doughnut center
                x = (wrapRect.width - tipWidth) / 2;
                y = -tipHeight - 8;
            }

            // Boundary clamping to prevent overflowing or clipping
            if (x + tipWidth > wrapRect.width + 10) {
                if (typeof clientX === 'number') {
                    x = clientX - wrapRect.left - tipWidth - 12;
                } else {
                    x = wrapRect.width - tipWidth;
                }
            }
            if (x < -10) x = 0;
            if (y < -35) {
                // If it exceeds the top, show below cursor or inside
                y = (typeof clientY === 'number') ? (clientY - wrapRect.top + 18) : 10;
            }

            tooltip.style.left = Math.round(x) + 'px';
            tooltip.style.top = Math.round(y) + 'px';
        }

        function hideTooltip() {
            tooltip.classList.remove('is-visible');
            tooltip.setAttribute('aria-hidden', 'true');
        }

        function setActiveCategory(index, clientX, clientY) {
            svg.classList.add('has-active-segment');

            let activeData = null;

            segments.forEach(function (seg) {
                if (seg.dataset.index === String(index)) {
                    seg.classList.add('is-active');
                    activeData = seg.dataset;
                } else {
                    seg.classList.remove('is-active');
                }
            });

            legendRows.forEach(function (row) {
                if (row.dataset.index === String(index)) {
                    row.classList.add('is-highlighted');
                    if (!activeData) activeData = row.dataset;
                    // Keep visible in scroll container
                    if (typeof row.scrollIntoView === 'function') {
                        row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                    }
                } else {
                    row.classList.remove('is-highlighted');
                }
            });

            if (activeData) {
                showTooltip(activeData, clientX, clientY);
                if (centerEl && centerPercentEl) {
                    centerPercentEl.textContent = activeData.percent || '';
                    if (activeData.color) centerPercentEl.style.color = activeData.color;
                    if (centerLabelEl) centerLabelEl.textContent = activeData.category || '';
                    centerEl.classList.add('is-visible');
                }
            }
        }

        function clearActiveCategory() {
            svg.classList.remove('has-active-segment');
            segments.forEach(function (seg) {
                seg.classList.remove('is-active');
            });
            legendRows.forEach(function (row) {
                row.classList.remove('is-highlighted');
            });
            hideTooltip();
            if (centerEl) {
                centerEl.classList.remove('is-visible');
                if (centerPercentEl) centerPercentEl.textContent = '';
                if (centerLabelEl) centerLabelEl.textContent = '';
            }
        }

        // Attach events to doughnut segments
        segments.forEach(function (seg) {
            seg.addEventListener('mouseenter', function (e) {
                setActiveCategory(seg.dataset.index, e.clientX, e.clientY);
            });
            seg.addEventListener('mousemove', function (e) {
                positionTooltip(e.clientX, e.clientY);
            });
            seg.addEventListener('mouseleave', function () {
                clearActiveCategory();
            });
            seg.addEventListener('focus', function () {
                const rect = seg.getBoundingClientRect();
                setActiveCategory(seg.dataset.index, rect.left + rect.width / 2, rect.top);
            });
            seg.addEventListener('blur', function () {
                clearActiveCategory();
            });
        });

        // Attach events to legend rows
        legendRows.forEach(function (row) {
            row.addEventListener('mouseenter', function () {
                const targetSeg = Array.from(segments).find(function (s) {
                    return s.dataset.index === row.dataset.index;
                });
                let x, y;
                if (targetSeg) {
                    const rect = targetSeg.getBoundingClientRect();
                    x = rect.left + rect.width / 2;
                    y = rect.top + rect.height / 2;
                }
                setActiveCategory(row.dataset.index, x, y);
            });
            row.addEventListener('mouseleave', function () {
                clearActiveCategory();
            });
            row.addEventListener('focus', function () {
                const targetSeg = Array.from(segments).find(function (s) {
                    return s.dataset.index === row.dataset.index;
                });
                let x, y;
                if (targetSeg) {
                    const rect = targetSeg.getBoundingClientRect();
                    x = rect.left + rect.width / 2;
                    y = rect.top + rect.height / 2;
                }
                setActiveCategory(row.dataset.index, x, y);
            });
            row.addEventListener('blur', function () {
                clearActiveCategory();
            });
        });
    });

    // Make low stock rows clickable to navigate directly to inventory
    document.querySelectorAll('.low-stock-clickable-row').forEach(function (row) {
        row.addEventListener('click', function (e) {
            if (e.target.closest('a, button')) return;
            const href = row.dataset.href;
            if (href) window.location.href = href;
        });
    });
});
