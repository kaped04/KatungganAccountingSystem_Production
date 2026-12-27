document.addEventListener('DOMContentLoaded', function () {
    // Profile information editor
    (function initProfileInfoEditor() {
        const editButton = document.getElementById('editProfileInfoBtn');
        const readView = document.getElementById('profileInfoReadView');
        const editForm = document.getElementById('profileInfoEditForm');
        if (!editButton || !readView || !editForm) return;

        const cancelButton = document.getElementById('cancelProfileInfoBtn');
        const csrfInput = document.getElementById('profileInfoCsrf');
        const fullNameInput = document.getElementById('editProfileFullName');
        const usernameInput = document.getElementById('editProfileUsername');
        const nameDisplay = document.getElementById('profileInfoNameDisplay');
        const usernameDisplay = document.getElementById('profileInfoUsernameDisplay');
        const summaryName = document.getElementById('profileSummaryName');
        const successNotice = document.getElementById('profileInfoSuccessNotice');
        const errorNotice = document.getElementById('profileInfoErrorNotice');
        const saveButton = document.getElementById('saveProfileInfoBtn');

        function showNotice(element, message) {
            if (!element) return;
            element.textContent = message || '';
            element.hidden = !message;
        }

        function setEditing(isEditing) {
            readView.hidden = isEditing;
            editForm.hidden = !isEditing;
            editButton.hidden = isEditing;
            if (isEditing && fullNameInput) fullNameInput.focus();
        }

        function resetFields() {
            if (nameDisplay && fullNameInput) fullNameInput.value = nameDisplay.textContent.trim();
            if (usernameDisplay && usernameInput) usernameInput.value = usernameDisplay.textContent.trim();
        }

        editButton.addEventListener('click', function () {
            showNotice(successNotice, '');
            showNotice(errorNotice, '');
            resetFields();
            setEditing(true);
        });

        if (cancelButton) {
            cancelButton.addEventListener('click', function () {
                resetFields();
                showNotice(errorNotice, '');
                setEditing(false);
            });
        }

        editForm.addEventListener('submit', function (event) {
            event.preventDefault();
            showNotice(successNotice, '');
            showNotice(errorNotice, '');

            if (!editForm.reportValidity()) return;
            if (!fullNameInput || !usernameInput) return;

            const fullName = fullNameInput.value.trim();
            const username = usernameInput.value.trim();
            if (!fullName || !username) {
                showNotice(errorNotice, 'Full name and username are required.');
                return;
            }

            const spinner = saveButton && saveButton.querySelector('.pwd-btn-spinner');
            const label = saveButton && saveButton.querySelector('.pwd-btn-text');
            const originalLabel = label ? label.textContent : 'Save Changes';
            if (saveButton) saveButton.disabled = true;
            if (spinner) spinner.hidden = false;
            if (label) label.textContent = 'Saving…';

            const body = new FormData();
            body.append('action', 'update_profile_info');
            body.append('_csrf', csrfInput ? csrfInput.value : '');
            body.append('full_name', fullName);
            body.append('username', username);

            fetch('settings.php', {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            }).then(function (response) {
                return response.json().catch(function () {
                    return { success: false, error: 'Unexpected server response. Please try again.' };
                }).then(function (data) {
                    return { ok: response.ok, data: data };
                });
            }).then(function (result) {
                if (!result.ok || !result.data || !result.data.success) {
                    showNotice(errorNotice, (result.data && result.data.error) || 'We could not update your profile. Please try again.');
                    return;
                }

                const updatedName = result.data.full_name || fullName;
                const updatedUsername = result.data.username || username;
                if (nameDisplay) nameDisplay.textContent = updatedName;
                if (usernameDisplay) usernameDisplay.textContent = updatedUsername;
                if (summaryName) summaryName.textContent = updatedName;
                fullNameInput.value = updatedName;
                usernameInput.value = updatedUsername;
                setEditing(false);
                showNotice(successNotice, result.data.message || 'Your profile information has been updated successfully.');
            }).catch(function () {
                showNotice(errorNotice, 'Unable to reach the server. Please check your connection and try again.');
            }).finally(function () {
                if (saveButton) saveButton.disabled = false;
                if (spinner) spinner.hidden = true;
                if (label) label.textContent = originalLabel;
            });
        });
    })();

    const addProfilePhotoBtn = document.getElementById('addProfilePhotoBtn') || document.getElementById('togglePhotoEditBtn');
    const photoEditDrawer = document.getElementById('photoEditDrawer');
    const browsePhotoBtn = document.getElementById('browsePhotoBtn');
    const fileInput = document.getElementById('profilePhotoFile');
    const selectionBar = document.getElementById('profilePhotoSelectionBar');
    const chosenFileName = document.getElementById('chosenFileName');
    const submitButton = document.getElementById('profilePhotoSubmit');
    const cancelPhotoEditBtn = document.getElementById('cancelPhotoEditBtn');

    const previewImage = document.getElementById('profilePhotoPreviewImage');
    const previewInitials = document.getElementById('profilePhotoPreviewInitials');
    const form = document.getElementById('profilePhotoForm');

    // Two-step Change Password modal
    (function initChangePasswordModal() {
        const openBtn = document.getElementById('openChangePasswordModalBtn');
        const modal = document.getElementById('changePasswordModal');
        if (!openBtn || !modal) return;

        const closeBtn = document.getElementById('closeChangePasswordModalBtn');
        const csrfInput = document.getElementById('changePasswordCsrf');
        const successNotice = document.getElementById('changePasswordSuccessNotice');
        const modalTitle = document.getElementById('pwdModalTitle');

        const step1Form = document.getElementById('pwdStep1Form');
        const step1Error = document.getElementById('pwdStep1Error');
        const currentInput = document.getElementById('modalCurrentPassword');
        const step1ContinueBtn = document.getElementById('pwdStep1ContinueBtn');
        const step1CancelBtn = document.getElementById('pwdStep1CancelBtn');

        const step2Form = document.getElementById('pwdStep2Form');
        const step2Error = document.getElementById('pwdStep2Error');
        const newInput = document.getElementById('modalNewPassword');
        const confirmInput = document.getElementById('modalConfirmPassword');
        const step2BackBtn = document.getElementById('pwdStep2BackBtn');
        const step2CancelBtn = document.getElementById('pwdStep2CancelBtn');
        const step2SaveBtn = document.getElementById('pwdStep2SaveBtn');

        const stepInd1 = document.getElementById('pwdStepIndicator1');
        const stepInd2 = document.getElementById('pwdStepIndicator2');
        const stepConnector = document.getElementById('pwdStepConnector');

        let verificationToken = null;
        let busy = false;

        function setError(el, message) {
            if (!el) return;
            if (!message) {
                el.textContent = '';
                el.hidden = true;
                return;
            }
            el.textContent = message;
            el.hidden = false;
        }

        function setButtonLoading(button, isLoading, idleText, loadingText) {
            if (!button) return;
            const spinner = button.querySelector('.pwd-btn-spinner');
            const label = button.querySelector('.pwd-btn-text');
            button.disabled = isLoading;
            if (spinner) spinner.hidden = !isLoading;
            if (label) label.textContent = isLoading ? loadingText : idleText;
        }

        function resetPasswordVisibility(container) {
            container.querySelectorAll('input[type="text"]').forEach(function (inp) {
                inp.setAttribute('type', 'password');
            });
            container.querySelectorAll('.js-pwd-modal-toggle').forEach(function (btn) {
                btn.setAttribute('aria-label', 'Show password');
                btn.setAttribute('title', 'Show password');
                const eyeShow = btn.querySelector('.eye-show');
                const eyeHide = btn.querySelector('.eye-hide');
                if (eyeShow) eyeShow.style.display = 'block';
                if (eyeHide) eyeHide.style.display = 'none';
            });
        }

        function cancelServerVerification() {
            if (!verificationToken) return;
            verificationToken = null;
            const fd = new FormData();
            fd.append('action', 'cancel_password_change_verification');
            fd.append('_csrf', csrfInput ? csrfInput.value : '');
            fetch('settings.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
        }

        function showStep1(clearCurrent) {
            step2Form.hidden = true;
            step1Form.hidden = false;
            modal.setAttribute('aria-labelledby', 'pwdModalTitle');
            stepInd1.classList.add('active');
            stepInd1.classList.remove('completed');
            stepInd1.setAttribute('aria-current', 'step');
            stepInd2.classList.remove('active', 'completed');
            stepInd2.removeAttribute('aria-current');
            if (stepConnector) stepConnector.classList.remove('completed');
            if (newInput) newInput.value = '';
            if (confirmInput) confirmInput.value = '';
            if (clearCurrent && currentInput) currentInput.value = '';
            setError(step2Error, '');
            resetPasswordVisibility(modal);
            setTimeout(function () {
                if (currentInput) currentInput.focus();
            }, 30);
        }

        function showStep2() {
            step1Form.hidden = true;
            step2Form.hidden = false;
            modal.setAttribute('aria-labelledby', 'pwdStep2Title');
            stepInd1.classList.remove('active');
            stepInd1.classList.add('completed');
            stepInd1.removeAttribute('aria-current');
            stepInd2.classList.add('active');
            stepInd2.setAttribute('aria-current', 'step');
            if (stepConnector) stepConnector.classList.add('completed');
            setError(step1Error, '');
            setError(step2Error, '');
            if (currentInput) currentInput.value = '';
            resetPasswordVisibility(modal);
            setTimeout(function () {
                if (newInput) newInput.focus();
            }, 30);
        }

        function openModal() {
            if (successNotice) {
                successNotice.hidden = true;
                successNotice.textContent = '';
            }
            verificationToken = null;
            setError(step1Error, '');
            setError(step2Error, '');
            setButtonLoading(step1ContinueBtn, false, 'Continue', 'Verifying…');
            setButtonLoading(step2SaveBtn, false, 'Save New Password', 'Saving…');
            showStep1(true);
            modal.hidden = false;
            document.body.classList.add('pwd-modal-open');
        }

        function closeModal(skipServerCancel) {
            if (busy) return;
            if (!skipServerCancel) {
                cancelServerVerification();
            } else {
                verificationToken = null;
            }
            modal.hidden = true;
            document.body.classList.remove('pwd-modal-open');
            if (currentInput) currentInput.value = '';
            if (newInput) newInput.value = '';
            if (confirmInput) confirmInput.value = '';
            setError(step1Error, '');
            setError(step2Error, '');
            resetPasswordVisibility(modal);
            openBtn.focus();
        }

        modal.querySelectorAll('.js-pwd-modal-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const wrapper = btn.closest('.password-field-wrapper');
                const input = wrapper ? wrapper.querySelector('input') : null;
                if (!input) return;
                const isPass = input.getAttribute('type') === 'password';
                input.setAttribute('type', isPass ? 'text' : 'password');
                const label = isPass ? 'Hide password' : 'Show password';
                btn.setAttribute('aria-label', label);
                btn.setAttribute('title', label);
                const eyeShow = btn.querySelector('.eye-show');
                const eyeHide = btn.querySelector('.eye-hide');
                if (eyeShow && eyeHide) {
                    eyeShow.style.display = isPass ? 'none' : 'block';
                    eyeHide.style.display = isPass ? 'block' : 'none';
                }
            });
        });

        openBtn.addEventListener('click', openModal);
        if (closeBtn) closeBtn.addEventListener('click', function () { closeModal(false); });
        if (step1CancelBtn) step1CancelBtn.addEventListener('click', function () { closeModal(false); });
        if (step2CancelBtn) step2CancelBtn.addEventListener('click', function () { closeModal(false); });

        if (step2BackBtn) {
            step2BackBtn.addEventListener('click', function () {
                if (busy) return;
                cancelServerVerification();
                setError(step1Error, '');
                showStep1(true);
            });
        }

        modal.addEventListener('click', function (event) {
            if (event.target === modal) closeModal(false);
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) {
                closeModal(false);
            }
        });

        step1Form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;

            const currentPassword = currentInput ? currentInput.value : '';
            if (currentPassword === '') {
                setError(step1Error, 'Please enter your current password.');
                if (currentInput) currentInput.focus();
                return;
            }

            busy = true;
            setError(step1Error, '');
            setButtonLoading(step1ContinueBtn, true, 'Continue', 'Verifying…');
            if (step1CancelBtn) step1CancelBtn.disabled = true;

            const fd = new FormData();
            fd.append('action', 'verify_current_password');
            fd.append('_csrf', csrfInput ? csrfInput.value : '');
            fd.append('current_password', currentPassword);

            fetch('settings.php', {
                method: 'POST',
                body: fd,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            })
                .then(function (resp) {
                    return resp.json().catch(function () {
                        return { success: false, error: 'Unexpected server response. Please try again.' };
                    }).then(function (data) {
                        return { ok: resp.ok, data: data };
                    });
                })
                .then(function (result) {
                    if (result.ok && result.data && result.data.success && result.data.verification_token) {
                        verificationToken = result.data.verification_token;
                        showStep2();
                    } else {
                        setError(step1Error, (result.data && result.data.error) || 'Incorrect current password. Please try again.');
                        if (currentInput) {
                            currentInput.focus();
                            currentInput.select();
                        }
                    }
                })
                .catch(function () {
                    setError(step1Error, 'Unable to reach the server. Please check your connection and try again.');
                })
                .finally(function () {
                    busy = false;
                    setButtonLoading(step1ContinueBtn, false, 'Continue', 'Verifying…');
                    if (step1CancelBtn) step1CancelBtn.disabled = false;
                });
        });

        step2Form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;

            const newPassword = newInput ? newInput.value : '';
            const confirmPassword = confirmInput ? confirmInput.value : '';

            if (newPassword === '') {
                setError(step2Error, 'Please enter a new password.');
                if (newInput) newInput.focus();
                return;
            }
            if (newPassword.length < 8) {
                setError(step2Error, 'New password must contain at least 8 characters.');
                if (newInput) newInput.focus();
                return;
            }
            if (confirmPassword === '') {
                setError(step2Error, 'Please confirm your new password.');
                if (confirmInput) confirmInput.focus();
                return;
            }
            if (newPassword !== confirmPassword) {
                setError(step2Error, 'New password and confirmation password do not match.');
                if (confirmInput) confirmInput.focus();
                return;
            }
            if (!verificationToken) {
                setError(step1Error, 'Please verify your current password first.');
                showStep1(true);
                return;
            }

            busy = true;
            setError(step2Error, '');
            setButtonLoading(step2SaveBtn, true, 'Save New Password', 'Saving…');
            if (step2BackBtn) step2BackBtn.disabled = true;
            if (step2CancelBtn) step2CancelBtn.disabled = true;

            const fd = new FormData();
            fd.append('action', 'change_personal_password');
            fd.append('_csrf', csrfInput ? csrfInput.value : '');
            fd.append('verification_token', verificationToken);
            fd.append('new_password', newPassword);
            fd.append('confirm_password', confirmPassword);

            fetch('settings.php', {
                method: 'POST',
                body: fd,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            })
                .then(function (resp) {
                    return resp.json().catch(function () {
                        return { success: false, error: 'Unexpected server response. Please try again.' };
                    }).then(function (data) {
                        return { ok: resp.ok, data: data };
                    });
                })
                .then(function (result) {
                    if (result.ok && result.data && result.data.success) {
                        const message = result.data.message || 'Your password has been changed successfully.';
                        busy = false;
                        setButtonLoading(step2SaveBtn, false, 'Save New Password', 'Saving…');
                        if (step2BackBtn) step2BackBtn.disabled = false;
                        if (step2CancelBtn) step2CancelBtn.disabled = false;
                        closeModal(true);
                        if (successNotice) {
                            successNotice.textContent = message;
                            successNotice.hidden = false;
                        }
                        return;
                    }

                    if (result.data && result.data.restart_step1) {
                        verificationToken = null;
                        setError(step1Error, result.data.error || 'Please verify your current password again.');
                        showStep1(true);
                        return;
                    }

                    setError(step2Error, (result.data && result.data.error) || 'We could not update your password. Please try again.');
                })
                .catch(function () {
                    setError(step2Error, 'Unable to reach the server. Please check your connection and try again.');
                })
                .finally(function () {
                    busy = false;
                    setButtonLoading(step2SaveBtn, false, 'Save New Password', 'Saving…');
                    if (step2BackBtn) step2BackBtn.disabled = false;
                    if (step2CancelBtn) step2CancelBtn.disabled = false;
                });
        });
    })();

    if (!form || !fileInput) return;

    // Cache original preview state
    const originalImageUrl = previewImage && !previewImage.hidden && previewImage.getAttribute('src')
        ? previewImage.getAttribute('src')
        : null;
    const originalHasImage = Boolean(originalImageUrl && originalImageUrl.trim() !== '');

    let currentObjectUrl = null;

    if (previewImage) {
        previewImage.addEventListener('error', function () {
            previewImage.hidden = true;
            if (previewInitials) previewInitials.hidden = false;
        });
    }

    // "Add Profile Photo" button click directly opens drawer & triggers file selection
    if (addProfilePhotoBtn && photoEditDrawer) {
        addProfilePhotoBtn.addEventListener('click', function () {
            photoEditDrawer.hidden = false;
            addProfilePhotoBtn.setAttribute('aria-expanded', 'true');
            if (fileInput) {
                fileInput.click();
            }
        });
    }

    // Browse Photo button clicks hidden file input
    if (browsePhotoBtn && fileInput) {
        browsePhotoBtn.addEventListener('click', function () {
            fileInput.click();
        });
    }

    // Handle File Selection and Live Preview
    fileInput.addEventListener('change', function () {
        const file = fileInput.files && fileInput.files[0];
        if (!file) return;

        if (file.size > 10 * 1024 * 1024) {
            alert('Profile photos must be no larger than 10 MB.');
            resetFileInput();
            return;
        }

        const extension = file.name.split('.').pop().toLowerCase();
        const acceptedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
        const acceptedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!acceptedExtensions.includes(extension) || (file.type !== '' && !acceptedTypes.includes(file.type))) {
            alert('Please select a JPG, PNG, or WebP image file.');
            resetFileInput();
            return;
        }

        // Live preview
        if (currentObjectUrl) {
            URL.revokeObjectURL(currentObjectUrl);
        }
        currentObjectUrl = URL.createObjectURL(file);

        if (previewImage) {
            previewImage.src = currentObjectUrl;
            previewImage.hidden = false;
        }
        if (previewInitials) {
            previewInitials.hidden = true;
        }

        // Show file name & save button
        if (chosenFileName) {
            chosenFileName.textContent = file.name;
            chosenFileName.style.display = 'inline-block';
        }
        if (selectionBar) {
            selectionBar.hidden = false;
        }
        if (submitButton) {
            submitButton.style.display = 'inline-block';
        }
    });

    // Helper: Reset file input and preview
    function resetFileInput() {
        fileInput.value = '';
        if (currentObjectUrl) {
            URL.revokeObjectURL(currentObjectUrl);
            currentObjectUrl = null;
        }
        if (chosenFileName) {
            chosenFileName.textContent = '';
            chosenFileName.style.display = 'none';
        }
        if (selectionBar) {
            selectionBar.hidden = true;
        }
        if (submitButton) {
            submitButton.style.display = 'none';
        }

        if (originalHasImage && previewImage) {
            previewImage.src = originalImageUrl;
            previewImage.hidden = false;
            if (previewInitials) previewInitials.hidden = true;
        } else {
            if (previewImage) {
                previewImage.src = '';
                previewImage.hidden = true;
            }
            if (previewInitials) {
                previewInitials.hidden = false;
            }
        }
    }

    // Cancel Button
    if (cancelPhotoEditBtn) {
        cancelPhotoEditBtn.addEventListener('click', function () {
            resetFileInput();
            if (photoEditDrawer) {
                photoEditDrawer.hidden = true;
            }
            if (addProfilePhotoBtn) {
                addProfilePhotoBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Form submission state
    form.addEventListener('submit', function (event) {
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Saving…';
        }
    });
});
