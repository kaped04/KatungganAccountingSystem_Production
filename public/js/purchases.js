/**
 * Katunggan Cove Resort Management & Accounting System
 * JavaScript for Purchase Orders & Payables Module
 */

document.addEventListener('DOMContentLoaded', function () {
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
        if (['createPoModal', 'quickAddInventoryModal'].includes(modal.id)) {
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
        if (['createPoModal', 'quickAddInventoryModal'].includes(modal.id) && modal.dataset.cleanState !== getModalState(modal)) {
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
            if (modal === closeConfirmModal) return;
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
        if (amount === null || amount === undefined || amount === '') return '—';
        return '₱' + Number(amount || 0).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function formatDisplayDate(value) {
        const text = String(value || '');
        const match = text.match(/^(\d{4})-(\d{2})-(\d{2})(.*)$/);
        if (!match) return text;
        return match[2] + '-' + match[3] + '-' + match[1] + match[4].replace('T', ' ');
    }

    function formatQty(qty, unit = '') {
        if (qty === null || qty === undefined || qty === '') {
            return '—';
        }
        const val = Number(qty);
        if (isNaN(val)) return '—';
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
        const clearButton = newRow.querySelector('.po-item-clear-btn');
        const results = newRow.querySelector('.po-item-search-results');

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
                        clearButton.hidden = false;
                        unitInput.value = option.dataset.unit || '-';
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
            }
        }

        function syncExactMatch() {
            const val = searchInput.value.trim().toLowerCase();
            if (!val) {
                select.value = '';
                unitInput.value = '-';
                clearButton.hidden = true;
                return;
            }
            if (!select.value) {
                const match = Array.from(select.options).slice(1).find(function (opt) {
                    return opt.textContent.trim().toLowerCase() === val;
                });
                if (match) {
                    select.value = match.value;
                    unitInput.value = match.dataset.unit || '-';
                    clearButton.hidden = false;
                }
            }
        }

        searchInput.addEventListener('input', function () {
            clearButton.hidden = this.value === '';
            if (this.value.trim() === '') {
                results.hidden = true;
                return;
            }
            // Editing the search clears the prior selection until a result is chosen.
            select.value = '';
            unitInput.value = '-';
            showItemResults();
        });
        searchInput.addEventListener('change', syncExactMatch);
        clearButton.addEventListener('click', function () {
            searchInput.value = '';
            select.value = '';
            unitInput.value = '-';
            clearButton.hidden = true;
            results.hidden = true;
            searchInput.focus();
        });
        searchInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                showItemResults();
            }
        });

        searchInput.addEventListener('blur', function () {
            syncExactMatch();
            // Allow the result's Select button to receive its click before hiding.
            window.setTimeout(function () {
                if (!results.contains(document.activeElement)) results.hidden = true;
            }, 150);
        });

        if (selectedItemId && select.selectedOptions[0]) {
            searchInput.value = select.selectedOptions[0].textContent.trim();
            clearButton.hidden = false;
        }

        newRow.querySelector('.item-qty')?.addEventListener('input', calculatePoTotals);
        newRow.querySelector('.item-cost')?.addEventListener('input', calculatePoTotals);

        newRow.querySelector('.btn-remove-row')?.addEventListener('click', function () {
            results?.remove();
            newRow.remove();
            calculatePoTotals();
        });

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
            alert('Please add at least one line item to the purchase order.');
            return;
        }

        // Auto-match if user typed product name without clicking dropdown
        rows.forEach(function (row) {
            const sel = row.querySelector('.item-select');
            const search = row.querySelector('.po-item-search');
            if (sel && search && !sel.value && search.value.trim()) {
                const text = search.value.trim().toLowerCase();
                const match = Array.from(sel.options).slice(1).find(function (opt) {
                    return opt.textContent.trim().toLowerCase() === text;
                });
                if (match) {
                    sel.value = match.value;
                }
            }
        });

        const missingItem = rows.some(function (row) {
            return !row.querySelector('.item-select')?.value;
        });
        if (missingItem) {
            event.preventDefault();
            alert('Search for and select an inventory item for each order line.');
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
            alert('Please enter a product name.');
            return;
        }

        if (!cat) {
            alert('Please enter a category.');
            return;
        }

        if (unit === 'other' && !customUnit) {
            alert('Please specify the custom unit of measure.');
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
                alert(data.error);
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
                    targetRow.querySelector('.po-item-clear-btn').hidden = false;
                }

                targetRow?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

                resetQuickAddModal('');
                closeModal(quickAddInventoryModal);
            }
        })
        .catch(function () {
            alert('Failed to register item. Please try again.');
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
    let receiptGroupCounter = 0;
    let receiptItems = [];
    let receiptDefaultSupplier = '';
    const receiptAssignments = new Map();

    function receiptLocalDateTime() {
        const now = new Date();
        const pad = function (value) { return String(value).padStart(2, '0'); };
        return now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate())
            + 'T' + pad(now.getHours()) + ':' + pad(now.getMinutes());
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
        const amountPaid = group.querySelector('.rcv-group-amount-paid');
        if (amountPaid) {
            amountPaid.max = total.toFixed(2);
            amountPaid.setCustomValidity(
                amountPaid.value !== '' && Number(amountPaid.value) > total + 0.009
                    ? 'Amount Paid cannot exceed the receipt group total.'
                    : ''
            );
        }
        group.querySelector('.rcv-group-total').textContent = formatMoney(total);
        group.querySelector('.rcv-group-count').textContent = count + (count === 1 ? ' item selected' : ' items selected');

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
        const activeGroup = groups.reduce(function (latest, group) {
            return !latest || Number(group.dataset.sequence) > Number(latest.dataset.sequence) ? group : latest;
        }, null);

        groups.forEach(function (group) {
            const isActive = group === activeGroup;
            const isCompleted = !isActive;
            const sequence = Number(group.dataset.sequence);
            group.dataset.completed = isCompleted ? 'true' : 'false';
            group.classList.toggle('rcv-group-active', isActive);
            group.classList.toggle('rcv-group-completed', isCompleted);
            group.style.order = isActive ? '0' : String(sequence);
            group.querySelector('h4').textContent = 'Receipt Group ' + sequence
                + (isActive ? ' — New Receipt' : ' — Received');
            group.querySelector('.rcv-remove-group').hidden = groups.length === 1 || isCompleted;
            group.querySelectorAll('input, textarea, select').forEach(function (control) {
                if (control.type === 'checkbox') {
                    control.disabled = isCompleted;
                } else if (control.type === 'file') {
                    control.tabIndex = isCompleted ? -1 : 0;
                    control.style.pointerEvents = isCompleted ? 'none' : '';
                } else if (control.tagName === 'SELECT') {
                    control.tabIndex = isCompleted ? -1 : 0;
                    control.style.pointerEvents = isCompleted ? 'none' : '';
                    control.setAttribute('aria-disabled', isCompleted ? 'true' : 'false');
                } else {
                    control.readOnly = isCompleted;
                }
            });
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
        const invoiceDate = field('date', key + '_invoice_date', groupMeta('invoice_date'), '');
        const invoiceFile = field('file', key + '_invoice_file', '');
        invoiceFile.name = 'invoice_files[' + key + ']';
        invoiceFile.accept = '.pdf,.jpg,.jpeg,.png,.webp';
        const receiptDate = field('datetime-local', key + '_receipt_date', groupMeta('receipt_date'), receiptLocalDateTime());
        receiptDate.dataset.groupRequired = 'true';
        const amountPaid = field('number', key + '_amount_paid', groupMeta('amount_paid'), '0.00');
        amountPaid.className = 'rcv-group-amount-paid';
        amountPaid.step = '0.01';
        amountPaid.min = '0';
        amountPaid.required = true;
        const paymentMethod = document.createElement('select');
        paymentMethod.id = key + '_payment_method';
        paymentMethod.name = groupMeta('payment_method');
        [
            ['Cash', 'Cash'],
            ['Card', 'Card'],
            ['Bank Transfer', 'Bank Transfer'],
            ['Online', 'Online'],
            ['Check', 'Check'],
            ['Other', 'Other']
        ].forEach(function (optionData) {
            const option = document.createElement('option');
            option.value = optionData[0];
            option.textContent = optionData[1];
            paymentMethod.appendChild(option);
        });
        const remarks = document.createElement('textarea');
        remarks.id = key + '_remarks';
        remarks.name = groupMeta('remarks');
        remarks.rows = 2;
        remarks.placeholder = 'Optional receipt remarks';

        const metadata = document.createElement('div');
        metadata.className = 'rcv-group-meta';
        metadata.append(
            addField('Actual Supplier / Store Name *', supplier),
            addField('Invoice / Receipt Number', invoice),
            addField('Invoice Date (optional)', invoiceDate),
            addField('Receipt / Invoice Scan (optional; max 5MB)', invoiceFile, 'rcv-group-field rcv-group-upload'),
            addField('Receipt Date & Time *', receiptDate),
            addField('Amount Paid (₱)', amountPaid),
            addField('Payment Method', paymentMethod),
            addField('Remarks (optional)', remarks, 'rcv-group-field rcv-group-remarks')
        );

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
        ['38%', '13%', '15%', '17%', '17%'].forEach(function (width) {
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
        itemColumnHeading.append(selectAll, document.createTextNode(' Item'));
        const headings = ['Status', 'Qty Ordered', 'Qty Received', 'Total Cost (₱)'];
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
            status.className = 'status-pill status-draft';
            status.textContent = 'Pending';

            const orderedCell = document.createElement('td');
            orderedCell.className = 'rcv-ordered-cell';
            orderedCell.textContent = item.quantity_ordered === null || item.quantity_ordered === ''
                ? '—'
                : formatQty(item.quantity_ordered);
            const statusCell = document.createElement('td');
            statusCell.appendChild(status);

            const quantityInput = field('number', key + '_qty_' + itemId, '', '');
            quantityInput.className = 'rcv-group-quantity';
            quantityInput.step = '0.001';
            quantityInput.min = '0.001';
            quantityInput.disabled = true;
            quantityInput.setAttribute('aria-label', 'Quantity received for ' + (item.item_name || 'item'));
            const costInput = field('number', key + '_cost_' + itemId, '', '');
            costInput.className = 'rcv-group-cost';
            costInput.step = '0.01';
            costInput.min = '0';
            costInput.placeholder = '0.00';
            costInput.disabled = true;
            costInput.setAttribute('aria-label', 'Total cost for ' + (item.item_name || 'item'));
            const itemCell = document.createElement('td');
            itemCell.className = 'rcv-item-cell';
            const itemContent = document.createElement('div');
            itemContent.className = 'rcv-item-content';
            itemContent.append(checkbox, itemTitle);
            itemCell.appendChild(itemContent);
            const quantityCell = document.createElement('td');
            quantityCell.appendChild(quantityInput);
            const costCell = document.createElement('td');
            costCell.appendChild(costInput);
            row.append(itemCell, statusCell, orderedCell, quantityCell, costCell);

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
                } else {
                    if (receiptAssignments.get(itemId) === key) receiptAssignments.delete(itemId);
                    quantityInput.removeAttribute('name');
                    costInput.removeAttribute('name');
                    quantityInput.value = '';
                    costInput.value = '';
                    quantityInput.setCustomValidity('');
                }
                syncReceiptAssignmentOptions();
            });
            [quantityInput, costInput].forEach(function (input) {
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
        total.querySelector('strong').textContent = '₱0.00';
        const receiptDetails = document.createElement('details');
        receiptDetails.className = 'rcv-receipt-details';
        receiptDetails.open = true;
        const detailsSummary = document.createElement('summary');
        detailsSummary.textContent = 'Receipt Details';
        receiptDetails.append(detailsSummary, metadata);
        group.append(header, itemList, total, receiptDetails);
        receiptGroupsContainer.appendChild(group);
        refreshReceiptGroupDisplayOrder();
        syncReceiptAssignmentOptions();
        return group;
    }

    document.getElementById('addReceiptGroupBtn')?.addEventListener('click', function () {
        const activeGroup = receiptGroupsContainer.querySelector('.rcv-group-active');
        const selectedItems = activeGroup ? activeGroup.querySelectorAll('.rcv-item-select:checked') : [];
        if (activeGroup && selectedItems.length === 0) {
            alert('Select at least one PO item for this receipt before adding another group.');
            return;
        }
        if (activeGroup) {
            const supplier = activeGroup.querySelector('[name$="[supplier_name]"]');
            const receiptDate = activeGroup.querySelector('[name$="[receipt_date]"]');
            if (!supplier.value.trim() || !receiptDate.value) {
                alert('Enter the supplier/store name and receipt date & time before adding another group.');
                (supplier.value.trim() ? receiptDate : supplier).focus();
                return;
            }
            for (const checkbox of selectedItems) {
                const row = checkbox.closest('.rcv-item-row');
                const quantity = row.querySelector('.rcv-group-quantity');
                const cost = row.querySelector('.rcv-group-cost');
                if (!quantity.value || Number(quantity.value) <= 0 || !quantity.checkValidity()) {
                    alert('Enter a valid received quantity for each selected item before adding another group.');
                    quantity.focus();
                    return;
                }
                if (!cost.value || Number(cost.value) < 0 || !cost.checkValidity()) {
                    alert('Enter the actual total cost for each selected item before adding another group.');
                    cost.focus();
                    return;
                }
            }
            const amountPaid = activeGroup.querySelector('.rcv-group-amount-paid');
            if (!amountPaid.value || !amountPaid.checkValidity()) {
                alert('Enter an Amount Paid that does not exceed this receipt group total.');
                amountPaid.focus();
                amountPaid.reportValidity();
                return;
            }
            activeGroup.dataset.completed = 'true';
        }
        createReceiptGroup(receiptDefaultSupplier);
    });

    document.querySelectorAll('.open-receive-modal-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            const poId = button.dataset.poId;
            receiptPoId.value = poId;
            receiptKeyInput.value = 'rcv_' + Date.now() + '_' + Math.random().toString(36).slice(2, 11);
            receiptPoNumber.textContent = button.dataset.poNumber || '—';
            receiptTransactionDate.textContent = new Date().toLocaleString();
            receiptGroupsContainer.replaceChildren();
            receiptAssignments.clear();
            receiptItems = [];
            receiptGroupCounter = 0;
            receiptOverallTotal.textContent = formatMoney(0);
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
                    receiptSubmitButton.disabled = false;
                    receiptSubmitButton.textContent = 'Confirm Goods Receipt';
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

    receiptForm?.addEventListener('submit', function (event) {
        const selectedItems = receiptGroupsContainer.querySelectorAll('.rcv-item-select:checked');
        if (selectedItems.length === 0) {
            event.preventDefault();
            alert('Select at least one PO item and enter its received quantity.');
            return;
        }
        for (const checkbox of selectedItems) {
            const row = checkbox.closest('.rcv-item-row');
            const quantity = row.querySelector('.rcv-group-quantity');
            const cost = row.querySelector('.rcv-group-cost');
            if (!quantity.value || Number(quantity.value) <= 0 || !cost.value || Number(cost.value) < 0) {
                event.preventDefault();
                alert('Enter a received quantity and actual total cost for every selected item.');
                (quantity.value ? cost : quantity).focus();
                return;
            }
            if (!quantity.checkValidity()) {
                event.preventDefault();
                quantity.reportValidity();
                return;
            }
            if (!cost.checkValidity()) {
                event.preventDefault();
                cost.reportValidity();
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
            const amountPaid = group.querySelector('.rcv-group-amount-paid');
            const totalCost = Array.from(selected).reduce(function (sum, checkbox) {
                return sum + (Number(checkbox.closest('.rcv-item-row').querySelector('.rcv-group-cost').value) || 0);
            }, 0);
            return !group.querySelector('[name$="[supplier_name]"]').value.trim()
                || !group.querySelector('[name$="[receipt_date]"]').value
                || !amountPaid.value
                || Number(amountPaid.value) > totalCost + 0.009;
        });
        if (invalidGroup) {
            event.preventDefault();
            alert('Enter the supplier/store name and receipt date & time for each group that contains items.');
            return;
        }
        receiptSubmitButton.disabled = true;
        receiptSubmitButton.textContent = 'Recording Goods Receipt...';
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
    // SHORT-CLOSE PO MODAL
    // =========================================================================
    const closePoModal = document.getElementById('closePoModal');
    const closePoId = document.getElementById('closePoId');
    const closePoNumberDisplay = document.getElementById('closePoNumberDisplay');

    document.querySelectorAll('.open-close-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (closePoId) closePoId.value = btn.dataset.poId;
            if (closePoNumberDisplay) closePoNumberDisplay.textContent = btn.dataset.poNumber;
            openModal(closePoModal);
        });
    });

    // =========================================================================
    // SUPPLIER INVOICES (Option C Matching & Clearing)
    // =========================================================================
    const createInvoiceModal = document.getElementById('createInvoiceModal');
    const invPoId = document.getElementById('invPoId');
    const invSupplierName = document.getElementById('invSupplierName');
    const invAmountField = document.getElementById('invAmountField');
    const unbilledMatchBody = document.getElementById('unbilledMatchBody');
    const unreceivedFlagCheckbox = document.getElementById('unreceivedFlagCheckbox');
    const summaryGrniCleared = document.getElementById('summaryGrniCleared');
    const summaryInvoiceAmount = document.getElementById('summaryInvoiceAmount');
    const summaryVariance = document.getElementById('summaryVariance');

    function updateInvoiceMatchingSummary() {
        let totalGrni = 0.0;
        let totalBilled = 0.0;

        if (unbilledMatchBody) {
            unbilledMatchBody.querySelectorAll('.unbilled-match-row').forEach(function (row) {
                const chk = row.querySelector('.match-checkbox');
                if (chk && chk.checked) {
                    const grniVal = parseFloat(chk.dataset.grniValue || 0);
                    const billedInput = row.querySelector('.match-billed-cost');
                    const billedVal = billedInput ? (parseFloat(billedInput.value) || 0) : grniVal;
                    totalGrni += grniVal;
                    totalBilled += billedVal;
                }
            });
        }

        const invTotal = parseFloat(invAmountField?.value || 0) || totalBilled;
        const variance = invTotal - totalGrni;

        if (summaryGrniCleared) summaryGrniCleared.textContent = formatMoney(totalGrni);
        if (summaryInvoiceAmount) summaryInvoiceAmount.textContent = formatMoney(invTotal);
        if (summaryVariance) {
            summaryVariance.textContent = formatMoney(variance);
            if (Math.abs(variance) > 0.01) {
                summaryVariance.style.color = variance > 0 ? '#b91c1c' : '#166534';
            } else {
                summaryVariance.style.color = '#0284c7';
            }
        }
    }

    invAmountField?.addEventListener('input', updateInvoiceMatchingSummary);

    unreceivedFlagCheckbox?.addEventListener('change', function () {
        const matchingSection = document.getElementById('matchingItemsSection');
        if (matchingSection) {
            matchingSection.style.display = this.checked ? 'none' : 'block';
        }
        updateInvoiceMatchingSummary();
    });

    function loadUnbilledReceipts(poId = '', supplier = '') {
        if (!unbilledMatchBody) return;
        unbilledMatchBody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading unbilled receipt items...</td></tr>';

        let url = 'purchases.php?api=get_unbilled_receipts';
        if (poId) url += '&po_id=' + encodeURIComponent(poId);
        if (supplier) url += '&supplier=' + encodeURIComponent(supplier);

        fetch(url)
            .then(function (res) { return res.json(); })
            .then(function (data) {
                const items = data.receipt_items || [];
                if (items.length === 0) {
                    unbilledMatchBody.innerHTML = '<tr><td colspan="6" class="empty-state">No unbilled receipt items available for matching.</td></tr>';
                    updateInvoiceMatchingSummary();
                    return;
                }

                let html = '';
                items.forEach(function (item) {
                    const unbilledQty = parseFloat(item.unbilled_quantity || 0);
                    const unbilledCost = parseFloat(item.estimated_unbilled_cost || 0);

                    html += '<tr class="unbilled-match-row" data-sri-id="' + item.receipt_item_id + '">';
                    html += '<td style="text-align: center;"><input type="checkbox" class="match-checkbox" name="matched_items[' + item.receipt_item_id + '][selected]" value="1" data-grni-value="' + unbilledCost + '" checked></td>';
                    html += '<td><strong>' + item.item_name + '</strong> <span class="muted-text">(' + item.unit + ')</span></td>';
                    html += '<td><span class="status-pill status-draft">' + item.receipt_reference + '</span> ' + (item.po_number ? '· ' + item.po_number : '') + '</td>';
                    html += '<td style="text-align: center;">' + formatQty(unbilledQty, item.unit) + '</td>';
                    html += '<td style="text-align: right; font-weight: 600;">' + formatMoney(unbilledCost) + '</td>';
                    html += '<td style="text-align: right;">';
                    html += '<input type="number" step="0.01" min="0" name="matched_items[' + item.receipt_item_id + '][billed_cost]" value="' + (unbilledCost > 0 ? unbilledCost.toFixed(2) : '') + '" class="match-billed-cost" style="width: 100px; text-align: right; border: 1px solid var(--border); border-radius: 5px; padding: 3px;">';
                    html += '<input type="hidden" name="matched_items[' + item.receipt_item_id + '][billed_qty]" value="' + unbilledQty + '">';
                    html += '</td>';
                    html += '</tr>';
                });

                unbilledMatchBody.innerHTML = html;

                unbilledMatchBody.querySelectorAll('.match-checkbox, .match-billed-cost').forEach(function (el) {
                    el.addEventListener('change', updateInvoiceMatchingSummary);
                    el.addEventListener('input', updateInvoiceMatchingSummary);
                });

                const sumTotal = items.reduce(function (acc, it) { return acc + (parseFloat(it.estimated_unbilled_cost) || 0); }, 0);
                if (invAmountField && (!invAmountField.value || parseFloat(invAmountField.value) <= 0)) {
                    invAmountField.value = sumTotal > 0 ? sumTotal.toFixed(2) : '';
                }

                updateInvoiceMatchingSummary();
            })
            .catch(function () {
                unbilledMatchBody.innerHTML = '<tr><td colspan="6" class="empty-state" style="color: red;">Error loading unbilled receipts.</td></tr>';
            });
    }

    document.querySelectorAll('[data-open-modal="createInvoiceModal"]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (invPoId) invPoId.value = '';
            if (invSupplierName) invSupplierName.value = '';
            if (invAmountField) invAmountField.value = '';
            loadUnbilledReceipts();
            openModal(createInvoiceModal);
        });
    });

    document.querySelectorAll('.quick-invoice-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const poId = btn.dataset.poId || '';
            const supplier = btn.dataset.supplier || '';
            if (invPoId) invPoId.value = poId;
            if (invSupplierName) invSupplierName.value = supplier;
            loadUnbilledReceipts(poId, supplier);
            openModal(createInvoiceModal);
        });
    });

    // =========================================================================
    // RESOLVE GRNI MODAL
    // =========================================================================
    const grniReceiptSelect = document.getElementById('grniReceiptSelect');
    const grniAmountCleared = document.getElementById('grniAmountCleared');

    grniReceiptSelect?.addEventListener('change', function () {
        const opt = this.options[this.selectedIndex];
        if (opt && opt.dataset.balance && grniAmountCleared) {
            grniAmountCleared.value = parseFloat(opt.dataset.balance).toFixed(2);
        }
    });

    // =========================================================================
    // SUPPLIER DISBURSEMENTS (PAYMENTS)
    // =========================================================================
    const recordPaymentModal = document.getElementById('recordPaymentModal');
    const recordPaymentForm = document.getElementById('recordPaymentForm');
    const payInvoiceId = document.getElementById('payInvoiceId');
    const payReceiptId = document.getElementById('payReceiptId');
    const payInvoiceSelect = document.getElementById('payInvoiceSelect');
    const payInvoiceDisplay = document.getElementById('payInvoiceDisplay');
    const payBalanceDisplay = document.getElementById('payBalanceDisplay');
    const payAmount = document.getElementById('payAmount');

    payInvoiceSelect?.addEventListener('change', function () {
        const selected = this.options[this.selectedIndex];
        if (!selected || !selected.value) {
            if (payInvoiceId) payInvoiceId.value = '';
            if (payReceiptId) payReceiptId.value = '';
            if (payInvoiceDisplay) payInvoiceDisplay.textContent = '-';
            if (payBalanceDisplay) payBalanceDisplay.textContent = '₱0.00';
            if (payAmount) {
                payAmount.value = '';
                payAmount.max = '';
            }
            return;
        }

        const itemType = selected.dataset.type || 'invoice';
        const rawId = selected.dataset.id || selected.value.replace(/^(inv_|rcv_)/, '');
        const invNum = selected.dataset.invNumber || selected.text;
        const bal = parseFloat(selected.dataset.balance) || 0;

        if (itemType === 'receipt') {
            if (payReceiptId) payReceiptId.value = rawId;
            if (payInvoiceId) payInvoiceId.value = '';
        } else {
            if (payInvoiceId) payInvoiceId.value = rawId;
            if (payReceiptId) payReceiptId.value = '';
        }

        if (payInvoiceDisplay) payInvoiceDisplay.textContent = invNum;
        if (payBalanceDisplay) payBalanceDisplay.textContent = formatMoney(bal);
        if (payAmount) {
            payAmount.value = bal > 0 ? bal.toFixed(2) : '';
            payAmount.max = bal > 0 ? bal.toFixed(2) : '';
        }
    });

    document.querySelectorAll('.quick-pay-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const invId = btn.dataset.invId;
            const invNum = btn.dataset.invNumber;
            const bal = parseFloat(btn.dataset.balance) || 0;

            if (payInvoiceSelect) {
                payInvoiceSelect.value = 'inv_' + invId;
                if (!payInvoiceSelect.value) {
                    payInvoiceSelect.value = invId;
                }
            }
            if (payInvoiceId) payInvoiceId.value = invId;
            if (payReceiptId) payReceiptId.value = '';
            if (payInvoiceDisplay) payInvoiceDisplay.textContent = invNum;
            if (payBalanceDisplay) payBalanceDisplay.textContent = formatMoney(bal);
            if (payAmount) {
                payAmount.value = bal.toFixed(2);
                payAmount.max = bal.toFixed(2);
            }
            openModal(recordPaymentModal);
        });
    });

    recordPaymentForm?.addEventListener('submit', function (e) {
        const hasInv = payInvoiceId && payInvoiceId.value && parseInt(payInvoiceId.value, 10) > 0;
        const hasRcv = payReceiptId && payReceiptId.value && parseInt(payReceiptId.value, 10) > 0;
        if (!hasInv && !hasRcv) {
            e.preventDefault();
            alert('Please select an outstanding supplier invoice or unpaid goods receipt to settle.');
            return;
        }
    });

    // =========================================================================
    // PO DETAILS MODAL (Enhanced with Native Banner, Audit Trail & Hidden SKU)
    // =========================================================================
    const poDetailsModal = document.getElementById('poDetailsModal');
    const poDetailsBody = document.getElementById('poDetailsBody');
    const poDetailsCancelButton = document.getElementById('poDetailsCancelBtn');

    poDetailsCancelButton?.addEventListener('click', function () {
        closeModal(poDetailsModal);
        if (cancelPoId) cancelPoId.value = this.dataset.poId || '';
        if (cancelPoNumberDisplay) cancelPoNumberDisplay.textContent = this.dataset.poNumber || '—';
        openModal(cancelPoModal);
    });

    document.querySelectorAll('.po-clickable-row').forEach(function (row) {
        const showDetails = function () {
            row.querySelector('.view-po-btn')?.click();
        };
        row.addEventListener('click', function (event) {
            if (event.target.closest('button, a, input, select, textarea, [data-open-modal]')) return;
            showDetails();
        });
        row.addEventListener('keydown', function (event) {
            if (event.target !== row || (event.key !== 'Enter' && event.key !== ' ')) return;
            event.preventDefault();
            showDetails();
        });
    });

    document.querySelectorAll('.view-po-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const poId = btn.dataset.poId;
            if (!poId) return;

            poDetailsBody.innerHTML = '<div class="empty-state">Loading purchase order details...</div>';
            if (poDetailsCancelButton) poDetailsCancelButton.hidden = true;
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
                    const canViewFinancials = data.can_view_financials === true;
                    const canApproveExcess = data.can_approve_excess === true;
                    const csrfToken = data.csrf_token || (document.querySelector('input[name="_csrf"]')?.value || '');

                    let html = '';

                    // 1. Order Info Banner (Clean native styling with separate labels and values)
                    let statusPillClass = 'status-draft';
                    const st = po.status;
                    if (st === 'Pending') statusPillClass = 'status-pending-approval';
                    else if (st === 'Pending Excess Approval') statusPillClass = 'status-pending-approval';
                    else if (st === 'Partially Received') statusPillClass = 'status-partially-received';
                    else if (st === 'Fully Received' || st === 'Received' || st === 'Over-Received') statusPillClass = 'status-fully-received';
                    else if (st === 'Closed') statusPillClass = 'status-draft';
                    else if (st === 'Cancelled' || st === 'Rejected') statusPillClass = 'status-rejected';

                    html += '<div class="order-info-banner">';
                    html += '<div><span class="label">PO Number</span><strong>' + escapeHtml(po.po_number) + '</strong></div>';
                    html += '<div><span class="label">Date Created</span><strong>' + escapeHtml(formatDisplayDate(po.created_at || po.order_date)) + '</strong></div>';
                    html += '<div><span class="label">Original Supplier</span><strong>' + escapeHtml(po.display_supplier || '—') + '</strong></div>';
                    html += '<div><span class="label">Requested By</span><strong>Not separately recorded</strong></div>';
                    html += '<div><span class="label">Encoded By / Created By</span><strong>' + escapeHtml(po.created_by || '—') + '</strong></div>';
                    if (canViewFinancials) {
                        html += '<div><span class="label">Total Cost</span><strong>' + (po.grand_total_display || '—') + '</strong></div>';
                    }
                    html += '<div><span class="label">Current Status</span><div><span class="status-pill ' + statusPillClass + '">' + escapeHtml(po.status) + '</span></div></div>';
                    html += '</div>';

                    // Closed Order Banner
                    if (po.status === 'Closed') {
                        html += '<div class="notice notice-warning" style="margin-bottom: 16px;"><strong>Order Short-Closed:</strong> Closed by ' + (po.closed_by || 'Management') + ' on ' + (po.closed_at || '—') + '. Reason: <em>' + (po.close_reason || 'Unfulfilled balance short-closed.') + '</em></div>';
                    }

                    if (po.remarks) {
                        html += '<div style="font-size: 13px; color: var(--text-muted); margin-bottom: 12px;"><strong>Order Notes:</strong> ' + po.remarks + '</div>';
                    }

                    const pendingItems = items.filter(function (item) {
                        return item.is_pending_receivable === true;
                    });

                    html += '<h3 style="font-size: 14.5px; color: var(--primary); margin: 14px 0 8px 0; font-weight: 700;">Received Items</h3>';
                    html += '<div class="table-wrap"><table class="data-table"><thead><tr>';
                    html += '<th>Item Name</th><th class="numeric">Qty Ordered</th><th class="numeric">Qty Received / Qty Pending</th><th>Status</th><th class="numeric">Actual Line Total / PO Line Total</th>';
                    html += '</tr></thead><tbody>';
                    if (pendingItems.length === 0) {
                        html += '<tr><td colspan="5" class="empty-state">No pending PO items are available.</td></tr>';
                    }
                    pendingItems.forEach(function (it) {
                        const orderedQty = it.quantity_ordered === null || it.quantity_ordered === ''
                            ? null
                            : parseFloat(it.quantity_ordered);
                        const cancelledQty = parseFloat(it.quantity_cancelled || 0);
                        const pendingQty = it.remaining_qty !== null && it.remaining_qty !== undefined
                            ? it.remaining_qty
                            : (orderedQty === null ? null : Math.max(0, orderedQty - cancelledQty));

                        html += '<tr>';
                        html += '<td><strong style="font-size: 13px;">' + escapeHtml(it.item_name || 'Item') + '</strong> <span class="muted-text" style="font-size: 12px;">[' + escapeHtml(it.unit || 'unit') + ']</span></td>';
                        html += '<td class="numeric">' + formatQty(it.quantity_ordered) + '</td>';
                        html += '<td class="numeric"><strong>' + formatQty(pendingQty) + '</strong></td>';
                        html += '<td><span class="status-pill status-draft">Pending</span></td>';
                        html += '<td class="numeric">' + (canViewFinancials ? escapeHtml(it.po_line_total_display || '—') : 'Restricted') + '</td>';
                        html += '</tr>';
                    });
                    html += '</tbody></table></div>';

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
                            html += '<div class="description-sub">' + escapeHtml(formatDisplayDate(r.receipt_date)) + ' · ' + escapeHtml(r.supplier_name || 'Supplier not recorded') + '</div></div>';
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
                            html += '<div><span class="label">Invoice / Receipt #</span><strong>' + escapeHtml(r.invoice_number || '—') + '</strong>';
                            if (r.invoice_date) html += '<div class="description-sub">Invoice date: ' + escapeHtml(formatDisplayDate(r.invoice_date)) + '</div>';
                            if (r.invoice_attachment_url) {
                                html += '<div><a href="' + escapeHtml(r.invoice_attachment_url) + '" target="_blank" rel="noopener noreferrer">View Scan</a></div>';
                            }
                            html += '</div>';
                            html += '<div><span class="label">Receipt Total</span><strong>' + (canViewFinancials && r.total_receipt_cost !== null ? formatMoney(parseFloat(r.total_receipt_cost || 0)) : (canViewFinancials ? '—' : 'Restricted')) + '</strong></div>';
                            html += '<div><span class="label">Payment</span>';
                            const receiptTotal = parseFloat(r.total_receipt_cost || 0);
                            let amountPaid = parseFloat(r.amount_paid || 0);
                            if (amountPaid <= 0.009 && r.payment_status === 'Paid') {
                                amountPaid = receiptTotal;
                            }
                            if (amountPaid >= receiptTotal - 0.009 && receiptTotal > 0) {
                                html += '<span class="status-pill status-fully-received">Paid</span>';
                            } else if (amountPaid > 0.009) {
                                html += '<span class="status-pill status-pending-approval">Partially Paid</span>';
                            } else {
                                html += '<span class="status-pill status-pending-approval">Unpaid</span>';
                            }
                            if (amountPaid > 0.009 && canViewFinancials) {
                                html += '<div class="description-sub">' + formatMoney(amountPaid) + ' via ' + escapeHtml(r.payment_method || 'Cash') + '</div>';
                            }
                            html += '</div></div>';
                            html += '<div class="table-wrap receipt-history-items-wrap"><table class="data-table receipt-history-items"><thead><tr>';
                            html += '<th>Item</th><th class="numeric">Qty Ordered</th><th class="numeric">Qty Received</th><th class="numeric">Unit Cost</th><th class="numeric">Total Cost</th>';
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
                                const actualUnitCost = receivedQty > 0 && lineCost !== null
                                    ? lineCost / receivedQty
                                    : (item.received_unit_cost || item.unit_cost || null);
                                html += '<tr>';
                                const itemStatus = receivedQty > 0 ? 'Received' : 'Pending';
                                html += '<td>' + escapeHtml(item.item_name || 'Item') + (item.unit ? ' [' + escapeHtml(item.unit) + ']' : '')
                                    + ' <span class="status-pill ' + (itemStatus === 'Received' ? 'status-fully-received' : 'status-draft') + '">' + itemStatus + '</span></td>';
                                html += '<td class="numeric">' + formatQty(item.quantity_ordered) + '</td>';
                                html += '<td class="numeric">' + formatQty(item.quantity_received) + '</td>';
                                html += '<td class="numeric">' + (canViewFinancials && actualUnitCost !== null ? formatMoney(parseFloat(actualUnitCost)) : (canViewFinancials ? '—' : 'Restricted')) + '</td>';
                                html += '<td class="numeric">' + (canViewFinancials && lineCost !== null ? formatMoney(lineCost) : (canViewFinancials ? '—' : 'Restricted')) + '</td>';
                                html += '</tr>';
                            });
                            if (!r.items || r.items.length === 0) {
                                html += '<tr><td colspan="5" class="muted-text">No receipt item details are available.</td></tr>';
                            }
                            html += '</tbody></table></div>';
                            html += '<div class="receipt-history-footer"><div><strong>Received by:</strong> ' + escapeHtml(r.received_by || '—');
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

                                    html += '<form method="POST" action="purchases.php" style="margin: 0;" onsubmit="var re=prompt(\'Reason for rejecting excess:\'); if(!re) return false; this.rejection_reason.value=re;">';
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
                        html += '<div class="notice notice-error" style="margin-top: 14px;"><strong>Order Cancelled:</strong> This purchase order has been cancelled. No invoices or delivery receipts can be issued.</div>';
                    }

                    poDetailsBody.innerHTML = html;
                    const canCancelThisOrder = data.can_cancel_po
                        && po.status === 'Pending'
                        && parseFloat(po.total_received || 0) <= 0.0001;
                    if (poDetailsCancelButton) {
                        poDetailsCancelButton.hidden = !canCancelThisOrder;
                        poDetailsCancelButton.dataset.poId = canCancelThisOrder ? String(po.id) : '';
                        poDetailsCancelButton.dataset.poNumber = canCancelThisOrder ? String(po.po_number || '') : '';
                    }

                })
                .catch(function () {
                    poDetailsBody.innerHTML = '<div class="empty-state" style="color: red;">Error loading purchase order details.</div>';
                });
        });
    });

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
    // SECTION 14: PURCHASE & PAYABLES REPORTS
    // =========================================================================
    const btnGenPurchaseReport = document.getElementById('btnGenPurchaseReport');
    const btnExportPurchaseCsv = document.getElementById('btnExportPurchaseCsv');
    const btnPrintPurchaseReport = document.getElementById('btnPrintPurchaseReport');
    const repType = document.getElementById('repType');
    const repDateFrom = document.getElementById('repDateFrom');
    const repDateTo = document.getElementById('repDateTo');
    const repStatus = document.getElementById('repStatus');
    const purchaseReportHead = document.getElementById('purchaseReportHead');
    const purchaseReportBody = document.getElementById('purchaseReportBody');
    let purchaseReportRows = [];

    btnGenPurchaseReport?.addEventListener('click', function () {
        const type = repType?.value || 'orders';
        const dFrom = repDateFrom?.value || '';
        const dTo = repDateTo?.value || '';
        const st = repStatus?.value || '';

        purchaseReportBody.innerHTML = '<tr><td colspan="7" class="empty-state">Generating report...</td></tr>';

        fetch('purchases.php?api=get_purchase_report&report_type=' + encodeURIComponent(type) + '&date_from=' + encodeURIComponent(dFrom) + '&date_to=' + encodeURIComponent(dTo) + '&status=' + encodeURIComponent(st))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                purchaseReportRows = data.rows || [];

                if (type === 'orders') {
                    purchaseReportHead.innerHTML = '<tr><th>PO Number</th><th>Order Date</th><th>Supplier / Store</th><th>Status</th><th class="numeric">Items Count</th><th class="numeric">Total Amount (₱)</th></tr>';

                    if (purchaseReportRows.length === 0) {
                        purchaseReportBody.innerHTML = '<tr><td colspan="6" class="empty-state">No purchase orders found matching criteria.</td></tr>';
                        return;
                    }

                    let html = '';
                    purchaseReportRows.forEach(function (r) {
                        html += '<tr>';
                        html += '<td><strong>' + r.po_number + '</strong></td>';
                        html += '<td>' + formatDisplayDate(r.order_date) + '</td>';
                        html += '<td>' + r.display_supplier + '</td>';
                        html += '<td>' + r.status + '</td>';
                        html += '<td class="numeric">' + r.item_count + '</td>';
                        html += '<td class="numeric"><strong>' + r.total_formatted + '</strong></td>';
                        html += '</tr>';
                    });
                    purchaseReportBody.innerHTML = html;
                } else if (type === 'payables') {
                    purchaseReportHead.innerHTML = '<tr><th>Invoice #</th><th>Invoice Date</th><th>Due Date</th><th>Supplier</th><th>PO #</th><th class="numeric">Invoiced</th><th class="numeric">Paid</th><th class="numeric">Balance</th><th>Status</th></tr>';

                    if (purchaseReportRows.length === 0) {
                        purchaseReportBody.innerHTML = '<tr><td colspan="9" class="empty-state">No payables found matching criteria.</td></tr>';
                        return;
                    }

                    let html = '';
                    purchaseReportRows.forEach(function (r) {
                        html += '<tr>';
                        html += '<td><strong>' + r.invoice_number + '</strong></td>';
                        html += '<td>' + formatDisplayDate(r.invoice_date) + '</td>';
                        html += '<td>' + formatDisplayDate(r.due_date || '—') + '</td>';
                        html += '<td>' + r.display_supplier + '</td>';
                        html += '<td>' + (r.po_number || '—') + '</td>';
                        html += '<td class="numeric">' + r.amount_formatted + '</td>';
                        html += '<td class="numeric">' + r.paid_formatted + '</td>';
                        html += '<td class="numeric" style="color: #b91c1c;"><strong>' + r.balance_formatted + '</strong></td>';
                        html += '<td>' + r.status + '</td>';
                        html += '</tr>';
                    });
                    purchaseReportBody.innerHTML = html;
                }
            });
    });

    btnExportPurchaseCsv?.addEventListener('click', function () {
        if (purchaseReportRows.length === 0) {
            alert('Please generate the report before exporting.');
            return;
        }

        const type = repType?.value || 'orders';
        const dFrom = repDateFrom?.value || 'all';
        const dTo = repDateTo?.value || 'all';
        let csv = '\uFEFF';

        if (type === 'orders') {
            csv += 'PO Number,Order Date,Supplier,Status,Item Count,Total Amount\n';
            purchaseReportRows.forEach(function (r) {
                const amountVal = (r.priced_subtotal !== undefined && r.priced_subtotal !== null)
                    ? Number(r.priced_subtotal).toFixed(2)
                    : '';
                csv += [
                    '"' + (r.po_number || '').replace(/"/g, '""') + '"',
                    '"' + (r.order_date || '').replace(/"/g, '""') + '"',
                    '"' + (r.display_supplier || '').replace(/"/g, '""') + '"',
                    '"' + (r.status || '').replace(/"/g, '""') + '"',
                    Number(r.item_count || 0),
                    amountVal
                ].join(',') + '\n';
            });
        } else {
            csv += 'Invoice Number,Invoice Date,Due Date,Supplier,PO Number,Invoiced Amount,Total Paid,Balance,Status\n';
            purchaseReportRows.forEach(function (r) {
                csv += [
                    '"' + (r.invoice_number || '').replace(/"/g, '""') + '"',
                    '"' + (r.invoice_date || '').replace(/"/g, '""') + '"',
                    '"' + (r.due_date || '').replace(/"/g, '""') + '"',
                    '"' + (r.display_supplier || '').replace(/"/g, '""') + '"',
                    '"' + (r.po_number || '').replace(/"/g, '""') + '"',
                    Number(r.amount || 0).toFixed(2),
                    Number(r.total_paid || 0).toFixed(2),
                    Number(r.outstanding_balance || 0).toFixed(2),
                    '"' + (r.status || '').replace(/"/g, '""') + '"'
                ].join(',') + '\n';
            });
        }

        const safePrefix = type === 'orders' ? 'Katunggan_Purchase_Orders' : 'Katunggan_Supplier_Payables';
        const safePeriod = `${dFrom}_to_${dTo}`.replace(/[^a-zA-Z0-9_-]+/g, '_');
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${safePrefix}_${safePeriod}.csv`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    });

    btnPrintPurchaseReport?.addEventListener('click', function () {
        const printTable = document.getElementById('purchaseReportTable');
        if (!printTable) return;
        const type = document.getElementById('repType')?.value || 'orders';
        const isOrders = type === 'orders';
        const title = isOrders ? 'PURCHASE ORDERS REPORT' : 'SUPPLIER PAYABLES REPORT';
        const fromDate = document.getElementById('repDateFrom')?.value || 'All';
        const toDate = document.getElementById('repDateTo')?.value || 'Present';
        const statSelect = document.getElementById('repStatus');
        const selectedStat = statSelect ? statSelect.options[statSelect.selectedIndex]?.text || 'All Statuses' : 'All Statuses';
        const rowCount = document.querySelectorAll('#purchaseReportBody tr:not(:has(.empty-state))').length;

        const tableClone = printTable.cloneNode(true);
        if (purchaseReportRows.length > 0) {
            let tfoot = tableClone.querySelector('tfoot');
            if (!tfoot) {
                tfoot = document.createElement('tfoot');
                tableClone.appendChild(tfoot);
            }
            if (isOrders) {
                let totalItems = 0;
                let totalAmount = 0;
                purchaseReportRows.forEach(function (r) {
                    totalItems += Number(r.item_count || 0);
                    totalAmount += Number(r.priced_subtotal || 0);
                });
                tfoot.innerHTML = `
                    <tr class="excel-total-row">
                        <td colspan="4"><strong>TOTAL PURCHASE ORDERS (${purchaseReportRows.length} orders)</strong></td>
                        <td class="numeric"><strong>${totalItems}</strong></td>
                        <td class="numeric"><strong>₱${totalAmount.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
                    </tr>
                `;
            } else {
                let totalInvoiced = 0;
                let totalPaid = 0;
                let totalBalance = 0;
                purchaseReportRows.forEach(function (r) {
                    totalInvoiced += Number(r.amount || 0);
                    totalPaid += Number(r.total_paid || 0);
                    totalBalance += Number(r.outstanding_balance || 0);
                });
                tfoot.innerHTML = `
                    <tr class="excel-total-row">
                        <td colspan="5"><strong>TOTAL PAYABLES (${purchaseReportRows.length} invoices)</strong></td>
                        <td class="numeric"><strong>₱${totalInvoiced.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
                        <td class="numeric"><strong>₱${totalPaid.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
                        <td class="numeric"><strong>₱${totalBalance.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
                        <td></td>
                    </tr>
                `;
            }
        }

        const periodStr = `${formatDisplayDate(fromDate)} to ${formatDisplayDate(toDate)}`;
        if (window.KatungganPlainPrint) {
            window.KatungganPlainPrint({
                title: title,
                subtitle: isOrders ? 'Procurement Orders, Fulfillment Status & Vendor Commitments' : 'Vendor Invoices, Disbursements & Outstanding Payables',
                period: periodStr,
                meta: [
                    { label: 'Report', value: isOrders ? 'Purchase Orders' : 'Supplier Payables' },
                    { label: 'Period', value: periodStr },
                    { label: 'Status Filter', value: selectedStat },
                    { label: 'Records', value: String(rowCount) }
                ],
                orientation: 'landscape',
                tableHtml: tableClone.outerHTML
            });
        }
    });

    // =========================================================================
    // CONTEXTUAL ACTIONS MENU & DROPDOWNS
    // =========================================================================
    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('.action-menu-trigger');
        const openDropdowns = document.querySelectorAll('.action-menu-dropdown.show');

        if (trigger) {
            e.preventDefault();
            e.stopPropagation();
            const wrap = trigger.closest('.action-dropdown-wrap');
            const dropdown = wrap?.querySelector('.action-menu-dropdown');
            const isAlreadyOpen = dropdown?.classList.contains('show');

            // Close all currently open dropdowns
            openDropdowns.forEach(function (d) {
                d.classList.remove('show');
                d.closest('.action-dropdown-wrap')?.querySelector('.action-menu-trigger')?.setAttribute('aria-expanded', 'false');
            });

            // Toggle target dropdown
            if (!isAlreadyOpen && dropdown) {
                dropdown.classList.add('show');
                trigger.setAttribute('aria-expanded', 'true');

                // Smart dropup detection if overflowing viewport bottom
                const rect = dropdown.getBoundingClientRect();
                if (rect.bottom > window.innerHeight - 20) {
                    dropdown.classList.add('dropup');
                } else {
                    dropdown.classList.remove('dropup');
                }
            }
        } else {
            // Click outside closes dropdowns
            if (!e.target.closest('.action-menu-dropdown')) {
                openDropdowns.forEach(function (d) {
                    d.classList.remove('show');
                    d.closest('.action-dropdown-wrap')?.querySelector('.action-menu-trigger')?.setAttribute('aria-expanded', 'false');
                });
            }
        }
    });

    // Close dropdown when any item inside is clicked
    document.addEventListener('click', function (e) {
        const item = e.target.closest('.action-menu-dropdown .action-menu-item');
        if (item) {
            const dropdown = item.closest('.action-menu-dropdown');
            if (dropdown) {
                dropdown.classList.remove('show');
                dropdown.closest('.action-dropdown-wrap')?.querySelector('.action-menu-trigger')?.setAttribute('aria-expanded', 'false');
            }
        }
    });
});
