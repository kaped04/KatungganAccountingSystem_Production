/**
 * Katunggan Cove Resort Management & Accounting System
 * JavaScript for Inventory Module
 */

document.addEventListener('DOMContentLoaded', function () {
    function dismissInventoryToast(toast) {
        toast.classList.add('is-hiding');
        window.setTimeout(function () { toast.remove(); }, 180);
    }

    document.querySelectorAll('[data-auto-dismiss]').forEach(function (toast) {
        toast.querySelector('.purchase-toast-close')?.addEventListener('click', function () {
            dismissInventoryToast(toast);
        });
        window.setTimeout(function () { dismissInventoryToast(toast); }, 5000);
    });

    function showInventoryToast(message) {
        const toast = document.createElement('div');
        toast.className = 'purchase-toast purchase-toast-error';
        toast.setAttribute('role', 'alert');

        const text = document.createElement('span');
        text.textContent = message;
        const closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.className = 'purchase-toast-close';
        closeButton.setAttribute('aria-label', 'Dismiss notification');
        closeButton.textContent = '×';
        closeButton.addEventListener('click', function () {
            dismissInventoryToast(toast);
        });

        toast.append(text, closeButton);
        document.body.appendChild(toast);
        window.setTimeout(function () { dismissInventoryToast(toast); }, 5000);
    }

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
    // Modal Helpers
    function openModal(modal) {
        if (!modal) return;
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeModal(modal) {
        if (!modal) return;
        if (modal.id === 'editItemModal' && editItemForm && editItemForm.dataset.submitting !== 'true' && hasUnsavedEditChanges()) {
            if (!window.confirm('You have unsaved changes. Are you sure you want to discard your edits?')) return false;
        }
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        if (modal.id === 'deleteItemModal') {
            modal.dataset.reopen = 'false';
            const deleteModalErr = document.getElementById('deleteItemModalError');
            if (deleteModalErr) {
                deleteModalErr.textContent = '';
                deleteModalErr.style.display = 'none';
            }
            const deleteBtn = document.getElementById('btnConfirmDeleteItem');
            if (deleteBtn) {
                deleteBtn.disabled = false;
                deleteBtn.textContent = 'Delete Selected';
            }
            const deleteForm = document.getElementById('deleteItemForm');
            if (deleteForm) {
                deleteForm.dataset.submitting = 'false';
            }
        }
        return true;
    }

    function escapeHtml(str) {
        if (!str && str !== 0) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    document.querySelectorAll('[data-open-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const modalId = btn.dataset.openModal;
            openModal(document.getElementById(modalId));
        });
    });

    document.querySelectorAll('[data-close-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            closeModal(btn.closest('.modal'));
        });
    });

    document.querySelectorAll('.modal').forEach(function (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal(modal);
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal.show').forEach(closeModal);
        }
    });

    // Live inventory search updates the existing table and pagination in place.
    const inventorySearch = document.getElementById('invSearch');
    const inventorySearchForm = inventorySearch?.closest('form');
    const inventoryTable = document.getElementById('inventoryTable');
    let inventorySearchTimer = null;
    let inventorySearchController = null;
    let inventorySearchRequestId = 0;
    let refreshInventoryTableRows = function () {};

    function showInventorySearchFailure(message) {
        const tableBody = inventoryTable?.querySelector('tbody');
        if (!tableBody || !inventoryTable) return;
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.className = 'empty-state';
        cell.colSpan = inventoryTable.querySelectorAll('thead th').length;
        cell.textContent = message;
        row.appendChild(cell);
        tableBody.replaceChildren(row);
        inventoryTable.querySelector('tfoot')?.remove();
        const pagination = inventoryTable.closest('.inventory-table-wrap')?.nextElementSibling;
        const info = pagination?.querySelector('.pagination-info');
        if (info) info.innerHTML = '<strong>0</strong> items';
        pagination?.querySelector('.pagination-controls')?.remove();
    }

    async function refreshInventoryTable() {
        if (!inventorySearchForm || !inventoryTable) return;
        if (inventorySearchController) inventorySearchController.abort();
        const requestId = ++inventorySearchRequestId;
        inventorySearchController = new AbortController();

        const requestUrl = new URL(inventorySearchForm.action, window.location.href);
        const params = new URLSearchParams();
        new FormData(inventorySearchForm).forEach(function (value, key) {
            params.set(key, String(value));
        });
        requestUrl.search = params.toString();

        try {
            const response = await fetch(requestUrl.toString(), {
                credentials: 'same-origin',
                signal: inventorySearchController.signal,
                headers: { 'Accept': 'text/html' },
            });
            if (!response.ok) throw new Error('Search request failed.');
            const html = await response.text();
            if (requestId !== inventorySearchRequestId) return;

            const parsedPage = new DOMParser().parseFromString(html, 'text/html');
            const nextTable = parsedPage.getElementById('inventoryTable');
            const nextBody = nextTable?.querySelector('tbody');
            const currentBody = inventoryTable.querySelector('tbody');
            if (!nextBody || !currentBody) throw new Error('Inventory results were unavailable.');

            currentBody.innerHTML = nextBody.innerHTML;
            const currentFoot = inventoryTable.querySelector('tfoot');
            const nextFoot = nextTable.querySelector('tfoot');
            if (currentFoot && nextFoot) {
                currentFoot.innerHTML = nextFoot.innerHTML;
            } else if (currentFoot) {
                currentFoot.remove();
            } else if (nextFoot) {
                inventoryTable.appendChild(document.importNode(nextFoot, true));
            }

            const currentPagination = inventoryTable.closest('.inventory-table-wrap')?.nextElementSibling;
            const nextPagination = parsedPage.querySelector('.pagination-bar');
            if (currentPagination?.classList.contains('pagination-bar') && nextPagination) {
                currentPagination.replaceWith(document.importNode(nextPagination, true));
            }

            refreshInventoryTableRows();
            window.history.replaceState(null, '', requestUrl.pathname + requestUrl.search + requestUrl.hash);
        } catch (error) {
            if (error.name === 'AbortError' || requestId !== inventorySearchRequestId) return;
            showInventorySearchFailure('Unable to load matching inventory items.');
        }
    }

    if (inventorySearch && inventorySearchForm && inventoryTable) {
        inventorySearch.addEventListener('input', function () {
            clearTimeout(inventorySearchTimer);
            if (inventorySearchController) inventorySearchController.abort();
            inventorySearchRequestId++;
            inventorySearchTimer = window.setTimeout(function () {
                if (inventorySearchForm.elements.page) inventorySearchForm.elements.page.value = '1';
                refreshInventoryTable();
            }, 220);
        });

        inventorySearchForm.addEventListener('submit', function (event) {
            event.preventDefault();
            clearTimeout(inventorySearchTimer);
            if (inventorySearchForm.elements.page) inventorySearchForm.elements.page.value = '1';
            refreshInventoryTable();
        });
    }
    function formatMoney(amount) {
        if (amount === null || amount === undefined || amount === '') return '—';
        return '₱' + Number(amount || 0).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function formatQty(qty, unit = '') {
        const val = Number(qty || 0);
        const formatted = Math.floor(val) === val ? val.toString() : val.toFixed(3);
        return unit ? formatted + ' ' + unit : formatted;
    }

    // =========================================================================
    // UNIT DROPDOWN 'OTHER' TOGGLE (Section 4)
    // =========================================================================
    function setupUnitToggle(selectId, wrapId, inputId) {
        const select = document.getElementById(selectId);
        const wrap = document.getElementById(wrapId);
        const input = document.getElementById(inputId);
        if (!select || !wrap) return;

        function check() {
            if (select.value === 'other') {
                wrap.style.display = 'block';
                if (input) input.required = true;
            } else {
                wrap.style.display = 'none';
                if (input) {
                    input.required = false;
                    input.value = '';
                }
            }
        }

        select.addEventListener('change', check);
        check();
    }

    setupUnitToggle('newProdUnit', 'newCustomUnitWrap', 'newCustomUnit');
    setupUnitToggle('editProdUnit', 'editCustomUnitWrap', 'editCustomUnit');

    // =========================================================================
    // ADD ITEM MODAL & LIVE DUPLICATE WARNING (Section 3.1)
    // =========================================================================
    const openAddItemBtn = document.getElementById('openAddItemModal');
    const addItemModal = document.getElementById('addItemModal');
    const newProdName = document.getElementById('newProdName');
    const addDuplicateWarning = document.getElementById('addDuplicateWarning');
    let duplicateTimer = null;

    openAddItemBtn?.addEventListener('click', function () {
        const form = addItemModal?.querySelector('form');
        if (form) form.reset();
        const unitSel = document.getElementById('newProdUnit');
        if (unitSel) unitSel.selectedIndex = 0;
        const customUnitWrap = document.getElementById('newCustomUnitWrap');
        if (customUnitWrap) customUnitWrap.style.display = 'none';
        const customUnit = document.getElementById('newCustomUnit');
        if (customUnit) {
            customUnit.required = false;
            customUnit.value = '';
        }
        const minStock = document.getElementById('newProdMinStock');
        if (minStock) minStock.value = '0';
        const initQty = document.getElementById('newProdInitQty');
        if (initQty) initQty.value = '0';
        if (addDuplicateWarning) {
            addDuplicateWarning.style.display = 'none';
            addDuplicateWarning.innerHTML = '';
        }
        openModal(addItemModal);
    });

    newProdName?.addEventListener('input', function () {
        clearTimeout(duplicateTimer);
        const query = this.value.trim();
        if (query.length < 2) {
            if (addDuplicateWarning) addDuplicateWarning.style.display = 'none';
            return;
        }

        duplicateTimer = setTimeout(function () {
            fetch('inventory.php?api=check_duplicate&name=' + encodeURIComponent(query))
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (!addDuplicateWarning) return;

                    const matches = [];
                    if (data.exact) matches.push(data.exact);
                    (data.similar || []).forEach(function (item) { matches.push(item); });
                    addDuplicateWarning.replaceChildren();
                    if (!matches.length) {
                        addDuplicateWarning.style.display = 'none';
                        return;
                    }
                    addDuplicateWarning.style.display = 'block';
                    matches.forEach(function (item) {
                        const option = document.createElement('div');
                        option.className = 'catalog-match-option';
                        option.setAttribute('role', 'option');
                        const name = document.createElement('strong');
                        name.textContent = item.name;
                        const details = document.createElement('span');
                        details.textContent = [item.category, item.unit].filter(Boolean).join(' • ');
                        option.append(name, details);
                        addDuplicateWarning.appendChild(option);
                    });
                })
                .catch(function () {});
        }, 300);
    });

    // =========================================================================
    // EDIT ITEM MODAL
    // =========================================================================
    const editItemModal = document.getElementById('editItemModal');
    const editItemId = document.getElementById('editItemId');
    const editProdName = document.getElementById('editProdName');
    const editProdSku = document.getElementById('editProdSku');
    const editProdCategory = document.getElementById('editProdCategory');
    const editProdUnit = document.getElementById('editProdUnit');
    const editCustomUnitWrap = document.getElementById('editCustomUnitWrap');
    const editCustomUnit = document.getElementById('editCustomUnit');
    const editProdMinStock = document.getElementById('editProdMinStock');
    const editProdActive = document.getElementById('editProdActive');
    const editProdRemarks = document.getElementById('editProdRemarks');
    const editUnitWarning = document.getElementById('editUnitWarning');
    const editSelectedItemButton = document.getElementById('btnEditSelectedItem');
    const deleteSelectedItemButton = document.getElementById('btnDeleteSelectedItem');
    const cancelSelectedItemsButton = document.getElementById('btnCancelSelectedItems');
    const selectionFeedback = document.getElementById('inventorySelectionFeedback');
    const inventoryTableToolbar = document.getElementById('inventoryTableToolbar');
    const selectVisibleItems = document.getElementById('selectVisibleInventoryItems');
    let inventoryRowCheckboxes = [];
    const editItemForm = document.getElementById('editItemForm');
    const editItemSubmitButton = document.getElementById('btnSubmitEditItem');
    const deleteItemModal = document.getElementById('deleteItemModal');
    const deleteItemId = document.getElementById('deleteItemId');
    const deleteItemCode = document.getElementById('deleteItemCode');
    const deleteItemName = document.getElementById('deleteItemName');
    const deleteItemNameDisplay = document.getElementById('deleteItemNameDisplay');
    const deleteItemCountDisplay = document.getElementById('deleteItemCountDisplay');
    const deleteItemIdsContainer = document.getElementById('deleteItemIds');
    const deleteItemForm = document.getElementById('deleteItemForm');
    const deleteItemSubmitButton = document.getElementById('btnConfirmDeleteItem');
    const deleteItemModalError = document.getElementById('deleteItemModalError');

    function getEditFormSnapshot() {
        if (!editItemForm) return '';
        const values = Array.from(editItemForm.elements)
            .filter(function (control) {
                return control.name && control.type !== 'hidden' && !['submit', 'button', 'reset'].includes(control.type);
            })
            .map(function (control) {
                return [control.name, control.type === 'checkbox' || control.type === 'radio' ? control.checked : control.value];
            });
        return JSON.stringify(values);
    }

    function setEditFormBaseline() {
        if (editItemForm) editItemForm.dataset.editBaseline = getEditFormSnapshot();
    }

    function hasUnsavedEditChanges() {
        if (!editItemForm || !editItemForm.dataset.editBaseline) return false;
        return editItemForm.dataset.editBaseline !== getEditFormSnapshot();
    }

    setEditFormBaseline();

    function clearDeleteModalError() {
        if (deleteItemModalError) {
            deleteItemModalError.textContent = '';
            deleteItemModalError.style.display = 'none';
        }
    }

    function selectedInventoryCheckboxes() {
        return inventoryRowCheckboxes.filter(function (checkbox) { return checkbox.checked; });
    }

    function renderDeleteItemSummary(items, totalCount) {
        const count = Number.isInteger(totalCount) ? totalCount : items.length;
        if (deleteItemCountDisplay) {
            deleteItemCountDisplay.textContent = count + (count === 1 ? ' item selected' : ' items selected');
        }
        if (!deleteItemNameDisplay) return;

        deleteItemNameDisplay.replaceChildren();
        items.forEach(function (item) {
            const name = document.createElement('li');
            name.textContent = item.name || item.code || 'Unnamed inventory item';
            deleteItemNameDisplay.appendChild(name);
        });
        if (items.length < count) {
            const note = document.createElement('li');
            note.className = 'delete-item-list-note';
            note.textContent = items.length > 0
                ? 'Showing ' + items.length + ' of ' + count + ' selected items.'
                : 'Selected item names are unavailable in the current list.';
            deleteItemNameDisplay.appendChild(note);
        }
    }

    function updateInventorySelection() {
        const selected = selectedInventoryCheckboxes();
        const hasSingleSelection = selected.length === 1;
        if (inventoryTableToolbar) inventoryTableToolbar.hidden = selected.length === 0;
        if (editSelectedItemButton) {
            editSelectedItemButton.hidden = !hasSingleSelection;
            editSelectedItemButton.disabled = !hasSingleSelection;
        }
        if (deleteSelectedItemButton) {
            deleteSelectedItemButton.hidden = selected.length === 0;
            deleteSelectedItemButton.disabled = selected.length === 0 || selected.length > 500;
        }
        if (cancelSelectedItemsButton) {
            cancelSelectedItemsButton.hidden = selected.length === 0;
            cancelSelectedItemsButton.disabled = selected.length === 0;
        }
        if (selectionFeedback) {
            if (selected.length === 1) selectionFeedback.textContent = '1 item selected.';
            else if (selected.length > 1) selectionFeedback.textContent = selected.length + ' items selected.';
            else selectionFeedback.textContent = '';
        }

        inventoryRowCheckboxes.forEach(function (checkbox) {
            const row = checkbox.closest('.inventory-item-row');
            row?.classList.toggle('inventory-row-selected', checkbox.checked);
        });

        if (selectVisibleItems) {
            const selectedCount = selected.length;
            selectVisibleItems.checked = inventoryRowCheckboxes.length > 0 && selectedCount === inventoryRowCheckboxes.length;
            selectVisibleItems.indeterminate = selectedCount > 0 && selectedCount < inventoryRowCheckboxes.length;
        }
    }

    function bindInventoryCheckboxes() {
        inventoryRowCheckboxes = Array.from(document.querySelectorAll('.inventory-row-select'));
        inventoryRowCheckboxes.forEach(function (checkbox) {
            checkbox.addEventListener('change', updateInventorySelection);
        });
        updateInventorySelection();
    }

    selectVisibleItems?.addEventListener('change', function () {
        inventoryRowCheckboxes.forEach(function (checkbox) { checkbox.checked = selectVisibleItems.checked; });
        updateInventorySelection();
    });

    cancelSelectedItemsButton?.addEventListener('click', function () {
        inventoryRowCheckboxes.forEach(function (checkbox) { checkbox.checked = false; });
        if (selectVisibleItems) {
            selectVisibleItems.checked = false;
            selectVisibleItems.indeterminate = false;
        }
        updateInventorySelection();
    });

    function loadEditItem(itemId) {
        return fetch('inventory.php?api=get_item&id=' + encodeURIComponent(itemId))
            .then(function (res) {
                if (!res.ok) throw new Error('Failed to load item details.');
                return res.json();
            })
            .then(function (data) {
                if (data.error || !data.item) throw new Error(data.error || 'Failed to load item details.');
                const it = data.item;

                editItemId.value = it.id;
                editProdName.value = it.name;
                editProdSku.value = it.item_code || '';
                editProdCategory.value = it.category || '';
                editProdMinStock.value = parseFloat(it.reorder_level || 0);
                editProdActive.value = it.active ? '1' : '0';
                editProdRemarks.value = it.remarks || '';

                const hasStandardUnit = Array.from(editProdUnit.options).some(function (option) {
                    return option.value === it.unit && option.value !== 'other';
                });
                if (hasStandardUnit) {
                    editProdUnit.value = it.unit;
                    editCustomUnitWrap.style.display = 'none';
                    editCustomUnit.required = false;
                    editCustomUnit.value = '';
                } else {
                    editProdUnit.value = 'other';
                    editCustomUnitWrap.style.display = 'block';
                    editCustomUnit.required = true;
                    editCustomUnit.value = it.unit;
                }

                editUnitWarning.style.display = it.movement_count > 0 ? 'block' : 'none';
                editItemForm.dataset.submitting = 'false';
                setEditFormBaseline();
                openModal(editItemModal);
            });
    }

    editSelectedItemButton?.addEventListener('click', function () {
        const selected = selectedInventoryCheckboxes();
        if (selected.length !== 1) {
            updateInventorySelection();
            return;
        }

        const checkbox = selected[0];
        const row = checkbox.closest('.inventory-item-row');
        const itemId = checkbox.value;
        if (!/^[1-9][0-9]*$/.test(itemId) || !row || row.dataset.itemId !== itemId) {
            showInventoryToast('The selected inventory item is no longer available. Refresh the list and select it again.');
            return;
        }

        editSelectedItemButton.disabled = true;
        editSelectedItemButton.textContent = 'Loading…';
        loadEditItem(itemId).catch(function (error) {
            showInventoryToast(error.message || 'Error connecting to server.');
        }).finally(function () {
            editSelectedItemButton.textContent = 'Edit Item';
            updateInventorySelection();
        });
    });

    deleteSelectedItemButton?.addEventListener('click', function () {
        const selected = selectedInventoryCheckboxes();
        if (selected.length === 0 || selected.length > 500) {
            updateInventorySelection();
            return;
        }

        const selectedItems = [];
        for (const checkbox of selected) {
            const row = checkbox.closest('.inventory-item-row');
            const itemId = checkbox.value;
            if (!/^[1-9][0-9]*$/.test(itemId) || !row || row.dataset.itemId !== itemId) {
                showInventoryToast('A selected inventory item is no longer available. Refresh the list and select it again.');
                return;
            }
            selectedItems.push({
                id: itemId,
                code: row.dataset.itemCode || '',
                name: row.dataset.itemName || ''
            });
        }

        deleteItemId.value = selectedItems.length === 1 ? selectedItems[0].id : '';
        deleteItemCode.value = selectedItems.length === 1 ? selectedItems[0].code : '';
        deleteItemName.value = selectedItems.length === 1 ? selectedItems[0].name : '';
        deleteItemIdsContainer.replaceChildren();
        selectedItems.forEach(function (item) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'item_ids[]';
            input.value = item.id;
            deleteItemIdsContainer.appendChild(input);
        });
        renderDeleteItemSummary(selectedItems, selectedItems.length);
        deleteItemSubmitButton.disabled = false;
        deleteItemSubmitButton.textContent = 'Delete Selected';
        deleteItemForm.dataset.submitting = 'false';
        clearDeleteModalError();
        openModal(deleteItemModal);
    });

    if (editItemModal?.dataset.reopen === 'true') {
        const selectedId = editItemId.value;
        openModal(editItemModal);
        if (/^[1-9][0-9]*$/.test(selectedId)) {
            fetch('inventory.php?api=get_item&id=' + encodeURIComponent(selectedId))
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (data.item && data.item.movement_count > 0) editUnitWarning.style.display = 'block';
                })
                .catch(function () {});
        }
    }

    if (deleteItemModal?.dataset.reopen === 'true') {
        const restoredItems = selectedInventoryCheckboxes().map(function (checkbox) {
            const row = checkbox.closest('.inventory-item-row');
            return {
                code: row?.dataset.itemCode || '',
                name: row?.dataset.itemName || ''
            };
        });
        const restoredCount = deleteItemIdsContainer?.querySelectorAll('input[name="item_ids[]"]').length || restoredItems.length;
        renderDeleteItemSummary(restoredItems, restoredCount);
        openModal(deleteItemModal);
    }
    const importInventoryModal = document.getElementById('importInventoryModal');
    if (importInventoryModal?.dataset.reopen === 'true') openModal(importInventoryModal);
    const importPreviewModal = document.getElementById('importPreviewModal');
    if (importPreviewModal?.dataset.reopen === 'true') openModal(importPreviewModal);

    editItemForm?.addEventListener('submit', function (event) {
        if (editItemForm.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        editItemForm.dataset.submitting = 'true';
        if (editItemSubmitButton) {
            editItemSubmitButton.disabled = true;
            editItemSubmitButton.textContent = 'Saving…';
        }
    });

    deleteItemForm?.addEventListener('submit', function (event) {
        event.preventDefault();

        if (deleteItemForm.dataset.submitting === 'true') {
            return;
        }
        const selectedIds = deleteItemIdsContainer?.querySelectorAll('input[name="item_ids[]"]') || [];
        if (selectedIds.length === 0 || selectedIds.length > 500) {
            if (deleteItemModalError) {
                deleteItemModalError.textContent = 'Select between 1 and 500 inventory items.';
                deleteItemModalError.style.display = 'block';
            }
            return;
        }

        deleteItemForm.dataset.submitting = 'true';
        if (deleteItemSubmitButton) {
            deleteItemSubmitButton.disabled = true;
            deleteItemSubmitButton.textContent = 'Deleting…';
        }
        clearDeleteModalError();

        const formData = new FormData(deleteItemForm);

        fetch('inventory.php', {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        })
        .then(function (res) {
            return res.text().then(function (text) {
                let data = null;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    // response is not JSON
                }
                if (!res.ok) {
                    const err = (data && data.error) ? data.error : (text && text.length < 300 ? text : 'Server error (' + res.status + ')');
                    throw new Error(err);
                }
                if (!data || !data.success) {
                    throw new Error((data && data.error) || 'Failed to delete inventory item.');
                }
                return data;
            });
        })
        .then(function () {
            // Deletion successful: close modal and reload page to reflect deletion and flash message
            closeModal(deleteItemModal);
            deleteItemForm.dataset.submitting = 'false';
            window.location.reload();
        })
        .catch(function (error) {
            // Deletion failed: keep modal open and display error inside the modal above the buttons
            deleteItemForm.dataset.submitting = 'false';
            if (deleteItemSubmitButton) {
                deleteItemSubmitButton.disabled = false;
                deleteItemSubmitButton.textContent = 'Delete Selected';
            }
            if (deleteItemModalError) {
                deleteItemModalError.textContent = error.message || 'Failed to delete inventory item.';
                deleteItemModalError.style.display = 'block';
            }
        });
    });

    // =========================================================================
    // MANUAL STOCK OUT
    // =========================================================================
    const stockOutModal = document.getElementById('stockOutModal');
    const stockOutForm = document.getElementById('stockOutForm');
    const outItemId = document.getElementById('outItemId');
    const outItemDisplayName = document.getElementById('outItemDisplayName');
    const outItemCurrentStock = document.getElementById('outItemCurrentStock');
    const outQty = document.getElementById('outQty');
    const outStockWarning = document.getElementById('outStockWarning');
    const outStockWarningMsg = document.getElementById('outStockWarningMsg');
    const outSubmitBtn = document.getElementById('outSubmitBtn');

    let currentOutAvail = 0;
    let currentOutUnit = '';

    function validateStockOut() {
        if (!outQty || !outStockWarning || !outStockWarningMsg) return true;

        const valStr = outQty.value.trim();
        const entered = parseFloat(valStr);

        // Case 1: Item has 0 or no on-hand stock available
        if (currentOutAvail <= 0.0001) {
            outStockWarning.style.display = 'flex';
            outStockWarningMsg.innerHTML = 'This item currently has <strong>0 on-hand stock</strong>. You cannot deduct stock until more inventory is received or stocked in.';
            if (outSubmitBtn) {
                outSubmitBtn.disabled = true;
                outSubmitBtn.style.opacity = '0.5';
                outSubmitBtn.style.cursor = 'not-allowed';
            }
            outQty.classList.add('input-error');
            return false;
        }

        // Case 2: Quantity exceeds available stock
        if (valStr !== '' && entered > currentOutAvail) {
            outStockWarning.style.display = 'flex';
            outStockWarningMsg.innerHTML = 'Cannot deduct <strong>' + formatQty(entered, currentOutUnit) + '</strong>. Only <strong>' + formatQty(currentOutAvail, currentOutUnit) + '</strong> is available in stock. Negative stock balance is not allowed.';
            if (outSubmitBtn) {
                outSubmitBtn.disabled = true;
                outSubmitBtn.style.opacity = '0.5';
                outSubmitBtn.style.cursor = 'not-allowed';
            }
            outQty.classList.add('input-error');
            outStockWarning.classList.remove('shake');
            void outStockWarning.offsetWidth; // trigger reflow
            outStockWarning.classList.add('shake');
            return false;
        }

        // Case 3: Negative or zero entered
        if (valStr !== '' && (isNaN(entered) || entered <= 0)) {
            outStockWarning.style.display = 'flex';
            outStockWarningMsg.innerHTML = 'Quantity to deduct must be <strong>greater than zero</strong>. Negative values are not allowed.';
            if (outSubmitBtn) {
                outSubmitBtn.disabled = true;
                outSubmitBtn.style.opacity = '0.5';
                outSubmitBtn.style.cursor = 'not-allowed';
            }
            outQty.classList.add('input-error');
            return false;
        }

        // Valid state
        outStockWarning.style.display = 'none';
        if (outSubmitBtn) {
            outSubmitBtn.disabled = false;
            outSubmitBtn.style.opacity = '1';
            outSubmitBtn.style.cursor = 'pointer';
        }
        outQty.classList.remove('input-error');
        return true;
    }

    if (outQty) {
        // Prevent typing negative sign or invalid keys
        outQty.addEventListener('keydown', function (e) {
            if (e.key === '-' || e.key === '+' || e.key === 'e' || e.key === 'E') {
                e.preventDefault();
            }
        });

        outQty.addEventListener('input', function () {
            if (this.value.includes('-')) {
                this.value = this.value.replace(/-/g, '');
            }
            validateStockOut();
        });
    }

    if (stockOutForm) {
        stockOutForm.addEventListener('submit', function (e) {
            const entered = parseFloat(outQty ? outQty.value : '0') || 0;
            if (currentOutAvail <= 0.0001 || entered <= 0 || entered > currentOutAvail) {
                e.preventDefault();
                validateStockOut();
                if (outStockWarning) {
                    outStockWarning.classList.remove('shake');
                    void outStockWarning.offsetWidth;
                    outStockWarning.classList.add('shake');
                }
                if (outQty) outQty.focus();
                return false;
            }
            const submitBtn = stockOutForm.querySelector('button[type="submit"]');
            if (submitBtn) {
                if (submitBtn.disabled) {
                    e.preventDefault();
                    return false;
                }
                submitBtn.disabled = true;
                submitBtn.textContent = 'Recording Stock Out...';
            }
        });
    }

    function bindQuickOutButtons() {
        document.querySelectorAll('.quick-out-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                currentOutAvail = parseFloat(btn.dataset.stock) || 0;
                currentOutUnit = btn.dataset.unit || '';
                outItemId.value = btn.dataset.itemId;
                outItemDisplayName.textContent = btn.dataset.itemName;
                outItemCurrentStock.textContent = formatQty(currentOutAvail, currentOutUnit);
                if (outQty) {
                    outQty.value = '';
                    outQty.max = Math.max(0, currentOutAvail);
                    outQty.classList.remove('input-error');
                }
                validateStockOut();
                openModal(stockOutModal);
            });
        });
    }

    // =========================================================================
    // ITEM PURCHASE & MOVEMENT HISTORY MODAL (Dual-Tab)
    // =========================================================================
    const itemHistoryModal = document.getElementById('itemHistoryModal');
    const itemHistoryBody = document.getElementById('itemHistoryBody');

    function formatDateTime12h(dateStr) {
        if (!dateStr) return '—';
        const d = new Date(String(dateStr).replace(/-/g, '/'));
        if (isNaN(d.getTime())) return dateStr;
        const month = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        const year = d.getFullYear();
        let hours = d.getHours();
        const minutes = String(d.getMinutes()).padStart(2, '0');
        const ampm = hours >= 12 ? 'PM' : 'AM';
        hours = hours % 12 || 12;
        return `${month}-${day}-${year}, ${hours}:${minutes} ${ampm}`;
    }

    // Toggle custom department for Stock Out
    const outDepartment = document.getElementById('outDepartment');
    const outCustomDeptWrap = document.getElementById('outCustomDeptWrap');
    const outCustomDept = document.getElementById('outCustomDept');
    outDepartment?.addEventListener('change', function () {
        if (this.value === 'Others') {
            if (outCustomDeptWrap) outCustomDeptWrap.style.display = 'block';
            if (outCustomDept) outCustomDept.required = true;
        } else {
            if (outCustomDeptWrap) outCustomDeptWrap.style.display = 'none';
            if (outCustomDept) { outCustomDept.required = false; outCustomDept.value = ''; }
        }
    });

    // Make inventory item name and table rows clickable to open Price & Movement History
    function openItemHistory(itemId) {
        if (!itemId || !itemHistoryModal) return;

        itemHistoryBody.innerHTML = '<div class="ih-loading-skeleton"><div class="ih-spinner"></div><div style="font-size: 14px; font-weight: 600; color: #475569;">Loading historical logs...</div></div>';
        openModal(itemHistoryModal);

        fetch('inventory.php?api=get_item_history&id=' + encodeURIComponent(itemId))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.error) {
                    itemHistoryBody.innerHTML = '<div class="empty-state" style="color: #b91c1c; font-weight: 600;">' + data.error + '</div>';
                    return;
                }

                const item = data.item;
                const purchases = data.purchases || [];
                const movements = data.movements || [];

                const curStock = parseFloat(item.current_stock) || 0;
                const reorder = parseFloat(item.reorder_level) || 0;
                let stockBadge = '<span class="status-pill status-approved">In Stock</span>';
                if (curStock <= 0.0001) {
                    stockBadge = '<span class="status-pill status-cancelled">Out of Stock</span>';
                } else if (curStock <= reorder) {
                    stockBadge = '<span class="status-pill status-draft" style="background:#fef3c7; color:#92400e;">Low Stock</span>';
                }

                let latestCostDisplay = '—';
                let latestSupplierDisplay = 'No purchase records';
                if (purchases.length > 0) {
                    const latest = purchases[0];
                    if (latest.unit_cost !== null && latest.unit_cost !== undefined && latest.unit_cost !== '') {
                        latestCostDisplay = formatMoney(latest.unit_cost);
                    } else {
                        latestCostDisplay = '<span style="color:#64748b; font-size:13px; font-weight:500;">Not priced</span>';
                    }
                    latestSupplierDisplay = (latest.supplier_name || 'Store / Market') + ' · ' + formatDateTime12h(latest.receipt_date || '');
                }

                let html = '';

                // Header Hero Card
                html += '<div class="ih-hero-card">';
                html += '  <div class="ih-hero-main">';
                html += '    <div class="ih-hero-tags">';
                html += '      <span class="ih-cat-badge">' + (item.category || 'General') + '</span>';
                html += '      <span class="ih-unit-badge">Unit: <strong>' + (item.unit || 'pcs') + '</strong></span>';
                html += '    </div>';
                html += '    <h3 class="ih-product-title">' + item.name + '</h3>';
                html += '  </div>';
                html += '  <div class="ih-hero-metrics">';
                html += '    <div class="ih-metric-item">';
                html += '      <div class="ih-metric-label">Current Stock Balance</div>';
                html += '      <div class="ih-metric-value" style="color: #065f46; font-size: 17px;">' + formatQty(item.current_stock, item.unit) + ' ' + stockBadge + '</div>';
                html += '    </div>';
                html += '    <div class="ih-metric-item">';
                html += '      <div class="ih-metric-label">Min. Reorder Level</div>';
                html += '      <div class="ih-metric-value" style="color: #b45309;">' + formatQty(item.reorder_level, item.unit) + '</div>';
                html += '    </div>';
                html += '  </div>';
                html += '</div>';

                // Segmented Tabs Bar
                html += '<div class="ih-tabs-bar">';
                html += '  <button type="button" class="ih-tab-btn tab-btn active" data-tab="tabPurchases">';
                html += '    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>';
                html += '    <span>Purchase Price History</span>';
                html += '    <span class="ih-tab-count">' + purchases.length + '</span>';
                html += '  </button>';
                html += '  <button type="button" class="ih-tab-btn tab-btn" data-tab="tabMovements">';
                html += '    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 21h5v-5"/></svg>';
                html += '    <span>Stock Movement Logs</span>';
                html += '    <span class="ih-tab-count">' + movements.length + '</span>';
                html += '  </button>';
                html += '</div>';

                // Tab 1: Purchase History Tab
                html += '<div class="tab-pane active" id="tabPurchases">';
                if (purchases.length === 0) {
                    html += '<div class="ih-empty-state">';
                    html += '  <div class="ih-empty-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></div>';
                    html += '  <h4>No Purchase Receipts Recorded</h4>';
                    html += '  <p>When physical purchase orders for this item are delivered and received, their total costs and supplier information will be logged here.</p>';
                    html += '</div>';
                } else {
                    html += '<div class="table-wrap"><table class="data-table ih-table"><thead><tr>';
                    html += '<th>Date Received</th><th>Supplier / Vendor</th><th class="numeric">Qty Received</th><th class="numeric">Total Cost</th><th>Received By</th>';
                    html += '</tr></thead><tbody>';

                    purchases.forEach(function (p) {
                        const rawTotal = (p.total_cost !== null && p.total_cost !== undefined && p.total_cost !== '')
                            ? p.total_cost
                            : ((p.line_total !== null && p.line_total !== undefined && p.line_total !== '')
                                ? p.line_total
                                : (p.unit_cost !== null && p.unit_cost !== undefined && p.unit_cost !== '' ? (parseFloat(p.quantity_received) * parseFloat(p.unit_cost)) : null));

                        const totalDisplay = (rawTotal !== null && rawTotal !== undefined && rawTotal !== '')
                            ? '<strong style="color: #065f46; font-size: 13.5px;">' + formatMoney(rawTotal) + '</strong>'
                            : '<span class="muted-text" style="font-size: 11.5px; font-style: italic;">Not priced</span>';

                        html += '<tr>';
                        html += '<td><span style="font-weight: 600; color: #1e293b;">' + formatDateTime12h(p.receipt_date) + '</span></td>';
                        html += '<td><strong style="color: var(--primary);">' + escapeHtml(p.supplier_name) + '</strong></td>';
                        html += '<td class="numeric"><strong>' + formatQty(p.quantity_received) + '</strong></td>';
                        html += '<td class="numeric">' + totalDisplay + '</td>';
                        html += '<td><span style="color: #475569; font-size: 12px;">' + escapeHtml(p.received_by || '—') + '</span></td>';
                        html += '</tr>';
                    });

                    html += '</tbody></table></div>';
                }
                html += '</div>';

                // Tab 2: Stock Movement Logs
                html += '<div class="tab-pane" id="tabMovements">';
                if (movements.length === 0) {
                    html += '<div class="ih-empty-state">';
                    html += '  <div class="ih-empty-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 21h5v-5"/></svg></div>';
                    html += '  <h4>No Stock Movements Recorded</h4>';
                    html += '  <p>Manual stock adjustments, inventory receipts, and station consumptions for this item will be logged here.</p>';
                    html += '</div>';
                } else {
                    html += '<div class="table-wrap"><table class="data-table ih-table"><thead><tr>';
                    html += '<th>Date &amp; Time</th><th>Movement Type</th><th class="numeric">Quantity</th><th class="numeric">Resulting Balance</th><th>Recorded By</th>';
                    html += '</tr></thead><tbody>';

                    movements.forEach(function (m) {
                        const isPositive = Number(m.quantity_added) > 0;
                        const qtyVal = isPositive ? m.quantity_added : (m.quantity_removed || m.quantity_deducted);
                        const qtyText = isPositive 
                            ? '<span style="color: #166534; font-weight: 700;">+' + formatQty(qtyVal) + '</span>' 
                            : '<span style="color: #b91c1c; font-weight: 700;">-' + formatQty(qtyVal) + '</span>';

                        let typeBadge = 'status-draft';
                        let typeName = m.movement_type;
                        if (m.movement_type === 'purchase_received' || m.movement_type === 'Purchase Receipt') {
                            typeBadge = 'status-fully-received';
                            typeName = 'Purchase Received';
                        } else if (m.movement_type === 'Stock In' || m.movement_type === 'Opening Stock' || m.movement_type === 'Positive Adjustment') {
                            typeBadge = 'status-approved';
                        } else if (m.movement_type === 'stock_out' || m.movement_type === 'Stock Out' || m.movement_type === 'Negative Adjustment') {
                            typeBadge = 'status-rejected';
                            if (m.movement_type === 'stock_out') typeName = 'Stock Out';
                        } else if (m.movement_type === 'Reversal') {
                            typeBadge = 'status-warning';
                        }

                        const balDisplay = (m.resulting_balance !== null && m.resulting_balance !== undefined)
                            ? '<span style="font-weight: 600; color: #0f172a;">' + formatQty(m.resulting_balance) + '</span>'
                            : '<span class="muted-text">—</span>';

                        html += '<tr>';
                        html += '<td><span style="font-size: 12px; color: #334155;">' + formatDateTime12h(m.movement_date) + '</span></td>';
                        html += '<td><span class="status-pill ' + typeBadge + '">' + typeName + '</span></td>';
                        html += '<td class="numeric">' + qtyText + '</td>';
                        html += '<td class="numeric">' + balDisplay + '</td>';
                        html += '<td><span style="font-size: 12px; color: #475569;">' + (m.created_by || '—') + '</span></td>';
                        html += '</tr>';
                    });

                    html += '</tbody></table></div>';
                }
                html += '</div>';

                itemHistoryBody.innerHTML = html;

                // Tab switching
                itemHistoryBody.querySelectorAll('.tab-btn').forEach(function (tb) {
                    tb.addEventListener('click', function () {
                        itemHistoryBody.querySelectorAll('.tab-btn').forEach(function (b) { b.classList.remove('active'); });
                        itemHistoryBody.querySelectorAll('.tab-pane').forEach(function (p) { p.classList.remove('active'); });
                        tb.classList.add('active');
                        const target = itemHistoryBody.querySelector('#' + tb.dataset.tab);
                        if (target) target.classList.add('active');
                    });
                });
            })
            .catch(function () {
                itemHistoryBody.innerHTML = '<div class="empty-state" style="color: #b91c1c; font-weight: 600;">Failed to load item price history.</div>';
            });
    }

    function bindInventoryHistoryButtons() {
        document.querySelectorAll('.open-history-btn').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                const row = btn.closest('.inventory-item-row');
                if (row?.dataset.editable === 'true') {
                    loadEditItem(btn.dataset.itemId).catch(function (error) {
                        showInventoryToast(error.message || 'Unable to load this inventory item.');
                    });
                } else {
                    openItemHistory(btn.dataset.itemId);
                }
            });
        });
    }

    // Keep the item-name history control intact while making the rest of each row editable.
    function bindInventoryClickableRows() {
        document.querySelectorAll('.inventory-item-row').forEach(function (row) {
            row.addEventListener('click', function (event) {
                if (event.target.closest('button, a, input, select, textarea, label, [role="button"]')) return;
                const itemId = row.dataset.itemId;
                if (!itemId) return;
                if (row.dataset.editable !== 'true') {
                    openItemHistory(itemId);
                    return;
                }
                loadEditItem(itemId).catch(function (error) {
                    showInventoryToast(error.message || 'Unable to load this inventory item.');
                });
            });
        });
    }

    refreshInventoryTableRows = function () {
        bindInventoryCheckboxes();
        bindQuickOutButtons();
        bindInventoryHistoryButtons();
        bindInventoryClickableRows();
    };
    refreshInventoryTableRows();

    // =========================================================================
    // INVENTORY REPORTS & AUDIT COUNT SHEET
    // =========================================================================
    const btnGenInvReport = document.getElementById('btnGenInvReport');
    const btnInvReportExportMenu = document.getElementById('btnInvReportExportMenu');
    const invReportExportMenu = document.getElementById('invReportExportMenu');
    const btnInvReportPdf = document.getElementById('btnInvReportPdf');
    const btnInvReportExcel = document.getElementById('btnInvReportExcel');
    const repCat = document.getElementById('repCat');
    const repStat = document.getElementById('repStat');
    const invReportBody = document.getElementById('invReportBody');
    let invRows = [];
    let generatedInvFilters = null;
    let invReportRequestSequence = 0;

    function getInvReportFilters() {
        return { category: repCat?.value || '', status: repStat?.value || '' };
    }

    function isInvReportCurrent() {
        const filters = getInvReportFilters();
        return generatedInvFilters && generatedInvFilters.category === filters.category && generatedInvFilters.status === filters.status;
    }

    function closeInvReportExportMenu() {
        if (!invReportExportMenu || !btnInvReportExportMenu) return;
        invReportExportMenu.hidden = true;
        btnInvReportExportMenu.setAttribute('aria-expanded', 'false');
    }

    function setInvReportExportAvailability(available) {
        const enabled = Boolean(available && invRows.length > 0 && isInvReportCurrent());
        if (btnInvReportExportMenu) btnInvReportExportMenu.disabled = !enabled;
        if (btnInvReportPdf) btnInvReportPdf.disabled = !enabled;
        if (btnInvReportExcel) btnInvReportExcel.disabled = !enabled;
        if (!enabled) closeInvReportExportMenu();
    }

    function requireCurrentInvReport() {
        if (isInvReportCurrent() && invRows.length > 0) return true;
        showInventoryToast('Please click Generate to prepare the current report before exporting or printing.');
        return false;
    }

    setInvReportExportAvailability(false);

    btnGenInvReport?.addEventListener('click', function () {
        const filters = getInvReportFilters();
        const requestSequence = ++invReportRequestSequence;
        generatedInvFilters = null;
        invRows = [];
        setInvReportExportAvailability(false);
        btnGenInvReport.disabled = true;
        const originalLabel = btnGenInvReport.textContent;
        btnGenInvReport.textContent = 'Generating...';
        invReportBody.innerHTML = '<tr><td colspan="8" class="empty-state">Loading stock count sheet...</td></tr>';

        fetch('inventory.php?api=get_report&category=' + encodeURIComponent(filters.category) + '&status=' + encodeURIComponent(filters.status))
            .then(function (res) {
                if (!res.ok) throw new Error('Unable to generate the inventory report.');
                return res.json();
            })
            .then(function (data) {
                if (requestSequence !== invReportRequestSequence) return;
                if (data && data.error) throw new Error(data.error);
                invRows = data.rows || [];
                if (invRows.length === 0) {
                    invReportBody.innerHTML = '<tr><td colspan="8" class="empty-state">No items match the filter criteria.</td></tr>';
                    return;
                }

                let html = '';
                invRows.forEach(function (r) {
                    const costVal = (r.last_purchased_cost !== null && r.last_purchased_cost !== undefined && r.last_purchased_cost !== '')
                        ? formatMoney(r.last_purchased_cost)
                        : '<span class="muted-text">—</span>';

                    html += '<tr>';
                    html += '<td><strong>' + r.item_code + '</strong></td>';
                    html += '<td>' + r.name + '</td>';
                    html += '<td>' + (r.category || '—') + '</td>';
                    html += '<td>' + r.unit + '</td>';
                    html += '<td class="numeric"><strong>' + formatQty(r.current_stock, r.unit) + '</strong></td>';
                    html += '<td class="numeric">' + formatQty(r.reorder_level, r.unit) + '</td>';
                    html += '<td class="numeric">' + costVal + '</td>';
                    html += '<td>' + r.stock_status + '</td>';
                    html += '</tr>';
                });
                invReportBody.innerHTML = html;
                generatedInvFilters = filters;
                setInvReportExportAvailability(true);
            })
            .catch(function (error) {
                if (requestSequence !== invReportRequestSequence) return;
                invRows = [];
                generatedInvFilters = null;
                invReportBody.innerHTML = '<tr><td colspan="8" class="empty-state">Unable to load the inventory report.</td></tr>';
                showInventoryToast(error.message || 'Unable to generate the inventory report.');
            })
            .finally(function () {
                if (requestSequence !== invReportRequestSequence) return;
                btnGenInvReport.disabled = false;
                btnGenInvReport.textContent = originalLabel;
            });
    });

    [repCat, repStat].forEach(function (field) {
        field?.addEventListener('change', function () {
            invReportRequestSequence += 1;
            generatedInvFilters = null;
            setInvReportExportAvailability(false);
            if (btnGenInvReport) {
                btnGenInvReport.disabled = false;
                btnGenInvReport.textContent = 'Generate';
            }
        });
    });

    function printCurrentInvReport() {
        if (!requireCurrentInvReport()) return;
        const printTable = document.getElementById('invReportTable');
        if (!printTable) return;
        const catSelect = document.getElementById('repCat');
        const statSelect = document.getElementById('repStat');
        const selectedCat = catSelect ? catSelect.options[catSelect.selectedIndex]?.text || 'All Categories' : 'All Categories';
        const selectedStat = statSelect ? statSelect.options[statSelect.selectedIndex]?.text || 'All Statuses' : 'All Statuses';
        const rowCount = document.querySelectorAll('#invReportBody tr:not(:has(.empty-state))').length;
        const safeFilters = ((generatedInvFilters.category || 'All_Categories') + '_' + (generatedInvFilters.status || 'All_Statuses')).replace(/[^a-zA-Z0-9_-]+/g, '_');
        const dateToken = new Date().toISOString().slice(0, 10);

        const tableClone = printTable.cloneNode(true);
        tableClone.classList.add('report-print-table', 'inventory-report-print-table');
        tableClone.querySelectorAll('tr').forEach(function (row) {
            if (row.cells.length >= 8) {
                row.deleteCell(6);
                row.deleteCell(2);
            }
        });
        const rows = tableClone.querySelectorAll('tbody tr:not(:has(.empty-state))');
        if (rows.length && !tableClone.querySelector('tfoot')) {
            const tfoot = document.createElement('tfoot');
            tfoot.innerHTML = `
                <tr class="excel-total-row">
                    <td colspan="6">TOTAL INVENTORY ITEMS COUNTED (${rows.length} items)</td>
                </tr>
            `;
            tableClone.appendChild(tfoot);
        }

        if (window.KatungganPlainPrint) {
            window.KatungganPlainPrint({
                title: 'INVENTORY STOCK SHEET & COUNT REPORT',
                documentTitle: 'Katunggan_Inventory_Stock_Sheet_' + safeFilters + '_' + dateToken,
                orientation: 'portrait',
                subtitle: 'Stock-On-Hand, Minimum Stock Levels & Reorder Status',
                period: 'As of ' + new Date().toLocaleDateString('en-US', { year: 'numeric', month: '2-digit', day: '2-digit' }).replaceAll('/', '-'),
                meta: [
                    { label: 'Category', value: selectedCat },
                    { label: 'Status Filter', value: selectedStat },
                    { label: 'Items Listed', value: String(rowCount) }
                ],
                tableHtml: tableClone.outerHTML
            });
        }
    }

    btnInvReportPdf?.addEventListener('click', function () {
        closeInvReportExportMenu();
        printCurrentInvReport();
    });

    function escapeInventoryXml(value) {
        return String(value ?? '').replace(/[&<>"']/g, function (character) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' }[character];
        });
    }

    function createInventoryStoredZip(files) {
        const encoder = new TextEncoder();
        const crcTable = new Uint32Array(256);
        for (let index = 0; index < 256; index++) {
            let crc = index;
            for (let bit = 0; bit < 8; bit++) crc = (crc & 1) ? (0xEDB88320 ^ (crc >>> 1)) : (crc >>> 1);
            crcTable[index] = crc >>> 0;
        }
        const crc32 = function (bytes) {
            let crc = 0xFFFFFFFF;
            for (const byte of bytes) crc = crcTable[(crc ^ byte) & 0xFF] ^ (crc >>> 8);
            return (crc ^ 0xFFFFFFFF) >>> 0;
        };
        const set16 = (view, offset, value) => view.setUint16(offset, value, true);
        const set32 = (view, offset, value) => view.setUint32(offset, value >>> 0, true);
        const join = function (chunks) {
            const output = new Uint8Array(chunks.reduce((sum, chunk) => sum + chunk.length, 0));
            let offset = 0;
            chunks.forEach(function (chunk) { output.set(chunk, offset); offset += chunk.length; });
            return output;
        };
        const localParts = [];
        const centralParts = [];
        let localOffset = 0;
        files.forEach(function (file) {
            const name = encoder.encode(file.name);
            const data = encoder.encode(file.content);
            const checksum = crc32(data);
            const local = new Uint8Array(30);
            const localView = new DataView(local.buffer);
            set32(localView, 0, 0x04034B50); set16(localView, 4, 20); set16(localView, 12, 0x21);
            set32(localView, 14, checksum); set32(localView, 18, data.length); set32(localView, 22, data.length);
            set16(localView, 26, name.length);
            localParts.push(local, name, data);
            const central = new Uint8Array(46);
            const centralView = new DataView(central.buffer);
            set32(centralView, 0, 0x02014B50); set16(centralView, 4, 20); set16(centralView, 6, 20);
            set16(centralView, 14, 0x21); set32(centralView, 16, checksum);
            set32(centralView, 20, data.length); set32(centralView, 24, data.length);
            set16(centralView, 28, name.length); set32(centralView, 42, localOffset);
            centralParts.push(central, name);
            localOffset += local.length + name.length + data.length;
        });
        const centralDirectory = join(centralParts);
        const end = new Uint8Array(22);
        const endView = new DataView(end.buffer);
        set32(endView, 0, 0x06054B50); set16(endView, 8, files.length); set16(endView, 10, files.length);
        set32(endView, 12, centralDirectory.length); set32(endView, 16, localOffset);
        return join(localParts.concat([centralDirectory, end]));
    }

    function exportCurrentInvReportExcel() {
        if (!requireCurrentInvReport()) return;
        const headers = ['Item Code', 'Product Name', 'Category', 'Unit', 'On-Hand Stock', 'Minimum Stock Level', 'Last Unit Cost', 'Status'];
        const xmlTextCell = (reference, value, style) => '<c r="' + reference + '" t="inlineStr"' + (style ? ' s="' + style + '"' : '') + '><is><t xml:space="preserve">' + escapeInventoryXml(value) + '</t></is></c>';
        const xmlNumberCell = (reference, value, style) => {
            const number = Number(value);
            return Number.isFinite(number) ? '<c r="' + reference + '"' + (style ? ' s="' + style + '"' : '') + '><v>' + number + '</v></c>' : xmlTextCell(reference, '');
        };
        const columnName = number => String.fromCharCode(64 + number);
        let sheetRows = '<row r="1">' + xmlTextCell('A1', 'KATUNGGAN COVE RESORT - INVENTORY STOCK SHEET & COUNT REPORT', 1) + '</row>';
        sheetRows += '<row r="2">' + xmlTextCell('A2', 'Generated: ' + new Date().toLocaleDateString('en-PH')) + '</row>';
        sheetRows += '<row r="3">' + xmlTextCell('A3', 'Category: ' + (generatedInvFilters.category || 'All Categories')) + xmlTextCell('B3', 'Status: ' + (generatedInvFilters.status || 'All Statuses')) + '</row>';
        sheetRows += '<row r="5">' + headers.map((header, index) => xmlTextCell(columnName(index + 1) + '5', header, 1)).join('') + '</row>';
        invRows.forEach(function (row, index) {
            const rowNumber = index + 6;
            const values = [
                xmlTextCell('A' + rowNumber, row.item_code || ''),
                xmlTextCell('B' + rowNumber, row.name || ''),
                xmlTextCell('C' + rowNumber, row.category || ''),
                xmlTextCell('D' + rowNumber, row.unit || ''),
                xmlNumberCell('E' + rowNumber, row.current_stock, 2),
                xmlNumberCell('F' + rowNumber, row.reorder_level, 2),
                row.last_purchased_cost === null || row.last_purchased_cost === undefined || row.last_purchased_cost === '' ? xmlTextCell('G' + rowNumber, '') : xmlNumberCell('G' + rowNumber, row.last_purchased_cost, 3),
                xmlTextCell('H' + rowNumber, row.stock_status || '')
            ].join('');
            sheetRows += '<row r="' + rowNumber + '">' + values + '</row>';
        });
        const lastRow = Math.max(5, invRows.length + 5);
        const worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' +
            '<cols><col min="1" max="1" width="18" customWidth="1"/><col min="2" max="2" width="32" customWidth="1"/><col min="3" max="4" width="16" customWidth="1"/><col min="5" max="7" width="18" customWidth="1"/><col min="8" max="8" width="18" customWidth="1"/></cols>' +
            '<sheetData>' + sheetRows + '</sheetData><autoFilter ref="A5:H' + lastRow + '"/><pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup orientation="portrait" paperSize="9" fitToWidth="1" fitToHeight="0"/></worksheet>';
        const files = [
            { name: '[Content_Types].xml', content: '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>' },
            { name: '_rels/.rels', content: '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' },
            { name: 'xl/workbook.xml', content: '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Inventory Report" sheetId="1" r:id="rId1"/></sheets></workbook>' },
            { name: 'xl/_rels/workbook.xml.rels', content: '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>' },
            { name: 'xl/styles.xml', content: '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="&quot;&#8369;&quot;#,##0.00"/><numFmt numFmtId="165" formatCode="0.###"/></numFmts><fonts count="2"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDCE3EA"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="1" borderId="0" applyFont="1" applyFill="1" xfId="0"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" applyNumberFormat="1" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1" xfId="0"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>' },
            { name: 'xl/worksheets/sheet1.xml', content: worksheet }
        ];
        const safeFilters = ((generatedInvFilters.category || 'All_Categories') + '_' + (generatedInvFilters.status || 'All_Statuses')).replace(/[^a-zA-Z0-9_-]+/g, '_');
        const date = new Date().toISOString().slice(0, 10);
        const url = URL.createObjectURL(new Blob([createInventoryStoredZip(files)], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'Katunggan_Inventory_Stock_Sheet_' + safeFilters + '_' + date + '.xlsx';
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(function () { URL.revokeObjectURL(url); }, 1500);
    }

    btnInvReportExcel?.addEventListener('click', function () {
        closeInvReportExportMenu();
        exportCurrentInvReportExcel();
    });

    btnInvReportExportMenu?.addEventListener('click', function () {
        if (btnInvReportExportMenu.disabled || !invReportExportMenu) return;
        invReportExportMenu.hidden = !invReportExportMenu.hidden;
        btnInvReportExportMenu.setAttribute('aria-expanded', invReportExportMenu.hidden ? 'false' : 'true');
        if (!invReportExportMenu.hidden) invReportExportMenu.querySelector('button:not(:disabled)')?.focus();
    });

    document.addEventListener('click', function (event) {
        if (!(event.target instanceof Element) || !event.target.closest('.inventory-report-export-wrap')) closeInvReportExportMenu();
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && invReportExportMenu && !invReportExportMenu.hidden) {
            closeInvReportExportMenu();
            btnInvReportExportMenu?.focus();
            return;
        }
        if (!invReportExportMenu || invReportExportMenu.hidden || !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
        const menuItems = Array.from(invReportExportMenu.querySelectorAll('button:not(:disabled)'));
        if (!menuItems.length) return;
        event.preventDefault();
        const currentIndex = menuItems.indexOf(document.activeElement);
        const nextIndex = event.key === 'Home' ? 0 : event.key === 'End' ? menuItems.length - 1 : event.key === 'ArrowDown' ? (currentIndex + 1 + menuItems.length) % menuItems.length : (currentIndex - 1 + menuItems.length) % menuItems.length;
        menuItems[nextIndex]?.focus();
    });
});
