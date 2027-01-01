/**
 * Katunggan Cove Resort Management & Accounting System
 * JavaScript for Purchase Orders & Payables Module
 */

document.addEventListener('DOMContentLoaded', function () {
    // Delegated PO row overflow controller supports rows that are later replaced.
    let openPoRowMenu = null;
    function closePoRowMenu(restoreFocus) {
        if (!openPoRowMenu) return;
        const state = openPoRowMenu;
        state.menu.hidden = true;
        state.menu.classList.remove('is-portaled');
        state.menu.style.removeProperty('left');
        state.menu.style.removeProperty('top');
        if (state.home && state.menu.parentNode !== state.home) {
            state.home.insertBefore(state.menu, state.nextSibling?.parentNode === state.home ? state.nextSibling : null);
        }
        state.trigger.setAttribute('aria-expanded', 'false');
        openPoRowMenu = null;
        if (restoreFocus) state.trigger.focus();
    }

    function openPoRowOverflow(trigger) {
        const wrapper = trigger.closest('.po-row-overflow');
        const menu = wrapper?.querySelector('.po-row-overflow-menu');
        if (!wrapper || !menu) return;
        const home = menu.parentNode;
        const nextSibling = menu.nextSibling;
        document.body.appendChild(menu);
        menu.hidden = false;
        menu.classList.add('is-portaled');
        const triggerRect = trigger.getBoundingClientRect();
        const menuRect = menu.getBoundingClientRect();
        const left = Math.max(8, Math.min(window.innerWidth - menuRect.width - 8, triggerRect.right - menuRect.width));
        const below = window.innerHeight - triggerRect.bottom;
        const top = below >= menuRect.height + 8 || triggerRect.top < menuRect.height
            ? Math.min(window.innerHeight - menuRect.height - 8, triggerRect.bottom + 6)
            : Math.max(8, triggerRect.top - menuRect.height - 6);
        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
        trigger.setAttribute('aria-expanded', 'true');
        openPoRowMenu = { trigger, menu, home, nextSibling };
        menu.querySelector('.open-cancel-btn')?.focus({ preventScroll: true });
    }

    document.addEventListener('click', function (event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const trigger = target.closest('.po-row-overflow-trigger');
        if (trigger) {
            event.preventDefault();
            if (openPoRowMenu?.trigger === trigger) closePoRowMenu(false);
            else {
                closePoRowMenu(false);
                openPoRowOverflow(trigger);
            }
            return;
        }
        if (openPoRowMenu && !openPoRowMenu.menu.contains(target)) closePoRowMenu(false);
        else if (openPoRowMenu && target.closest('.open-cancel-btn')) closePoRowMenu(false);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && openPoRowMenu) {
            event.preventDefault();
            closePoRowMenu(true);
            return;
        }
        const trigger = event.target instanceof Element ? event.target.closest('.po-row-overflow-trigger') : null;
        if (trigger && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            if (openPoRowMenu?.trigger !== trigger) {
                closePoRowMenu(false);
                openPoRowOverflow(trigger);
            }
            openPoRowMenu?.menu.querySelector('.open-cancel-btn')?.focus();
        }
    });

    window.addEventListener('resize', function () {
        if (openPoRowMenu) closePoRowMenu(false);
    });
    window.addEventListener('scroll', function () {
        if (openPoRowMenu) closePoRowMenu(false);
    }, true);

    function activatePurchaseOrderRow(row) {
        row.querySelector('.view-po-btn')?.click();
    }

    document.addEventListener('click', function (event) {
        const target = event.target instanceof Element ? event.target : null;
        const row = target?.closest('#poTable tbody tr.po-clickable-row');
        if (!target || !row || target.closest('button, a, input, select, textarea, label, summary, [role="button"], [contenteditable="true"], .po-row-overflow')) return;
        activatePurchaseOrderRow(row);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const row = event.target instanceof Element ? event.target.closest('#poTable tbody tr.po-clickable-row') : null;
        if (!row || event.target !== row) return;
        event.preventDefault();
        activatePurchaseOrderRow(row);
    });

    const poSearchForm = document.getElementById('poSearchForm');
    const poSearchInput = poSearchForm?.querySelector('input[name="search"]');
    if (poSearchForm && poSearchInput) {
        let searchTimer;
        poSearchInput.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(function () {
                poSearchForm.requestSubmit();
            }, 300);
        });

    }

    document.querySelectorAll('[data-auto-dismiss]').forEach(function (toast) {
        const dismiss = function () {
            toast.classList.add('is-hiding');
            window.setTimeout(function () { toast.remove(); }, 180);
        };
        toast.querySelector('.purchase-toast-close')?.addEventListener('click', dismiss);
        window.setTimeout(dismiss, 5000);
    });

    function showValidationNote(message) {
        const modal = document.querySelector('.modal.show');
        const host = modal?.querySelector('.modal-body') || modal || document.body;
        let note = host.querySelector('[data-validation-popup]');
        if (!note) {
            note = document.createElement('div');
            note.className = 'validation-note';
            note.dataset.validationPopup = '';
            note.setAttribute('role', 'alert');
            host.prepend(note);
        }
        note.textContent = message;
        note.hidden = false;
    }
    document.addEventListener('input', function (event) {
        const modal = event.target.closest('.modal');
        modal?.querySelectorAll('[data-validation-popup]').forEach(function (note) {
            note.hidden = true;
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.target.matches('input[type="number"]') && event.key === '-') event.preventDefault();
    }, true);
    document.addEventListener('beforeinput', function (event) {
        if (event.target.matches('input[type="number"]') && event.data === '-') event.preventDefault();
    }, true);
    document.addEventListener('input', function (event) {
        const input = event.target;
        if (input.matches('input[type="number"]') && input.value !== '' && Number(input.value) < 0) input.value = '';
    }, true);
    document.addEventListener('wheel', function (event) {
        if (event.target.matches('.item-qty, .rcv-group-quantity') && document.activeElement === event.target) {
            event.target.blur();
        }
    }, { passive: true });
    // Modal Helpers
    function openModal(modal) {
        if (!modal) return;
        if (['createPoModal', 'quickAddInventoryModal', 'receiveItemsModal'].includes(modal.id)) {
            modal.dataset.cleanState = getModalState(modal);
        }
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
    }

    const closeConfirmModal = document.getElementById('unsavedCloseConfirmModal');
    let closeConfirmTarget = null;
    function getModalState(modal) {
        const form = modal?.querySelector('form');
        if (!form) return '';
        return JSON.stringify(Array.from(form.elements).map(function (field) {
            return [field.name, field.type, field.value, field.checked];
        }));
    }
    function requestModalClose(modal) {
        if (!modal) return;
        if (['createPoModal', 'quickAddInventoryModal', 'receiveItemsModal'].includes(modal.id) && modal.dataset.cleanState !== getModalState(modal)) {
            closeConfirmTarget = modal;
            openModal(closeConfirmModal);
            return;
        }
        closeModal(modal);
    }

    document.querySelectorAll('[data-open-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const modalId = btn.dataset.openModal;
            openModal(document.getElementById(modalId));
        });
    });

    document.querySelectorAll('[data-close-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            requestModalClose(btn.closest('.modal'));
        });
    });

    document.querySelectorAll('.modal').forEach(function (modal) {
        modal.addEventListener('click', function (e) {
            if (modal === closeConfirmModal || modal.id === 'receiveItemsModal') return;
            if (e.target === modal) requestModalClose(modal);
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            const activeModal = Array.from(document.querySelectorAll('.modal.show')).pop();
            if (activeModal === closeConfirmModal) {
                closeModal(closeConfirmModal);
                closeConfirmTarget = null;
            } else {
                requestModalClose(activeModal);
            }
        }
    });

    document.getElementById('stayOnModalBtn')?.addEventListener('click', function () {
        closeModal(closeConfirmModal);
        closeConfirmTarget = null;
    });
    document.getElementById('discardModalChangesBtn')?.addEventListener('click', function () {
        const target = closeConfirmTarget;
        closeModal(closeConfirmModal);
        closeModal(target);
        target?.querySelector('form')?.reset();
        closeConfirmTarget = null;
    });

    function formatMoney(amount) {
        if (amount === null || amount === undefined || amount === '') return '\u2014';
        return window.KatungganSettings.formatCurrency(amount);
    }


    function formatDisplayDate(value) {
        const text = String(value || '');
        const match = text.match(/^(\d{4})-(\d{2})-(\d{2})(.*)$/);
        if (!match) return text;
        return window.KatungganSettings.formatDate(text);
    }

    function formatQty(qty, unit = '') {
        if (qty === null || qty === undefined || qty === '') {
            return '\u2014';
        }
        const val = Number(qty);
        if (isNaN(val)) return '\u2014';
        const formatted = Math.floor(val) === val ? val.toString() : val.toFixed(3);
        return unit ? formatted + ' ' + unit : formatted;
    }

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // =========================================================================
    // CREATE PURCHASE ORDER FORM (Section 7 & 8)
    // =========================================================================
    const openNewPoBtn = document.getElementById('openNewPoModal');
    const createPoModal = document.getElementById('createPoModal');
    const poItemsBody = document.getElementById('poItemsBody');
    const poRowTemplate = document.getElementById('poRowTemplate');
    const addPoItemRowBtn = document.getElementById('addPoItemRowBtn');
    const poGrandTotalDisplay = document.getElementById('poGrandTotalDisplay');
    let poRowCounter = 0;
    let quickAddTargetRow = null;
    let quickAddTargetResults = null;

    function calculatePoTotals() {
        // Estimated unit costs and grand totals removed from PO creation per requirements
    }

    function addPoRow(selectedItemId = '') {
        if (!poRowTemplate || !poItemsBody) return;
        const html = poRowTemplate.innerHTML.replace(/__INDEX__/g, poRowCounter++);
        const temp = document.createElement('tbody');
        temp.innerHTML = html;
        const newRow = temp.firstElementChild;

        const select = newRow.querySelector('.item-select');
        const unitInput = newRow.querySelector('.item-unit');

        if (selectedItemId && select) {
            select.value = selectedItemId;
        }

        function updateUnit() {
            const opt = select.options[select.selectedIndex];
            unitInput.value = opt ? (opt.dataset.unit || '-') : '-';
        }

        select.addEventListener('change', updateUnit);
        updateUnit();

        const searchInput = newRow.querySelector('.po-item-search');
        const results = newRow.querySelector('.po-item-search-results');
        const itemError = document.createElement('small');
        itemError.className = 'validation-note po-item-validation-error';
        itemError.setAttribute('role', 'alert');
        itemError.hidden = true;
        const searchControls = searchInput.closest('.po-item-search-controls');
        if (searchControls) searchControls.insertAdjacentElement('afterend', itemError);
        else searchInput.insertAdjacentElement('afterend', itemError);
        function validateItemSelection(showEmpty) {
            const valid = Boolean(select.value);
            const message = valid ? '' : (searchInput.value.trim()
                ? 'Select a matching item or add this item to Inventory.'
                : (showEmpty ? 'Choose an inventory item or add a new item.' : ''));
            itemError.textContent = message;
            itemError.hidden = !message;
            searchInput.classList.toggle('input-error', Boolean(message));
            return valid;
        }

        // Render the results at document level so modal/table overflow cannot clip them.
        document.body.appendChild(results);

        function showItemResults() {
            const query = searchInput.value.trim().toLowerCase();
            results.replaceChildren();
            const searchRect = searchInput.getBoundingClientRect();
            results.style.left = searchRect.left + 'px';
            results.style.top = searchRect.bottom + 4 + 'px';
            results.style.width = searchRect.width + 'px';
            results.hidden = false;

            if (query.length < 1) {
                const prompt = document.createElement('div');
                prompt.className = 'po-item-search-message';
                prompt.textContent = 'Type a product name to search.';
                results.appendChild(prompt);
                return;
            }

            const matches = Array.from(select.options).slice(1).filter(function (option) {
                return option.textContent.toLowerCase().includes(query);
            }).slice(0, 12);

            const addButton = document.createElement('button');
            addButton.type = 'button';
            addButton.className = 'btn btn-primary btn-sm po-item-add-result';
            addButton.textContent = '+ Add Item to Inventory';
            addButton.addEventListener('click', function () {
                results.hidden = true;
                quickAddTargetRow = newRow;
                quickAddTargetResults = results;
                resetQuickAddModal(searchInput.value.trim());
                openModal(quickAddInventoryModal);
            });
            results.appendChild(addButton);

            if (matches.length) {
                matches.forEach(function (option) {
                    const result = document.createElement('div');
                    result.className = 'po-item-search-result';
                    result.style.cursor = 'pointer';
                    const details = document.createElement('div');
                    details.className = 'po-item-result-details';
                    const name = document.createElement('strong');
                    name.className = 'po-item-result-name';
                    name.textContent = option.textContent.trim();
                    const meta = document.createElement('span');
                    meta.className = 'po-item-result-meta';
                    meta.textContent = 'Unit: ' + (option.dataset.unit || '-');
                    details.append(name, meta);
                    result.appendChild(details);
                    const chooseButton = document.createElement('button');
                    chooseButton.type = 'button';
                    chooseButton.className = 'po-item-select-result';
                    chooseButton.textContent = 'Select';

                    function chooseItem() {
                        select.value = option.value;
                        searchInput.value = option.textContent.trim();
                        unitInput.value = option.dataset.unit || '-';
                        validateItemSelection(false);
                        results.hidden = true;
                        calculatePoTotals();
                    }

                    result.addEventListener('mousedown', function (e) {
                        e.preventDefault();
                    });
                    result.addEventListener('click', chooseItem);

                    result.appendChild(chooseButton);
                    results.appendChild(result);
                });
            } else {
                const noMatch = document.createElement('div');
                noMatch.className = 'po-item-search-message';
                noMatch.textContent = 'No matching inventory item found.';
                results.appendChild(noMatch);

            }
        }

        searchInput.addEventListener('input', function () {
            select.value = '';
            unitInput.value = '-';
            validateItemSelection(true);
            if (this.value.trim() === '') {
                results.hidden = true;
                return;
            }
            // Editing the search clears the prior selection until a result is chosen.
            showItemResults();
        });
        // Existing inventory items are selected explicitly from autocomplete.
        searchInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                showItemResults();
            }
        });

        searchInput.addEventListener('blur', function () {
            // Allow the result's Select button to receive its click before hiding.
            window.setTimeout(function () {
                if (!results.contains(document.activeElement)) results.hidden = true;
            }, 150);
        });

        if (selectedItemId && select.selectedOptions[0]) {
            searchInput.value = select.selectedOptions[0].textContent.trim();
        }

        newRow.querySelector('.item-qty')?.addEventListener('input', calculatePoTotals);
        newRow.querySelector('.item-cost')?.addEventListener('input', calculatePoTotals);

        newRow.querySelector('.btn-remove-row')?.addEventListener('click', function () {
            results?.remove();
            newRow.remove();
            calculatePoTotals();
        });

        select.addEventListener('change', function () { validateItemSelection(false); });

        poItemsBody.appendChild(newRow);
        calculatePoTotals();
        window.requestAnimationFrame(function () {
            newRow.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            searchInput.focus({ preventScroll: true });
        });
        return newRow;
    }

    addPoItemRowBtn?.addEventListener('click', function () {
        addPoRow();
    });

    document.getElementById('createPoForm')?.addEventListener('submit', function (event) {
        const rows = Array.from(poItemsBody.querySelectorAll('.po-item-row'));
        if (rows.length === 0) {
            event.preventDefault();
            showValidationNote('Please add at least one line item to the purchase order.');
            return;
        }

        const missingItem = rows.find(function (row) {
            const select = row.querySelector('.item-select');
            const search = row.querySelector('.po-item-search');
            const error = row.querySelector('.po-item-validation-error');
            const valid = Boolean(select?.value);
            if (error && !valid) {
                error.textContent = search?.value.trim()
                    ? 'Select a matching item or add this item to Inventory.'
                    : 'Choose an inventory item or add a new item.';
                error.hidden = false;
                search?.classList.add('input-error');
            }
            return !valid;
        });
        if (missingItem) {
            event.preventDefault();
            missingItem.querySelector('.po-item-search')?.focus();
        }
    });

    openNewPoBtn?.addEventListener('click', function () {
        document.querySelectorAll('body > .po-item-search-results').forEach(function (el) {
            el.remove();
        });
        if (poItemsBody) {
            poItemsBody.innerHTML = '';
            poRowCounter = 0;
            addPoRow();
        }
        openModal(createPoModal);
    });

    const poNotes = document.getElementById('poNotes');
    function resizePoNotes() {
        if (!poNotes) return;
        poNotes.style.height = 'auto';
        poNotes.style.height = poNotes.scrollHeight + 'px';
    }
    poNotes?.addEventListener('input', resizePoNotes);
    resizePoNotes();

    // =========================================================================
    // MINI MODAL: "+ Add New Item to Inventory" inside PO builder (Section 6)
    // =========================================================================
    const btnOpenQuickAddModal = document.getElementById('btnOpenQuickAddModal');
    const quickAddInventoryModal = document.getElementById('quickAddInventoryModal');
    const quickProdName = document.getElementById('quickProdName');
    const quickProdCategory = document.getElementById('quickProdCategory');
    const quickCustomCategoryWrap = document.getElementById('quickCustomCategoryWrap');
    const quickCustomCategory = document.getElementById('quickCustomCategory');
    const quickProdUnit = document.getElementById('quickProdUnit');
    const quickCustomUnitWrap = document.getElementById('quickCustomUnitWrap');
    const quickCustomUnit = document.getElementById('quickCustomUnit');
    const quickProdMinStock = document.getElementById('quickProdMinStock');
    const btnSaveQuickItem = document.getElementById('btnSaveQuickItem');
    const quickDuplicateWarning = document.getElementById('quickDuplicateWarning');
    let quickDupTimer = null;

    function resetQuickAddModal(initialName = '') {
        const form = document.getElementById('quickAddItemForm');
        if (form) form.reset();
        if (quickProdName) quickProdName.value = initialName;
        if (quickProdCategory) {
            quickProdCategory.selectedIndex = 0;
            if (quickCustomCategoryWrap) quickCustomCategoryWrap.style.display = 'none';
            if (quickCustomCategory) {
                quickCustomCategory.required = false;
                quickCustomCategory.value = '';
            }
        }
        if (quickProdUnit) {
            quickProdUnit.selectedIndex = 0;
            if (quickCustomUnitWrap) quickCustomUnitWrap.style.display = 'none';
            if (quickCustomUnit) {
                quickCustomUnit.required = false;
                quickCustomUnit.value = '';
            }
        }
        if (quickProdMinStock) {
            quickProdMinStock.value = '0';
        }
        if (quickDuplicateWarning) {
            quickDuplicateWarning.style.display = 'none';
            quickDuplicateWarning.innerHTML = '';
        }
    }

    btnOpenQuickAddModal?.addEventListener('click', function () {
        quickAddTargetRow = null;
        if (quickAddTargetResults) quickAddTargetResults.hidden = true;
        quickAddTargetResults = null;
        resetQuickAddModal('');
        openModal(quickAddInventoryModal);
    });

    quickProdUnit?.addEventListener('change', function () {
        if (this.value === 'other') {
            if (quickCustomUnitWrap) quickCustomUnitWrap.style.display = 'block';
            if (quickCustomUnit) quickCustomUnit.required = true;
        } else {
            if (quickCustomUnitWrap) quickCustomUnitWrap.style.display = 'none';
            if (quickCustomUnit) {
                quickCustomUnit.required = false;
                quickCustomUnit.value = '';
            }
        }
    });

    quickProdCategory?.addEventListener('change', function () {
        const custom = this.value === 'other';
        if (quickCustomCategoryWrap) quickCustomCategoryWrap.style.display = custom ? 'block' : 'none';
        if (quickCustomCategory) {
            quickCustomCategory.required = custom;
            if (!custom) quickCustomCategory.value = '';
        }
    });

    quickProdName?.addEventListener('input', function () {
        clearTimeout(quickDupTimer);
        const query = this.value.trim();
        if (query.length < 2) {
            if (quickDuplicateWarning) quickDuplicateWarning.style.display = 'none';
            return;
        }

        quickDupTimer = setTimeout(function () {
            fetch('inventory.php?api=check_duplicate&name=' + encodeURIComponent(query))
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (!quickDuplicateWarning) return;

                    if (data.exact) {
                        quickDuplicateWarning.style.display = 'block';
                        quickDuplicateWarning.className = 'duplicate-warning-box warning-danger';
                        quickDuplicateWarning.innerHTML = '<strong>Exact Match Found:</strong> <em>"' + data.exact.name + '"</em> already exists in inventory (Code: ' + data.exact.item_code + '). Specify variant in product name if different.';
                    } else if (data.similar && data.similar.length > 0) {
                        quickDuplicateWarning.style.display = 'block';
                        quickDuplicateWarning.className = 'duplicate-warning-box warning-info';
                        let list = data.similar.map(function (s) {
                            return '<li><strong>' + s.name + '</strong> (' + s.item_code + ' &bull; ' + s.unit + ')</li>';
                        }).join('');
                        quickDuplicateWarning.innerHTML = '<strong>Similar Items:</strong><ul>' + list + '</ul>';
                    } else {
                        quickDuplicateWarning.style.display = 'none';
                    }
                })
                .catch(function () {});
        }, 300);
    });

    btnSaveQuickItem?.addEventListener('click', function () {
        const name = quickProdName?.value.trim();
        const cat = quickProdCategory?.value === 'other' ? quickCustomCategory?.value.trim() : quickProdCategory?.value;
        const unit = quickProdUnit?.value;
        const customUnit = quickCustomUnit?.value.trim();
        const minStock = quickProdMinStock?.value || 0;

        if (!name) {
            showValidationNote('Please enter a product name.');
            return;
        }

        if (!cat) {
            showValidationNote('Please enter a category.');
            return;
        }

        if (unit === 'other' && !customUnit) {
            showValidationNote('Please specify the custom unit of measure.');
            return;
        }

        const formData = new FormData();
        formData.append('name', name);
        formData.append('category', cat);
        formData.append('unit', unit);
        formData.append('custom_unit', customUnit);
        formData.append('reorder_level', minStock);
        const csrfInput = quickAddInventoryModal.querySelector('input[name="_csrf"]');
        if (csrfInput) formData.append('_csrf', csrfInput.value);

        fetch('purchases.php?api=quick_add_item', {
            method: 'POST',
            body: formData
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (data.error) {
                showValidationNote(data.error);
                return;
            }

            if (data.success && data.item) {
                const newItem = data.item;

                // Add to all PO select dropdowns
                document.querySelectorAll('.item-select').forEach(function (sel) {
                    const opt = document.createElement('option');
                    opt.value = newItem.id;
                    opt.dataset.unit = newItem.unit;
                    opt.dataset.sku = newItem.item_code;
                    opt.dataset.cost = newItem.last_purchased_cost || '';
                    opt.textContent = newItem.name;
                    sel.appendChild(opt);
                });

                // Use the row that requested an item; otherwise fill the first empty row.
                let targetRow = quickAddTargetRow;
                quickAddTargetRow = null;
                if (quickAddTargetResults) quickAddTargetResults.hidden = true;
                quickAddTargetResults = null;
                if (!targetRow || !poItemsBody.contains(targetRow) || targetRow.querySelector('.item-select').value) {
                    targetRow = Array.from(poItemsBody.querySelectorAll('.po-item-row')).find(function (row) {
                        return !row.querySelector('.item-select').value;
                    });
                }
                if (!targetRow) {
                    targetRow = addPoRow(newItem.id);
                } else {
                    const sel = targetRow.querySelector('.item-select');
                    sel.value = newItem.id;
                    targetRow.querySelector('.item-unit').value = newItem.unit;
                    targetRow.querySelector('.po-item-search').value = newItem.name;
                    const itemError = targetRow.querySelector('.po-item-validation-error');
                    if (itemError) { itemError.hidden = true; itemError.textContent = ''; }
                    targetRow.querySelector('.po-item-search').classList.remove('input-error');
                }

                targetRow?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

                resetQuickAddModal('');
                closeModal(quickAddInventoryModal);
            }
        })
        .catch(function () {
            showValidationNote('Failed to register item. Please try again.');
        });
    });

    // =========================================================================
    // SECTION 9: STREAMLINED "RECEIVE ITEMS" MODAL
    // =========================================================================
    // Receipt groups use one receipt header per supplier/invoice group.
    const receiptModal = document.getElementById('receiveItemsModal');
    const receiptForm = document.getElementById('receiveItemsForm');
    const receiptGroupsContainer = document.getElementById('receiptGroupsContainer');
    const receiptOverallTotal = document.getElementById('rcvOverallTotal');
    const receiptSubmitButton = document.getElementById('confirmReceiptBtn');
    const receiptPoId = document.getElementById('rcvPoId');
    const receiptKeyInput = document.getElementById('rcvReceiptKey');
    const receiptPoNumber = document.getElementById('rcvPoNumberDisplay');
    const receiptTransactionDate = document.getElementById('rcvDateDisplay');
    const addReceiptGroupButton = document.getElementById('addReceiptGroupBtn');
    const receiptConfirmationModal = document.getElementById('receiptConfirmationModal');
    const receiptConfirmationDetails = document.getElementById('receiptConfirmationDetails');
    const receiptConfirmationBack = document.getElementById('receiptConfirmationBack');
    const receiptConfirmationSave = document.getElementById('receiptConfirmationSave');
    const cancelPoItemModal = document.getElementById('cancelPoItemModal');
    const cancelPoItemForm = document.getElementById('cancelPoItemForm');
    const deletePoItemModal = document.getElementById('deletePoItemModal');
    const deletePoItemForm = document.getElementById('deletePoItemForm');
    let receiptGroupCounter = 0;
    let receiptItems = [];
    let receiptDefaultSupplier = '';
    let canCancelPoItems = false;
    let canEditPoItemQuantity = false;
    const receiptAssignments = new Map();

    function receiptLocalDateTime() {
        const now = new Date();
        const configuredZone = receiptModal?.dataset.timeZone || window.KatungganSettings?.timeZone;
        const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: configuredZone || undefined,
            year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
        }).formatToParts(now).reduce(function (values, part) {
            if (part.type !== 'literal') values[part.type] = part.value;
            return values;
        }, {});
        return parts.year + '-' + parts.month + '-' + parts.day + 'T' + parts.hour + ':' + parts.minute;
    }

    function updateDuplicateReceiptWarnings() {
        const groups = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-group'));
        const counts = new Map();
        groups.forEach(function (group) {
            const selected = group.querySelectorAll('.rcv-item-select:checked').length > 0;
            const supplier = String(group.querySelector('[name$="[supplier_name]"]')?.value || '').trim().toLocaleLowerCase();
            const invoice = String(group.querySelector('[name$="[invoice_number]"]')?.value || '').trim().toLocaleLowerCase();
            const date = String(group.querySelector('[name$="[receipt_date]"]')?.value || '').slice(0, 10);
            const signature = selected && supplier && invoice && date ? [supplier, invoice, date].join('|') : '';
            group.dataset.receiptSignature = signature;
            if (signature) counts.set(signature, (counts.get(signature) || 0) + 1);
        });
        groups.forEach(function (group) {
            const warning = group.querySelector('.rcv-group-duplicate-warning');
            if (warning) warning.hidden = !group.dataset.receiptSignature || (counts.get(group.dataset.receiptSignature) || 0) < 2;
        });
    }

    function updateReceiptGroupSummary(group) {
        let total = 0;
        let count = 0;
        group.querySelectorAll('.rcv-item-row').forEach(function (row) {
            const checkbox = row.querySelector('.rcv-item-select');
            const quantity = row.querySelector('.rcv-group-quantity');
            const cost = row.querySelector('.rcv-group-cost');
            const selected = checkbox?.checked === true;
            row.classList.toggle('is-selected', selected);
            if (quantity) {
                quantity.required = selected;
                quantity.disabled = !selected;
            }
            if (cost) {
                cost.required = selected;
                cost.disabled = !selected;
            }
            if (!selected) {
                return;
            }
            count += 1;
            const amount = Number(cost.value);
            if (Number.isFinite(amount) && cost.value !== '') {
                total += amount;
            }
        });
        group.querySelector('.rcv-group-total').textContent = formatMoney(total);
        group.querySelector('.rcv-group-count').textContent = count + (count === 1 ? ' item selected' : ' items selected');
        group.querySelectorAll('[data-group-required]').forEach(function (control) { control.required = count > 0; });
        const paymentMethod = group.querySelector('select[name$="[payment_method]"]');
        if (paymentMethod) paymentMethod.required = count > 0;

        let allTotal = 0;
        receiptGroupsContainer.querySelectorAll('.rcv-group').forEach(function (receiptGroup) {
            receiptGroup.querySelectorAll('.rcv-item-row').forEach(function (row) {
                const checkbox = row.querySelector('.rcv-item-select');
                const cost = row.querySelector('.rcv-group-cost');
                if (checkbox?.checked && cost?.value !== '' && Number.isFinite(Number(cost.value))) {
                    allTotal += Number(cost.value);
                }
            });
        });
        receiptOverallTotal.textContent = formatMoney(allTotal);
        updateDuplicateReceiptWarnings();
    }

    function syncReceiptAssignmentOptions() {
        receiptGroupsContainer.querySelectorAll('.rcv-group').forEach(function (group) {
            const isCompleted = group.dataset.completed === 'true';
            const checkboxes = Array.from(group.querySelectorAll('.rcv-item-select'));
            checkboxes.forEach(function (checkbox) {
                const assignedTo = receiptAssignments.get(checkbox.dataset.poiId);
                checkbox.disabled = isCompleted || Boolean(assignedTo && assignedTo !== group.dataset.groupKey);
                checkbox.closest('.rcv-item-row').hidden = isCompleted
                    ? !checkbox.checked
                    : Boolean(assignedTo && assignedTo !== group.dataset.groupKey);
            });
            const selectAll = group.querySelector('.rcv-select-all');
            const available = checkboxes.filter(function (checkbox) { return !checkbox.disabled; });
            const selectedCount = available.filter(function (checkbox) { return checkbox.checked; }).length;
            if (selectAll) {
                selectAll.disabled = available.length === 0;
                selectAll.checked = available.length > 0 && selectedCount === available.length;
                selectAll.indeterminate = selectedCount > 0 && selectedCount < available.length;
            }
            updateReceiptGroupSummary(group);
        });
    }

    function refreshReceiptGroupDisplayOrder() {
        const groups = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-group'));
        groups.forEach(function (group, index) {
            const sequence = index + 1;
            group.dataset.sequence = String(sequence);
            group.dataset.completed = 'false';
            group.classList.remove('rcv-group-completed');
            group.classList.toggle('rcv-group-active', index === groups.length - 1);
            group.style.order = String(sequence);
            group.querySelector('h4').textContent = 'Receipt Group ' + sequence + ' \u2014 New Receipt';
            group.querySelector('.rcv-remove-group').hidden = groups.length === 1;
        });
    }

    function createReceiptGroup(supplierName) {
        const key = 'group_' + (++receiptGroupCounter);
        const group = document.createElement('section');
        group.className = 'rcv-group';
        group.dataset.groupKey = key;
        group.dataset.sequence = String(receiptGroupCounter);
        const addField = function (labelText, control, className) {
            const wrapper = document.createElement('div');
            wrapper.className = className || 'rcv-group-field';
            const label = document.createElement('label');
            label.htmlFor = control.id;
            label.textContent = labelText;
            wrapper.append(label, control);
            return wrapper;
        };
        const field = function (type, id, name, value) {
            const input = document.createElement('input');
            input.type = type;
            input.id = id;
            input.name = name;
            input.value = value || '';
            return input;
        };
        const groupMeta = function (name) { return 'receipt_groups[' + key + '][' + name + ']'; };
        const header = document.createElement('div');
        header.className = 'rcv-group-header';
        const title = document.createElement('h4');
        title.textContent = 'Receipt Group ' + receiptGroupCounter;
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'btn btn-secondary btn-sm rcv-remove-group';
        removeButton.textContent = 'Remove Group';
        removeButton.addEventListener('click', function () {
            group.querySelectorAll('.rcv-item-select:checked').forEach(function (checkbox) {
                receiptAssignments.delete(checkbox.dataset.poiId);
            });
            group.remove();
            refreshReceiptGroupDisplayOrder();
            syncReceiptAssignmentOptions();
        });
        header.append(title, removeButton);

        const supplier = field('text', key + '_supplier', groupMeta('supplier_name'), supplierName);
        supplier.maxLength = 180;
        supplier.placeholder = 'Actual supplier or store name';
        supplier.autocomplete = 'organization';
        supplier.dataset.groupRequired = 'true';
        const invoice = field('text', key + '_invoice', groupMeta('invoice_number'), '');
        invoice.maxLength = 100;
        invoice.placeholder = 'Invoice / receipt number';
        invoice.dataset.groupRequired = 'true';
        const invoiceFile = field('file', key + '_invoice_file', '');
        invoiceFile.name = 'invoice_files[' + key + ']';
        invoiceFile.accept = '.pdf,.jpg,.jpeg,.png,.webp';
        const receiptDate = field('datetime-local', key + '_receipt_date', groupMeta('receipt_date'), receiptLocalDateTime());
        receiptDate.dataset.groupRequired = 'true';
        const paymentMethod = document.createElement('select');
        paymentMethod.id = key + '_payment_method';
        paymentMethod.name = groupMeta('payment_method');
        paymentMethod.required = false;
        paymentMethod.dataset.groupRequired = 'true';
        [
            ['Cash', 'Cash'],
            ['Card', 'Card'],
            ['Online', 'Online']
        ].forEach(function (choice) {
            const option = document.createElement('option');
            option.value = choice[0];
            option.textContent = choice[1];
            paymentMethod.appendChild(option);
        });
        paymentMethod.selectedIndex = -1;
        const remarks = document.createElement('textarea');
        remarks.id = key + '_remarks';
        remarks.name = groupMeta('remarks');
        remarks.rows = 2;
        remarks.placeholder = 'Optional receipt remarks';

        const metadata = document.createElement('div');
        metadata.className = 'rcv-group-meta rcv-group-required-meta';
        metadata.append(
            addField('Actual Supplier / Store Name *', supplier),
            addField('Invoice / Receipt Number *', invoice),
            addField('Payment Method *', paymentMethod),
            addField('Receipt Date & Time *', receiptDate)
        );
        const optionalMetadata = document.createElement('div');
        optionalMetadata.className = 'rcv-group-meta rcv-group-optional-meta';
        optionalMetadata.append(
            addField('Receipt / Invoice Scan (optional; max 5MB)', invoiceFile, 'rcv-group-field rcv-group-upload'),
            addField('Remarks (optional)', remarks, 'rcv-group-field rcv-group-remarks')
        );
        const duplicateWarning = document.createElement('p');
        duplicateWarning.className = 'rcv-group-duplicate-warning';
        duplicateWarning.setAttribute('role', 'status');
        duplicateWarning.hidden = true;
        duplicateWarning.textContent = 'Another selected receipt group has the same supplier, invoice, and date. Merge them if these items came on the same receipt.';

        const itemHeading = document.createElement('div');
        itemHeading.className = 'rcv-group-items-heading';
        const itemHeadingText = document.createElement('strong');
        itemHeadingText.textContent = 'PO Items';
        const itemCount = document.createElement('span');
        itemCount.className = 'rcv-group-count';
        itemCount.textContent = '0 items selected';
        itemHeading.append(itemHeadingText, itemCount);

        const tableWrap = document.createElement('div');
        tableWrap.className = 'rcv-table-wrap';
        const table = document.createElement('table');
        table.className = 'rcv-items-table';
        const colgroup = document.createElement('colgroup');
        ['28%', '13%', '12%', '15%', '16%', '16%'].forEach(function (width) {
            const col = document.createElement('col');
            col.style.width = width;
            colgroup.appendChild(col);
        });
        const thead = document.createElement('thead');
        const headingRow = document.createElement('tr');
        const itemColumnHeading = document.createElement('th');
        itemColumnHeading.className = 'rcv-item-heading';
        const selectAll = document.createElement('input');
        selectAll.type = 'checkbox';
        selectAll.className = 'rcv-select-all';
        selectAll.setAttribute('aria-label', 'Select all available items in this receipt group');
        const itemHeadingContent = document.createElement('span');
        itemHeadingContent.className = 'rcv-item-heading-content';
        const itemHeadingLabel = document.createElement('span');
        itemHeadingLabel.textContent = 'Item';
        itemHeadingContent.append(selectAll, itemHeadingLabel);
        itemColumnHeading.appendChild(itemHeadingContent);
        const headings = ['Qty Ordered', 'Status', 'Qty Received', `Total Cost (${window.KatungganSettings.currencySymbol})`, 'Action'];
        headingRow.appendChild(itemColumnHeading);
        headings.forEach(function (text) {
            const th = document.createElement('th');
            th.textContent = text;
            headingRow.appendChild(th);
        });
        thead.appendChild(headingRow);
        const tbody = document.createElement('tbody');
        table.append(colgroup, thead, tbody);
        tableWrap.appendChild(table);

        receiptItems.forEach(function (item) {
            const row = document.createElement('tr');
            row.className = 'rcv-item-row';
            const itemId = String(item.id);
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'rcv-item-select';
            checkbox.dataset.poiId = itemId;
            checkbox.id = key + '_select_' + itemId;

            const itemTitle = document.createElement('label');
            itemTitle.className = 'rcv-item-title';
            itemTitle.htmlFor = checkbox.id;
            const itemName = document.createElement('strong');
            itemName.textContent = item.item_name || 'Item';
            const unit = document.createElement('span');
            unit.textContent = item.unit ? ' [' + item.unit + ']' : '';
            itemTitle.append(itemName, unit);

            const status = document.createElement('span');
            status.className = 'status-pill ' + (item.item_status === 'Partially Received' ? 'status-partially-received' : 'status-pending-approval');
            status.textContent = item.item_status || 'Pending';

            const orderedCell = document.createElement('div');
            orderedCell.className = 'rcv-ordered-cell';
            orderedCell.hidden = true;
            const orderedInput = field('number', key + '_ordered_' + itemId, '', item.quantity_ordered ?? '');
            orderedInput.className = 'rcv-ordered-quantity';
            orderedInput.step = '0.001';
            orderedInput.min = '0.001';
            orderedInput.max = '99999999999.999';
            orderedInput.placeholder = 'Open quantity';
            orderedInput.disabled = !canEditPoItemQuantity;
            orderedInput.dataset.poiId = itemId;
            orderedInput.dataset.originalValue = item.quantity_ordered ?? '';
            orderedInput.setAttribute('aria-label', 'Ordered quantity for ' + (item.item_name || 'item') + (item.unit ? ' in ' + item.unit : ''));
            orderedCell.appendChild(orderedInput);
            const statusCell = document.createElement('td');
            statusCell.appendChild(status);

            const quantityInput = field('number', key + '_qty_' + itemId, '', '');
            quantityInput.className = 'rcv-group-quantity';
            quantityInput.step = '0.001';
            quantityInput.min = '0.001';
            quantityInput.placeholder = '-';
            quantityInput.dataset.poiId = itemId;
            quantityInput.max = item.remaining_qty === null || item.remaining_qty === undefined ? '' : String(item.remaining_qty);
            quantityInput.disabled = true;
            quantityInput.setAttribute('aria-label', 'Quantity received for ' + (item.item_name || 'item'));
            const costInput = field('text', key + '_cost_' + itemId, '', '');
            costInput.className = 'rcv-group-cost';
            costInput.inputMode = 'decimal';
            costInput.maxLength = 15;
            costInput.pattern = '([0-9]{1,12}([.][0-9]{1,2})?|[.][0-9]{1,2})';
            costInput.placeholder = '0.00';
            costInput.disabled = true;
            costInput.setAttribute('aria-label', 'Total cost for ' + (item.item_name || 'item'));
            let lastValidCost = '';
            const validPartialCost = /^(?:[0-9]{0,12})(?:\.[0-9]{0,2})?$/;
            costInput.addEventListener('beforeinput', function (event) {
                if (!event.data || !event.inputType?.startsWith('insert')) return;
                const start = costInput.selectionStart ?? costInput.value.length;
                const end = costInput.selectionEnd ?? start;
                const next = costInput.value.slice(0, start) + event.data + costInput.value.slice(end);
                if (!validPartialCost.test(next)) event.preventDefault();
            });
            costInput.addEventListener('input', function () {
                if (!validPartialCost.test(costInput.value)) {
                    costInput.value = lastValidCost;
                    return;
                }
                if (costInput.value.startsWith('.')) costInput.value = '0' + costInput.value;
                lastValidCost = costInput.value;
                updateReceiptGroupSummary(group);
            });
            costInput.addEventListener('keydown', function (event) {
                if (['-', '+', 'e', 'E'].includes(event.key)) event.preventDefault();
            });
            costInput.addEventListener('blur', function () {
                if (costInput.value.endsWith('.')) costInput.value = costInput.value.slice(0, -1);
                if (costInput.value !== '') costInput.value = Number(costInput.value).toFixed(2);
                lastValidCost = costInput.value;
                updateReceiptGroupSummary(group);
            });
            const itemCell = document.createElement('td');
            itemCell.className = 'rcv-item-cell';
            const itemContent = document.createElement('div');
            itemContent.className = 'rcv-item-content';
            itemContent.append(checkbox, itemTitle, orderedCell);
            itemCell.appendChild(itemContent);
            const orderedDisplayCell = document.createElement('td');
            orderedDisplayCell.className = 'rcv-ordered-display numeric';
            orderedDisplayCell.dataset.poiId = itemId;
            orderedDisplayCell.textContent = formatQty(item.quantity_ordered);
            const quantityCell = document.createElement('td');
            quantityCell.appendChild(quantityInput);
            const costCell = document.createElement('td');
            costCell.appendChild(costInput);
            const actionCell = document.createElement('td');
            actionCell.className = 'rcv-item-action-cell';
            const remainingQuantity = item.remaining_qty === null || item.remaining_qty === undefined
                ? null
                : Number(item.remaining_qty);
            if (canCancelPoItems && Number.isFinite(remainingQuantity) && remainingQuantity > 0.0001) {
                const cancelButton = document.createElement('button');
                cancelButton.type = 'button';
                cancelButton.className = 'btn btn-danger btn-sm rcv-cancel-item-btn';
                cancelButton.textContent = 'Cancel Item';
                cancelButton.dataset.cancelPoItem = itemId;
                cancelButton.dataset.poId = receiptPoId?.value || '';
                cancelButton.dataset.itemName = item.item_name || 'PO item';
                cancelButton.dataset.orderedQuantity = item.quantity_ordered ?? '';
                cancelButton.dataset.receivedQuantity = String(item.quantity_received || 0);
                cancelButton.dataset.remainingQuantity = String(remainingQuantity);
                cancelButton.setAttribute('aria-label', 'Cancel remaining quantity for ' + (item.item_name || 'PO item'));
                actionCell.appendChild(cancelButton);
            }
            if (canCancelPoItems && item.can_delete === true) {
                const deleteButton = document.createElement('button');
                deleteButton.type = 'button';
                deleteButton.className = 'btn btn-danger btn-sm rcv-delete-item-btn';
                deleteButton.textContent = 'Delete';
                deleteButton.dataset.deletePoItem = itemId;
                deleteButton.dataset.poId = receiptPoId?.value || '';
                deleteButton.dataset.itemName = item.item_name || 'PO item';
                actionCell.appendChild(deleteButton);
            }
            if (!actionCell.hasChildNodes()) actionCell.textContent = formatQty(null);
            row.append(itemCell, orderedDisplayCell, statusCell, quantityCell, costCell, actionCell);

            checkbox.addEventListener('change', function () {
                if (checkbox.checked) {
                    const assignedTo = receiptAssignments.get(itemId);
                    if (assignedTo && assignedTo !== key) {
                        checkbox.checked = false;
                        return;
                    }
                    receiptAssignments.set(itemId, key);
                    quantityInput.name = groupMeta('items') + '[' + itemId + '][quantity]';
                    costInput.name = groupMeta('items') + '[' + itemId + '][total_cost]';
                    orderedInput.disabled = true;
                } else {
                    if (receiptAssignments.get(itemId) === key) receiptAssignments.delete(itemId);
                    quantityInput.removeAttribute('name');
                    costInput.removeAttribute('name');
                    quantityInput.value = '';
                    costInput.value = '';
                    quantityInput.setCustomValidity('');
                    orderedInput.disabled = !canEditPoItemQuantity;
                }
                syncReceiptAssignmentOptions();
            });
            orderedInput.addEventListener('change', async function () {
                const raw = orderedInput.value.trim();
                const previous = orderedInput.dataset.originalValue || '';
                let normalized = raw;
                if (raw !== '' && (!/^(?:\d{1,11}(?:\.\d{1,3})?|\.\d{1,3})$/.test(raw) || Number(raw) <= 0)) {
                    showValidationNote('Qty Ordered must be a positive number with up to three decimal places, or blank for an open quantity.');
                    orderedInput.value = previous;
                    return;
                }
                if (normalized.startsWith('.')) normalized = '0' + normalized;
                const nextQty = raw === '' ? null : Number(normalized);
                const receivedQty = Number(item.quantity_received || 0);
                const cancelledQty = Number(item.quantity_cancelled || 0);
                if (nextQty !== null && nextQty + 0.0001 < receivedQty + cancelledQty) {
                    showValidationNote('Qty Ordered cannot be lower than the confirmed received and cancelled quantity.');
                    orderedInput.value = previous;
                    return;
                }
                const selected = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-item-select:checked'))
                    .some(function (checkbox) { return checkbox.dataset.poiId === itemId; });
                if (selected) {
                    showValidationNote('Unselect this item from its receipt group before changing Qty Ordered.');
                    orderedInput.value = previous;
                    return;
                }
                if (raw === previous) return;
                orderedInput.disabled = true;
                try {
                    const csrf = receiptForm.querySelector('input[name="_csrf"]')?.value || '';
                    const body = new URLSearchParams({
                        _csrf: csrf,
                        action: 'update_po_item_quantity',
                        po_id: receiptPoId.value,
                        po_item_id: itemId,
                        quantity_ordered: raw
                    });
                    const response = await fetch('purchases.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'Accept': 'application/json' },
                        body: body.toString()
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) throw new Error(result.error || 'Unable to save Qty Ordered.');
                    item.quantity_ordered = result.quantity_ordered;
                    item.remaining_qty = result.quantity_ordered === null
                        ? null
                        : Math.max(0, Number(result.quantity_ordered) - receivedQty - cancelledQty);
                    item.is_fully_received = result.quantity_ordered !== null && Number(result.quantity_ordered) <= receivedQty + 0.0001;
                    item.item_status = result.quantity_ordered === null
                        ? (receivedQty > 0 ? 'Receiving Recorded' : 'Pending')
                        : (item.is_fully_received ? 'Received' : (receivedQty > 0 ? 'Partially Received' : 'Pending'));
                    item.can_delete = item.can_delete === true;
                    receiptGroupsContainer.querySelectorAll('.rcv-ordered-quantity[data-poi-id="' + itemId + '"]').forEach(function (input) {
                        input.value = result.quantity_ordered ?? '';
                        input.dataset.originalValue = result.quantity_ordered ?? '';
                    });
                    receiptGroupsContainer.querySelectorAll('.rcv-ordered-display[data-poi-id="' + itemId + '"]').forEach(function (cell) {
                        cell.textContent = formatQty(result.quantity_ordered);
                    });
                    receiptGroupsContainer.querySelectorAll('.rcv-group-quantity[data-poi-id="' + itemId + '"]').forEach(function (input) {
                        input.max = item.remaining_qty === null ? '' : String(item.remaining_qty);
                    });
                    receiptGroupsContainer.querySelectorAll('.rcv-cancel-item-btn[data-cancel-po-item="' + itemId + '"]').forEach(function (button) {
                        button.dataset.orderedQuantity = result.quantity_ordered ?? '';
                        button.dataset.remainingQuantity = String(item.remaining_qty ?? '');
                    });
                    if (item.remaining_qty !== null && item.remaining_qty <= 0.0001) {
                        receiptAssignments.delete(itemId);
                        receiptItems = receiptItems.filter(function (entry) { return String(entry.id) !== itemId; });
                        receiptGroupsContainer.querySelectorAll('.rcv-item-row').forEach(function (row) {
                            if (row.querySelector('.rcv-item-select')?.dataset.poiId === itemId) row.remove();
                        });
                        syncReceiptAssignmentOptions();
                    } else {
                        syncReceiptAssignmentOptions();
                    }
                    receiptSubmitButton.disabled = receiptItems.length === 0;
                    const progressValue = Math.min(100, Math.max(0, Number(result.progress_percent) || 0));
                    const detailsProgress = document.querySelector('#poDetailsBody .po-receiving-progress');
                    if (detailsProgress) {
                        const value = detailsProgress.querySelector('.po-receiving-progress-heading span');
                        const bar = detailsProgress.querySelector('.po-receiving-progress-track');
                        const fill = bar?.querySelector('span');
                        if (value) value.textContent = progressValue + '%';
                        if (bar) bar.setAttribute('aria-valuenow', String(progressValue));
                        if (fill) fill.style.width = progressValue + '%';
                    }
                    const poRow = document.querySelector('tr[data-po-id="' + receiptPoId.value + '"]');
                    const statusPill = poRow?.querySelector('.col-status .status-pill');
                    if (statusPill && result.po_status) {
                        statusPill.textContent = result.po_status;
                        statusPill.className = 'status-pill ' + (result.po_status === 'Fully Received' ? 'status-fully-received'
                            : (result.po_status === 'Partially Received' ? 'status-partially-received'
                                : (result.po_status === 'Cancelled' ? 'status-rejected' : 'status-pending-approval')));
                    }
                    const receiveButton = poRow?.querySelector('.open-receive-modal-btn');
                    if (receiveButton) {
                        receiveButton.dataset.items = String(receiptItems.length);
                        receiveButton.hidden = receiptItems.length === 0 || ['Fully Received', 'Received', 'Cancelled'].includes(result.po_status);
                    }
                    showValidationNote('Qty Ordered was saved.');
                } catch (error) {
                    orderedInput.value = previous;
                    showValidationNote(error.message || 'Unable to save Qty Ordered.');
                } finally {
                    orderedInput.disabled = false;
                }
            });
            [quantityInput].forEach(function (input) {
                input.addEventListener('input', function () {
                    updateReceiptGroupSummary(group);
                });
            });
            tbody.appendChild(row);
        });

        selectAll.addEventListener('change', function () {
            const shouldSelect = selectAll.checked;
            Array.from(tbody.querySelectorAll('.rcv-item-select')).forEach(function (checkbox) {
                if (!checkbox.disabled && checkbox.checked !== shouldSelect) {
                    checkbox.checked = shouldSelect;
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
            syncReceiptAssignmentOptions();
        });

        const itemList = document.createElement('div');
        itemList.className = 'rcv-group-items';
        itemList.append(itemHeading, tableWrap);

        const total = document.createElement('div');
        total.className = 'rcv-group-total-row';
        total.append(document.createTextNode('Receipt group total'), document.createElement('strong'));
        total.querySelector('strong').className = 'rcv-group-total';
        total.querySelector('strong').textContent = window.KatungganSettings.formatCurrency(0);
        const receiptDetails = document.createElement('details');
        receiptDetails.className = 'rcv-receipt-details';
        const detailsSummary = document.createElement('summary');
        detailsSummary.textContent = 'Optional Receipt Details';
        receiptDetails.append(detailsSummary, optionalMetadata);
        group.append(header, metadata, duplicateWarning, itemList, total, receiptDetails);
        [supplier, invoice, receiptDate].forEach(function (control) {
            control.addEventListener('input', updateDuplicateReceiptWarnings);
            control.addEventListener('change', updateDuplicateReceiptWarnings);
        });
        receiptGroupsContainer.appendChild(group);
        refreshReceiptGroupDisplayOrder();
        syncReceiptAssignmentOptions();
        return group;
    }

    addReceiptGroupButton?.addEventListener('click', function () {
        const activeGroup = receiptGroupsContainer.querySelector('.rcv-group-active');
        const selectedItems = activeGroup ? activeGroup.querySelectorAll('.rcv-item-select:checked') : [];
        if (activeGroup && selectedItems.length === 0) {
            showValidationNote('Select at least one PO item for this receipt before adding another group.');
            return;
        }
        if (activeGroup) {
            const supplier = activeGroup.querySelector('[name$="[supplier_name]"]');
            const invoice = activeGroup.querySelector('[name$="[invoice_number]"]');
            const receiptDate = activeGroup.querySelector('[name$="[receipt_date]"]');
            if (!supplier.value.trim() || !invoice.value.trim() || !receiptDate.value) {
                showValidationNote('Enter the supplier/store name, invoice/receipt number, and receipt date & time before adding another group.');
                (!supplier.value.trim() ? supplier : (!invoice.value.trim() ? invoice : receiptDate)).focus();
                return;
            }
            const paymentMethod = activeGroup.querySelector('[name$="[payment_method]"]');
            if (!paymentMethod.value) {
                showValidationNote('Choose a payment method for each supplier receipt before adding another group.');
                paymentMethod.focus();
                return;
            }
            for (const checkbox of selectedItems) {
                const row = checkbox.closest('.rcv-item-row');
                const quantity = row.querySelector('.rcv-group-quantity');
                const cost = row.querySelector('.rcv-group-cost');
                if (!quantity.value || Number(quantity.value) <= 0 || !quantity.checkValidity()) {
                    showValidationNote('Enter a valid received quantity for each selected item before adding another group.');
                    quantity.focus();
                    return;
                }
                if (!cost.value || Number(cost.value) < 0 || !cost.checkValidity()) {
                    showValidationNote('Enter the actual total cost for each selected item before adding another group.');
                    cost.focus();
                    return;
                }
            }
        }
        createReceiptGroup(receiptDefaultSupplier);
    });

    document.querySelectorAll('.open-receive-modal-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            const poId = button.dataset.poId;
            receiptPoId.value = poId;
            receiptKeyInput.value = 'rcv_' + Date.now() + '_' + Math.random().toString(36).slice(2, 11);
            receiptPoNumber.textContent = button.dataset.poNumber || '\u2014';
            receiptTransactionDate.textContent = window.KatungganSettings.formatDate(new Date().toISOString(), true);
            receiptGroupsContainer.replaceChildren();
            receiptAssignments.clear();
            receiptItems = [];
            canCancelPoItems = false;
            canEditPoItemQuantity = false;
            receiptGroupCounter = 0;
            receiptOverallTotal.textContent = formatMoney(0);
            const itemCountCell = button.closest('tr')?.querySelector('td.col-items-count');
            const poItemCount = Number((itemCountCell?.textContent || '').replace(/[^0-9.-]/g, '')) || 0;
            if (addReceiptGroupButton) addReceiptGroupButton.hidden = poItemCount <= 1;
            receiptSubmitButton.disabled = true;
            receiptSubmitButton.textContent = 'Loading PO Items...';
            openModal(receiptModal);

            fetch('purchases.php?api=get_po&id=' + encodeURIComponent(poId))
                .then(function (response) {
                    if (!response.ok) throw new Error('Unable to load PO items.');
                    return response.json();
                })
                .then(function (data) {
                    if (data.error) throw new Error(data.error);
                    receiptItems = Array.isArray(data.pending_items) ? data.pending_items : [];
                    canCancelPoItems = data.can_cancel_po === true
                        && ['Pending', 'Partially Received', 'Ordered', 'Approved'].includes((data.po || {}).status);
                    canEditPoItemQuantity = data.can_edit_po === true
                        && ['Pending', 'Partially Received', 'Ordered', 'Approved'].includes((data.po || {}).status);
                    if (receiptItems.length === 0) {
                        const empty = document.createElement('p');
                        empty.className = 'empty-state';
                        empty.textContent = 'There are no remaining PO quantities available to receive.';
                        receiptGroupsContainer.appendChild(empty);
                        receiptSubmitButton.textContent = 'No Remaining Items';
                        return;
                    }
                    receiptDefaultSupplier = String((data.po || {}).supplier_name || button.dataset.supplier || '').trim();
                    createReceiptGroup(receiptDefaultSupplier);
                    receiptModal.dataset.cleanState = getModalState(receiptModal);
                    receiptSubmitButton.disabled = false;
                    receiptSubmitButton.textContent = 'Confirm';
                })
                .catch(function (error) {
                    const message = document.createElement('p');
                    message.className = 'empty-state';
                    message.textContent = error.message || 'Error loading purchase order.';
                    receiptGroupsContainer.replaceChildren(message);
                    receiptSubmitButton.disabled = true;
                    receiptSubmitButton.textContent = 'Unable to Load PO Items';
                });
        });
    });

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-cancel-po-item]');
        if (!button || !cancelPoItemModal) return;
        event.preventDefault();
        event.stopPropagation();
        document.getElementById('cancelPoItemPoId').value = button.dataset.poId || receiptPoId?.value || '';
        document.getElementById('cancelPoItemId').value = button.dataset.cancelPoItem || '';
        document.getElementById('cancelPoItemName').textContent = button.dataset.itemName || 'PO item';
        const orderedQuantity = document.getElementById('cancelPoItemOrdered');
        const receivedQuantity = document.getElementById('cancelPoItemReceived');
        if (orderedQuantity) orderedQuantity.textContent = button.dataset.orderedQuantity ? formatQty(button.dataset.orderedQuantity) : formatQty(null);
        if (receivedQuantity) receivedQuantity.textContent = formatQty(button.dataset.receivedQuantity || 0);
        document.getElementById('cancelPoItemQuantity').textContent = formatQty(button.dataset.remainingQuantity);
        const reason = document.getElementById('cancelPoItemReason');
        if (reason) reason.value = '';
        openModal(cancelPoItemModal);
    });

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-delete-po-item]');
        if (!button || !deletePoItemModal) return;
        event.preventDefault();
        event.stopPropagation();
        document.getElementById('deletePoItemPoId').value = button.dataset.poId || '';
        document.getElementById('deletePoItemId').value = button.dataset.deletePoItem || '';
        document.getElementById('deletePoItemName').textContent = button.dataset.itemName || 'PO item';
        openModal(deletePoItemModal);
    });

    cancelPoItemForm?.addEventListener('submit', function (event) {
        if (!this.checkValidity()) {
            event.preventDefault();
            this.reportValidity();
            return;
        }
        const submitButton = this.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Cancelling…';
        }
    });
    deletePoItemForm?.addEventListener('submit', function (event) {
        if (!this.checkValidity()) {
            event.preventDefault();
            this.reportValidity();
            return;
        }
        const submitButton = this.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Deleting Item...';
        }
    });

    const reopenReceivePoId = new URLSearchParams(window.location.search).get('receive_po');
    if (reopenReceivePoId) {
        const receiveButton = Array.from(document.querySelectorAll('.open-receive-modal-btn'))
            .find(function (button) { return button.dataset.poId === reopenReceivePoId; });
        receiveButton?.click();
    }

    receiptForm?.addEventListener('submit', function (event) {
        const selectedItems = receiptGroupsContainer.querySelectorAll('.rcv-item-select:checked');
        if (selectedItems.length === 0) {
            event.preventDefault();
            showValidationNote('Select at least one PO item and enter its received quantity.');
            return;
        }
        const emptyReceiptGroup = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-group')).find(function (group) {
            return group.querySelectorAll('.rcv-item-select:checked').length === 0;
        });
        if (emptyReceiptGroup) {
            event.preventDefault();
            showValidationNote('Select at least one PO item in every receipt group, or remove the unused group.');
            emptyReceiptGroup.querySelector('.rcv-select-all')?.focus();
            return;
        }
        for (const checkbox of selectedItems) {
            const row = checkbox.closest('.rcv-item-row');
            const quantity = row.querySelector('.rcv-group-quantity');
            const cost = row.querySelector('.rcv-group-cost');
            if (!quantity.value || Number(quantity.value) <= 0 || !cost.value || Number(cost.value) < 0) {
                event.preventDefault();
                showValidationNote('Enter a received quantity and actual total cost for every selected item.');
                (quantity.value ? cost : quantity).focus();
                return;
            }
            if (!quantity.checkValidity()) {
                event.preventDefault();
                showValidationNote(quantity.validationMessage || 'Enter a valid received quantity.');
                quantity.focus();
                return;
            }
            if (!cost.checkValidity()) {
                event.preventDefault();
                showValidationNote(cost.validationMessage || 'Enter a valid total cost.');
                cost.focus();
                return;
            }
        }
        const emptyGroups = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-group')).filter(function (group) {
            return !group.querySelector('.rcv-item-select:checked');
        });
        emptyGroups.forEach(function (group) {
            group.querySelectorAll('[data-group-required]').forEach(function (input) {
                input.required = false;
            });
        });
        const invalidGroup = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-group')).find(function (group) {
            const selected = group.querySelectorAll('.rcv-item-select:checked');
            if (selected.length === 0) return false;
            return !group.querySelector('[name$="[supplier_name]"]').value.trim()
                || !group.querySelector('[name$="[invoice_number]"]').value.trim()
                || !group.querySelector('[name$="[receipt_date]"]').value
                || !group.querySelector('[name$="[payment_method]"]').value;
        });
        if (invalidGroup) {
            event.preventDefault();
            showValidationNote('Enter the supplier/store name, invoice/receipt number, receipt date & time, and payment method for each receipt group that contains items.');
            const supplier = invalidGroup.querySelector('[name$="[supplier_name]"]');
            const invoice = invalidGroup.querySelector('[name$="[invoice_number]"]');
            const receiptDate = invalidGroup.querySelector('[name$="[receipt_date]"]');
            const paymentMethod = invalidGroup.querySelector('[name$="[payment_method]"]');
            (!supplier.value.trim() ? supplier : (!invoice.value.trim() ? invoice : (!receiptDate.value ? receiptDate : paymentMethod))).focus();
            return;
        }
        if (receiptForm.dataset.confirmed !== 'true') {
            event.preventDefault();
            const groupsHtml = Array.from(receiptGroupsContainer.querySelectorAll('.rcv-group')).map(function (group) {
                const selected = Array.from(group.querySelectorAll('.rcv-item-select:checked'));
                if (selected.length === 0) return '';
                const supplier = group.querySelector('[name$="[supplier_name]"]').value.trim();
                const invoice = group.querySelector('[name$="[invoice_number]"]').value.trim();
                const method = group.querySelector('[name$="[payment_method]"]').value;
                const receiptDate = group.querySelector('[name$="[receipt_date]"]').value;
                const lines = selected.map(function (checkbox) {
                    const row = checkbox.closest('.rcv-item-row');
                    const item = receiptItems.find(function (entry) { return String(entry.id) === checkbox.dataset.poiId; });
                    return '<li>' + escapeHtml(item?.item_name || 'Item')
                        + (item?.unit ? ' [' + escapeHtml(item.unit) + ']' : '')
                        + ' \u2014 ' + escapeHtml(row.querySelector('.rcv-group-quantity').value) + ' received; '
                        + escapeHtml(formatMoney(Number(row.querySelector('.rcv-group-cost').value))) + '</li>';
                }).join('');
                return '<section class="rcv-confirmation-group"><h3>Receipt Group ' + escapeHtml(group.dataset.sequence) + '</h3>'
                    + '<p><strong>Supplier / Store:</strong> ' + escapeHtml(supplier) + '<br>'
                    + '<strong>Invoice / Receipt:</strong> ' + escapeHtml(invoice) + '<br>'
                    + '<strong>Payment Method:</strong> ' + escapeHtml(method) + '<br>'
                    + '<strong>Receipt Date &amp; Time:</strong> ' + escapeHtml(receiptDate) + '</p>'
                    + '<ul>' + lines + '</ul><strong>Group total: ' + escapeHtml(group.querySelector('.rcv-group-total').textContent) + '</strong></section>';
            }).join('');
            receiptConfirmationDetails.innerHTML = groupsHtml;
            if (receiptConfirmationSave) receiptConfirmationSave.disabled = false;
            openModal(receiptConfirmationModal);
            return;
        }
        delete receiptForm.dataset.confirmed;
        receiptForm.dataset.submitting = 'true';
        receiptSubmitButton.disabled = true;
        receiptSubmitButton.textContent = 'Recording Goods Receipt...';
    });

    receiptConfirmationBack?.addEventListener('click', function () {
        closeModal(receiptConfirmationModal);
    });
    receiptConfirmationSave?.addEventListener('click', function () {
        if (receiptForm.dataset.submitting === 'true') return;
        receiptForm.dataset.confirmed = 'true';
        receiptConfirmationSave.disabled = true;
        closeModal(receiptConfirmationModal);
        receiptForm.requestSubmit();
    });


    // =========================================================================
    // CANCEL PO MODAL
    // =========================================================================
    const cancelPoModal = document.getElementById('cancelPoModal');
    const cancelPoId = document.getElementById('cancelPoId');
    const cancelPoNumberDisplay = document.getElementById('cancelPoNumberDisplay');

    document.querySelectorAll('.open-cancel-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (cancelPoId) cancelPoId.value = btn.dataset.poId;
            if (cancelPoNumberDisplay) cancelPoNumberDisplay.textContent = btn.dataset.poNumber;
            openModal(cancelPoModal);
        });
    });

    // =========================================================================
    // PO DETAILS MODAL (Enhanced with Native Banner, Audit Trail & Hidden SKU)
    // =========================================================================
    const poDetailsModal = document.getElementById('poDetailsModal');
    const poDetailsBody = document.getElementById('poDetailsBody');
    const poDetailsCancelButton = document.getElementById('poDetailsCancelBtn');
    const restorePoForm = document.getElementById('restorePoForm');
    const restorePoId = document.getElementById('restorePoId');
    const poDetailsHeaderStatus = document.getElementById('poDetailsHeaderStatus');
    poDetailsCancelButton?.addEventListener('click', function () {
        closeModal(poDetailsModal);
        if (cancelPoId) cancelPoId.value = this.dataset.poId || '';
        if (cancelPoNumberDisplay) cancelPoNumberDisplay.textContent = this.dataset.poNumber || '\u2014';
        openModal(cancelPoModal);
    });

    document.querySelectorAll('.view-po-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const poId = btn.dataset.poId;
            if (!poId) return;

            poDetailsBody.innerHTML = '<div class="empty-state">Loading purchase order details...</div>';
            const poNumberBadge = document.getElementById('poDetailsHeaderNumber');
            if (poNumberBadge) {
                poNumberBadge.textContent = '';
                poNumberBadge.hidden = true;
            }
            if (poDetailsCancelButton) poDetailsCancelButton.hidden = true;
            if (restorePoForm) restorePoForm.hidden = true;
            if (poDetailsCancelButton?.closest('.modal-footer')) poDetailsCancelButton.closest('.modal-footer').hidden = true;
            if (poDetailsHeaderStatus) poDetailsHeaderStatus.hidden = true;
            openModal(poDetailsModal);

            fetch('purchases.php?api=get_po&id=' + poId)
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (data.error || !data.po) {
                        poDetailsBody.innerHTML = '<div class="empty-state" style="color: red;">' + (data.error || 'Failed to load PO') + '</div>';
                        return;
                    }

                    const po = data.po;
                    const items = data.items || [];
                    const receipts = data.receipts || [];
                    const canApproveExcess = data.can_approve_excess === true;
                    const csrfToken = data.csrf_token || (document.querySelector('input[name="_csrf"]')?.value || '');

                    let html = '';

                    // 1. Order heading and info banner
                    let statusPillClass = 'status-draft';
                    const st = po.status;
                    if (st === 'Pending') statusPillClass = 'status-pending-approval';
                    else if (st === 'Pending Excess Approval') statusPillClass = 'status-pending-approval';
                    else if (st === 'Partially Received') statusPillClass = 'status-partially-received';
                    else if (st === 'Fully Received' || st === 'Received' || st === 'Over-Received') statusPillClass = 'status-fully-received';
                    else if (st === 'Cancelled' || st === 'Rejected') statusPillClass = 'status-rejected';
                    else if (st === 'Closed') statusPillClass = 'status-draft';

                    if (poDetailsHeaderStatus) {
                        poDetailsHeaderStatus.className = 'status-pill ' + statusPillClass + ' po-details-status-pill';
                        poDetailsHeaderStatus.textContent = po.status || '?';
                        poDetailsHeaderStatus.hidden = false;
                    }
                    const poNumberBadge = document.getElementById('poDetailsHeaderNumber');
                    if (poNumberBadge) {
                        poNumberBadge.textContent = po.po_number || '';
                        poNumberBadge.hidden = !po.po_number;
                    }

                    html += '<div class="order-info-banner order-info-banner-compact">';
                    html += '<div class="order-info-meta-row">';
                    html += '<div><span class="po-details-summary-label"><svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="17" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg>DATE CREATED</span><strong>' + escapeHtml(formatDisplayDate(po.created_at || po.order_date)) + '</strong></div>';
                    html += '<div><span class="po-details-summary-label"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"></path><circle cx="12" cy="10" r="2.5"></circle></svg>ORIGINAL SUPPLIER</span><strong>' + escapeHtml(po.display_supplier || '\u2014') + '</strong></div>';
                    html += '<div><span class="po-details-summary-label"><svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"></circle><path d="M4 21a8 8 0 0 1 16 0"></path></svg>ENCODED BY</span><strong>' + escapeHtml(po.created_by || '\u2014') + '</strong></div>';
                    html += '<div><span class="po-details-summary-label"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3v18M17 7H9.5a3.5 3.5 0 0 0 0 7H14a3.5 3.5 0 0 1 0 7H6"></path></svg>TOTAL COST</span><strong class="po-details-total-cost">' + escapeHtml(po.grand_total_display || '\u2014') + '</strong></div>';
                    html += '</div>';
                    html += '</div>';

                    const receivingProgress = Math.min(100, Math.max(0, Number(po.receiving_progress_percent) || 0));
                    const fixedRequired = Number(po.fixed_quantity_required) || 0;
                    const fixedReceived = Number(po.fixed_quantity_received) || 0;
                    const unresolvedOpenQuantity = Number(po.unresolved_open_quantity_items) || 0;
                    let progressHelp = fixedRequired > 0
                        ? formatQty(fixedReceived) + ' of ' + formatQty(fixedRequired) + ' fixed-quantity units received.'
                        : 'No fixed ordered quantities are available for a quantity-based progress calculation.';
                    if (unresolvedOpenQuantity > 0) {
                        progressHelp += ' ' + unresolvedOpenQuantity + ' open-quantity item(s) still need a receiving record.';
                    }
                    html += '<section class="po-receiving-progress" aria-label="Receiving completion">';
                    html += '<div class="po-receiving-progress-heading"><strong>Receiving completion</strong><span>' + receivingProgress + '%</span></div>';
                    html += '<div class="po-receiving-progress-track" role="progressbar" aria-label="Purchase order receiving completion" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + receivingProgress + '"><span style="width:' + receivingProgress + '%"></span></div>';
                    html += '<p>' + escapeHtml(progressHelp) + '</p>';
                    html += '</section>';

                    if (po.remarks) {
                        html += '<div style="font-size: 13px; color: var(--text-muted); margin-bottom: 12px;"><strong>Order Notes:</strong> ' + po.remarks + '</div>';
                    }

                    const pendingItems = Array.isArray(data.pending_items) ? data.pending_items : [];
                    if (pendingItems.length > 0) {
                        html += '<h3 style="font-size: 14.5px; color: var(--primary); margin: 14px 0 8px 0; font-weight: 700;">Pending Items</h3>';
                        html += '<div class="table-wrap"><table class="data-table"><thead><tr>';
                        html += '<th>Item Name</th><th class="numeric">Qty Ordered</th><th>Status</th>';
                        html += '</tr></thead><tbody>';
                        pendingItems.forEach(function (it) {
                            const orderedQty = it.quantity_ordered === null || it.quantity_ordered === ''
                                ? null
                                : parseFloat(it.quantity_ordered);
                            const receivedQty = parseFloat(it.quantity_received || 0);
                            const itemStatus = it.item_status || (it.is_cancelled
                                ? 'Cancelled'
                                : (receivedQty > 0.0001 ? 'Partially Received' : 'Pending'));
                            const itemStatusClass = itemStatus === 'Partially Received'
                                ? 'status-partially-received'
                                : (itemStatus === 'Cancelled' ? 'status-rejected' : 'status-pending-approval');

                            html += '<tr>';
                            html += '<td style="text-align:left"><strong style="font-size: 13px;">' + escapeHtml(it.item_name || 'Item') + '</strong> <span class="muted-text" style="font-size: 12px;">[' + escapeHtml(it.unit || 'unit') + ']</span></td>';
                            html += '<td class="numeric">' + formatQty(orderedQty) + '</td>';
                            html += '<td><span class="status-pill ' + itemStatusClass + '">' + itemStatus + '</span></td>';
                            html += '</tr>';
                        });
                        html += '</tbody></table></div>';
                    }

                    // 3. Goods Delivery & Receiving History (Full Audit Trail & Approval Actions)
                    html += '<h3 style="font-size: 14.5px; color: var(--primary); margin: 18px 0 8px 0; font-weight: 700;">Delivery &amp; Receiving History (' + receipts.length + ')</h3>';
                    if (receipts.length === 0) {
                        html += '<p class="muted-text" style="font-size: 13px; margin-bottom: 12px;">No delivery receipts processed yet for this order.</p>';
                    } else {
                        receipts.forEach(function (r) {
                            const hasExcess = parseInt(r.has_excess, 10) === 1;
                            const appStatus = r.approval_status || 'Received';
                            html += '<section class="receipt-history-group">';
                            html += '<div class="receipt-history-group-header">';
                            html += '<div><strong>' + escapeHtml(r.receipt_reference || 'Receipt') + '</strong>';
                            html += '<div class="description-sub">' + escapeHtml(formatDisplayDate(r.receipt_date)) + ' · ' + escapeHtml(r.supplier_name || '—') + '</div></div>';
                            html += '<div>';
                            if (appStatus === 'Pending' || appStatus === 'Pending Excess Approval') {
                                html += '<span class="status-pill status-pending-approval">Pending Approval</span> ';
                            } else if (appStatus === 'Approved' || appStatus === 'Excess Approved') {
                                html += '<span class="status-pill status-fully-received">Approved</span> ';
                            } else if (appStatus === 'Rejected') {
                                html += '<span class="status-pill status-rejected">Rejected</span> ';
                            } else {
                                html += '<span class="status-pill status-approved">Received</span> ';
                            }
                            if (r.excess_approved_by) {
                                html += '<div class="description-sub">Reviewed by ' + escapeHtml(r.excess_approved_by) + '</div>';
                            }
                            html += '</div></div>';
                            html += '<div class="receipt-history-meta">';
                            html += '<div><span class="label">Received Date &amp; Time</span><strong>' + escapeHtml(window.KatungganSettings.formatDate(r.receipt_date, true)) + '</strong></div>';
                            html += '<div><span class="label">Invoice / Receipt #</span><strong>' + escapeHtml(r.invoice_number || '\u2014') + '</strong>';
                            if (r.invoice_date) html += '<div class="description-sub">Invoice date: ' + escapeHtml(formatDisplayDate(r.invoice_date)) + '</div>';
                            if (r.invoice_attachment_url) {
                                html += '<div><a href="' + escapeHtml(r.invoice_attachment_url) + '" target="_blank" rel="noopener noreferrer">View Scan</a></div>';
                            }
                            html += '</div>';
                            html += '<div><span class="label">Payment Method</span><strong>' + escapeHtml(r.payment_method || '\u2014') + '</strong></div>';
                            html += '<div><span class="label">Payment Status</span><strong>' + escapeHtml(r.payment_status || 'Unpaid') + '</strong></div>';
                            html += '<div class="receipt-history-total"><span class="label">Receipt Total</span><strong>' + (r.total_receipt_cost !== null ? formatMoney(parseFloat(r.total_receipt_cost || 0)) : '\u2014') + '</strong></div>';
                            html += '</div>';
                            html += '<div class="table-wrap receipt-history-items-wrap"><table class="data-table receipt-history-items"><thead><tr>';
                            html += '<th>Item</th><th class="numeric">Qty Ordered</th><th class="numeric">Qty Received</th><th class="numeric">Total Cost</th>';
                            html += '</tr></thead><tbody>';
                            (r.items || []).forEach(function (item) {
                                const receivedQty = parseFloat(item.quantity_received || 0);
                                const lineCost = item.received_total_cost !== null && item.received_total_cost !== undefined
                                    ? parseFloat(item.received_total_cost)
                                    : (item.total_cost !== null && item.total_cost !== undefined
                                        ? parseFloat(item.total_cost)
                                        : (item.unit_cost !== null && item.unit_cost !== undefined
                                            ? parseFloat(item.unit_cost) * receivedQty
                                            : null));
                                html += '<tr>';
                                html += '<td>' + escapeHtml(item.item_name || 'Item') + (item.unit ? ' [' + escapeHtml(item.unit) + ']' : '') + '</td>';
                                html += '<td class="numeric">' + formatQty(item.quantity_ordered) + '</td>';
                                html += '<td class="numeric">' + formatQty(item.quantity_received) + '</td>';
                                html += '<td class="numeric">' + (lineCost !== null ? formatMoney(lineCost) : '\u2014') + '</td>';
                                html += '</tr>';
                            });
                            if (!r.items || r.items.length === 0) {
                                html += '<tr><td colspan="4" class="muted-text">No receipt item details are available.</td></tr>';
                            }
                            html += '</tbody></table></div>';
                            html += '<div class="receipt-history-footer"><div><strong>Received by:</strong> ' + escapeHtml(r.received_by || '\u2014');
                            if (r.remarks) html += '<div class="description-sub">' + escapeHtml(r.remarks) + '</div>';
                            html += '</div><div class="receipt-history-actions">';
                            if ((appStatus === 'Pending' || appStatus === 'Pending Excess Approval') && hasExcess) {
                                if (canApproveExcess) {
                                    html += '<div style="display: flex; gap: 6px; align-items: center;">';
                                    html += '<form method="POST" action="purchases.php" style="margin: 0;">';
                                    html += '<input type="hidden" name="_csrf" value="' + csrfToken + '">';
                                    html += '<input type="hidden" name="action" value="approve_excess">';
                                    html += '<input type="hidden" name="receipt_id" value="' + r.id + '">';
                                    html += '<button type="submit" class="btn btn-primary btn-sm" style="min-height: 26px; padding: 3px 8px; font-size: 11px;">Approve</button>';
                                    html += '</form>';

                                    html += '<form method="POST" action="purchases.php" class="js-reject-excess-form" style="margin: 0;">';
                                    html += '<input type="hidden" name="_csrf" value="' + csrfToken + '">';
                                    html += '<input type="hidden" name="action" value="reject_excess">';
                                    html += '<input type="hidden" name="receipt_id" value="' + r.id + '">';
                                    html += '<input type="hidden" name="rejection_reason" value="">';
                                    html += '<button type="submit" class="btn btn-danger btn-sm" style="min-height: 26px; padding: 3px 8px; font-size: 11px;">Reject</button>';
                                    html += '</form>';
                                    html += '</div>';
                                } else {
                                    html += '<span class="muted-text" style="font-size: 11.5px;">Awaiting Review</span>';
                                }
                            }
                            html += '</div></div></section>';
                        });
                    }

                    // Keep the terminal-order notice without exposing additional modal actions.
                    if (po.status === 'Cancelled' || po.status === 'Rejected') {
                        html += '<div class="notice notice-error" style="margin-top: 14px;"><strong>Order Cancelled:</strong> This purchase order has been cancelled. No further deliveries can be received.</div>';
                    }

                    poDetailsBody.innerHTML = html;
                    const canCancelThisOrder = data.can_cancel_po
                        && po.status === 'Pending'
                        && parseFloat(po.total_received || 0) <= 0.0001;
                    if (poDetailsCancelButton) {
                        poDetailsCancelButton.hidden = !canCancelThisOrder;
                        if (poDetailsCancelButton.closest('.modal-footer')) {
                            poDetailsCancelButton.closest('.modal-footer').hidden = !canCancelThisOrder;
                        }
                        poDetailsCancelButton.dataset.poId = canCancelThisOrder ? String(po.id) : '';
                        poDetailsCancelButton.dataset.poNumber = canCancelThisOrder ? String(po.po_number || '') : '';
                    }
                    const canRestoreThisOrder = Boolean(data.can_edit_po) && po.status === 'Cancelled';
                    if (restorePoForm) restorePoForm.hidden = !canRestoreThisOrder;
                    if (restorePoId) restorePoId.value = canRestoreThisOrder ? String(po.id) : '';

                })
                .catch(function () {
                    poDetailsBody.innerHTML = '<div class="empty-state" style="color: red;">Error loading purchase order details.</div>';
                });
        });
    });

    if (poDetailsBody && poDetailsBody.dataset.rejectReasonBound !== 'true') {
        poDetailsBody.dataset.rejectReasonBound = 'true';
        poDetailsBody.addEventListener('submit', function (event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.matches('.js-reject-excess-form')) return;
            if (form.dataset.reasonConfirmed === 'true') {
                delete form.dataset.reasonConfirmed;
                return;
            }
            event.preventDefault();
            if (form.dataset.reasonPending === 'true') return;
            form.dataset.reasonPending = 'true';
            if (!window.KatungganMessage?.requestText) {
                delete form.dataset.reasonPending;
                return;
            }
            window.KatungganMessage.requestText({
                title: 'Reject Excess Delivery',
                message: 'Enter the reason for rejecting the pending excess delivery.',
                label: 'Rejection reason',
                maxLength: 255,
                confirmLabel: 'Reject Delivery',
                requiredMessage: 'A rejection reason is required.'
            }).then(function (reason) {
                delete form.dataset.reasonPending;
                if (reason === null || !form.isConnected) return;
                const reasonInput = form.elements.namedItem('rejection_reason');
                if (!(reasonInput instanceof HTMLInputElement)) return;
                reasonInput.value = reason;
                form.dataset.reasonConfirmed = 'true';
                const submitButton = form.querySelector('button[type="submit"]');
                if (submitButton) {
                    submitButton.disabled = true;
                    submitButton.textContent = 'Processing…';
                }
                form.requestSubmit();
            });
        });
    }

    const refreshedPoId = new URLSearchParams(window.location.search).get('view_po');
    if (/^\d+$/.test(refreshedPoId || '')) {
        const refreshedPoButton = Array.from(document.querySelectorAll('.view-po-btn'))
            .find(function (button) { return button.dataset.poId === refreshedPoId; });
        if (refreshedPoButton) {
            refreshedPoButton.click();
            const refreshedUrl = new URL(window.location.href);
            refreshedUrl.searchParams.delete('view_po');
            window.history.replaceState(null, '', refreshedUrl.pathname + refreshedUrl.search + refreshedUrl.hash);
        }
    }

    // =========================================================================
    // PRINT PENDING ITEMS (read-only consolidated purchasing checklist)
    // =========================================================================
    const printPendingItemsBtn = document.getElementById('btnPrintPendingItems');
    const generatePendingItemsPrint = document.getElementById('generatePendingItemsPrint');
    if (printPendingItemsBtn) {
        const escapeReportHtml = function (value) {
            return String(value === null || value === undefined ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        };
        const formatReportQty = function (value) {
            if (value === null || value === undefined || value === '') return '';
            const num = Number(value);
            if (!isFinite(num) || num <= 0) return '';
            const rounded = Math.round(num * 1000) / 1000;
            return rounded.toString();
        };
        const buildPendingReportHtml = function (data, section) {
            const rows = Array.isArray(data.rows) ? data.rows : [];
            const sectionRows = [];
            let title = 'CONSOLIDATED PENDING PURCHASE ITEMS';
            let subtitle = '';
            let headers = ['Date', 'Purchase Order No.', 'Item Name', 'Qty to Buy'];
            let totalLabel = 'Total Pending PO Items';
            if (section === 'overview') {
                title = 'PURCHASE ORDER OVERVIEW';
                subtitle = 'Pending purchase items grouped by purchase order';
                headers = ['Date', 'Purchase Order No.', 'Pending Item Count'];
                totalLabel = 'Purchase Orders Listed';
                const byOrder = new Map();
                rows.forEach(function (row) {
                    const key = String(row.po_number || '');
                    if (!byOrder.has(key)) byOrder.set(key, { date: row.order_date || row.date || '', po_number: key, item_count: 0 });
                    byOrder.get(key).item_count += 1;
                });
                sectionRows.push.apply(sectionRows, Array.from(byOrder.values()));
            } else if (section === 'items') {
                title = 'PENDING PURCHASE ITEM DETAILS';
                subtitle = 'Item names and quantities for the selected period';
                headers = ['Purchase Order No.', 'Item Name', 'Qty to Buy'];
                totalLabel = 'Pending Items Listed';
                rows.forEach(function (row) { sectionRows.push(row); });
            } else {
                rows.forEach(function (row) { sectionRows.push(row); });
            }
            const totalCount = section === 'overview' ? sectionRows.length : (Number(data.total_items !== undefined ? data.total_items : rows.length));
            let bodyHtml = '';
            if (sectionRows.length === 0) {
                bodyHtml = '<tr><td colspan="' + headers.length + '" class="empty-row">No records match the selected section and period.</td></tr>';
            } else if (section === 'overview') {
                sectionRows.forEach(function (row) {
                    bodyHtml += '<tr><td>' + escapeReportHtml(row.date) + '</td><td>' + escapeReportHtml(row.po_number) + '</td><td class="numeric">' + escapeReportHtml(String(row.item_count)) + '</td></tr>';
                });
            } else if (section === 'items') {
                sectionRows.forEach(function (row) {
                    bodyHtml += '<tr><td>' + escapeReportHtml(row.po_number || '') + '</td><td>' + escapeReportHtml(row.item_name || '') + '</td><td class="numeric">' + escapeReportHtml(formatReportQty(row.qty_to_buy) + (row.unit ? ' ' + row.unit : '')) + '</td></tr>';
                });
            } else {
                sectionRows.forEach(function (row) {
                    bodyHtml += '<tr>'
                        + '<td class="col-date">' + escapeReportHtml(row.date || '') + '</td>'
                        + '<td class="col-po">' + escapeReportHtml(row.po_number || '') + '</td>'
                        + '<td class="col-item">' + escapeReportHtml(row.item_name || '') + '</td>'
                        + '<td class="col-qty numeric">' + escapeReportHtml(formatReportQty(row.qty_to_buy) + (row.unit ? ' ' + row.unit : '')) + '</td>'
                        + '</tr>';
                });
            }
            return {
                title: title,
                subtitle: subtitle,
                tableHtml: '<table class="report-print-table"><thead><tr>' + headers.map(function (header) { return '<th>' + escapeReportHtml(header) + '</th>'; }).join('') + '</tr></thead>'
                    + '<tbody>' + bodyHtml + '</tbody><tfoot><tr class="total-row"><td colspan="' + (headers.length - 1) + '">' + escapeReportHtml(totalLabel) + ': ' + escapeReportHtml(String(totalCount)) + '</td><td></td></tr></tfoot></table>'
            };
        };

        let printPendingItemsController = null;
        const pendingReportSection = document.getElementById('pendingReportSection');
        const pendingReportMode = document.getElementById('pendingReportMode');
        const pendingReportDateField = document.getElementById('pendingReportDateField');
        const pendingReportDate = document.getElementById('pendingReportDate');
        const pendingReportRangeFields = document.getElementById('pendingReportRangeFields');
        const pendingReportWeek = document.getElementById('pendingReportWeek');
        const pendingReportWeekField = document.getElementById('pendingReportWeekField');
        const pendingReportFrom = document.getElementById('pendingReportFrom');
        const pendingReportTo = document.getElementById('pendingReportTo');
        const pendingReportMonth = document.getElementById('pendingReportMonth');
        const pendingReportMonthField = document.getElementById('pendingReportMonthField');
        const pendingReportError = document.getElementById('pendingReportError');
        printPendingItemsBtn?.addEventListener('click', function () {
            generatePendingItemsPrint?.click();
        });
        const updatePendingReportMode = function () {
            const mode = pendingReportMode?.value || 'date';
            if (pendingReportDateField) pendingReportDateField.hidden = mode !== 'date';
            if (pendingReportRangeFields) pendingReportRangeFields.hidden = mode !== 'range';
            if (pendingReportWeekField) pendingReportWeekField.hidden = mode !== 'week';
            if (pendingReportMonthField) pendingReportMonthField.hidden = mode !== 'month';
            if (pendingReportError) pendingReportError.hidden = true;
        };
        const getPendingReportRange = function () { return { from: '', to: '' }; };
        pendingReportMode?.addEventListener('change', updatePendingReportMode);
        [pendingReportDate, pendingReportFrom, pendingReportTo, pendingReportWeek, pendingReportMonth, pendingReportSection].forEach(function (field) {
            field?.addEventListener('change', function () { if (pendingReportError) pendingReportError.hidden = true; });
        });
        updatePendingReportMode();
        generatePendingItemsPrint?.addEventListener('click', function () {
            if (generatePendingItemsPrint.disabled) return;
            const range = getPendingReportRange();
            if (printPendingItemsController) printPendingItemsController.abort();
            printPendingItemsController = new AbortController();
            const section = pendingReportSection?.value || 'checklist';
            const originalLabel = generatePendingItemsPrint.textContent;
            generatePendingItemsPrint.disabled = true;
            generatePendingItemsPrint.textContent = 'Preparing…';

            fetch('purchases.php?api=pending_purchase_items', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' },
                signal: printPendingItemsController.signal,
            })
                .then(function (response) {
                    if (!response.ok) throw new Error('Unable to load pending purchase items.');
                    return response.json();
                })
                .then(function (data) {
                    if (data && data.error) throw new Error(data.error);
                    const report = buildPendingReportHtml(data || {}, section);
                    if (!window.KatungganPlainPrint) throw new Error('PDF printing is unavailable. Please reload the page and try again.');
                    window.KatungganPlainPrint({
                        title: report.title,
                        subtitle: report.subtitle,
                        period: data.period || 'All Pending Purchase Orders',
                        orientation: 'portrait',
                        showSystem: false,
                        showGenerated: false,
                        tableHtml: report.tableHtml
                    });
                    const printModal = document.getElementById('printPoModal');
                    if (printModal && typeof closeModal === 'function') closeModal(printModal);
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') return;
                    if (pendingReportError) {
                        pendingReportError.textContent = error && error.message ? error.message : 'Unable to prepare the pending purchase items report.';
                        pendingReportError.hidden = false;
                    } else {
                        showValidationNote(error && error.message ? error.message : 'Unable to prepare the pending purchase items report.');
                    }
                })
                .finally(function () {
                    generatePendingItemsPrint.disabled = false;
                    generatePendingItemsPrint.textContent = originalLabel;
                });
        });
    }

});
