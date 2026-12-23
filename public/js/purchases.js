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
    const receiveModal = document.getElementById('receiveItemsModal');
    const rcvPoId = document.getElementById('rcvPoId');
    const rcvReceiptKey = document.getElementById('rcvReceiptKey');
    const rcvPoNumberDisplay = document.getElementById('rcvPoNumberDisplay');
    const rcvActualSupplier = document.getElementById('rcvActualSupplier');
    const rcvActualSupplierDisplay = document.getElementById('rcvActualSupplierDisplay');
    const rcvDateDisplay = document.getElementById('rcvDateDisplay');
    const rcvInvNum = document.getElementById('rcvInvNum');
    const receiveModalTableBody = document.getElementById('receiveModalTableBody');
    const receiveItemsForm = document.getElementById('receiveItemsForm');
    function syncReceivingSupplierDisplay() {
        if (rcvActualSupplierDisplay) {
            rcvActualSupplierDisplay.textContent = rcvActualSupplier?.value.trim() || '—';
        }
    }
    rcvActualSupplier?.addEventListener('input', syncReceivingSupplierDisplay);

    const rcvPaymentStatus = document.getElementById('rcvPaymentStatus');
    const rcvPaymentMethodWrap = document.getElementById('rcvPaymentMethodWrap');
    const rcvPaidExtraWrap = document.getElementById('rcvPaidExtraWrap');
    const rcvPaymentMethod = document.getElementById('rcvPaymentMethod');
    const rcvPaymentRef = document.getElementById('rcvPaymentRef');
    const rcvPaymentReceiptFile = document.getElementById('rcvPaymentReceiptFile');
    const rcvInvFile = document.getElementById('rcvInvFile');

    function updateRcvPaymentVisibility() {
        const isPaid = (rcvPaymentStatus?.value || 'Paid') === 'Paid';
        if (rcvPaymentMethodWrap) rcvPaymentMethodWrap.style.display = isPaid ? 'block' : 'none';
        if (rcvPaidExtraWrap) rcvPaidExtraWrap.style.display = isPaid ? 'grid' : 'none';
    }
    rcvPaymentStatus?.addEventListener('change', updateRcvPaymentVisibility);

    document.querySelectorAll('.open-receive-modal-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const poId = btn.dataset.poId;
            if (rcvPoId) rcvPoId.value = poId;
            if (rcvReceiptKey) rcvReceiptKey.value = 'rcv_' + Date.now() + '_' + Math.random().toString(36).substr(2, 9);

            if (rcvPoNumberDisplay) rcvPoNumberDisplay.textContent = btn.dataset.poNumber || '—';
            const initialSupplier = (btn.dataset.supplier || '').trim();
            if (rcvActualSupplier) {
                rcvActualSupplier.value = initialSupplier === '—' ? '' : initialSupplier;
            }
            syncReceivingSupplierDisplay();
            if (rcvDateDisplay) rcvDateDisplay.textContent = btn.dataset.date || '—';

            if (rcvPaymentStatus) {
                rcvPaymentStatus.value = 'Paid';
                updateRcvPaymentVisibility();
            }
            if (rcvPaymentMethod) rcvPaymentMethod.value = 'Cash';
            if (rcvPaymentRef) rcvPaymentRef.value = '';
            if (rcvPaymentReceiptFile) rcvPaymentReceiptFile.value = '';
            if (rcvInvNum) rcvInvNum.value = '';
            if (rcvInvFile) rcvInvFile.value = '';

            receiveModalTableBody.innerHTML = '<tr><td colspan="7" class="empty-state">Loading items for physical receiving...</td></tr>';
            openModal(receiveModal);

            fetch('purchases.php?api=get_po&id=' + poId)
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (data.error) {
                        receiveModalTableBody.innerHTML = '<tr><td colspan="7" class="empty-state" style="color: red;">' + escapeHtml(data.error) + '</td></tr>';
                        return;
                    }

                    const po = data.po || {};
                    const poSupplier = String(po.supplier_name || '').trim();
                    if (rcvActualSupplier && !rcvActualSupplier.value.trim() && poSupplier !== '') {
                        rcvActualSupplier.value = poSupplier;
                    }
                    syncReceivingSupplierDisplay();
                    const items = data.items || [];
                    const isPoCompleted = ['Cancelled', 'Rejected', 'Closed', 'Received', 'Fully Received', 'Completed'].includes(po.status);

                    if (items.length === 0) {
                        receiveModalTableBody.innerHTML = '<tr><td colspan="7" class="empty-state">No items found on this order.</td></tr>';
                        return;
                    }

                    let html = '';

                    items.forEach(function (poi) {
                        const hasOrdered = (poi.quantity_ordered !== null && poi.quantity_ordered !== undefined && poi.quantity_ordered !== '');
                        const orderedDisplay = hasOrdered ? formatQty(poi.quantity_ordered, poi.unit) : '—';
                        const alreadyReceived = parseFloat(poi.quantity_received || 0);
                        const isReceived = poi.is_fully_received === true || poi.item_status === 'Received';
                        const hasPriorReceipt = alreadyReceived > 0.0001;

                        // Status pill HTML
                        let statusPillHtml = '';
                        if (isReceived) {
                            statusPillHtml = '<span class="status-pill status-fully-received">Received</span>';
                        } else if (hasPriorReceipt) {
                            statusPillHtml = '<span class="status-pill status-partially-received">Partially Received</span>';
                        } else {
                            statusPillHtml = '<span class="status-pill status-draft">Pending</span>';
                        }

                        const remainingDisplay = poi.remaining_qty === null || poi.remaining_qty === undefined
                            ? ''
                            : String(poi.remaining_qty);
                        const totalReceivedCost = poi.total_received_cost === null || poi.total_received_cost === undefined
                            ? ''
                            : String(poi.total_received_cost);
                        html += '<tr class="rcv-row" tabindex="0" aria-selected="false" data-poi-id="' + poi.id + '" data-item-code="' + escapeHtml(poi.item_code || '') + '" data-item-name="' + escapeHtml(poi.item_name || '') + '" data-unit="' + escapeHtml(poi.unit || '') + '" data-ordered="' + (hasOrdered ? escapeHtml(String(poi.quantity_ordered)) : '') + '" data-previously-received="' + escapeHtml(String(alreadyReceived)) + '" data-remaining="' + escapeHtml(remainingDisplay) + '" data-total-received-cost="' + escapeHtml(totalReceivedCost) + '" data-received-suppliers="' + escapeHtml(poi.received_suppliers || '') + '">';
                        
                        // 1. Item Name & Unit
                        html += '<td style="vertical-align: middle;">';
                        html += '<div style="font-weight: 600; font-size: 13.5px; color: var(--text); line-height: 1.35;">' + escapeHtml(poi.item_name) + '</div>';
                        if (poi.unit && poi.unit !== '—') {
                            html += '<span class="muted-text" style="font-size: 12px;">(' + escapeHtml(poi.unit) + ')</span>';
                        }
                        html += '</td>';

                        // 2. Status Badge (centered)
                        html += '<td style="text-align: center; vertical-align: middle;">' + statusPillHtml + '</td>';

                        // 3. Ordered Quantity (centered) - reference information only
                        html += '<td style="text-align: center; vertical-align: middle; font-size: 13px; font-weight: 500; color: #334155;">' + orderedDisplay + '</td>';

                        // This is the quantity received in this transaction; ordered and cumulative quantities stay separate.
                        html += '<td style="text-align: center; vertical-align: middle;">';
                        if (isReceived) {
                            html += '<div style="font-weight: 600; font-size: 13px; color: #166534;">' + escapeHtml(formatQty(alreadyReceived, poi.unit)) + '</div>';
                            html += '<small class="text-muted" style="font-size: 11px;">Total received</small>';
                        } else {
                            if (hasPriorReceipt) html += '<small class="text-muted" style="display:block; font-size:11px;">Received so far: ' + escapeHtml(formatQty(alreadyReceived, poi.unit)) + '</small>';
                            html += '<input type="number" step="any" min="0.001" name="accepted_qty[' + poi.id + ']" value="" placeholder="Qty" class="rcv-accepted-input" style="width: 100%; max-width: 92px; height: 32px !important; min-height: 32px !important; text-align: center; font-size: 12px; font-weight: 600; margin: 0 auto; display: block; border: 1px solid var(--border); border-radius: 6px; padding: 4px 6px; box-sizing: border-box;">';
                        }
                        html += '</td>';

                        // 5. Total Cost (₱)
                        html += '<td style="text-align: center; vertical-align: middle;">';
                        if (isReceived) {
                            html += '<span style="font-size: 13px; font-weight: 600;">' + escapeHtml(poi.received_cost_display || '—') + '</span>';
                        } else {
                            html += '<input type="number" step="0.01" min="0" name="confirmed_cost[' + poi.id + ']" value="" placeholder="₱ Cost" class="rcv-cost-input" style="width: 100%; max-width: 92px; height: 32px !important; min-height: 32px !important; text-align: center; font-size: 12px; margin: 0 auto; display: block; border: 1px solid var(--border); border-radius: 6px; padding: 4px 6px; box-sizing: border-box;" title="Actual total purchase cost for received quantity">';
                        }
                        html += '</td>';

                        // 6. Store/Supplier (optional)
                        html += '<td style="vertical-align: middle;">';
                        if (isReceived) {
                            const receivedSuppliers = String(poi.received_suppliers || '').trim();
                            html += receivedSuppliers
                                ? '<span style="font-size: 12px;">' + escapeHtml(receivedSuppliers) + '</span>'
                                : '<span class="text-muted" style="font-size: 12px;">—</span>';
                        } else {
                            html += '<input type="text" name="item_suppliers[' + poi.id + ']" placeholder="Same as actual supplier" class="rcv-supplier-input" style="width: 100%; min-width: 0; height: 32px !important; min-height: 32px !important; font-size: 11px; border: 1px solid var(--border); border-radius: 5px; padding: 4px 6px; box-sizing: border-box;">';
                        }
                        html += '</td>';

                        html += '<td style="vertical-align: middle;">';
                        if (isReceived) {
                            const receivedInvoices = String(poi.received_invoice_numbers || '').trim();
                            const receiptReferences = String(poi.received_receipt_references || '').trim();
                            if (receivedInvoices || receiptReferences) {
                                html += '<div style="font-size: 12px;">';
                                if (receivedInvoices) {
                                    html += '<div>Invoice: <strong>' + escapeHtml(receivedInvoices) + '</strong></div>';
                                }
                                if (receiptReferences) {
                                    html += '<small class="text-muted">Receipt ref: ' + escapeHtml(receiptReferences) + '</small>';
                                }
                                html += '</div>';
                            } else {
                                html += '<span class="text-muted" style="font-size: 12px;">—</span>';
                            }
                        } else {
                            html += '<input type="text" name="item_invoice_numbers[' + poi.id + ']" placeholder="Use default above" class="rcv-invoice-number-input" style="width: 100%; min-width: 0; height: 32px !important; min-height: 32px !important; font-size: 11px; border: 1px solid var(--border); border-radius: 5px; padding: 4px 6px; box-sizing: border-box;">';
                        }
                        html += '</td>';

                        html += '</tr>';
                    });

                    receiveModalTableBody.innerHTML = html;

                    // Update notice banner & submit button state
                    const rcvNoticeBanner = document.getElementById('rcvNoticeBanner');
                    const submitBtn = document.getElementById('confirmReceiptBtn');
                    const allItemsReceived = items.length > 0 && items.every(function (poi) {
                        const alreadyReceived = parseFloat(poi.quantity_received || 0);
                        return poi.is_fully_received === true || poi.item_status === 'Received';
                    });

                    if (isPoCompleted) {
                        if (rcvNoticeBanner) {
                            rcvNoticeBanner.style.display = 'block';
                            rcvNoticeBanner.className = 'notice notice-info';
                            rcvNoticeBanner.innerHTML = '<strong>Order Finalized:</strong> This purchase order has status (' + escapeHtml(po.status || 'Closed') + ').';
                        }
                        if (submitBtn) {
                            submitBtn.disabled = true;
                            submitBtn.style.opacity = '0.5';
                            submitBtn.style.cursor = 'not-allowed';
                            submitBtn.textContent = 'Order Closed';
                        }
                    } else if (allItemsReceived) {
                        if (rcvNoticeBanner) {
                            rcvNoticeBanner.style.display = 'block';
                            rcvNoticeBanner.className = 'notice notice-success';
                            rcvNoticeBanner.innerHTML = '<strong>All Items Received:</strong> All items on this purchase order have already been received.';
                        }
                        if (submitBtn) {
                            submitBtn.disabled = true;
                            submitBtn.style.opacity = '0.5';
                            submitBtn.style.cursor = 'not-allowed';
                            submitBtn.textContent = 'All Items Received';
                        }
                    } else {
                        if (rcvNoticeBanner) {
                            rcvNoticeBanner.style.display = 'none';
                            rcvNoticeBanner.innerHTML = '';
                        }
                        if (submitBtn) {
                            submitBtn.disabled = false;
                            submitBtn.style.opacity = '1';
                            submitBtn.style.cursor = 'pointer';
                            submitBtn.textContent = 'Confirm Goods Receipt';
                        }
                    }
                })
                .catch(function () {
                    receiveModalTableBody.innerHTML = '<tr><td colspan="7" class="empty-state" style="color: red;">Error loading purchase order.</td></tr>';
                });
        });
    });

    // Client-side validation & submit guard for receiving form
    receiveItemsForm?.addEventListener('submit', function (e) {
        let hasAnyAccepted = false;
        let hasNegative = false;
        let missingCostWhenPaid = false;
        const isPaid = (rcvPaymentStatus?.value || 'Paid') === 'Paid';

        receiveModalTableBody.querySelectorAll('.rcv-row').forEach(function (row) {
            const input = row.querySelector('.rcv-accepted-input');
            const costInput = row.querySelector('.rcv-cost-input');
            if (!input) return;
            const val = input.value.trim();
            if (val === '') return; // Leave blank! Never auto-populate zero.
            const num = parseFloat(val);
            if (num < 0) {
                hasNegative = true;
            } else if (num > 0.00001) {
                hasAnyAccepted = true;
                if (isPaid) {
                    if (!costInput || costInput.value.trim() === '') {
                        missingCostWhenPaid = true;
                    }
                }
            }
        });

        if (hasNegative) {
            e.preventDefault();
            alert('Received quantities cannot be negative.');
            return;
        }

        if (!hasAnyAccepted) {
            e.preventDefault();
            alert('Please enter an actual received quantity greater than 0 for at least one item.');
            return;
        }

        if (missingCostWhenPaid) {
            e.preventDefault();
            alert('Enter a total cost for each received item, including 0.00 when the item is free, or choose Unpaid.');
            return;
        }

        // Idempotency: prevent double-clicks
        const submitBtn = document.getElementById('confirmReceiptBtn');
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Recording Goods Receipt...';
        }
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
                    const invoice = data.invoice;
                    const payments = data.payments || [];
                    const canViewFinancials = data.can_view_financials === true;
                    const canApproveExcess = data.can_approve_excess === true;
                    const canClosePo = data.can_close_po === true;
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
                    html += '<div><span class="label">PO Number</span><strong>' + po.po_number + '</strong></div>';
                    html += '<div><span class="label">Order Date</span><strong>' + formatDisplayDate(po.order_date) + '</strong></div>';
                    html += '<div><span class="label">Supplier / Store</span><strong>' + po.display_supplier + '</strong></div>';
                    if (canViewFinancials) {
                        html += '<div><span class="label">Total Cost</span><strong>' + (po.grand_total_display || '—') + '</strong></div>';
                    }
                    html += '<div><span class="label">Status</span><div><span class="status-pill ' + statusPillClass + '">' + po.status + '</span></div></div>';
                    html += '</div>';

                    // Closed Order Banner
                    if (po.status === 'Closed') {
                        html += '<div class="notice notice-warning" style="margin-bottom: 16px;"><strong>Order Short-Closed:</strong> Closed by ' + (po.closed_by || 'Management') + ' on ' + (po.closed_at || '—') + '. Reason: <em>' + (po.close_reason || 'Unfulfilled balance short-closed.') + '</em></div>';
                    }

                    if (po.remarks) {
                        html += '<div style="font-size: 13px; color: var(--text-muted); margin-bottom: 12px;"><strong>Order Notes:</strong> ' + po.remarks + '</div>';
                    }

                    // 2. Ordered Items Table (SKU is intentionally omitted/hidden)
                    html += '<h3 style="font-size: 14.5px; color: var(--primary); margin: 14px 0 8px 0; font-weight: 700;">Ordered Items</h3>';
                    html += '<div class="table-wrap"><table class="data-table"><thead><tr>';
                    html += '<th>Item Name</th>';
                    html += '<th class="numeric">Ordered</th>';
                    html += '<th class="numeric">Received</th>';
                    html += '<th>Status</th>';
                    if (canViewFinancials) {
                        html += '<th class="numeric">Unit Cost</th>';
                        html += '<th class="numeric">Line Total</th>';
                    }
                    html += '</tr></thead><tbody>';

                    items.forEach(function (it) {
                        const recQty = parseFloat(it.quantity_received || 0);
                        let itemStatusHtml = '<span class="status-pill status-draft">Pending</span>';
                        if (it.is_fully_received === true || it.item_status === 'Received') {
                            itemStatusHtml = '<span class="status-pill status-fully-received">Received</span>';
                        } else if (recQty > 0.0001) {
                            itemStatusHtml = '<span class="status-pill status-partially-received">Partially Received</span>';
                        }

                        html += '<tr>';
                        html += '<td><strong style="font-size: 13px;">' + it.item_name + '</strong> <span class="muted-text" style="font-size: 12px;">(' + it.unit + ')</span></td>';
                        html += '<td class="numeric" style="font-size: 13px;">' + formatQty(it.quantity_ordered, it.unit) + '</td>';
                        html += '<td class="numeric" style="font-size: 13px;"><strong>' + formatQty(it.quantity_received, it.unit) + '</strong></td>';
                        html += '<td>' + itemStatusHtml + '</td>';
                        if (canViewFinancials) {
                            html += '<td class="numeric" style="font-size: 13px;">' + it.cost_display + '</td>';
                            html += '<td class="numeric" style="font-size: 13px;">' + it.line_total_display + '</td>';
                        }
                        html += '</tr>';
                    });

                    html += '</tbody><tfoot><tr>';
                    if (canViewFinancials) {
                        const totalLabel = (po.valid_receipts_count > 0) ? 'Total Received Cost:' : 'Total Order Value:';
                        html += '<td colspan="5" style="text-align: right; font-weight: 600; font-size: 13px;">' + totalLabel + '</td>';
                        html += '<td class="numeric"><strong style="font-size: 13px;">' + (po.grand_total_display || '—') + '</strong></td>';
                    } else {
                        html += '<td colspan="4"></td>';
                    }
                    html += '</tr></tfoot></table></div>';

                    // 3. Goods Delivery & Receiving History (Full Audit Trail & Approval Actions)
                    html += '<h3 style="font-size: 14.5px; color: var(--primary); margin: 18px 0 8px 0; font-weight: 700;">Delivery &amp; Receiving History (' + receipts.length + ')</h3>';
                    if (receipts.length === 0) {
                        html += '<p class="muted-text" style="font-size: 13px; margin-bottom: 12px;">No delivery receipts processed yet for this order.</p>';
                    } else {
                        html += '<div class="table-wrap"><table class="data-table"><thead><tr>';
                        html += '<th>Reference</th>';
                        html += '<th>Receipt Date</th>';
                        html += '<th>Supplier</th>';
                        html += '<th>Invoice / Receipt #</th>';
                        html += '<th>Items Summary</th>';
                        html += '<th>Total Cost</th>';
                        html += '<th>Payment Status</th>';
                        html += '<th>Status</th>';
                        html += '<th>Received By</th>';
                        html += '<th>Action / Remarks</th>';
                        html += '</tr></thead><tbody>';

                        receipts.forEach(function (r) {
                            html += '<tr>';
                            html += '<td><strong style="font-size: 13px;">' + r.receipt_reference + '</strong></td>';
                            html += '<td style="font-size: 12.5px;">' + formatDisplayDate(r.receipt_date) + '</td>';
                            html += '<td style="font-size: 12.5px;">' + escapeHtml(r.supplier_name || '—') + '</td>';
                            html += '<td style="font-size: 12.5px;">' + escapeHtml(r.invoice_number || '—') + '</td>';
                            html += '<td style="font-size: 12.5px; line-height: 1.4; white-space: normal;">' + (r.items_received_summary || '—') + '</td>';

                            // Total Cost
                            const rcvCost = parseFloat(r.total_receipt_cost || 0);
                            html += '<td style="font-size: 12.5px; font-weight: 600;">' + (r.total_receipt_cost !== null && r.total_receipt_cost !== undefined && r.total_receipt_cost !== '' ? formatMoney(rcvCost) : '—') + '</td>';

                            // Payment Status
                            html += '<td>';
                            if (r.payment_status === 'Paid') {
                                html += '<span class="status-pill status-fully-received">Paid</span>';
                                html += '<div class="description-sub" style="font-size: 11px;">via ' + (r.payment_method || 'Cash') + '</div>';
                            } else if (r.payment_status === 'Unpaid') {
                                html += '<span class="status-pill status-rejected">Unpaid</span>';
                            } else {
                                html += '—';
                            }
                            html += '</td>';

                            // Status
                            html += '<td>';
                            const hasExcess = parseInt(r.has_excess, 10) === 1;
                            const appStatus = r.approval_status || 'Received';
                            if (appStatus === 'Pending' || appStatus === 'Pending Excess Approval') {
                                html += '<span class="status-pill status-pending-approval">Pending Approval</span>';
                            } else if (appStatus === 'Approved' || appStatus === 'Excess Approved') {
                                html += '<span class="status-pill status-fully-received">Approved</span>';
                                if (r.excess_approved_by) {
                                    html += '<div class="description-sub" style="font-size: 11px;">By ' + r.excess_approved_by + '</div>';
                                }
                            } else if (appStatus === 'Rejected') {
                                html += '<span class="status-pill status-rejected">Rejected</span>';
                                if (r.excess_approved_by) {
                                    html += '<div class="description-sub" style="font-size: 11px;">By ' + r.excess_approved_by + '</div>';
                                }
                            } else {
                                html += '<span class="status-pill status-approved">Received</span>';
                            }
                            html += '</td>';

                            // Received By
                            html += '<td><strong style="font-size: 12.5px;">' + (r.received_by || '—') + '</strong></td>';

                            // Action / Remarks
                            html += '<td>';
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
                            } else if (r.remarks) {
                                html += '<span class="muted-text" style="font-size: 12px;">' + r.remarks + '</span>';
                            } else {
                                html += '—';
                            }
                            html += '</td>';

                            html += '</tr>';
                        });

                        html += '</tbody></table></div>';
                    }

                    // 4. Linked Payables and Payment Details (If financials allowed)
                    if (canViewFinancials) {
                        html += '<h3 style="font-size: 14.5px; color: var(--primary); margin: 18px 0 8px 0; font-weight: 700;">Supplier Invoice &amp; Payment Records</h3>';
                        const invoicesList = data.invoices && data.invoices.length > 0 ? data.invoices : (invoice ? [invoice] : []);
                        if (invoicesList.length === 0) {
                            html += '<p class="muted-text" style="font-size: 13px; margin-bottom: 12px;">No supplier invoice has been recorded for this purchase order yet.</p>';
                        } else {
                            invoicesList.forEach(function (inv) {
                                html += '<div style="background: #f8fafc; padding: 12px 16px; border-radius: 8px; border: 1px solid var(--border); margin-bottom: 14px;">';
                                html += '<div style="display: flex; justify-content: space-between; font-size: 13px; flex-wrap: wrap; gap: 8px;">';
                                html += '<div>Invoice #: <strong>' + inv.invoice_number + '</strong> &bull; Date: ' + formatDisplayDate(inv.invoice_date) + (inv.supplier_name ? ' &bull; Supplier: ' + inv.supplier_name : '') + '</div>';
                                html += '<div>Invoiced: <strong>' + formatMoney(inv.amount) + '</strong> &bull; Balance: <strong style="color: #b91c1c;">' + formatMoney(inv.outstanding_balance) + '</strong> (' + inv.status + ')</div>';
                                html += '</div>';

                                if (inv.invoice_attachment) {
                                    html += '<div style="margin-top: 6px; font-size: 12px;"><a href="' + inv.invoice_attachment + '" target="_blank" class="btn btn-secondary btn-sm" style="padding: 2px 8px; font-size: 11px;">View Attachment</a></div>';
                                }

                                if (data.can_record_payment && parseFloat(inv.outstanding_balance || 0) > 0.009) {
                                    html += '<div style="margin-top: 8px;"><button type="button" class="btn btn-secondary btn-sm quick-pay-from-details-btn" style="padding: 2px 8px; font-size: 11px;" data-inv-id="' + inv.id + '" data-inv-number="' + inv.invoice_number + '" data-balance="' + inv.outstanding_balance + '">Pay Invoice</button></div>';
                                }

                                const invPayments = inv.payments || [];
                                if (invPayments.length > 0) {
                                    html += '<div class="table-wrap" style="margin-top: 10px;"><table class="data-table"><thead><tr>';
                                    html += '<th>Payment Ref</th><th>Date</th><th class="numeric">Amount</th><th>Method</th><th>Remarks</th>';
                                    html += '</tr></thead><tbody>';

                                    invPayments.forEach(function (p) {
                                        html += '<tr>';
                                        html += '<td>' + p.payment_reference + '</td>';
                                        html += '<td>' + formatDisplayDate(p.payment_date) + '</td>';
                                        html += '<td class="numeric"><strong>' + formatMoney(p.amount) + '</strong></td>';
                                        html += '<td>' + p.payment_method + '</td>';
                                        html += '<td>' + (p.remarks || '—') + '</td>';
                                        html += '</tr>';
                                    });

                                    html += '</tbody></table></div>';
                                }
                                html += '</div>';
                            });
                        }
                    }

                    // 5. Contextual Action Shortcuts inside Modal (according to status & permissions)
                    if (po.status === 'Cancelled' || po.status === 'Rejected') {
                        html += '<div class="notice notice-error" style="margin-top: 14px;"><strong>Order Cancelled:</strong> This purchase order has been cancelled. No invoices or delivery receipts can be issued.</div>';
                    } else {
                        let modalActionsHtml = '';
                        if (canClosePo && po.status === 'Partially Received') {
                            modalActionsHtml += '<button type="button" class="btn btn-secondary btn-sm open-close-modal-from-details" data-po-id="' + po.id + '" data-po-number="' + po.po_number + '">Short-Close Remaining Quantities</button>';
                        }
                        if (data.can_cancel_po && po.status === 'Pending' && parseFloat(po.total_received || 0) <= 0.0001) {
                            modalActionsHtml += '<button type="button" class="btn btn-danger btn-sm open-cancel-modal-from-details" data-po-id="' + po.id + '" data-po-number="' + po.po_number + '">Cancel Purchase Order</button>';
                        }
                        if (modalActionsHtml) {
                            html += '<div style="margin-top: 14px; padding-top: 10px; border-top: 1px solid var(--border); display: flex; justify-content: flex-end; gap: 8px;">';
                            html += modalActionsHtml;
                            html += '</div>';
                        }
                    }

                    poDetailsBody.innerHTML = html;

                    // Bind short-close button inside details modal
                    poDetailsBody.querySelector('.open-close-modal-from-details')?.addEventListener('click', function () {
                        closeModal(poDetailsModal);
                        if (closePoId) closePoId.value = this.dataset.poId;
                        if (closePoNumberDisplay) closePoNumberDisplay.textContent = this.dataset.poNumber;
                        openModal(closePoModal);
                    });

                    // Bind cancel button inside details modal
                    poDetailsBody.querySelector('.open-cancel-modal-from-details')?.addEventListener('click', function () {
                        closeModal(poDetailsModal);
                        if (cancelPoId) cancelPoId.value = this.dataset.poId;
                        if (cancelPoNumberDisplay) cancelPoNumberDisplay.textContent = this.dataset.poNumber;
                        openModal(cancelPoModal);
                    });

                    // Bind pay invoice button inside details modal
                    poDetailsBody.querySelectorAll('.quick-pay-from-details-btn').forEach(function (pBtn) {
                        pBtn.addEventListener('click', function () {
                            closeModal(poDetailsModal);
                            const invId = this.dataset.invId;
                            const invNum = this.dataset.invNumber;
                            const bal = parseFloat(this.dataset.balance) || 0;

                            if (payInvoiceSelect) {
                                payInvoiceSelect.value = invId;
                            }
                            if (payInvoiceId) payInvoiceId.value = invId;
                            if (payInvoiceDisplay) payInvoiceDisplay.textContent = invNum;
                            if (payBalanceDisplay) payBalanceDisplay.textContent = formatMoney(bal);
                            if (payAmount) {
                                payAmount.value = bal.toFixed(2);
                                payAmount.max = bal.toFixed(2);
                            }
                            openModal(recordPaymentModal);
                        });
                    });
                })
                .catch(function () {
                    poDetailsBody.innerHTML = '<div class="empty-state" style="color: red;">Error loading purchase order details.</div>';
                });
        });
    });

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
