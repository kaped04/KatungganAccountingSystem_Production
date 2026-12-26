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

    // Live catalog search starts on the first character. Suggestions are fetched
    // from the full catalog so items on later result pages are searchable too.
    const inventorySearch = document.getElementById('invSearch');
    const inventorySearchResults = document.getElementById('inventorySearchResults');
    const inventorySearchForm = inventorySearch?.closest('form');
    let inventorySearchTimer = null;
    let inventoryFilterTimer = null;
    let inventorySearchController = null;
    if (inventorySearch && inventorySearchResults && inventorySearchForm) {
        const initialSearchTerm = inventorySearch.value.trim();
        document.body.appendChild(inventorySearchResults);
        const inventoryCatalogRows = Array.from(document.querySelectorAll('#inventoryTable tbody .inventory-item-row'));
        const inventoryTableBody = document.querySelector('#inventoryTable tbody');
        let inventoryLiveEmptyRow = null;

        function filterVisibleInventoryRows(term) {
            if (!inventoryCatalogRows.length) return;
            const query = term.toLowerCase();
            let visibleCount = 0;
            inventoryCatalogRows.forEach(function (row) {
                const searchableText = ((row.dataset.itemName || '') + ' ' + (row.dataset.itemCode || '')).toLowerCase();
                row.hidden = query !== '' && !searchableText.includes(query);
                if (!row.hidden) visibleCount++;
            });

            if (visibleCount === 0 && !inventoryLiveEmptyRow && inventoryTableBody) {
                inventoryLiveEmptyRow = document.createElement('tr');
                inventoryLiveEmptyRow.className = 'inventory-live-empty-row';
                const cell = document.createElement('td');
                cell.className = 'empty-state';
                cell.colSpan = document.querySelectorAll('#inventoryTable thead th').length;
                cell.textContent = 'No matching inventory items on this page.';
                inventoryLiveEmptyRow.appendChild(cell);
                inventoryTableBody.appendChild(inventoryLiveEmptyRow);
            } else if (visibleCount > 0 && inventoryLiveEmptyRow) {
                inventoryLiveEmptyRow.remove();
                inventoryLiveEmptyRow = null;
            }
        }

        function hideInventorySuggestions() {
            inventorySearchResults.hidden = true;
            inventorySearchResults.replaceChildren();
        }

        function positionInventorySuggestions() {
            const rect = inventorySearch.getBoundingClientRect();
            inventorySearchResults.style.left = rect.left + 'px';
            inventorySearchResults.style.top = rect.bottom + 4 + 'px';
            inventorySearchResults.style.width = rect.width + 'px';
        }

        inventorySearch.addEventListener('input', function () {
            const term = this.value.trim();
            filterVisibleInventoryRows(term);
            clearTimeout(inventorySearchTimer);
            clearTimeout(inventoryFilterTimer);
            if (inventorySearchController) inventorySearchController.abort();
            if (!term) {
                hideInventorySuggestions();
                if (initialSearchTerm !== '') {
                    inventorySearchForm.requestSubmit();
                }
                return;
            }

            positionInventorySuggestions();
            inventorySearchResults.hidden = false;
            inventorySearchResults.innerHTML = '<div class="inventory-search-message">Searching inventory…</div>';
            inventorySearchTimer = window.setTimeout(async function () {
                inventorySearchController = new AbortController();
                const params = new URLSearchParams({
                    api: 'search_items',
                    q: term,
                    active_filter: inventorySearchForm.elements.active_filter?.value || '1',
                    category: inventorySearchForm.elements.category?.value || 'All'
                });
                try {
                    const response = await fetch('inventory.php?' + params.toString(), { signal: inventorySearchController.signal });
                    if (!response.ok) throw new Error('Search request failed');
                    const data = await response.json();
                    if (inventorySearch.value.trim() !== term) return;
                    inventorySearchResults.replaceChildren();
                    if (!data.items?.length) {
                        const empty = document.createElement('div');
                        empty.className = 'inventory-search-message';
                        empty.textContent = 'No matching inventory items.';
                        inventorySearchResults.appendChild(empty);
                    } else {
                        data.items.forEach(function (item) {
                            const result = document.createElement('button');
                            result.type = 'button';
                            result.className = 'inventory-search-result';
                            result.setAttribute('role', 'option');
                            const details = document.createElement('span');
                            details.className = 'inventory-search-result-details';
                            const name = document.createElement('strong');
                            name.textContent = item.name;
                            const meta = document.createElement('small');
                            meta.textContent = item.item_code + ' · ' + item.category + ' · ' + item.unit;
                            details.append(name, meta);
                            const pick = document.createElement('span');
                            pick.className = 'inventory-search-pick';
                            pick.textContent = 'View';
                            result.append(details, pick);
                            result.addEventListener('mousedown', event => event.preventDefault());
                            result.addEventListener('click', function () {
                                clearTimeout(inventoryFilterTimer);
                                inventorySearch.value = item.name;
                                hideInventorySuggestions();
                                if (inventorySearchForm.elements.page) inventorySearchForm.elements.page.value = '1';
                                inventorySearchForm.requestSubmit();
                            });
                            inventorySearchResults.appendChild(result);
                        });
                    }
                    positionInventorySuggestions();
                } catch (error) {
                    if (error.name !== 'AbortError') {
                        inventorySearchResults.innerHTML = '<div class="inventory-search-message">Unable to search right now.</div>';
                    }
                }
            }, 100);
        });

        inventorySearch.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') hideInventorySuggestions();
            if (event.key === 'Enter' && !inventorySearchResults.hidden) {
                event.preventDefault();
                const firstResult = inventorySearchResults.querySelector('.inventory-search-result');
                if (firstResult) firstResult.click();
                else inventorySearchForm.requestSubmit();
            }
        });

        inventorySearchForm.addEventListener('submit', function () {
            clearTimeout(inventoryFilterTimer);
            if (inventorySearchController) inventorySearchController.abort();
            hideInventorySuggestions();
        });

        document.addEventListener('pointerdown', function (event) {
            if (!inventorySearch.contains(event.target) && !inventorySearchResults.contains(event.target)) hideInventorySuggestions();
        });
        window.addEventListener('resize', function () {
            if (!inventorySearchResults.hidden) positionInventorySuggestions();
        });
        window.addEventListener('scroll', function () {
            if (!inventorySearchResults.hidden) positionInventorySuggestions();
        }, true);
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
    const selectionFeedback = document.getElementById('inventorySelectionFeedback');
    const inventoryTableToolbar = document.getElementById('inventoryTableToolbar');
    const selectVisibleItems = document.getElementById('selectVisibleInventoryItems');
    const inventoryRowCheckboxes = Array.from(document.querySelectorAll('.inventory-row-select'));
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

    inventoryRowCheckboxes.forEach(function (checkbox) {
        checkbox.addEventListener('change', updateInventorySelection);
    });
    selectVisibleItems?.addEventListener('change', function () {
        inventoryRowCheckboxes.forEach(function (checkbox) { checkbox.checked = selectVisibleItems.checked; });
        updateInventorySelection();
    });
    updateInventorySelection();

    function loadEditItem(itemId) {
        inventoryRowCheckboxes.forEach(function (checkbox) {
            checkbox.checked = (checkbox.value === String(itemId));
        });
        updateInventorySelection();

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

    document.querySelectorAll('.open-history-btn').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            openItemHistory(btn.dataset.itemId);
        });
    });

    // Keep the item-name history control intact while making the rest of each row editable.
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

    // =========================================================================
    // INVENTORY REPORTS & AUDIT COUNT SHEET
    // =========================================================================
    const btnGenInvReport = document.getElementById('btnGenInvReport');
    const btnExportInvCsv = document.getElementById('btnExportInvCsv');
    const btnPrintInvReport = document.getElementById('btnPrintInvReport');
    const repCat = document.getElementById('repCat');
    const repStat = document.getElementById('repStat');
    const invReportBody = document.getElementById('invReportBody');
    let invRows = [];

    btnGenInvReport?.addEventListener('click', function () {
        const cat = repCat?.value || '';
        const stat = repStat?.value || '';

        invReportBody.innerHTML = '<tr><td colspan="8" class="empty-state">Loading stock count sheet...</td></tr>';

        fetch('inventory.php?api=get_report&category=' + encodeURIComponent(cat) + '&status=' + encodeURIComponent(stat))
            .then(function (res) { return res.json(); })
            .then(function (data) {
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
            });
    });

    btnExportInvCsv?.addEventListener('click', function () {
        if (invRows.length === 0) {
            showInventoryToast('Please click Generate to prepare the report before exporting.');
            return;
        }

        const catSelect = document.getElementById('repCat');
        const selectedCat = catSelect ? catSelect.options[catSelect.selectedIndex]?.text || 'All' : 'All';
        const safeCat = selectedCat.replace(/[^a-zA-Z0-9_-]+/g, '_');
        const today = new Date().toISOString().slice(0, 10);

        let csv = '\uFEFF';
        csv += 'Item Code,Product Name,Category,Unit,On-Hand Stock,Minimum Stock Level,Last Unit Cost,Status\n';
        invRows.forEach(function (r) {
            csv += [
                '"' + (r.item_code || '').replace(/"/g, '""') + '"',
                '"' + (r.name || '').replace(/"/g, '""') + '"',
                '"' + (r.category || '').replace(/"/g, '""') + '"',
                '"' + (r.unit || '').replace(/"/g, '""') + '"',
                Number(r.current_stock || 0).toFixed(3),
                Number(r.reorder_level || 0).toFixed(3),
                (r.last_purchased_cost !== null && r.last_purchased_cost !== undefined && r.last_purchased_cost !== '') ? Number(r.last_purchased_cost).toFixed(2) : '',
                '"' + (r.stock_status || '').replace(/"/g, '""') + '"'
            ].join(',') + '\n';
        });

        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `Katunggan_Inventory_Stock_Sheet_${safeCat}_${today}.csv`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    });

    btnPrintInvReport?.addEventListener('click', function () {
        const printTable = document.getElementById('invReportTable');
        if (!printTable) return;
        const catSelect = document.getElementById('repCat');
        const statSelect = document.getElementById('repStat');
        const selectedCat = catSelect ? catSelect.options[catSelect.selectedIndex]?.text || 'All Categories' : 'All Categories';
        const selectedStat = statSelect ? statSelect.options[statSelect.selectedIndex]?.text || 'All Statuses' : 'All Statuses';
        const rowCount = document.querySelectorAll('#invReportBody tr:not(:has(.empty-state))').length;

        const tableClone = printTable.cloneNode(true);
        const rows = tableClone.querySelectorAll('tbody tr:not(:has(.empty-state))');
        if (rows.length && !tableClone.querySelector('tfoot')) {
            const tfoot = document.createElement('tfoot');
            tfoot.innerHTML = `
                <tr class="excel-total-row">
                    <td colspan="4"><strong>TOTAL INVENTORY ITEMS COUNTED (${rows.length} items)</strong></td>
                    <td colspan="4"></td>
                </tr>
            `;
            tableClone.appendChild(tfoot);
        }

        if (window.KatungganPlainPrint) {
            window.KatungganPlainPrint({
                title: 'INVENTORY STOCK SHEET & COUNT REPORT',
                subtitle: 'Stock-On-Hand, Par Levels, Last Purchased Cost & Reorder Status',
                period: 'As of ' + new Date().toLocaleDateString('en-US', { year: 'numeric', month: '2-digit', day: '2-digit' }).replaceAll('/', '-'),
                meta: [
                    { label: 'Category', value: selectedCat },
                    { label: 'Status Filter', value: selectedStat },
                    { label: 'Items Listed', value: String(rowCount) }
                ],
                orientation: 'landscape',
                tableHtml: tableClone.outerHTML
            });
        }
    });
});
