document.addEventListener('DOMContentLoaded', function () {
    const toast = document.getElementById('generalSettingsToast');
    if (toast) window.setTimeout(() => toast.remove(), 3000);

    const form = document.getElementById('generalSettingsForm');
    const modal = document.getElementById('generalSettingsConfirmModal');
    if (!form || !modal) return;

    const editButton = document.getElementById('editGeneralSettingsBtn');
    const cancelEditButton = document.getElementById('cancelGeneralSettingsEditBtn');
    const saveButton = document.getElementById('openGeneralSettingsConfirmationBtn');
    const editableFields = Array.from(form.querySelectorAll('[data-general-editable]'));
    const changeList = document.getElementById('generalSettingsChangeList');
    const passwordInput = document.getElementById('generalSettingsCurrentPassword');
    const confirmationInput = document.getElementById('confirmGeneralSettingsInput');
    const cancelButton = document.getElementById('cancelGeneralSettingsConfirmationBtn');
    const confirmButton = document.getElementById('confirmGeneralSettingsSaveBtn');
    const confirmLabel = document.getElementById('confirmGeneralSettingsSaveLabel');
    const spinner = modal.querySelector('.general-settings-save-spinner');
    const savingNote = document.getElementById('generalSettingsSavingNote');
    const confirmError = document.getElementById('generalSettingsConfirmError');
    const settingLabels = {
        business_address: 'Business Address',
        business_contact: 'Contact Number',
        business_email: 'Email Address',
    };
    let isSaving = false;

    function setEditing(editing) {
        form.dataset.editing = editing ? '1' : '0';
        editableFields.forEach((field) => { field.readOnly = !editing; });
        if (editButton) editButton.hidden = editing;
        if (cancelEditButton) cancelEditButton.hidden = !editing;
        if (saveButton) saveButton.hidden = !editing;
    }

    editButton?.addEventListener('click', () => setEditing(true));
    cancelEditButton?.addEventListener('click', () => {
        editableFields.forEach((field) => { field.value = field.dataset.original ?? ''; });
        setEditing(false);
    });
    setEditing(form.dataset.editing === '1');

    function changedSettings() {
        return Object.entries(settingLabels).flatMap(([name, label]) => {
            const field = form.elements.namedItem(name);
            if (!field || field.disabled) return [];
            const updated = field.tagName === 'INPUT' ? field.value.trim() : field.value;
            if (String(updated) === String(field.dataset.original ?? '')) return [];
            return [{ label, previous: field.dataset.original ?? '', updated }];
        });
    }

    function renderChanges() {
        if (!changeList) return [];
        const changes = changedSettings();
        changeList.replaceChildren();
        changes.forEach((change) => {
            const item = document.createElement('div');
            item.className = 'general-settings-change';
            const title = document.createElement('strong');
            title.textContent = change.label;
            const values = document.createElement('div');
            values.className = 'general-settings-change-values';
            const previous = document.createElement('span');
            previous.textContent = `Previous: ${change.previous || '(empty)'}`;
            const updated = document.createElement('span');
            updated.textContent = `New: ${change.updated || '(empty)'}`;
            values.append(previous, updated);
            item.append(title, values);
            changeList.appendChild(item);
        });
        return changes;
    }

    function openModal(preserveError = false) {
        if (!renderChanges().length) return false;
        modal.hidden = false;
        modal.classList.add('open');
        document.body.classList.add('general-settings-confirm-open');
        if (passwordInput) {
            passwordInput.required = true;
            passwordInput.focus();
        }
        if (confirmError && !preserveError) confirmError.hidden = true;
        return true;
    }

    function closeModal() {
        if (isSaving) return;
        modal.classList.remove('open');
        modal.hidden = true;
        document.body.classList.remove('general-settings-confirm-open');
        if (passwordInput) {
            passwordInput.required = false;
            passwordInput.value = '';
        }
        if (confirmationInput) confirmationInput.value = '0';
    }

    form.addEventListener('submit', function (event) {
        if (confirmationInput?.value !== '1') {
            event.preventDefault();
            if (!changedSettings().length) return;
            openModal();
            return;
        }
        if (isSaving) {
            event.preventDefault();
            return;
        }
        isSaving = true;
        if (confirmButton) confirmButton.disabled = true;
        if (cancelButton) cancelButton.disabled = true;
        if (spinner) spinner.hidden = false;
        if (confirmLabel) confirmLabel.textContent = 'Saving General Settings...';
        if (savingNote) {
            savingNote.textContent = 'Please keep this page open while the settings are being saved.';
            savingNote.hidden = false;
        }
    });

    if (cancelButton) cancelButton.addEventListener('click', closeModal);
    if (confirmButton) confirmButton.addEventListener('click', () => {
        if (confirmationInput) confirmationInput.value = '1';
    });
    if (passwordInput) passwordInput.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        if (confirmationInput) confirmationInput.value = '1';
        if (form.requestSubmit && confirmButton) form.requestSubmit(confirmButton);
    });
    modal.addEventListener('click', (event) => {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.hidden) closeModal();
    });

    window.addEventListener('beforeunload', function (event) {
        if (!isSaving && changedSettings().length) {
            event.preventDefault();
            event.returnValue = 'You have unsaved changes. Are you sure you want to leave this page? Your changes will be lost.';
        }
    });

    if (form.dataset.reopenConfirmation === '1') openModal(true);
});
