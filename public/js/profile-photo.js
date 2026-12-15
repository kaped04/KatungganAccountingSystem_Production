document.addEventListener('DOMContentLoaded', function () {
    const addProfilePhotoBtn = document.getElementById('addProfilePhotoBtn') || document.getElementById('togglePhotoEditBtn');
    const photoEditDrawer = document.getElementById('photoEditDrawer');
    const browsePhotoBtn = document.getElementById('browsePhotoBtn');
    const fileInput = document.getElementById('profilePhotoFile');
    const chosenFileName = document.getElementById('chosenFileName');
    const submitButton = document.getElementById('profilePhotoSubmit');
    const cancelPhotoEditBtn = document.getElementById('cancelPhotoEditBtn');

    const previewImage = document.getElementById('profilePhotoPreviewImage');
    const previewInitials = document.getElementById('profilePhotoPreviewInitials');
    const form = document.getElementById('profilePhotoForm');

    // Password visibility toggle on profile password card
    document.querySelectorAll('#profile-password .js-toggle-pwd').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const wrapper = btn.closest('.password-field-wrapper');
            if (!wrapper) return;
            const input = wrapper.querySelector('input');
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
