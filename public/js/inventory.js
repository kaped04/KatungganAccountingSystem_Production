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
        text.className = 'validation-note';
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
            if (modal.dataset.discardConfirmed !== 'true') {
                window.KatungganMessage?.confirm('You have unsaved changes. Are you sure you want to discard your edits?').then(function (confirmed) {
                    if (!confirmed) return;
                    modal.dataset.discardConfirmed = 'true';
                    closeModal(modal);
                });
                return false;
            }
            delete modal.dataset.discardConfirmed;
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
    let refreshInventorySelectionScope = function () {};
    let openInventoryActionMenu = null;

    function closeInventoryActionMenu(restoreFocus) {
        if (!openInventoryActionMenu) return;
        const state = openInventoryActionMenu;
        state.menu.hidden = true;
        state.menu.classList.add('hidden');
        state.menu.classList.remove('is-portaled');
        state.menu.style.removeProperty('left');
        state.menu.style.removeProperty('top');
        if (state.home?.isConnected) {
            state.home.insertBefore(state.menu, state.nextSibling?.parentNode === state.home ? state.nextSibling : null);
        } else {
            state.menu.remove();
        }
        state.trigger.setAttribute('aria-expanded', 'false');
        openInventoryActionMenu = null;
        if (restoreFocus && state.trigger.isConnected) state.trigger.focus();
    }

    function openInventoryActionMenuFor(trigger) {
        const wrapper = trigger.closest('.inventory-row-actions');
        const menu = wrapper?.querySelector('.inventory-row-action-menu');
        if (!wrapper || !menu) return;
        const home = menu.parentNode;
        const nextSibling = menu.nextSibling;
        document.body.appendChild(menu);
        menu.hidden = false;
        menu.classList.remove('hidden');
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
        openInventoryActionMenu = { trigger, menu, home, nextSibling };
        menu.querySelector('[role="menuitem"]:not(:disabled)')?.focus({ preventScroll: true });
    }

    document.addEventListener('click', function (event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const trigger = target.closest('.inventory-action-trigger');
        if (trigger) {
            event.preventDefault();
            if (openInventoryActionMenu?.trigger === trigger) closeInventoryActionMenu(false);
            else {
                closeInventoryActionMenu(false);
                openInventoryActionMenuFor(trigger);
            }
            return;
        }

        const actionButton = target.closest('[data-inventory-menu-action]');
        if (actionButton) {
            closeInventoryActionMenu(false);
            const itemId = String(actionButton.dataset.itemId || '');
            if (actionButton.dataset.inventoryMenuAction === 'delete') {
                openDeleteDialogForInventoryItem(itemId);
            } else if (actionButton.dataset.inventoryMenuAction === 'edit') {
                loadEditItem(itemId).catch(function (error) {
                    showInventoryToast(error.message || 'Error connecting to server.');
                });
            }
            return;
        }

        if (openInventoryActionMenu) {
            if (!openInventoryActionMenu.menu.contains(target)) closeInventoryActionMenu(false);
            else if (target.closest('[role="menuitem"]')) closeInventoryActionMenu(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && openInventoryActionMenu) {
            event.preventDefault();
            closeInventoryActionMenu(true);
            return;
        }
        if (!openInventoryActionMenu || !openInventoryActionMenu.menu.contains(event.target)) return;
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        const items = Array.from(openInventoryActionMenu.menu.querySelectorAll('[role="menuitem"]:not(:disabled)'));
        if (items.length === 0) return;
        event.preventDefault();
        const currentIndex = items.indexOf(document.activeElement);
        const offset = event.key === 'ArrowDown' ? 1 : -1;
        items[(currentIndex + offset + items.length) % items.length].focus();
    });

    window.addEventListener('resize', function () {
        if (openInventoryActionMenu) closeInventoryActionMenu(false);
    });
    window.addEventListener('scroll', function () {
        if (openInventoryActionMenu) closeInventoryActionMenu(false);
    }, true);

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

            closeInventoryActionMenu(false);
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

            inventoryTable.dataset.filteredItems = nextTable.dataset.filteredItems || '[]';
            inventoryTable.dataset.selectionStorageKey = nextTable.dataset.selectionStorageKey || '';
            refreshInventorySelectionScope();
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
        return window.KatungganSettings.formatCurrency(amount);
    }

    function formatQty(qty, unit = '') {
        const val = Number(qty || 0);
        const formatted = Math.floor(val) === val ? val.toString() : val.toFixed(3);
        return unit ? formatted + ' ' + unit : formatted;
    }

    function getInventoryMovementKind(type, quantityAdded = 0, quantityRemoved = 0) {
        const normalized = String(type || '').trim().toLowerCase();
        const added = Number(quantityAdded) || 0;
        const removed = Number(quantityRemoved) || 0;
        if (normalized.includes('adjustment') || normalized === 'reversal') return 'adjustment';
        if (normalized === 'stock out' || normalized === 'stock_out' || normalized.includes('correction: stock out') || (removed > 0 && added === 0)) return 'stock-out';
        if (normalized === 'stock in' || normalized === 'opening stock' || normalized === 'purchase receipt' || normalized === 'purchase_received' || normalized.includes('correction: stock in') || added > 0) return 'stock-in';
        return 'other';
    }

    function getInventoryMovementLabel(type, movementKind) {
        const label = String(type || 'Inventory Movement');
        if (movementKind === 'stock-in') return 'Stock In';
        if (movementKind === 'stock-out') return 'Stock Out';
        if (movementKind === 'adjustment') return 'Adjustment';
        return label;
    }

    function renderInventoryMovementText(type, movementKind) {
        const label = getInventoryMovementLabel(type, movementKind);
        return '<span class="ih-movement-text ih-movement-text-' + movementKind + '">' + escapeHtml(label) + '</span>';
    }

    function displayInventoryProcessorName(value) {
        return String(value || '').replace(/\s+\[[^\]]+\]\s*$/, '').trim();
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
    const inventoryCategoryName = document.getElementById('inventoryCategoryName');
    const inventoryExpenseCategory = document.getElementById('inventoryExpenseCategory');
    const inventoryCategoryExpenseMappings = window.inventoryCategoryExpenseMappings || {};
    inventoryCategoryName?.addEventListener('input', function () {
        const mappedExpense = inventoryCategoryExpenseMappings[inventoryCategoryName.value.trim()];
        if (mappedExpense && inventoryExpenseCategory) inventoryExpenseCategory.value = mappedExpense;
    });
    const editProdUnit = document.getElementById('editProdUnit');
    const editCustomUnitWrap = document.getElementById('editCustomUnitWrap');
    const editCustomUnit = document.getElementById('editCustomUnit');
    const editProdMinStock = document.getElementById('editProdMinStock');
    const editProdActive = document.getElementById('editProdActive');
    const editProdRemarks = document.getElementById('editProdRemarks');
    const editUnitWarning = document.getElementById('editUnitWarning');
    const startInventoryEditButton = document.getElementById('btnStartInventoryEdit');
    const deleteSelectedItemButton = document.getElementById('btnDeleteSelectedItem');
    const cancelSelectedItemsButton = document.getElementById('btnCancelSelectedItems');
    const selectionFeedback = document.getElementById('inventorySelectionFeedback');
    const inventoryTableToolbar = document.getElementById('inventoryTableToolbar');
    const selectVisibleItems = document.getElementById('selectVisibleInventoryItems');
    let inventoryRowCheckboxes = [];
    let inventorySelectionMode = inventoryTable?.dataset.selectionMode === 'true';
    let allFilteredItems = [];
    let allFilteredItemsById = new Map();
    const selectedInventoryItemsById = new Map();
    let selectionStorageKey = inventoryTable?.dataset.selectionStorageKey || '';

    function restoreInventorySelectionScope() {
        try {
            allFilteredItems = JSON.parse(inventoryTable?.dataset.filteredItems || '[]');
            if (!Array.isArray(allFilteredItems)) throw new Error('The filtered inventory item list is invalid.');
        } catch (error) {
            allFilteredItems = [];
            console.error('Unable to read the filtered inventory item list.', error);
            showInventoryToast('Unable to prepare inventory selection. Refresh the page and try again.');
        }
        allFilteredItemsById = new Map(allFilteredItems.map(function (item) {
            return [String(item.id), item];
        }));
        selectionStorageKey = inventoryTable?.dataset.selectionStorageKey || '';
        selectedInventoryItemsById.clear();
        if (selectionStorageKey) {
            try {
                const savedSelection = JSON.parse(window.sessionStorage.getItem(selectionStorageKey) || '[]');
                if (!Array.isArray(savedSelection)) throw new Error('Saved inventory selection is invalid.');
                savedSelection.forEach(function (item) {
                    const id = String(item?.id || '');
                    if (/^[1-9][0-9]*$/.test(id) && allFilteredItemsById.has(id)) {
                        selectedInventoryItemsById.set(id, allFilteredItemsById.get(id));
                    }
                });
            } catch (error) {
                console.error('Unable to restore the inventory selection.', error);
                try {
                    window.sessionStorage.removeItem(selectionStorageKey);
                } catch (storageError) {
                    console.error('Unable to clear the invalid inventory selection.', storageError);
                }
            }
        }
        if (selectedInventoryItemsById.size > 0) inventorySelectionMode = true;
    }
    refreshInventorySelectionScope = restoreInventorySelectionScope;
    restoreInventorySelectionScope();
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

    function selectedInventoryItems() {
        return Array.from(selectedInventoryItemsById.values());
    }

    function persistInventorySelection() {
        if (!selectionStorageKey) return;
        try {
            window.sessionStorage.setItem(selectionStorageKey, JSON.stringify(selectedInventoryItems()));
        } catch (error) {
            console.error('Unable to save the inventory selection across pages.', error);
            showInventoryToast('Your selection could not be saved for pagination. Keep this page open while editing or deleting items.');
        }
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
        const selected = selectedInventoryItems();
        const selectedCount = selected.length;
        if (selectedCount > 0) inventorySelectionMode = true;
        inventoryTable?.classList.toggle('inventory-selection-mode', inventorySelectionMode);
        if (inventoryTableToolbar) inventoryTableToolbar.hidden = !inventorySelectionMode;
        if (deleteSelectedItemButton) {
            deleteSelectedItemButton.hidden = !inventorySelectionMode || selectedCount === 0;
            deleteSelectedItemButton.disabled = selectedCount === 0 || selectedCount > 500;
        }
        if (cancelSelectedItemsButton) {
            cancelSelectedItemsButton.hidden = !inventorySelectionMode;
            cancelSelectedItemsButton.disabled = false;
        }
        if (selectionFeedback) {
            if (!inventorySelectionMode) selectionFeedback.textContent = '';
            else if (selectedCount === 0) selectionFeedback.textContent = 'Select one item to edit.';
            else if (selectedCount === 1) selectionFeedback.textContent = '1 item selected.';
            else if (selectedCount > 500) selectionFeedback.textContent = selectedCount + ' items selected; delete is limited to 500 at a time.';
            else if (!deleteSelectedItemButton) selectionFeedback.textContent = selectedCount + ' items selected; select one item to edit.';
            else selectionFeedback.textContent = selectedCount + ' items selected.';
        }

        inventoryRowCheckboxes.forEach(function (checkbox) {
            const row = checkbox.closest('.inventory-item-row');
            checkbox.checked = selectedInventoryItemsById.has(checkbox.value);
            row?.classList.toggle('inventory-row-selected', checkbox.checked);
        });

        if (selectVisibleItems) {
            const selectedFilteredCount = allFilteredItems.reduce(function (count, item) {
                return count + (selectedInventoryItemsById.has(String(item.id)) ? 1 : 0);
            }, 0);
            selectVisibleItems.checked = allFilteredItems.length > 0 && selectedFilteredCount === allFilteredItems.length;
            selectVisibleItems.indeterminate = selectedFilteredCount > 0 && selectedFilteredCount < allFilteredItems.length;
            selectVisibleItems.disabled = allFilteredItems.length === 0;
        }
        persistInventorySelection();
    }

    function bindInventoryCheckboxes() {
        inventoryRowCheckboxes = Array.from(document.querySelectorAll('.inventory-row-select'));
        inventoryRowCheckboxes.forEach(function (checkbox) {
            const itemId = checkbox.value;
            const row = checkbox.closest('.inventory-item-row');
            if (checkbox.checked && row && !selectedInventoryItemsById.has(itemId)) {
                selectedInventoryItemsById.set(itemId, {
                    id: itemId,
                    name: row.dataset.itemName || '',
                    code: row.dataset.itemCode || ''
                });
            }
            checkbox.checked = selectedInventoryItemsById.has(itemId);
            if (checkbox.dataset.selectionBound !== 'true') {
                checkbox.dataset.selectionBound = 'true';
                checkbox.addEventListener('change', function () {
                    if (checkbox.checked && row) {
                        selectedInventoryItemsById.set(itemId, {
                            id: itemId,
                            name: row.dataset.itemName || '',
                            code: row.dataset.itemCode || ''
                        });
                        inventorySelectionMode = true;
                    } else {
                        selectedInventoryItemsById.delete(itemId);
                    }
                    updateInventorySelection();
                });
            }
        });
        updateInventorySelection();
    }

    selectVisibleItems?.addEventListener('change', function () {
        if (selectVisibleItems.checked) {
            allFilteredItems.forEach(function (item) {
                selectedInventoryItemsById.set(String(item.id), item);
            });
            inventorySelectionMode = true;
        } else {
            selectedInventoryItemsById.clear();
        }
        updateInventorySelection();
    });

    cancelSelectedItemsButton?.addEventListener('click', function () {
        selectedInventoryItemsById.clear();
        inventorySelectionMode = false;
        updateInventorySelection();
        startInventoryEditButton?.focus();
    });

    bindInventoryCheckboxes();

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
                if (!Array.from(editProdCategory.options).some(function (option) { return option.value === (it.category || ''); }) && it.category) {
                    editProdCategory.add(new Option(it.category + ' (historical category)', it.category));
                }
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

    startInventoryEditButton?.addEventListener('click', function () {
        const selected = selectedInventoryItems();
        if (selected.length !== 1 || !editItemModal) {
            inventorySelectionMode = true;
            updateInventorySelection();
            if (selected.length === 0) inventoryRowCheckboxes[0]?.focus();
            return;
        }

        const itemId = String(selected[0].id);
        if (!/^[1-9][0-9]*$/.test(itemId)) {
            showInventoryToast('The selected inventory item is no longer available. Refresh the list and select it again.');
            return;
        }

        startInventoryEditButton.disabled = true;
        loadEditItem(itemId).catch(function (error) {
            showInventoryToast(error.message || 'Error connecting to server.');
        }).finally(function () {
            startInventoryEditButton.disabled = false;
            updateInventorySelection();
        });
    });

    function openDeleteDialogForInventoryItem(itemId) {
        if (!deleteSelectedItemButton || !/^[1-9][0-9]*$/.test(itemId)) return;
        const row = document.querySelector('.inventory-item-row[data-item-id="' + itemId + '"]');
        const item = allFilteredItemsById.get(itemId) || (row ? {
            id: itemId,
            name: row.dataset.itemName || '',
            code: row.dataset.itemCode || ''
        } : null);
        if (!item) {
            showInventoryToast('The selected inventory item is no longer available. Refresh the list and select it again.');
            return;
        }

        const previousSelection = new Map(selectedInventoryItemsById);
        selectedInventoryItemsById.clear();
        selectedInventoryItemsById.set(itemId, item);
        updateInventorySelection();
        try {
            deleteSelectedItemButton.click();
        } finally {
            selectedInventoryItemsById.clear();
            previousSelection.forEach(function (selectedItem, selectedId) {
                selectedInventoryItemsById.set(selectedId, selectedItem);
            });
            updateInventorySelection();
        }
    }

    deleteSelectedItemButton?.addEventListener('click', function () {
        const selected = selectedInventoryItems();
        if (selected.length === 0 || selected.length > 500) {
            updateInventorySelection();
            return;
        }

        const selectedItems = selected.map(function (item) {
            const itemId = String(item.id);
            if (!/^[1-9][0-9]*$/.test(itemId)) {
                showInventoryToast('A selected inventory item is no longer available. Refresh the list and select it again.');
                return null;
            }
            return {
                id: itemId,
                code: item.code || '',
                name: item.name || ''
            };
        });
        if (selectedItems.some(function (item) { return item === null; })) {
            return;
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
        const restoredItems = selectedInventoryItems();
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
        selectedInventoryItemsById.delete(String(editItemId.value || ''));
        inventorySelectionMode = false;
        persistInventorySelection();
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
            selectedInventoryItemsById.clear();
            inventorySelectionMode = false;
            persistInventorySelection();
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
    // INVENTORY ITEM HISTORY MODAL
    // =========================================================================
    const itemHistoryModal = document.getElementById('itemHistoryModal');
    const itemHistoryBody = document.getElementById('itemHistoryBody');

    function formatDateTime12h(dateStr) {
        return window.KatungganSettings.formatDate(dateStr, true);
    }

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
                currentHistoryItemName = item.name || 'Inventory Item';
                const purchases = data.purchases || [];
                const movements = data.movements || [];

                const purchaseByReceipt = new Map(purchases.map(function (purchase) {
                    return [String(purchase.receipt_id), purchase];
                }));
                const movementCountsByReceipt = new Map();
                movements.forEach(function (movement) {
                    if (movement.receipt_id === null || movement.receipt_id === undefined) return;
                    const receiptId = String(movement.receipt_id);
                    movementCountsByReceipt.set(receiptId, (movementCountsByReceipt.get(receiptId) || 0) + 1);
                });
                const movementReceiptIds = new Set();
                const historyRows = movements.map(function (movement) {
                    const receiptId = movement.receipt_id === null || movement.receipt_id === undefined
                        ? ''
                        : String(movement.receipt_id);
                    const purchase = receiptId ? purchaseByReceipt.get(receiptId) : null;
                    if (receiptId) movementReceiptIds.add(receiptId);
                    const quantityAdded = Number(movement.quantity_added) || 0;
                    const quantityRemoved = Number(movement.quantity_removed) || 0;
                    const quantity = Math.max(quantityAdded, quantityRemoved);
                    const unitCost = movement.unit_cost !== null && movement.unit_cost !== undefined && movement.unit_cost !== ''
                        ? movement.unit_cost
                        : (purchase ? purchase.unit_cost : null);
                    let totalCost = movement.total_cost !== null && movement.total_cost !== undefined && movement.total_cost !== ''
                        ? movement.total_cost
                        : null;
                    if (totalCost === null && purchase && movementCountsByReceipt.get(receiptId) === 1) {
                        totalCost = purchase.total_cost;
                    } else if (totalCost === null && unitCost !== null && unitCost !== '') {
                        totalCost = quantity * Number(unitCost);
                    }
                    return {
                        id: Number(movement.id) || 0,
                        date: movement.movement_date,
                        movement_type: movement.movement_type,
                        quantity_added: quantityAdded,
                        quantity_removed: quantityRemoved,
                        resulting_balance: movement.resulting_balance,
                        unit_cost: unitCost,
                        total_cost: totalCost,
                        supplier_name: movement.supplier_name || (purchase ? purchase.supplier_name : ''),
                        po_number: purchase ? purchase.po_number : '',
                        receipt_reference: purchase ? purchase.receipt_reference : '',
                        reference_no: movement.reference_no,
                        department: movement.department,
                        reason: movement.reason,
                        remarks: movement.remarks,
                        recorded_by: movement.created_by || (purchase ? purchase.received_by : ''),
                        is_purchase: Boolean(purchase)
                    };
                });
                purchases.forEach(function (purchase) {
                    const receiptId = String(purchase.receipt_id);
                    if (movementReceiptIds.has(receiptId)) return;
                    historyRows.push({
                        id: 0,
                        date: purchase.receipt_date,
                        movement_type: 'purchase_received',
                        quantity_added: Number(purchase.quantity_received) || 0,
                        quantity_removed: 0,
                        resulting_balance: null,
                        unit_cost: purchase.unit_cost,
                        total_cost: purchase.total_cost,
                        supplier_name: purchase.supplier_name,
                        po_number: purchase.po_number,
                        receipt_reference: purchase.receipt_reference,
                        reference_no: purchase.receipt_reference,
                        department: '',
                        reason: '',
                        remarks: '',
                        recorded_by: purchase.received_by,
                        is_purchase: true
                    });
                });
                historyRows.sort(function (a, b) {
                    return String(b.date || '').localeCompare(String(a.date || '')) || b.id - a.id;
                });

                let html = '';

                html += '<section class="ih-item-summary">';
                html += '  <div class="ih-summary-details">';
                html += '    <div class="ih-item-meta"><span>' + escapeHtml(item.category || 'General') + '</span><span>· Unit: ' + escapeHtml(item.unit || 'pcs') + '</span></div>';
                html += '    <h3 class="ih-product-title">' + escapeHtml(item.name || 'Inventory Item') + '</h3>';
                html += '    <p class="ih-minimum-order">Minimum Order Level: <strong>' + escapeHtml(formatQty(item.reorder_level, item.unit)) + '</strong></p>';
                html += '  </div>';
                html += '  <div class="ih-current-balance"><div class="ih-metric-label">Current Stock Balance</div><div class="ih-balance-value">' + escapeHtml(formatQty(item.current_stock, item.unit)) + '</div></div>';
                html += '</section>';

                if (historyRows.length === 0) {
                    html += '<div class="ih-empty-state"><h4>No Inventory History Recorded</h4><p>Stock movements and accepted purchase receipts for this item will appear here.</p></div>';
                } else {
                    html += '<div class="table-wrap ih-history-table-wrap"><table class="data-table ih-table ih-history-table"><thead><tr>';
                    html += '<th>Date &amp; Time</th><th>Movement</th><th class="numeric">Quantity</th><th>Supplier</th><th>Processed By</th>';
                    html += '</tr></thead><tbody>';

                    historyRows.forEach(function (entry) {
                        const typeName = String(entry.movement_type || 'Inventory Movement');
                        const added = Number(entry.quantity_added) || 0;
                        const removed = Number(entry.quantity_removed) || 0;
                        const movementKind = getInventoryMovementKind(typeName, added, removed);
                        const movementLabel = getInventoryMovementLabel(typeName, movementKind);
                        const movementArrow = movementKind === 'stock-out' ? '&darr;' : (movementKind === 'stock-in' ? '&uarr;' : '');
                        const movementText = '<span class="ih-movement-pill ih-movement-pill-' + movementKind + '">' + movementArrow + (movementArrow ? ' ' : '') + escapeHtml(movementLabel) + '</span>';

                        let quantityHtml = '<span class="muted-text">&mdash;</span>';
                        if (added > 0 && removed > 0) {
                            quantityHtml = '<span class="ih-quantity-in">+' + escapeHtml(formatQty(added, item.unit)) + '</span> <span class="muted-text">/</span> <span class="ih-quantity-out">−' + escapeHtml(formatQty(removed, item.unit)) + '</span>';
                        } else if (added > 0) {
                            quantityHtml = '<span class="ih-quantity-in">' + escapeHtml(formatQty(added, item.unit)) + '</span>';
                        } else if (removed > 0) {
                            quantityHtml = '<span class="ih-quantity-out">' + escapeHtml(formatQty(removed, item.unit)) + '</span>';
                        }
                        const processedBy = displayInventoryProcessorName(entry.recorded_by);
                        const processorInitial = processedBy ? Array.from(processedBy.trim())[0].toLocaleUpperCase() : '';
                        const processedByHtml = processedBy
                            ? '<span class="ih-processor"><span class="ih-processor-avatar" aria-hidden="true">' + escapeHtml(processorInitial) + '</span><span>' + escapeHtml(processedBy) + '</span></span>'
                            : '<span class="muted-text">&mdash;</span>';

                        html += '<tr data-movement-kind="' + movementKind + '">';
                        html += '<td class="ih-date-cell" data-label="Date &amp; Time">' + escapeHtml(formatDateTime12h(entry.date)) + '</td>';
                        html += '<td data-label="Movement">' + movementText + '</td>';
                        html += '<td class="numeric ih-quantity-cell" data-label="Quantity">' + quantityHtml + '</td>';
                        html += '<td class="ih-supplier-cell" data-label="Supplier">' + (entry.supplier_name ? escapeHtml(entry.supplier_name) : '<span class="muted-text">&mdash;</span>') + '</td>';
                        html += '<td data-label="Processed By">' + processedByHtml + '</td>';
                        html += '</tr>';
                    });

                    html += '</tbody></table></div>';
                }

                itemHistoryBody.innerHTML = html;
            })
            .catch(function () {
                itemHistoryBody.innerHTML = '<div class="empty-state" style="color: #b91c1c; font-weight: 600;">Failed to load item inventory history.</div>';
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
        document.querySelectorAll('.view-history-btn').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                openItemHistory(btn.dataset.itemId);
            });
        });
    }

    // The row opens item details; edits are only started from the Edit Item control.
    function bindInventoryClickableRows() {
        document.querySelectorAll('.inventory-item-row').forEach(function (row) {
            row.addEventListener('click', function (event) {
                if (event.target.closest('button, a, input, select, textarea, label, [role="button"]')) return;
                const itemId = row.dataset.itemId;
                if (!itemId) return;
                openItemHistory(itemId);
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
    const btnStockReportMode = document.getElementById('btnStockReportMode');
    const btnInventoryTransactionMode = document.getElementById('btnInventoryTransactionMode');
    const inventoryStockReportPanel = document.getElementById('inventoryStockReportPanel');
    const inventoryTransactionReportPanel = document.getElementById('inventoryTransactionReportPanel');
    const btnGenInvTransactions = document.getElementById('btnGenInvTransactions');
    const btnInvTransactionExportMenu = document.getElementById('btnInvTransactionExportMenu');
    const invTransactionExportMenu = document.getElementById('invTransactionExportMenu');
    const btnInvTransactionPdf = document.getElementById('btnInvTransactionPdf');
    const btnInvTransactionExcel = document.getElementById('btnInvTransactionExcel');
    const inventoryTransactionsBody = document.getElementById('inventoryTransactionsBody');
    const invTransactionFrom = document.getElementById('invTransactionFrom');
    const invTransactionTo = document.getElementById('invTransactionTo');
    const invTransactionMode = document.getElementById('invTransactionMode');
    const invTransactionDate = document.getElementById('invTransactionDate');
    const invTransactionWeek = document.getElementById('invTransactionWeek');
    const invTransactionMonth = document.getElementById('invTransactionMonth');
    const invTransactionDateField = document.getElementById('invTransactionDateField');
    const invTransactionRangeFields = document.getElementById('invTransactionRangeFields');
    const invTransactionWeekField = document.getElementById('invTransactionWeekField');
    const invTransactionMonthField = document.getElementById('invTransactionMonthField');
    const invTransactionPeriod = document.getElementById('invTransactionPeriod');
    const invTransactionCount = document.getElementById('invTransactionCount');
    let generatedInventoryTransactions = false;
    let generatedInventoryTransactionPeriod = '';
    let inventoryTransactionRequestSequence = 0;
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
        if (invReportExportMenu && btnInvReportExportMenu) {
            invReportExportMenu.hidden = true;
            btnInvReportExportMenu.setAttribute('aria-expanded', 'false');
        }
        if (invTransactionExportMenu && btnInvTransactionExportMenu) {
            invTransactionExportMenu.hidden = true;
            btnInvTransactionExportMenu.setAttribute('aria-expanded', 'false');
        }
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

    function setInventoryReportMode(mode) {
        const showTransactions = mode === 'transactions';
        if (inventoryStockReportPanel) inventoryStockReportPanel.hidden = showTransactions;
        if (inventoryTransactionReportPanel) inventoryTransactionReportPanel.hidden = !showTransactions;
        if (btnStockReportMode) {
            btnStockReportMode.classList.toggle('is-active', !showTransactions);
            btnStockReportMode.setAttribute('aria-selected', showTransactions ? 'false' : 'true');
        }
        if (btnInventoryTransactionMode) {
            btnInventoryTransactionMode.classList.toggle('is-active', showTransactions);
            btnInventoryTransactionMode.setAttribute('aria-selected', showTransactions ? 'true' : 'false');
        }
    }

    btnStockReportMode?.addEventListener('click', function () { setInventoryReportMode('stock'); });
    btnInventoryTransactionMode?.addEventListener('click', function () { setInventoryReportMode('transactions'); });

    function setInventoryTransactionExportAvailability() {
        const hasRows = Boolean(generatedInventoryTransactions && inventoryTransactionsBody?.querySelector('tr[data-inv-movement-kind]'));
        if (btnInvTransactionExportMenu) btnInvTransactionExportMenu.disabled = !hasRows;
        if (btnInvTransactionPdf) btnInvTransactionPdf.disabled = !hasRows;
        if (btnInvTransactionExcel) btnInvTransactionExcel.disabled = !hasRows;
        if (!hasRows && invTransactionExportMenu) closeInvReportExportMenu();
    }

    function updateInventoryTransactionMode() {
        const mode = invTransactionMode?.value || 'date';
        if (invTransactionDateField) invTransactionDateField.hidden = mode !== 'date';
        if (invTransactionRangeFields) invTransactionRangeFields.hidden = mode !== 'range';
        if (invTransactionWeekField) invTransactionWeekField.hidden = mode !== 'week';
        if (invTransactionMonthField) invTransactionMonthField.hidden = mode !== 'month';
    }

    function getInventoryTransactionRange() {
        const mode = invTransactionMode?.value || 'date';
        let start = '', end = '';
        const iso = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
        if (mode === 'date') start = end = invTransactionDate?.value || '';
        else if (mode === 'range') { start = invTransactionFrom?.value || ''; end = invTransactionTo?.value || ''; }
        else if (mode === 'week') {
            const selected = invTransactionWeek?.value || '';
            if (!selected) return null;
            const [year, month, day] = selected.split('-').map(Number);
            const monday = new Date(year, month - 1, day);
            monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7));
            const sunday = new Date(monday); sunday.setDate(sunday.getDate() + 6);
            start = iso(monday); end = iso(sunday);
        } else {
            const selected = invTransactionMonth?.value || '';
            if (!/^\d{4}-\d{2}$/.test(selected)) return null;
            const [year, month] = selected.split('-').map(Number);
            start = selected + '-01'; end = selected + '-' + String(new Date(year, month, 0).getDate()).padStart(2, '0');
        }
        if (!/^\d{4}-\d{2}-\d{2}$/.test(start) || !/^\d{4}-\d{2}-\d{2}$/.test(end) || end < start) return null;
        return { start, end, label: start === end ? start : start + ' to ' + end };
    }

    invTransactionMode?.addEventListener('change', function () {
        inventoryTransactionRequestSequence += 1;
        if (btnGenInvTransactions) btnGenInvTransactions.disabled = false;
        updateInventoryTransactionMode();
        generatedInventoryTransactions = false;
        if (invTransactionPeriod) invTransactionPeriod.textContent = 'Select a period';
        if (invTransactionCount) invTransactionCount.textContent = '0';
        if (inventoryTransactionsBody) inventoryTransactionsBody.innerHTML = '<tr><td colspan="5" class="empty-state">Generate the report for the selected period.</td></tr>';
        setInventoryTransactionExportAvailability();
    });
    updateInventoryTransactionMode();

    btnGenInvTransactions?.addEventListener('click', function () {
        const range = getInventoryTransactionRange();
        if (!range) {
            showInventoryToast('Choose a valid date period. Date From must be on or before Date To.');
            return;
        }
        const from = range.start;
        const to = range.end;
        const requestSequence = ++inventoryTransactionRequestSequence;
        generatedInventoryTransactions = false;
        setInventoryTransactionExportAvailability();
        btnGenInvTransactions.disabled = true;
        const originalLabel = btnGenInvTransactions.textContent;
        btnGenInvTransactions.textContent = 'Generating...';
        inventoryTransactionsBody.innerHTML = '<tr><td colspan="5" class="empty-state">Loading inventory transactions...</td></tr>';
        const query = new URLSearchParams({ api: 'get_transaction_report', from: from, to: to });
        fetch('inventory.php?' + query.toString())
            .then(function (response) {
                if (requestSequence !== inventoryTransactionRequestSequence) return null;
                if (!response.ok) throw new Error('Unable to load inventory transactions.');
                return response.json();
            })
            .then(function (data) {
                if (requestSequence !== inventoryTransactionRequestSequence || data === null) return;
                if (data?.error) throw new Error(data.error);
                const rows = data.rows || [];
                generatedInventoryTransactionPeriod = range.label;
                if (invTransactionPeriod) invTransactionPeriod.textContent = range.label;
                if (invTransactionCount) invTransactionCount.textContent = String(rows.length);
                if (!rows.length) {
                    inventoryTransactionsBody.innerHTML = '<tr><td colspan="5" class="empty-state">No inventory transactions match this date range.</td></tr>';
                    generatedInventoryTransactions = true;
                    setInventoryTransactionExportAvailability();
                    return;
                }
                inventoryTransactionsBody.innerHTML = rows.map(function (row) {
                    const added = Number(row.quantity_added) || 0;
                    const removed = Number(row.quantity_removed) || 0;
                    const movementKind = getInventoryMovementKind(row.movement_type, added, removed);
                    let quantity = '<span class="muted-text">&mdash;</span>';
                    if (added > 0 && removed > 0) {
                        quantity = '<span class="ih-quantity-in">' + escapeHtml(formatQty(added, row.unit)) + '</span><br><span class="ih-quantity-out">' + escapeHtml(formatQty(removed, row.unit)) + '</span>';
                    } else if (added > 0) {
                        quantity = '<span class="ih-quantity-in">' + escapeHtml(formatQty(added, row.unit)) + '</span>';
                    } else if (removed > 0) {
                        quantity = '<span class="ih-quantity-out">' + escapeHtml(formatQty(removed, row.unit)) + '</span>';
                    }
                    return '<tr data-inv-movement-kind="' + movementKind + '">' +
                        '<td class="ih-date-cell">' + escapeHtml(formatDateTime12h(row.movement_date)) + '</td>' +
                        '<td class="ih-item-name">' + escapeHtml(row.item_name || '') + '</td>' +
                        '<td>' + renderInventoryMovementText(row.movement_type, movementKind) + '</td>' +
                        '<td class="numeric ih-quantity-cell">' + quantity + '</td>' +
                        '<td>' + (displayInventoryProcessorName(row.processed_by) ? escapeHtml(displayInventoryProcessorName(row.processed_by)) : '<span class="muted-text">&mdash;</span>') + '</td>' +
                        '</tr>';
                }).join('');
                generatedInventoryTransactions = true;
                setInventoryTransactionExportAvailability();
            })
            .catch(function (error) {
                if (requestSequence !== inventoryTransactionRequestSequence) return;
                generatedInventoryTransactions = false;
                inventoryTransactionsBody.innerHTML = '<tr><td colspan="5" class="empty-state">Unable to load inventory transactions.</td></tr>';
                showInventoryToast(error.message || 'Unable to load inventory transactions.');
                setInventoryTransactionExportAvailability();
            })
            .finally(function () {
                if (requestSequence !== inventoryTransactionRequestSequence) return;
                btnGenInvTransactions.disabled = false;
                btnGenInvTransactions.textContent = originalLabel;
            });
    });

    [invTransactionDate, invTransactionFrom, invTransactionTo, invTransactionWeek, invTransactionMonth].forEach(function (field) {
        field?.addEventListener('change', function () {
            inventoryTransactionRequestSequence += 1;
            btnGenInvTransactions.disabled = false;
            generatedInventoryTransactions = false;
            if (invTransactionPeriod) invTransactionPeriod.textContent = 'Select a period';
            if (invTransactionCount) invTransactionCount.textContent = '0';
            if (inventoryTransactionsBody) inventoryTransactionsBody.innerHTML = '<tr><td colspan="5" class="empty-state">Generate the report for the selected period.</td></tr>';
            setInventoryTransactionExportAvailability();
        });
    });

    function getCurrentInventoryTransactionTable() {
        if (!generatedInventoryTransactions) return null;
        const table = document.getElementById('inventoryTransactionsTable');
        if (!table) return null;
        const tableClone = table.cloneNode(true);
        tableClone.querySelectorAll('tr[hidden]').forEach(function (row) { row.remove(); });
        const rowCount = tableClone.querySelectorAll('tbody tr[data-inv-movement-kind]').length;
        if (!rowCount) return null;
        const period = generatedInventoryTransactionPeriod;
        const footer = document.createElement('tfoot');
        footer.innerHTML = '<tr class="excel-total-row"><td colspan="5">TRANSACTIONS LISTED (' + rowCount + ')</td></tr>';
        tableClone.appendChild(footer);
        return { table: tableClone, rowCount: rowCount, period: period };
    }

    function printCurrentInventoryTransactions() {
        if (!window.KatungganPlainPrint) return;
        const report = getCurrentInventoryTransactionTable();
        if (!report) return;
        window.KatungganPlainPrint({
            title: 'INVENTORY TRANSACTION REPORT',
            documentTitle: 'Katunggan_Inventory_Transactions',
            subtitle: 'All Transactions',
            period: report.period,
            orientation: 'landscape',
            centerHeader: true,
            showPrintTimestamp: false,
            showSignatureFooter: false,
            meta: [{ label: 'Transactions Listed', value: String(report.rowCount) }],
            tableHtml: report.table.outerHTML
        });
    }

    function exportCurrentInventoryTransactionsExcel() {
        const report = getCurrentInventoryTransactionTable();
        if (!report) return;
        const tableRows = Array.from(report.table.querySelectorAll('tbody tr[data-inv-movement-kind]'));
        const columns = ['Date & Time', 'Item Name', 'Movement', 'Quantity', 'Processed By'];
        const columnName = function (number) { return String.fromCharCode(64 + number); };
        const cell = function (reference, value, bold) {
            return '<c r="' + reference + '" t="inlineStr"' + (bold ? ' s="1"' : '') + '><is><t xml:space="preserve">' + escapeInventoryXml(value) + '</t></is></c>';
        };
        let sheetRows = '<row r="1">' + cell('A1', window.KatungganSettings.businessName + ' - INVENTORY TRANSACTION REPORT', true) + '</row>';
        sheetRows += '<row r="2">' + cell('A2', 'Reporting Period: ' + report.period) + '</row>';
        sheetRows += '<row r="4" ht="22" customHeight="1">' + columns.map(function (header, index) { return cell(columnName(index + 1) + '4', header, true); }).join('') + '</row>';
        tableRows.forEach(function (row, index) {
            const rowNumber = index + 5;
            sheetRows += '<row r="' + rowNumber + '">' + Array.from(row.cells).map(function (tableCell, cellIndex) {
                return cell(columnName(cellIndex + 1) + rowNumber, tableCell.textContent.trim().replace(/\s+/g, ' '));
            }).join('') + '</row>';
        });
        const lastRow = Math.max(4, tableRows.length + 4);
        const worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' +
            '<cols><col min="1" max="1" width="22" customWidth="1"/><col min="2" max="2" width="34" customWidth="1"/><col min="3" max="3" width="16" customWidth="1"/><col min="4" max="4" width="20" customWidth="1"/><col min="5" max="5" width="24" customWidth="1"/></cols>' +
            '<sheetData>' + sheetRows + '</sheetData><autoFilter ref="A4:E' + lastRow + '"/><pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup orientation="landscape" paperSize="9" fitToWidth="1" fitToHeight="0"/></worksheet>';
        const files = [
            { name: '[Content_Types].xml', content: '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>' },
            { name: '_rels/.rels', content: '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' },
            { name: 'xl/workbook.xml', content: '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Transactions" sheetId="1" r:id="rId1"/></sheets></workbook>' },
            { name: 'xl/_rels/workbook.xml.rels', content: '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>' },
            { name: 'xl/styles.xml', content: '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="1"><fill><patternFill patternType="none"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" applyFont="1" applyAlignment="1" xfId="0"><alignment horizontal="center" vertical="center" wrapText="0"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>' },
            { name: 'xl/worksheets/sheet1.xml', content: worksheet }
        ];
        const date = new Date().toISOString().slice(0, 10);
        const url = URL.createObjectURL(new Blob([createInventoryStoredZip(files)], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'Katunggan_Inventory_Transactions_' + date + '.xlsx';
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(function () { URL.revokeObjectURL(url); }, 1500);
    }

    btnInvTransactionPdf?.addEventListener('click', function () {
        closeInvReportExportMenu();
        printCurrentInventoryTransactions();
    });
    btnInvTransactionExcel?.addEventListener('click', function () {
        closeInvReportExportMenu();
        exportCurrentInventoryTransactionsExcel();
    });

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
                    html += '<td class="numeric" style="text-align:center"><strong>' + formatQty(r.current_stock, r.unit) + '</strong></td>';
                    html += '<td class="numeric" style="text-align:center">' + formatQty(r.reorder_level, r.unit) + '</td>';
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
        const selectedStat = statSelect ? statSelect.options[statSelect.selectedIndex]?.text || 'All Status' : 'All Status';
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
                centerHeader: true,
                showPrintTimestamp: false,
                showSignatureFooter: false,
                subtitle: 'Stock-On-Hand, Minimum Stock Levels & Reorder Status',
                period: 'As of ' + window.KatungganSettings.formatDate(new Date().toISOString()),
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
        const headers = ['Item Code', 'Product Name', 'Category', 'Unit', 'On-Hand Stock', 'Minimum Stock Level', 'Status'];
        const xmlTextCell = (reference, value, style) => '<c r="' + reference + '" t="inlineStr"' + (style ? ' s="' + style + '"' : '') + '><is><t xml:space="preserve">' + escapeInventoryXml(value) + '</t></is></c>';
        const xmlNumberCell = (reference, value, style) => {
            const number = Number(value);
            return Number.isFinite(number) ? '<c r="' + reference + '"' + (style ? ' s="' + style + '"' : '') + '><v>' + number + '</v></c>' : xmlTextCell(reference, '');
        };
        const columnName = number => String.fromCharCode(64 + number);
        let sheetRows = '<row r="1">' + xmlTextCell('A1', window.KatungganSettings.businessName + ' - INVENTORY STOCK SHEET & COUNT REPORT', 1) + '</row>';
        sheetRows += '<row r="2">' + xmlTextCell('A2', 'Generated: ' + window.KatungganSettings.formatDate(new Date().toISOString())) + '</row>';
        sheetRows += '<row r="3">' + xmlTextCell('A3', 'Category: ' + (generatedInvFilters.category || 'All Categories')) + xmlTextCell('B3', 'Status: ' + (generatedInvFilters.status || 'All Status')) + '</row>';
        sheetRows += '<row r="5" ht="22" customHeight="1">' + headers.map((header, index) => xmlTextCell(columnName(index + 1) + '5', header, 1)).join('') + '</row>';
        invRows.forEach(function (row, index) {
            const rowNumber = index + 6;
            const values = [
                xmlTextCell('A' + rowNumber, row.item_code || ''),
                xmlTextCell('B' + rowNumber, row.name || ''),
                xmlTextCell('C' + rowNumber, row.category || ''),
                xmlTextCell('D' + rowNumber, row.unit || ''),
                xmlNumberCell('E' + rowNumber, row.current_stock, 2),
                xmlNumberCell('F' + rowNumber, row.reorder_level, 2),
                xmlTextCell('G' + rowNumber, row.stock_status || '')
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
            { name: 'xl/styles.xml', content: '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="&quot;' + window.KatungganSettings.currencySymbol + '&quot;#,##0.00"/><numFmt numFmtId="165" formatCode="0.###"/></numFmts><fonts count="2"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDCE3EA"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="1" borderId="0" applyFont="1" applyFill="1" applyAlignment="1" xfId="0"><alignment horizontal="center" vertical="center" wrapText="0"/></xf><xf numFmtId="165" fontId="0" fillId="0" borderId="0" applyNumberFormat="1" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1" xfId="0"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>' },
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

});
