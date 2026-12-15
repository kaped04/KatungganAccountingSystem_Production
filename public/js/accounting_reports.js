/**
 * Katunggan Cove Resort Management & Accounting System
 * Financial Reports Filter & Period Toggle Handler
 */
(() => {
    const select = document.getElementById('reportPeriod');
    if (!select) return;

    const fields = document.querySelectorAll('[data-period-field]');

    const toggle = () => {
        const currentPeriod = select.value;
        fields.forEach((field) => {
            const isMatch = field.dataset.periodField === currentPeriod;
            field.hidden = !isMatch;
            const input = field.querySelector('input');
            if (input) {
                input.disabled = !isMatch;
            }
        });
    };

    select.addEventListener('change', toggle);
    toggle();
})();
