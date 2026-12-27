document.addEventListener("DOMContentLoaded", function () {
  const addModal = document.getElementById("addCollectionModal");
  const reportsModal = document.getElementById("reportsModal");
  const addModalButton = document.getElementById("openAddCollectionModal");
  const form = document.getElementById("addCollectionForm");
  const selectedReportId = document.getElementById("selectedReportId");
  const selectedCollectionId = document.getElementById("selectedCollectionId");
  const returnShiftDetailsButton = document.querySelector(
    ".shift-editor-back-btn",
  );
  const businessDate = document.getElementById("business_date");
  const shiftSelect = document.getElementById("shift");
  const reportRows = Array.from(
    document.querySelectorAll("#shiftReportsBody [data-report-row]"),
  );
  const saveReportButton = form?.querySelector('button[type="submit"]');

  // Single Control Number elements
  const controlNumberInput = document.getElementById("control_number_input");
  const paperControlError = document.getElementById("paperControlError");
  const actionConfirmationModal = document.getElementById(
    "actionConfirmationModal",
  );
  const actionConfirmationMessage = document.getElementById(
    "actionConfirmationMessage",
  );
  const actionConfirmationConfirm = document.getElementById(
    "actionConfirmationConfirm",
  );

  // Cards Container & Templates
  const receiptCardsContainer = document.getElementById(
    "receiptCardsContainer",
  );
  const receiptCardTemplate = document.getElementById("receiptCardTemplate");
  const receiptCategoryRowTemplate = document.getElementById(
    "receiptCategoryRowTemplate",
  );

  // Summary elements
  const summaryCashTotal = document.getElementById("summaryCashTotal");
  const summaryCardTotal = document.getElementById("summaryCardTotal");
  const summaryOnlineTotal = document.getElementById("summaryOnlineTotal");
  const summaryGrandTotal = document.getElementById("summaryGrandTotal");

  let validationToastTimer = null;
  let pendingConfirmationForm = null;
  let pendingConfirmationSubmitter = null;

  function showValidationToast(message) {
    let toast = document.getElementById("revenueValidationToast");
    if (!toast) {
      toast = document.createElement("div");
      toast.id = "revenueValidationToast";
      toast.className = "revenue-validation-toast";
      toast.setAttribute("role", "alert");
      document.body.appendChild(toast);
    }
    toast.textContent = message;
    toast.classList.add("is-visible");
    clearTimeout(validationToastTimer);
    validationToastTimer = setTimeout(function () {
      toast.classList.remove("is-visible");
    }, 3800);
  }

  const serverValidationMessage = document.getElementById(
    "collectionsValidationError",
  )?.dataset.message;
  if (serverValidationMessage) showValidationToast(serverValidationMessage);

  function openModal(modal) {
    if (!modal) return;
    modal.classList.add("show");
    modal.setAttribute("aria-hidden", "false");
    modal.style.display = "flex";
  }

  function closeModal(modal) {
    if (!modal) return;
    modal.classList.remove("show");
    modal.setAttribute("aria-hidden", "true");
    modal.style.display = "none";
    if (
      modal.id === "feedbackSuccessModal" ||
      modal.id === "feedbackErrorModal"
    ) {
      try {
        const url = new URL(window.location.href);
        let changed = false;
        [
          "saved",
          "created",
          "submitted",
          "manager_submitted",
          "checked",
          "completed",
          "confirmed",
          "returned",
          "action_error",
          "action_failed",
        ].forEach(function (param) {
          if (url.searchParams.has(param)) {
            url.searchParams.delete(param);
            changed = true;
          }
        });
        if (changed) {
          window.history.replaceState({}, document.title, url.toString());
        }
      } catch (e) {}
    }
  }

  function cancelActionConfirmation(restoreFocus) {
    const submitter = pendingConfirmationSubmitter;
    pendingConfirmationForm = null;
    pendingConfirmationSubmitter = null;
    closeModal(actionConfirmationModal);
    if (restoreFocus && submitter?.isConnected) submitter.focus();
  }

  document.addEventListener("submit", function (event) {
    const targetForm = event.target;
    if (
      !(targetForm instanceof HTMLFormElement) ||
      !targetForm.hasAttribute("data-confirm-message")
    )
      return;
    if (targetForm.dataset.confirmationApproved === "true") {
      delete targetForm.dataset.confirmationApproved;
      return;
    }

    event.preventDefault();
    pendingConfirmationForm = targetForm;
    pendingConfirmationSubmitter = event.submitter || null;
    if (actionConfirmationMessage) {
      actionConfirmationMessage.textContent =
        targetForm.dataset.confirmMessage || "Continue with this action?";
    }
    openModal(actionConfirmationModal);
    actionConfirmationModal
      ?.querySelector("[data-action-confirm-cancel]")
      ?.focus();
  });

  actionConfirmationConfirm?.addEventListener("click", function () {
    const targetForm = pendingConfirmationForm;
    const submitter = pendingConfirmationSubmitter;
    pendingConfirmationForm = null;
    pendingConfirmationSubmitter = null;
    closeModal(actionConfirmationModal);
    if (!targetForm) return;

    targetForm.dataset.confirmationApproved = "true";
    if (typeof targetForm.requestSubmit === "function") {
      if (submitter?.form === targetForm) targetForm.requestSubmit(submitter);
      else targetForm.requestSubmit();
      window.setTimeout(function () {
        delete targetForm.dataset.confirmationApproved;
      }, 0);
    } else {
      delete targetForm.dataset.confirmationApproved;
      targetForm.submit();
    }
  });

  document
    .querySelectorAll("[data-action-confirm-cancel]")
    .forEach(function (button) {
      button.addEventListener("click", function () {
        cancelActionConfirmation(true);
      });
    });

  document.querySelectorAll("[data-open-modal]").forEach(function (button) {
    button.addEventListener("click", function () {
      const modal = document.getElementById(button.dataset.openModal);
      openModal(modal);
      if (modal === reportsModal) resetRevenueReport();
    });
  });

  document.querySelectorAll("[data-close-modal]").forEach(function (button) {
    button.addEventListener("click", function () {
      const modal = button.closest(".modal");
      if (modal?.id !== "feedbackSuccessModal") closeModal(modal);
    });
  });

  document.querySelectorAll(".modal").forEach(function (modal) {
    modal.addEventListener("click", function (event) {
      if (event.target === modal && modal.id !== "addCollectionModal") {
        if (modal === actionConfirmationModal) cancelActionConfirmation(true);
        else closeModal(modal);
      }
    });
  });

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
      if (actionConfirmationModal?.classList.contains("show")) {
        cancelActionConfirmation(true);
        return;
      }
      document.querySelectorAll(".modal.show").forEach(function (modal) {
        closeModal(modal);
      });
    }
  });

  const collectionViewTabs = Array.from(
    document.querySelectorAll("[data-collection-tab]"),
  );
  const collectionViewPanels = Array.from(
    document.querySelectorAll("[data-collection-tab-panel]"),
  );

  function activateCollectionView(tab) {
    const selectedView = tab.dataset.collectionTab;
    collectionViewTabs.forEach(function (item) {
      const selected = item === tab;
      item.classList.toggle("active", selected);
      item.setAttribute("aria-selected", String(selected));
      item.tabIndex = selected ? 0 : -1;
    });
    collectionViewPanels.forEach(function (panel) {
      const hidden = panel.dataset.collectionTabPanel !== selectedView;
      panel.hidden = hidden;
      panel.setAttribute("aria-hidden", String(hidden));
    });
  }

  collectionViewTabs.forEach(function (tab, index) {
    tab.addEventListener("click", function () {
      activateCollectionView(tab);
    });
    tab.addEventListener("keydown", function (event) {
      let nextIndex = index;
      if (event.key === "ArrowRight")
        nextIndex = (index + 1) % collectionViewTabs.length;
      else if (event.key === "ArrowLeft")
        nextIndex =
          (index - 1 + collectionViewTabs.length) % collectionViewTabs.length;
      else if (event.key === "Home") nextIndex = 0;
      else if (event.key === "End") nextIndex = collectionViewTabs.length - 1;
      else return;

      event.preventDefault();
      const nextTab = collectionViewTabs[nextIndex];
      nextTab.focus();
      activateCollectionView(nextTab);
    });
  });

  const selectedCollectionViewTab = collectionViewTabs.find(function (tab) {
    return tab.getAttribute("aria-selected") === "true";
  });
  if (selectedCollectionViewTab)
    activateCollectionView(selectedCollectionViewTab);

  function money(valueInCents) {
    const val = Number(valueInCents) || 0;
    return (
      "\u20B1" +
      (val / 100).toLocaleString("en-PH", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      })
    );
  }

  function parseAmount(val) {
    if (typeof val === "number") return isNaN(val) ? 0 : Math.max(0, val);
    const clean = String(val || "").replace(/[^0-9.]/g, "");
    const num = parseFloat(clean);
    return isNaN(num) ? 0 : Math.max(0, num);
  }

  function parseControlNumberInput(inputStr) {
    const trimmed = (inputStr || "").trim();
    if (!trimmed) {
      return {
        isValid: false,
        numbers: [],
        isRange: false,
        count: 0,
        error: null,
      };
    }

    if (/[,;\/&|\s]/u.test(trimmed)) {
      return {
        isValid: false,
        numbers: [],
        isRange: false,
        count: 0,
        error: "Enter only one control number for one receipt.",
      };
    }

    if (Array.from(trimmed).length > 30) {
      return {
        isValid: false,
        numbers: [],
        isRange: false,
        count: 0,
        error: "Control number cannot exceed 30 characters.",
      };
    }

    if (/[\u0000-\u001F\u007F]/u.test(trimmed)) {
      return {
        isValid: false,
        numbers: [],
        isRange: false,
        count: 0,
        error: "Control number contains unsupported characters.",
      };
    }

    return {
      isValid: true,
      numbers: [trimmed],
      isRange: false,
      count: 1,
      error: null,
    };
  }

  function setupAmountInput(input, onChange) {
    if (!input) return;
    input.addEventListener("keydown", function (e) {
      if (
        [
          "Backspace",
          "Delete",
          "Tab",
          "Enter",
          "Escape",
          "ArrowLeft",
          "ArrowRight",
          "Home",
          "End",
        ].includes(e.key)
      )
        return;
      if (e.ctrlKey || e.metaKey) return;
      if (e.key === "-" || e.key === "Subtract") {
        e.preventDefault();
        showValidationToast(
          "Payment amounts accept non-negative numbers with up to two decimal places.",
        );
        return;
      }
      if (e.key === ".") {
        if (this.value.includes(".")) {
          e.preventDefault();
          showValidationToast(
            "Invalid input: Only one decimal point is allowed.",
          );
        }
        return;
      }
      if (!/[0-9]/.test(e.key)) {
        e.preventDefault();
        showValidationToast(
          "Invalid character rejected: Only numbers and decimal points are allowed.",
        );
      }
    });

    input.addEventListener("beforeinput", function (e) {
      if (!e.data) return;
      if (e.data === "-" || /[^0-9.]/.test(e.data)) {
        e.preventDefault();
        showValidationToast(
          "Invalid character rejected: Only numbers and decimal points are allowed.",
        );
        return;
      }
      if (e.data === "." && this.value.includes(".")) {
        e.preventDefault();
        showValidationToast(
          "Invalid input: Only one decimal point is allowed.",
        );
      }
    });

    input.addEventListener("input", function () {
      let cleaned = this.value.replace(/[^0-9.]/g, "");
      const parts = cleaned.split(".");
      if (parts.length > 2) {
        cleaned = parts[0] + "." + parts.slice(1).join("");
      }
      const decimalParts = cleaned.split(".");
      if (decimalParts[1]?.length > 2)
        cleaned = decimalParts[0] + "." + decimalParts[1].slice(0, 2);
      if (cleaned.startsWith(".")) cleaned = "0" + cleaned;
      if (this.value !== cleaned) {
        this.value = cleaned;
      }
      if (typeof onChange === "function") onChange();
    });

    input.addEventListener("blur", function () {
      if (this.value.endsWith(".")) this.value = this.value.slice(0, -1);
      if (this.value !== "" && !isNaN(parseFloat(this.value))) {
        this.value = parseFloat(this.value).toFixed(2);
      }
      if (typeof onChange === "function") onChange();
    });
  }

  function calculateCardSubtotal(card) {
    let sum = 0;
    card.querySelectorAll(".category-amount-input").forEach(function (inp) {
      sum += parseAmount(inp.value);
    });
    return Math.round(sum * 100) / 100;
  }

  function updateReceiptCard(card) {
    if (!card) return;
    const subtotal = calculateCardSubtotal(card);
    const subtotalEl = card.querySelector(".receipt-subtotal-amount");
    if (subtotalEl) {
      subtotalEl.textContent = money(Math.round(subtotal * 100));
    }

    let cash = 0;
    let cardAmt = 0;
    let online = 0;
    card.querySelectorAll(".receipt-item-row").forEach(function (row) {
      cash += parseAmount(
        row.querySelector('[data-category-payment="Cash"]')?.value,
      );
      cardAmt += parseAmount(
        row.querySelector('[data-category-payment="Card"]')?.value,
      );
      online += parseAmount(
        row.querySelector('[data-category-payment="Online"]')?.value,
      );
    });
    cash = Math.round(cash * 100) / 100;
    cardAmt = Math.round(cardAmt * 100) / 100;
    online = Math.round(online * 100) / 100;
    const payTotal = Math.round((cash + cardAmt + online) * 100) / 100;

    const aggregateCash = card.querySelector('[data-pay-type="cash"]');
    const aggregateCard = card.querySelector('[data-pay-type="card"]');
    const aggregateOnline = card.querySelector('[data-pay-type="online"]');
    if (aggregateCash) aggregateCash.value = cash.toFixed(2);
    if (aggregateCard) aggregateCard.value = cardAmt.toFixed(2);
    if (aggregateOnline) aggregateOnline.value = online.toFixed(2);

    const diff = Math.round((subtotal - payTotal) * 100) / 100;
    const totalPaidEl = card.querySelector(".receipt-total-paid");
    const balanceDueEl = card.querySelector(".receipt-balance-due");
    const isPaid = subtotal > 0 && Math.abs(diff) < 0.009;
    const isOverpaid = diff < -0.009;
    const status = isOverpaid
      ? "Overpayment not allowed"
      : isPaid
        ? "Paid"
        : payTotal > 0
          ? "Partially Paid"
          : "Unpaid";

    if (totalPaidEl)
      totalPaidEl.textContent = money(Math.round(payTotal * 100));
    if (balanceDueEl)
      balanceDueEl.textContent = isOverpaid
        ? "Over by " + money(Math.round(Math.abs(diff) * 100))
        : money(Math.round(Math.max(diff, 0) * 100));

    const pill = card.querySelector(".receipt-balance-pill");
    const reconcile = card.querySelector(".receipt-payment-reconciliation");

    if (pill) {
      pill.className = "receipt-balance-pill";
      if (isOverpaid) {
        pill.classList.add("badge-error");
        pill.textContent = status;
      } else if (isPaid) {
        pill.classList.add("badge-balanced");
        pill.textContent = status;
      } else if (payTotal > 0 && subtotal > 0) {
        pill.classList.add("badge-unbalanced");
        pill.textContent = status;
      } else {
        pill.classList.add("badge-unbalanced");
        pill.textContent = "Unpaid";
      }
    }

    if (reconcile) {
      reconcile.textContent =
        "Total Paid: " +
        money(Math.round(payTotal * 100)) +
        " · Balance Due: " +
        (isOverpaid
          ? "Over by " + money(Math.round(Math.abs(diff) * 100))
          : money(Math.round(Math.max(diff, 0) * 100)));
      reconcile.style.color = isOverpaid
        ? "#dc2626"
        : isPaid
          ? "#059669"
          : "#64748b";
    }
  }

  const categoryPaymentMethods = ["Cash", "Card", "Online"];

  function setSingleCategoryPayment(row, method) {
    const amount = parseAmount(
      row.querySelector(".category-amount-input")?.value,
    );
    categoryPaymentMethods.forEach(function (candidate) {
      const input = row.querySelector(
        '[data-category-payment="' + candidate + '"]',
      );
      if (input)
        input.value =
          candidate === method && amount > 0 ? amount.toFixed(2) : "0.00";
    });
  }

  function bindCategoryPaymentControls(row, defaultMethod) {
    if (!row || row.dataset.paymentControlsBound === "true") return;
    row.dataset.paymentControlsBound = "true";
    const select = row.querySelector(".category-payment-method");
    const allocation = row.querySelector(".category-payment-allocation");
    const amountInput = row.querySelector(".category-amount-input");
    if (!select) return;

    function syncAmountValidationError(showEmptyHint) {
      if (!amountInput) return;
      if (showEmptyHint) amountInput.dataset.amountTouched = "true";
      setInlineFieldError(amountInput, amountFieldError(amountInput));
    }

    syncAmountValidationError(false);
    amountInput?.addEventListener("input", function () {
      syncAmountValidationError(false);
    });
    amountInput?.addEventListener("blur", function () {
      amountInput.dataset.amountTouched = "true";
      syncAmountValidationError(true);
    });
    amountInput?.addEventListener("invalid", function (event) {
      event.preventDefault();
      amountInput.dataset.amountTouched = "true";
      syncAmountValidationError(true);
    });

    const nonzero = categoryPaymentMethods.filter(function (method) {
      return (
        parseAmount(
          row.querySelector('[data-category-payment="' + method + '"]')?.value,
        ) > 0
      );
    });
    if (nonzero.length > 1) {
      row.dataset.mixedPaymentAllocation = "true";
      select.value = nonzero[0];
    } else if (nonzero.length === 1) {
      row.dataset.mixedPaymentAllocation = "false";
      select.value = nonzero[0];
    } else {
      row.dataset.mixedPaymentAllocation = "false";
      select.value = categoryPaymentMethods.includes(defaultMethod)
        ? defaultMethod
        : "Cash";
      setSingleCategoryPayment(row, select.value);
    }

    function syncMode(resetSingle) {
      const mixed = row.dataset.mixedPaymentAllocation === "true";
      if (allocation) allocation.hidden = true;
      if (!mixed && resetSingle) setSingleCategoryPayment(row, select.value);
      const card = row.closest(".receipt-card");
      if (card) {
        card.dataset.userEditedPayment = "true";
        updateReceiptCard(card);
      }
      updateBatchTotals();
      updateSaveReportButton();
    }

    select.addEventListener("change", function () {
      row.dataset.mixedPaymentAllocation = "false";
      syncMode(true);
    });

    categoryPaymentMethods.forEach(function (method) {
      const input = row.querySelector(
        '[data-category-payment="' + method + '"]',
      );
      if (input)
        setupAmountInput(input, function () {
          const card = row.closest(".receipt-card");
          if (card) {
            card.dataset.userEditedPayment = "true";
            updateReceiptCard(card);
          }
          updateBatchTotals();
          updateSaveReportButton();
        });
    });

    if (amountInput) {
      amountInput.addEventListener("input", function () {
        const isExplicitZero =
          amountInput.value.trim() !== "" &&
          parseAmount(amountInput.value) === 0;
        if (row.dataset.mixedPaymentAllocation !== "true" || isExplicitZero)
          setSingleCategoryPayment(row, select.value);
      });
      amountInput.addEventListener("blur", function () {
        const isExplicitZero =
          amountInput.value.trim() !== "" &&
          parseAmount(amountInput.value) === 0;
        if (row.dataset.mixedPaymentAllocation !== "true" || isExplicitZero)
          setSingleCategoryPayment(row, select.value);
      });
    }
    syncMode(false);
  }

  function syncBulkCategoryControls(card, applySelectedMethod) {
    const select = card?.querySelector(".bulk-payment-method");
    if (!select) return;
    const appliedMethod = card.dataset.appliedPaymentMethod || select.value;
    const mixedMode = appliedMethod === "Mixed Payment";
    card.dataset.paymentMode = mixedMode ? "mixed" : "single";
    card.querySelectorAll(".receipt-item-row").forEach(function (row) {
      const paymentControl = row.querySelector(".category-payment-control");
      const methodSelect = row.querySelector(".category-payment-method");
      if (!methodSelect) return;
      if (paymentControl) paymentControl.hidden = false;
      methodSelect.disabled = !mixedMode;
      if (!mixedMode && applySelectedMethod) {
        methodSelect.value = appliedMethod;
        row.dataset.mixedPaymentAllocation = "false";
        setSingleCategoryPayment(row, appliedMethod);
      } else if (mixedMode && applySelectedMethod) {
        row.dataset.mixedPaymentAllocation = "false";
        setSingleCategoryPayment(row, methodSelect.value || "Cash");
      }
    });
  }

  function inferBulkMethodFromRows(card) {
    const rows = Array.from(card.querySelectorAll(".receipt-item-row"));
    if (rows.length === 0) return "Cash";
    const methods = new Set();
    for (const row of rows) {
      if (row.dataset.mixedPaymentAllocation === "true") return "Mixed Payment";
      const method = row.querySelector(".category-payment-method")?.value;
      if (!method) return "Mixed Payment";
      methods.add(method);
    }
    return methods.size === 1 ? Array.from(methods)[0] : "Mixed Payment";
  }

  function bindBulkPaymentControl(card) {
    const select = card?.querySelector(".bulk-payment-method");
    if (!select || select.dataset.bound === "true") return;
    select.dataset.bound = "true";
    function applySelectedMethod() {
      const previousMethod = card.dataset.appliedPaymentMethod || select.value;
      const selectedMethod = select.value;
      const rows = card.querySelectorAll(".receipt-item-row");

      if (
        previousMethod === "Mixed Payment" &&
        selectedMethod !== "Mixed Payment"
      ) {
        rows.forEach(function (row) {
          const methodSelect = row.querySelector(".category-payment-method");
          if (
            methodSelect &&
            categoryPaymentMethods.includes(methodSelect.value)
          ) {
            row.dataset.lastMixedPaymentMethod = methodSelect.value;
          }
        });
      }

      card.dataset.appliedPaymentMethod = selectedMethod;
      if (selectedMethod === "Mixed Payment") {
        rows.forEach(function (row) {
          const methodSelect = row.querySelector(".category-payment-method");
          if (!methodSelect) return;
          const restoredMethod = row.dataset.lastMixedPaymentMethod;
          const method = categoryPaymentMethods.includes(restoredMethod)
            ? restoredMethod
            : categoryPaymentMethods.includes(methodSelect.value)
              ? methodSelect.value
              : "Cash";
          methodSelect.value = method;
          row.dataset.mixedPaymentAllocation = "false";
          setSingleCategoryPayment(row, method);
        });
        syncBulkCategoryControls(card, true);
      } else {
        syncBulkCategoryControls(card, true);
      }
      card.dataset.userEditedPayment = "true";
      updateReceiptCard(card);
      updateBatchTotals();
      updateSaveReportButton();
    }
    select.addEventListener("change", applySelectedMethod);
    card.dataset.appliedPaymentMethod = select.value;
    syncBulkCategoryControls(card, false);
  }

  function createCategoryRow(
    recIndex,
    itemIndex,
    itemData,
    defaultPaymentMethod,
  ) {
    itemData = itemData || {};
    if (!receiptCategoryRowTemplate) return null;
    const clone =
      receiptCategoryRowTemplate.content.firstElementChild.cloneNode(true);
    clone.dataset.itemIndex = String(itemIndex);

    // Update name attributes
    clone.querySelectorAll('[name*="__REC_INDEX__"]').forEach(function (el) {
      el.name = el.name
        .replace(/__REC_INDEX__/g, String(recIndex))
        .replace(/__ITEM_INDEX__/g, String(itemIndex));
    });

    const catSelect = clone.querySelector(".category-select");
    const othersWrap = clone.querySelector(".others-extra-wrap");
    const otherDesc = clone.querySelector(".item-other-description");
    const amountInput = clone.querySelector(".category-amount-input");
    const itemControlInput = clone.querySelector(".category-control-number");
    const removeBtn = clone.querySelector(".btn-remove-category");

    if (itemControlInput) {
      itemControlInput.value = String(itemData.control_number || "");
    }

    ["Cash", "Card", "Online"].forEach(function (method) {
      const paymentInput = clone.querySelector(
        '[data-category-payment="' + method + '"]',
      );
      if (
        paymentInput &&
        itemData.payments &&
        itemData.payments[method] !== undefined
      ) {
        paymentInput.value = parseFloat(itemData.payments[method] || 0).toFixed(
          2,
        );
      }
    });

    if (itemData.category && catSelect) {
      catSelect.value = itemData.category;
    }
    if (itemData.amount !== undefined && amountInput) {
      const parsedAmt = parseFloat(itemData.amount);
      amountInput.value = parsedAmt > 0 ? parsedAmt.toFixed(2) : "";
    }
    bindCategoryPaymentControls(
      clone,
      itemData.payment_method || defaultPaymentMethod || "Cash",
    );

    function syncOthersState() {
      const isOthers = catSelect?.value === "Others";
      if (othersWrap) othersWrap.style.display = isOthers ? "flex" : "none";
      if (otherDesc) {
        otherDesc.style.display = isOthers ? "block" : "none";
        otherDesc.hidden = !isOthers;
        otherDesc.required = isOthers;
        if (!isOthers) otherDesc.value = "";
      }
    }

    if (itemData.category === "Others" && itemData.other_revenue_description) {
      if (otherDesc) otherDesc.value = itemData.other_revenue_description;
    }

    syncOthersState();

    catSelect?.addEventListener("change", function () {
      syncOthersState();
      const card = clone.closest(".receipt-card");
      if (card) updateReceiptCard(card);
      updateSaveReportButton();
    });

    otherDesc?.addEventListener("input", function () {
      updateSaveReportButton();
    });

    setupAmountInput(amountInput, function () {
      const card = clone.closest(".receipt-card");
      if (card) {
        const method = clone.querySelector(".category-payment-method")?.value;
        const explicitZero =
          !!amountInput &&
          amountInput.value.trim() !== "" &&
          parseAmount(amountInput.value) === 0;
        if (
          method &&
          (clone.dataset.mixedPaymentAllocation !== "true" || explicitZero)
        )
          setSingleCategoryPayment(clone, method);
        updateReceiptCard(card);
      }
      updateBatchTotals();
      updateSaveReportButton();
    });

    removeBtn?.addEventListener("click", function () {
      const card = clone.closest(".receipt-card");
      if (!card) return;
      const itemsList = card.querySelector(".receipt-items-list");
      const totalRows = itemsList.querySelectorAll(".receipt-item-row").length;
      if (totalRows <= 1) {
        // Reset this single row
        if (catSelect) catSelect.value = "";
        if (otherDesc) {
          otherDesc.value = "";
          otherDesc.style.display = "none";
        }
        if (amountInput) amountInput.value = "";
        syncOthersState();
        showValidationToast("At least one category is required. Row cleared.");
      } else {
        clone.remove();
        reindexCardItems(card);
      }
      updateReceiptCard(card);
      updateBatchTotals();
      updateSaveReportButton();
    });

    return clone;
  }

  function reindexCardItems(card) {
    const recIndex = card.dataset.receiptIndex || "0";
    const rows = card.querySelectorAll(".receipt-item-row");
    rows.forEach(function (row, itemIdx) {
      row.dataset.itemIndex = String(itemIdx);
      row.querySelectorAll("input, select").forEach(function (input) {
        if (input.name) {
          input.name = input.name.replace(
            /receipts\[\d+\]\[items\]\[\d+\]/,
            "receipts[" + recIndex + "][items][" + itemIdx + "]",
          );
        }
      });
    });
  }

  function reindexAllCards() {
    if (!receiptCardsContainer) return;
    const cards = receiptCardsContainer.querySelectorAll(".receipt-card");
    cards.forEach(function (card, recIdx) {
      card.dataset.receiptIndex = String(recIdx);
      const ctrlNum = card.dataset.controlNumber || "";
      const ctrlHidden = card.querySelector(".receipt-ctrl-hidden");
      if (ctrlHidden)
        ctrlHidden.name = "receipts[" + recIdx + "][control_number]";
      const addCatBtn = card.querySelector(".btn-add-category");
      if (addCatBtn) addCatBtn.dataset.addCategoryFor = String(recIdx);
      const itemsList = card.querySelector(".receipt-items-list");
      if (itemsList) itemsList.dataset.itemsFor = String(recIdx);
      const cashInput = card.querySelector('[data-pay-type="cash"]');
      if (cashInput) cashInput.name = "receipts[" + recIdx + "][cash_amount]";
      const cardInput = card.querySelector('[data-pay-type="card"]');
      if (cardInput) cardInput.name = "receipts[" + recIdx + "][card_amount]";
      const onlineInput = card.querySelector('[data-pay-type="online"]');
      if (onlineInput)
        onlineInput.name = "receipts[" + recIdx + "][online_amount]";
      const remarksInput = card.querySelector(".receipt-remarks-input");
      if (remarksInput) remarksInput.name = "receipts[" + recIdx + "][remarks]";
      reindexCardItems(card);
    });
  }

  function createReceiptCard(
    recIndex,
    controlNumber,
    initialItems,
    paymentData,
  ) {
    initialItems = initialItems || [];
    paymentData = paymentData || {};
    if (!receiptCardTemplate) return null;
    const cardClone =
      receiptCardTemplate.content.firstElementChild.cloneNode(true);
    cardClone.dataset.receiptIndex = String(recIndex);
    cardClone.dataset.controlNumber = controlNumber;

    // Header
    const numLabel = cardClone.querySelector(".receipt-number");
    if (numLabel)
      numLabel.textContent = controlNumber
        ? "#" + controlNumber
        : "number not entered";
    const ctrlHidden = cardClone.querySelector(".receipt-ctrl-hidden");
    if (ctrlHidden) {
      ctrlHidden.name = "receipts[" + recIndex + "][control_number]";
      ctrlHidden.value = controlNumber;
    }

    // Add Category button
    const addCatBtn = cardClone.querySelector(".btn-add-category");
    if (addCatBtn) {
      addCatBtn.dataset.addCategoryFor = String(recIndex);
      addCatBtn.addEventListener("click", function () {
        const itemsList = cardClone.querySelector(".receipt-items-list");
        const nextItemIdx =
          itemsList.querySelectorAll(".receipt-item-row").length;
        const newRow = createCategoryRow(
          recIndex,
          nextItemIdx,
          null,
          cardClone.querySelector(".bulk-payment-method")?.value ||
            cardClone.dataset.appliedPaymentMethod ||
            "Cash",
        );
        if (newRow) {
          itemsList.appendChild(newRow);
          syncBulkCategoryControls(cardClone, false);
          newRow.querySelector(".category-select")?.focus();
          updateReceiptCard(cardClone);
          updateBatchTotals();
          updateSaveReportButton();
        }
      });
    }
    bindBulkPaymentControl(cardClone);

    // Populate items
    const itemsList = cardClone.querySelector(".receipt-items-list");
    if (itemsList) {
      itemsList.dataset.itemsFor = String(recIndex);
      if (initialItems.length > 0) {
        initialItems.forEach(function (it, idx) {
          const row = createCategoryRow(
            recIndex,
            idx,
            it,
            cardClone.querySelector(".bulk-payment-method")?.value || "Cash",
          );
          if (row) itemsList.appendChild(row);
        });
      } else {
        // Add 1 default empty item row
        const row = createCategoryRow(
          recIndex,
          0,
          null,
          cardClone.querySelector(".bulk-payment-method")?.value || "Cash",
        );
        if (row) itemsList.appendChild(row);
      }
    }
    const bulkSelect = cardClone.querySelector(".bulk-payment-method");
    if (bulkSelect) {
      const inferredMethod = inferBulkMethodFromRows(cardClone);
      bulkSelect.value = inferredMethod;
      cardClone.dataset.appliedPaymentMethod = inferredMethod;
      syncBulkCategoryControls(cardClone, false);
    }

    // Hidden totals remain form values used by validation and the collection summary.
    const cashInput = cardClone.querySelector('[data-pay-type="cash"]');
    const cardInput = cardClone.querySelector('[data-pay-type="card"]');
    const onlineInput = cardClone.querySelector('[data-pay-type="online"]');
    const remarksInput = cardClone.querySelector(".receipt-remarks-input");

    if (cashInput) {
      cashInput.name = "receipts[" + recIndex + "][cash_amount]";
      if (paymentData.cash_amount !== undefined)
        cashInput.value = parseFloat(paymentData.cash_amount || 0).toFixed(2);
      setupAmountInput(cashInput, function () {
        cardClone.dataset.userEditedPayment = "true";
        updateReceiptCard(cardClone);
        updateBatchTotals();
        updateSaveReportButton();
      });
    }
    if (cardInput) {
      cardInput.name = "receipts[" + recIndex + "][card_amount]";
      if (paymentData.card_amount !== undefined)
        cardInput.value = parseFloat(paymentData.card_amount || 0).toFixed(2);
      setupAmountInput(cardInput, function () {
        cardClone.dataset.userEditedPayment = "true";
        updateReceiptCard(cardClone);
        updateBatchTotals();
        updateSaveReportButton();
      });
    }
    if (onlineInput) {
      onlineInput.name = "receipts[" + recIndex + "][online_amount]";
      if (paymentData.online_amount !== undefined)
        onlineInput.value = parseFloat(paymentData.online_amount || 0).toFixed(
          2,
        );
      setupAmountInput(onlineInput, function () {
        cardClone.dataset.userEditedPayment = "true";
        updateReceiptCard(cardClone);
        updateBatchTotals();
        updateSaveReportButton();
      });
    }
    if (remarksInput) {
      remarksInput.name = "receipts[" + recIndex + "][remarks]";
      if (paymentData.remarks) remarksInput.value = paymentData.remarks;
    }

    updateReceiptCard(cardClone);
    return cardClone;
  }

  function updateBatchTotals() {
    if (!receiptCardsContainer) return;
    const cards = receiptCardsContainer.querySelectorAll(".receipt-card");
    const summaryBar = document.getElementById("batchSummaryBar");
    let totalCash = 0;
    let totalCard = 0;
    let totalOnline = 0;
    let grandTotal = 0;

    cards.forEach(function (card) {
      const sub = calculateCardSubtotal(card);
      grandTotal += sub;
      totalCash += parseAmount(
        card.querySelector('[data-pay-type="cash"]')?.value,
      );
      totalCard += parseAmount(
        card.querySelector('[data-pay-type="card"]')?.value,
      );
      totalOnline += parseAmount(
        card.querySelector('[data-pay-type="online"]')?.value,
      );
    });

    if (summaryCashTotal)
      summaryCashTotal.textContent = money(Math.round(totalCash * 100));
    if (summaryCardTotal)
      summaryCardTotal.textContent = money(Math.round(totalCard * 100));
    if (summaryOnlineTotal)
      summaryOnlineTotal.textContent = money(Math.round(totalOnline * 100));
    if (summaryGrandTotal)
      summaryGrandTotal.textContent = money(Math.round(grandTotal * 100));
    if (summaryBar)
      summaryBar.hidden = receiptCardsContainer.hidden || cards.length === 0;
  }

  let serverCheckDebounce = null;
  let serverCheckSequence = 0;

  function categoryControlInputs() {
    return Array.from(
      receiptCardsContainer?.querySelectorAll(".category-control-number") || [],
    );
  }

  function setInlineFieldError(input, message) {
    if (!input) return;
    const row = input.closest(".receipt-item-row");
    let note = null;
    if (input.matches(".category-select"))
      note = row?.querySelector(".category-validation-note");
    else if (input.matches(".category-control-number"))
      note = row?.querySelector(".control-number-validation-note");
    else if (input.matches(".item-other-description"))
      note = row?.querySelector(".other-description-validation-note");
    else if (input.matches(".category-amount-input"))
      note = row?.querySelector(".amount-validation-note");
    else if (input.id)
      note = form?.querySelector('[data-field-error="' + input.id + '"]');

    if (note) {
      note.textContent = message;
      note.hidden = message === "";
    }
    input.classList.toggle("input-error", message !== "");
    if (message) input.setAttribute("aria-invalid", "true");
    else input.removeAttribute("aria-invalid");
    if (input.matches(".category-amount-input"))
      input.closest(".currency-input-prefix")?.classList.toggle(
        "amount-input-invalid",
        message !== "",
      );
  }

  function controlNumberError(input) {
    const value = input?.value.trim() || "";
    if (!value)
      return input?.dataset.validationTouched === "true"
        ? "Enter a control number for this revenue category."
        : "";
    const parsed = parseControlNumberInput(value);
    if (parsed.error) return parsed.error;
    const key = value.toLocaleLowerCase();
    const duplicateInForm = categoryControlInputs().some(function (other) {
      return other !== input && other.value.trim().toLocaleLowerCase() === key;
    });
    if (duplicateInForm)
      return "Control number already used. Enter a different number.";
    if (input.dataset.serverDuplicate === "true")
      return input.dataset.serverDuplicateMessage ||
        "This control number is already in use on this date.";
    return "";
  }

  function amountFieldError(input) {
    const value = input?.value.trim() || "";
    if (!value)
      return input?.dataset.amountTouched === "true"
        ? "Enter an amount for this revenue category."
        : "";
    if (!/^\d+(?:\.\d{0,2})?$/.test(value))
      return "Use a non-negative amount with up to two decimal places.";
    if (Number(value) > 9999999999.99)
      return "The amount cannot exceed ₱9,999,999,999.99.";
    return "";
  }

  function refreshControlNumberFeedback(notifyInput) {
    let notifiedError = "";
    categoryControlInputs().forEach(function (input) {
      const message = controlNumberError(input);
      setInlineFieldError(input, message);
      const duplicate = message.includes("already in use") ||
        message.includes("already used") ||
        message.includes("Duplicate control numbers");
      if (notifyInput && duplicate) {
        const noticeKey = input.value.trim().toLocaleLowerCase();
        if (input.dataset.lastDuplicateNotice !== noticeKey) {
          input.dataset.lastDuplicateNotice = noticeKey;
          if (input === notifyInput) notifiedError = message;
        }
      } else if (
        !duplicate &&
        input.dataset.lastDuplicateNotice !==
          input.value.trim().toLocaleLowerCase()
      ) {
        delete input.dataset.lastDuplicateNotice;
      }
    });
    if (notifiedError) showValidationToast(notifiedError);
    return notifiedError;
  }

  function checkServerDuplicates(numbers) {
    if (!numbers || numbers.length === 0 || !businessDate?.value) return;
    const sequence = ++serverCheckSequence;
    const params = new URLSearchParams();
    params.set("action", "check_control_number");
    params.set("control_numbers", JSON.stringify(numbers));
    params.set("date", businessDate.value);
    if (selectedCollectionId?.value)
      params.set("collection_id", selectedCollectionId.value);

    fetch("collections.php?" + params.toString())
      .then(function (res) {
        return res.json();
      })
      .then(function (data) {
        if (sequence !== serverCheckSequence) return;
        categoryControlInputs().forEach(function (input) {
          delete input.dataset.serverDuplicate;
          delete input.dataset.serverDuplicateMessage;
        });
        receiptCardsContainer
          ?.querySelectorAll(".receipt-card.card-error")
          .forEach(function (c) {
            c.classList.remove("card-error");
          });
        if (data && data.exists) {
          const duplicateNumbers = Array.isArray(data.duplicate_numbers)
            ? data.duplicate_numbers
            : [data.duplicate_number];
          let firstDuplicateInput = null;
          duplicateNumbers.forEach(function (duplicateNumber) {
            const dupInput = categoryControlInputs().find(function (input) {
              return input.value.trim().toLocaleLowerCase() ===
                String(duplicateNumber || "").trim().toLocaleLowerCase();
            });
            if (!dupInput) return;
            if (!firstDuplicateInput) firstDuplicateInput = dupInput;
            dupInput.dataset.serverDuplicate = "true";
            dupInput.dataset.serverDuplicateMessage = data.message ||
              "This control number is already in use on this date.";
            dupInput.closest(".receipt-card")?.classList.add("card-error");
          });
          if (firstDuplicateInput)
            refreshControlNumberFeedback(firstDuplicateInput);
          if (paperControlError) {
            paperControlError.textContent = "\u26A0 " + data.message;
            paperControlError.style.display = "block";
          }
        } else if (paperControlError) {
          paperControlError.textContent = "";
          paperControlError.style.display = "none";
        }
        refreshControlNumberFeedback();
        updateSaveReportButton();
      })
      .catch(function () {
        if (paperControlError) {
          paperControlError.textContent =
            "Unable to check these control numbers right now. The server will still validate them when saved.";
          paperControlError.style.display = "block";
        }
      });
  }

  function syncReceiptCards() {
    if (!receiptCardsContainer) return;
    const cards = Array.from(
      receiptCardsContainer.querySelectorAll(".receipt-card"),
    );
    cards.forEach(function (card) {
      const firstNumber =
        card.querySelector(".category-control-number")?.value.trim() || "";
      card.dataset.controlNumber = firstNumber;
      const hiddenControl = card.querySelector(".receipt-ctrl-hidden");
      if (hiddenControl) hiddenControl.value = firstNumber;
      const numberLabel = card.querySelector(".receipt-number");
      if (numberLabel)
        numberLabel.textContent = firstNumber
          ? "#" + firstNumber
          : "number not entered";
    });
    if (controlNumberInput) {
      controlNumberInput.value =
        cards[0]?.querySelector(".category-control-number")?.value.trim() || "";
    }
    updateBatchTotals();
    updateSaveReportButton();
  }

  function updateSaveReportButton() {
    if (!form || !saveReportButton) return;
    refreshControlNumberFeedback();
    let invalid =
      !businessDate?.value ||
      !(shiftSelect?.value || form.querySelector('input[name="shift"]')?.value);

    const cards = Array.from(
      receiptCardsContainer?.querySelectorAll(".receipt-card") || [],
    );
    if (cards.length !== 1) invalid = true;

    const seen = new Set();
    cards.forEach(function (card) {
      const rows = Array.from(card.querySelectorAll(".receipt-item-row"));
      if (!rows.length) invalid = true;
      rows.forEach(function (row) {
        const input = row.querySelector(".category-control-number");
        const categorySelect = row.querySelector(".category-select");
        const amountInput = row.querySelector(".category-amount-input");
        const otherDescription = row.querySelector(".item-other-description");
        const val = input?.value.trim() || "";
        const parsed = parseControlNumberInput(val);
        const key = val.toLocaleLowerCase();
        if (
          !val ||
          parsed.error ||
          input?.dataset.serverDuplicate === "true" ||
          seen.has(key) ||
          !categorySelect?.value ||
          !amountInput?.value.trim() ||
          amountFieldError(amountInput) ||
          (categorySelect?.value === "Others" && !otherDescription?.value.trim())
        ) {
          invalid = true;
        }
        if (val) seen.add(key);
      });
    });

    saveReportButton.disabled = invalid;
  }

  function validateRequiredTopField(input) {
    if (!input) return true;
    const message = input.value.trim()
      ? ""
      : input.id === "business_date"
        ? "Choose a business date."
        : "Choose a shift. (Opening or Closing)";
    setInlineFieldError(input, message);
    return message === "";
  }

  [businessDate, shiftSelect].forEach(function (input) {
    input?.addEventListener("blur", function () {
      input.dataset.validationTouched = "true";
      validateRequiredTopField(input);
    });
    input?.addEventListener("change", function () {
      if (input.dataset.validationTouched === "true")
        validateRequiredTopField(input);
      updateSaveReportButton();
    });
  });

  form?.addEventListener("submit", function (event) {
    syncReceiptCards();
    const requiredTopFields = [businessDate, shiftSelect];
    const missingTopField = requiredTopFields.find(function (input) {
      return !validateRequiredTopField(input);
    });
    if (missingTopField) {
      event.preventDefault();
      missingTopField.dataset.validationTouched = "true";
      validateRequiredTopField(missingTopField);
      missingTopField.focus();
      return;
    }
    const cards = Array.from(
      receiptCardsContainer?.querySelectorAll(".receipt-card") || [],
    );
    if (cards.length !== 1) {
      event.preventDefault();
      showValidationToast("Add at least one revenue category with a Control Number (CN).");
      return;
    }

    const seen = new Set();
    for (const card of cards) {
      const itemRows = card.querySelectorAll(".receipt-item-row");
      if (itemRows.length === 0) {
        event.preventDefault();
        showValidationToast("Add at least one revenue category.");
        card.scrollIntoView({ behavior: "smooth", block: "center" });
        return;
      }

      for (const row of itemRows) {
        const cat = row.querySelector(".category-select")?.value || "";
        const amt = parseAmount(
          row.querySelector(".category-amount-input")?.value,
        );
        const amountInput = row.querySelector(".category-amount-input");
        const cnInput = row.querySelector(".category-control-number");
        const cnVal = cnInput?.value.trim() || "";
        const parsed = parseControlNumberInput(cnVal);
        const cnKey = cnVal.toLocaleLowerCase();

        if (!cat) {
          event.preventDefault();
          setInlineFieldError(
            row.querySelector(".category-select"),
            "Choose a revenue category for this row.",
          );
          row.querySelector(".category-select")?.focus();
          card.scrollIntoView({ behavior: "smooth", block: "center" });
          return;
        }
        if (!cnVal || parsed.error || cnInput?.dataset.serverDuplicate === "true" || seen.has(cnKey)) {
          event.preventDefault();
          cnInput.dataset.validationTouched = "true";
          refreshControlNumberFeedback(cnInput);
          cnInput?.focus();
          return;
        }
        seen.add(cnKey);
        if (!row.querySelector(".category-amount-input")?.value.trim()) {
          event.preventDefault();
          const amountInput = row.querySelector(".category-amount-input");
          if (amountInput) {
            amountInput.dataset.amountTouched = "true";
            amountInput.dispatchEvent(new Event("blur"));
          }
          row.querySelector(".category-amount-input")?.focus();
          card.scrollIntoView({ behavior: "smooth", block: "center" });
          return;
        }
        const amountError = amountFieldError(amountInput);
        if (amountError) {
          event.preventDefault();
          amountInput.dataset.amountTouched = "true";
          setInlineFieldError(amountInput, amountError);
          amountInput.focus();
          card.scrollIntoView({ behavior: "smooth", block: "center" });
          return;
        }
        if (cat === "Others") {
          const desc =
            row.querySelector(".item-other-description")?.value.trim() || "";
          if (!desc) {
            event.preventDefault();
            const descriptionInput = row.querySelector(
              ".item-other-description",
            );
            setInlineFieldError(
              descriptionInput,
              "Enter a description for the Others revenue category.",
            );
            descriptionInput?.focus();
            card.scrollIntoView({ behavior: "smooth", block: "center" });
            return;
          }
        }
        const allocationTotal = ["Cash", "Card", "Online"].reduce(function (
          sum,
          method,
        ) {
          return (
            sum +
            parseAmount(
              row.querySelector('[data-category-payment="' + method + '"]')
                ?.value,
            )
          );
        }, 0);
        if (Math.abs(Math.round(allocationTotal * 100) / 100 - amt) > 0.009) {
          event.preventDefault();
          showValidationToast(
            "Payment allocations for category " +
              cat +
              " must equal ₱" +
              amt.toFixed(2) +
              ".",
          );
          row.querySelector(".category-payment-input")?.focus();
          card.scrollIntoView({ behavior: "smooth", block: "center" });
          return;
        }
      }
    }
  });

  addModalButton?.addEventListener("click", function () {
    if (form) form.reset();
    if (selectedReportId) selectedReportId.value = "";
    if (selectedCollectionId) selectedCollectionId.value = "";
    if (businessDate) {
      businessDate.readOnly = false;
      const now = new Date();
      businessDate.value = [
        now.getFullYear(),
        String(now.getMonth() + 1).padStart(2, "0"),
        String(now.getDate()).padStart(2, "0"),
      ].join("-");
    }
    if (shiftSelect) {
      shiftSelect.disabled = false;
      shiftSelect.value = "";
    }
    [businessDate, shiftSelect].forEach(function (input) {
      if (!input) return;
      delete input.dataset.validationTouched;
      setInlineFieldError(input, "");
    });
    if (controlNumberInput) {
      controlNumberInput.value = "";
      controlNumberInput.classList.remove("input-error");
      delete controlNumberInput.dataset.serverDuplicate;
      delete controlNumberInput.dataset.serverDuplicateMessage;
    }
    if (paperControlError) {
      paperControlError.textContent = "";
      paperControlError.style.display = "none";
    }
    if (receiptCardsContainer) {
      const initialCard = createReceiptCard(0, "");
      receiptCardsContainer.replaceChildren(
        ...(initialCard ? [initialCard] : []),
      );
      receiptCardsContainer.hidden = !initialCard;
    }
    updateBatchTotals();
    updateSaveReportButton();
    openModal(addModal);
  });

  returnShiftDetailsButton?.addEventListener("click", function () {
    const reportId = this.dataset.returnShiftDetails;
    const shiftDetailsModal = document.getElementById("shiftModal_" + reportId);
    if (!shiftDetailsModal) {
      window.history.back();
      return;
    }

    const url = new URL(window.location.href);
    ["collection_id", "edit", "add"].forEach(function (param) {
      url.searchParams.delete(param);
    });
    url.hash = "";
    window.history.replaceState({}, document.title, url.toString());
    closeModal(addModal);
    openModal(shiftDetailsModal);
  });

  function initExistingCards() {
    if (!receiptCardsContainer) return;
    const cards = receiptCardsContainer.querySelectorAll(".receipt-card");
    receiptCardsContainer.hidden = cards.length === 0;
    if (cards.length > 0) {
      cards.forEach(function (card, recIdx) {
        bindBulkPaymentControl(card);
        const addCatBtn = card.querySelector(".btn-add-category");
        addCatBtn?.addEventListener("click", function () {
          const itemsList = card.querySelector(".receipt-items-list");
          const nextItemIdx =
            itemsList.querySelectorAll(".receipt-item-row").length;
          const newRow = createCategoryRow(
            recIdx,
            nextItemIdx,
            null,
            card.querySelector(".bulk-payment-method")?.value ||
              card.dataset.appliedPaymentMethod ||
              "Cash",
          );
          if (newRow) {
            itemsList.appendChild(newRow);
            syncBulkCategoryControls(card, false);
            newRow.querySelector(".category-select")?.focus();
            updateReceiptCard(card);
            updateBatchTotals();
            updateSaveReportButton();
          }
        });

        card.querySelectorAll(".receipt-item-row").forEach(function (row) {
          bindCategoryPaymentControls(
            row,
            card.querySelector(".bulk-payment-method")?.value || "Cash",
          );
          const catSelect = row.querySelector(".category-select");
          const othersWrap = row.querySelector(".others-extra-wrap");
          const otherDesc = row.querySelector(".item-other-description");
          const amountInput = row.querySelector(".category-amount-input");
          const removeBtn = row.querySelector(".btn-remove-category");

          function syncOthersState() {
            const isOthers = catSelect?.value === "Others";
            if (othersWrap)
              othersWrap.style.display = isOthers ? "flex" : "none";
            if (otherDesc) {
              otherDesc.style.display = isOthers ? "block" : "none";
              otherDesc.hidden = !isOthers;
              otherDesc.required = isOthers;
              if (!isOthers) otherDesc.value = "";
            }
          }

          catSelect?.addEventListener("change", function () {
            syncOthersState();
            updateReceiptCard(card);
            updateSaveReportButton();
          });

          setupAmountInput(amountInput, function () {
            const method = row.querySelector(".category-payment-method")?.value;
            const explicitZero =
              !!amountInput &&
              amountInput.value.trim() !== "" &&
              parseAmount(amountInput.value) === 0;
            if (
              method &&
              (row.dataset.mixedPaymentAllocation !== "true" || explicitZero)
            )
              setSingleCategoryPayment(row, method);
            updateReceiptCard(card);
            updateBatchTotals();
            updateSaveReportButton();
          });

          removeBtn?.addEventListener("click", function () {
            const itemsList = card.querySelector(".receipt-items-list");
            const totalRows =
              itemsList.querySelectorAll(".receipt-item-row").length;
            if (totalRows <= 1) {
              if (catSelect) catSelect.value = "";
              if (otherDesc) {
                otherDesc.value = "";
                otherDesc.style.display = "none";
              }
              if (amountInput) amountInput.value = "";
              syncOthersState();
              showValidationToast(
                "At least one category is required. Row cleared.",
              );
            } else {
              row.remove();
              reindexCardItems(card);
            }
            updateReceiptCard(card);
            updateBatchTotals();
            updateSaveReportButton();
          });
        });

        ["cash", "card", "online"].forEach(function (payType) {
          const payInp = card.querySelector(
            '[data-pay-type="' + payType + '"]',
          );
          setupAmountInput(payInp, function () {
            card.dataset.userEditedPayment = "true";
            updateReceiptCard(card);
            updateBatchTotals();
            updateSaveReportButton();
          });
        });

        const bulkSelect = card.querySelector(".bulk-payment-method");
        if (bulkSelect) {
          const inferredMethod = inferBulkMethodFromRows(card);
          bulkSelect.value = inferredMethod;
          card.dataset.appliedPaymentMethod = inferredMethod;
        }
        syncBulkCategoryControls(card, false);

        updateReceiptCard(card);
      });
    }
  }

  initExistingCards();
  updateBatchTotals();
  updateSaveReportButton();

  receiptCardsContainer?.addEventListener("focusout", function (event) {
    const input = event.target;
    if (!(input instanceof HTMLInputElement || input instanceof HTMLSelectElement))
      return;
    if (input.matches(".category-select")) {
      if (!input.value)
        setInlineFieldError(input, "Choose a revenue category for this row.");
      else setInlineFieldError(input, "");
    } else if (input.matches(".category-control-number")) {
      input.dataset.validationTouched = "true";
      refreshControlNumberFeedback(input);
    } else if (input.matches(".category-amount-input")) {
      input.dataset.amountTouched = "true";
      setInlineFieldError(
        input,
        amountFieldError(input),
      );
    } else if (input.matches(".item-other-description")) {
      setInlineFieldError(
        input,
        input.required && !input.value.trim()
          ? "Enter a description for the Others revenue category."
          : "",
      );
    }
  });

  receiptCardsContainer?.addEventListener("change", function (event) {
    const input = event.target;
    if (input instanceof HTMLSelectElement && input.matches(".category-select")) {
      setInlineFieldError(
        input,
        input.value ? "" : "Choose a revenue category for this row.",
      );
    }
  });

  receiptCardsContainer?.addEventListener("beforeinput", function (event) {
    const input = event.target;
    if (
      !(input instanceof HTMLInputElement) ||
      !input.matches(".category-control-number")
    )
      return;
    const insertedText = event.data ?? event.dataTransfer?.getData("text/plain");
    if (typeof insertedText !== "string") return;
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? start;
    const nextValue =
      input.value.slice(0, start) + insertedText + input.value.slice(end);
    if (Array.from(nextValue).length > 30)
      showValidationToast("Control number cannot exceed 30 characters.");
  });

  receiptCardsContainer?.addEventListener("input", function (event) {
    if (!(event.target instanceof HTMLInputElement)) return;
    if (event.target.matches(".category-control-number")) {
      event.target.dataset.validationTouched = "true";
      delete event.target.dataset.serverDuplicate;
      delete event.target.dataset.serverDuplicateMessage;
      refreshControlNumberFeedback(event.target);
      syncReceiptCards();
      clearTimeout(serverCheckDebounce);
      serverCheckDebounce = setTimeout(function () {
        const numbers = categoryControlInputs()
          .map(function (input) {
            return input.value.trim();
          })
          .filter(Boolean);
        if (numbers.length) checkServerDuplicates(numbers);
      }, 300);
    } else if (event.target.matches(".item-other-description")) {
      setInlineFieldError(
        event.target,
        event.target.required && !event.target.value.trim()
          ? "Enter a description for the Others revenue category."
          : "",
      );
    }
  });
  businessDate?.addEventListener("change", function () {
    clearTimeout(serverCheckDebounce);
    serverCheckSequence += 1;
    categoryControlInputs().forEach(function (input) {
      delete input.dataset.serverDuplicate;
      delete input.dataset.serverDuplicateMessage;
      delete input.dataset.lastDuplicateNotice;
    });
    refreshControlNumberFeedback();
    syncReceiptCards();
    const numbers = categoryControlInputs()
      .map(function (input) {
        return input.value.trim();
      })
      .filter(Boolean);
    if (numbers.length) checkServerDuplicates(numbers);
  });
  shiftSelect?.addEventListener("change", updateSaveReportButton);
  syncReceiptCards();
  const initialControlNumbers = categoryControlInputs()
    .map(function (input) {
      return input.value.trim();
    })
    .filter(Boolean);
  if (initialControlNumbers.length)
    checkServerDuplicates(initialControlNumbers);

  // Clickable shift rows and shift modal triggers
  document.querySelectorAll(".clickable-shift-row").forEach(function (row) {
    row.addEventListener("click", function (event) {
      if (event.target.closest("button, a, input, select, textarea, form"))
        return;
      const reportId = row.dataset.reportId;
      const modal = document.getElementById("shiftModal_" + reportId);
      if (modal) openModal(modal);
    });
    row.addEventListener("keydown", function (event) {
      if (event.key === "Enter" || event.key === " ") {
        if (event.target.closest("button, a, input, select, textarea, form"))
          return;
        event.preventDefault();
        const reportId = row.dataset.reportId;
        const modal = document.getElementById("shiftModal_" + reportId);
        if (modal) openModal(modal);
      }
    });
  });

  document
    .querySelectorAll("[data-open-shift-modal]")
    .forEach(function (button) {
      button.addEventListener("click", function (event) {
        event.stopPropagation();
        const modal = document.getElementById(
          "shiftModal_" + button.dataset.openShiftModal,
        );
        if (modal) openModal(modal);
      });
    });

  const successModal = document.getElementById("feedbackSuccessModal");

  let dailyRegisterRequestSequence = 0;
  let revenueChartsRequestSequence = 0;

  function downloadDailyRegisterPdf(panel) {
    const table = panel.querySelector(".daily-register-table");
    if (!table) return;

    if (!window.KatungganPlainPrint) {
      window.alert(
        "PDF printing is unavailable. Please reload the page and try again.",
      );
      return;
    }

    const tableClone = table.cloneNode(true);
    tableClone.classList.add(
      "report-print-table",
      "daily-register-print-table",
    );
    tableClone.querySelectorAll("tr").forEach(function (row) {
      if (row.cells[2]) row.deleteCell(2);
    });
    const summary = Array.from(
      panel.querySelectorAll(".register-summary-card"),
    ).map(function (card) {
      return {
        label: card.querySelector("span")?.textContent.trim() || "",
        value: card.querySelector("strong")?.textContent.trim() || "",
      };
    });
    const summaryTable = document.createElement("table");
    summaryTable.className = "daily-register-print-summary";
    summaryTable.innerHTML =
      '<thead><tr><th>Summary</th><th class="numeric">Amount</th></tr></thead>';
    const summaryBody = document.createElement("tbody");
    summary.forEach(function (item) {
      const row = document.createElement("tr");
      const label = document.createElement("td");
      const amount = document.createElement("td");
      label.textContent = item.label;
      amount.textContent = item.value;
      amount.className = "numeric";
      if (
        [
          "Total Revenue",
          "Total Paid / Collected",
          "Outstanding Balance",
        ].includes(item.label)
      ) {
        row.className = "daily-register-summary-key";
      }
      row.append(label, amount);
      summaryBody.appendChild(row);
    });
    summaryTable.appendChild(summaryBody);
    const reportSectionHeading = document.createElement("h2");
    reportSectionHeading.className = "daily-register-print-section-heading";
    reportSectionHeading.textContent = "Collection Transactions";
    const printContent = document.createElement("div");
    const summarySectionHeading = document.createElement("h2");
    summarySectionHeading.className =
      "daily-register-print-section-heading daily-register-summary-heading";
    summarySectionHeading.textContent = "Financial Summary";
    printContent.append(
      reportSectionHeading,
      tableClone,
      summarySectionHeading,
      summaryTable,
    );

    window.KatungganPlainPrint({
      title: "DAILY COLLECTION REGISTER",
      subtitle: "",
      period: panel.querySelector("#registerDate")?.value || "Selected date",
      orientation: "portrait",
      showSystem: false,
      showGenerated: false,
      centerHeadings: true,
      reportClass: "daily-collection-register",
      tableHtml: printContent.innerHTML,
    });
  }

  function exportDailyRegisterExcel(panel) {
    const sourceTable = panel.querySelector(".daily-register-table");
    if (!sourceTable) return;
    const table = sourceTable.cloneNode(true);
    table.querySelectorAll("tr").forEach(function (row) {
      if (row.cells[2]) row.deleteCell(2);
    });

    const date = panel.querySelector("#registerDate")?.value || "Selected date";
    const summaryRows = Array.from(
      panel.querySelectorAll(".register-summary-card"),
    ).map(function (card) {
      return [
        card.querySelector("span")?.textContent.trim() || "",
        card.querySelector("strong")?.textContent.trim() || "",
      ];
    });
    const columnName = function (number) {
      let name = "";
      while (number > 0) {
        const remainder = (number - 1) % 26;
        name = String.fromCharCode(65 + remainder) + name;
        number = Math.floor((number - 1) / 26);
      }
      return name;
    };
    const cell = function (reference, value, style) {
      return (
        '<c r="' +
        reference +
        '" t="inlineStr"' +
        (style ? ' s="' + style + '"' : "") +
        '><is><t xml:space="preserve">' +
        xmlEscape(value) +
        "</t></is></c>"
      );
    };
    const rows = [];
    let rowNumber = 1;
    rows.push(
      '<row r="' +
        rowNumber +
        '">' +
        cell(
          "A" + rowNumber,
          "KATUNGGAN COVE RESORT - DAILY COLLECTION REGISTER",
          1,
        ) +
        "</row>",
    );
    rowNumber++;
    rows.push(
      '<row r="' +
        rowNumber +
        '">' +
        cell("A" + rowNumber, "Reporting Period: " + date, 2) +
        "</row>",
    );
    rowNumber += 2;
    rows.push(
      '<row r="' +
        rowNumber +
        '">' +
        cell("A" + rowNumber, "Financial Summary", 1) +
        cell("B" + rowNumber, "Amount", 1) +
        "</row>",
    );
    rowNumber++;
    summaryRows.forEach(function (summaryRow) {
      rows.push(
        '<row r="' +
          rowNumber +
          '">' +
          cell("A" + rowNumber, summaryRow[0]) +
          cell("B" + rowNumber, summaryRow[1]) +
          "</row>",
      );
      rowNumber++;
    });
    rowNumber++;
    rows.push(
      '<row r="' +
        rowNumber +
        '">' +
        cell("A" + rowNumber, "Collection Transactions", 1) +
        "</row>",
    );
    rowNumber++;
    Array.from(table.rows).forEach(function (tableRow, tableRowIndex) {
      const cells = Array.from(tableRow.cells)
        .map(function (tableCell, columnIndex) {
          const value = tableCell.innerText.trim().replace(/\s*\n\s*/g, " | ");
          return cell(
            columnName(columnIndex + 1) + rowNumber,
            value,
            tableRowIndex === 0 ? 1 : 0,
          );
        })
        .join("");
      rows.push('<row r="' + rowNumber + '">' + cells + "</row>");
      rowNumber++;
    });

    const worksheet =
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' +
      '<sheetViews><sheetView workbookViewId="0"/></sheetViews>' +
      '<cols><col min="1" max="1" width="24" customWidth="1"/><col min="2" max="2" width="22" customWidth="1"/><col min="3" max="3" width="28" customWidth="1"/><col min="4" max="8" width="16" customWidth="1"/></cols>' +
      "<sheetData>" +
      rows.join("") +
      '</sheetData><mergeCells count="1"><mergeCell ref="A1:H1"/></mergeCells>' +
      '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup orientation="portrait" paperSize="9" fitToWidth="1" fitToHeight="0"/></worksheet>';
    const files = [
      {
        name: "[Content_Types].xml",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
      },
      {
        name: "_rels/.rels",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      },
      {
        name: "xl/workbook.xml",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Daily Register" sheetId="1" r:id="rId1"/></sheets></workbook>',
      },
      {
        name: "xl/_rels/workbook.xml.rels",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
      },
      {
        name: "xl/styles.xml",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDCE3EA"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="1" borderId="0" applyFont="1" applyFill="1" xfId="0"/><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
      },
      { name: "xl/worksheets/sheet1.xml", content: worksheet },
    ];
    const dateToken = date.replace(/[^a-zA-Z0-9_-]+/g, "_");
    downloadReportBlob(
      new Blob([createStoredZip(files)], {
        type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      }),
      "Daily_Collection_Register_" + dateToken + ".xlsx",
    );
  }

  function closeDailyRegisterExportMenu() {
    const menu = document.getElementById("dailyRegisterExportMenu");
    const toggle = document.getElementById("dailyRegisterExportToggle");
    if (!menu || !toggle) return;
    menu.hidden = true;
    toggle.setAttribute("aria-expanded", "false");
  }

  function refreshDailyRegister(event) {
    event.preventDefault();
    window.clearTimeout(dailyRegisterFilterTimer);
    dailyRegisterFilterTimer = null;
    const form = event.currentTarget;
    const requestSequence = ++dailyRegisterRequestSequence;
    const params = new URLSearchParams(new FormData(form));
    params.set("register_partial", "1");
    const requestUrl = new URL(form.action, window.location.href);
    requestUrl.search = params.toString();

    fetch(requestUrl.toString(), {
      headers: { "X-Requested-With": "XMLHttpRequest" },
    })
      .then(function (response) {
        return response.text().then(function (markup) {
          if (!response.ok)
            throw new Error("Unable to load the Daily Collection Register.");
          return markup;
        });
      })
      .then(function (markup) {
        if (requestSequence !== dailyRegisterRequestSequence) return;
        const responseDocument = new DOMParser().parseFromString(
          markup,
          "text/html",
        );
        const replacementSummary = responseDocument.getElementById(
          "dailyRegisterSummary",
        );
        const replacement = responseDocument.getElementById(
          "dailyRegisterResults",
        );
        const currentSummary = document.getElementById("dailyRegisterSummary");
        const currentResults = document.getElementById("dailyRegisterResults");
        if (
          !replacementSummary ||
          !replacement ||
          !currentSummary ||
          !currentResults
        ) {
          throw new Error(
            "The Daily Collection Register response was incomplete.",
          );
        }
        currentSummary.replaceWith(replacementSummary);
        currentResults.replaceWith(replacement);

        const pageUrl = new URL(window.location.href);
        new FormData(form).forEach(function (value, key) {
          pageUrl.searchParams.set(key, value);
        });
        window.history.replaceState({}, document.title, pageUrl.toString());
      })
      .catch(function (error) {
        if (requestSequence === dailyRegisterRequestSequence) {
          window.alert(
            error.message || "Unable to refresh the Daily Collection Register.",
          );
        }
      });
  }

  let dailyRegisterFilterTimer = null;

  function scheduleDailyRegisterRefresh(form) {
    window.clearTimeout(dailyRegisterFilterTimer);
    dailyRegisterRequestSequence += 1;
    dailyRegisterFilterTimer = window.setTimeout(function () {
      form.requestSubmit();
    }, 250);
  }

  function bindDailyRegisterPanel(panel) {
    const form = panel.querySelector(".daily-register-filters");
    form?.addEventListener("submit", refreshDailyRegister);
    form
      ?.querySelectorAll(
        '[name="register_date"], [name="register_department"], [name="register_shift"], [name="register_payment_status"]',
      )
      .forEach(function (field) {
        field.addEventListener("change", function () {
          scheduleDailyRegisterRefresh(form);
        });
      });
    panel.addEventListener("click", function (event) {
      if (!(event.target instanceof Element)) return;
      if (event.target.closest("#downloadDailyRegister")) {
        closeDailyRegisterExportMenu();
        downloadDailyRegisterPdf(panel);
      } else if (event.target.closest("#exportDailyRegisterExcel")) {
        closeDailyRegisterExportMenu();
        exportDailyRegisterExcel(panel);
      }
    });
  }

  const dailyRegisterPanel = document.getElementById("dailyRegisterPanel");
  if (dailyRegisterPanel) bindDailyRegisterPanel(dailyRegisterPanel);

  let revenueChartsFilterTimer = null;

  function refreshRevenueCharts(event) {
    event.preventDefault();
    window.clearTimeout(revenueChartsFilterTimer);
    revenueChartsFilterTimer = null;
    const form = event.currentTarget;
    const requestSequence = ++revenueChartsRequestSequence;
    const params = new URLSearchParams(new FormData(form));
    params.set("revenue_charts_partial", "1");
    const requestUrl = new URL(form.action, window.location.href);
    requestUrl.search = params.toString();

    fetch(requestUrl.toString(), {
      headers: { "X-Requested-With": "XMLHttpRequest" },
    })
      .then(function (response) {
        return response.text().then(function (markup) {
          if (!response.ok)
            throw new Error("Unable to load the revenue charts.");
          return markup;
        });
      })
      .then(function (markup) {
        if (requestSequence !== revenueChartsRequestSequence) return;
        const responseDocument = new DOMParser().parseFromString(
          markup,
          "text/html",
        );
        const replacementCharts = responseDocument.getElementById(
          "dailyRegisterCharts",
        );
        const currentCharts = document.getElementById("dailyRegisterCharts");
        if (!replacementCharts || !currentCharts) {
          throw new Error("The revenue charts response was incomplete.");
        }
        currentCharts.replaceWith(replacementCharts);

        const pageUrl = new URL(window.location.href);
        new FormData(form).forEach(function (value, key) {
          pageUrl.searchParams.set(key, value);
        });
        if (
          form.querySelector('[name="revenue_chart_range"]')?.value !==
          "custom_range"
        ) {
          pageUrl.searchParams.delete("revenue_chart_start");
          pageUrl.searchParams.delete("revenue_chart_end");
        }
        window.history.replaceState({}, document.title, pageUrl.toString());
      })
      .catch(function (error) {
        if (requestSequence === revenueChartsRequestSequence) {
          window.alert(
            error.message || "Unable to refresh the revenue charts.",
          );
        }
      });
  }

  const revenueChartForm = document.getElementById("revenueChartFilters");
  if (revenueChartForm) {
    const rangeSelect = document.getElementById("revenueChartRange");
    const customRangeRow = document.getElementById("revenueChartCustomRange");
    const customStartDate = document.getElementById("revenueChartStart");
    const customEndDate = document.getElementById("revenueChartEnd");

    function updateCustomRangeControls() {
      const customRangeSelected = rangeSelect?.value === "custom_range";
      if (customRangeRow) customRangeRow.hidden = !customRangeSelected;
      if (customStartDate) customStartDate.disabled = !customRangeSelected;
      if (customEndDate) customEndDate.disabled = !customRangeSelected;
      if (customStartDate)
        customStartDate.max = customRangeSelected
          ? customEndDate?.value || ""
          : "";
      if (customEndDate)
        customEndDate.min = customRangeSelected
          ? customStartDate?.value || ""
          : "";

      const endIsBeforeStart = Boolean(
        customRangeSelected &&
        customStartDate?.value &&
        customEndDate?.value &&
        customEndDate.value < customStartDate.value,
      );
      customEndDate?.setCustomValidity(
        endIsBeforeStart ? "End date cannot be earlier than start date." : "",
      );
      return customRangeSelected ? !endIsBeforeStart : true;
    }

    revenueChartForm.addEventListener("submit", refreshRevenueCharts);
    rangeSelect?.addEventListener("change", function () {
      if (updateCustomRangeControls()) {
        window.clearTimeout(revenueChartsFilterTimer);
        revenueChartsRequestSequence += 1;
        revenueChartsFilterTimer = window.setTimeout(function () {
          revenueChartForm.requestSubmit();
        }, 250);
      }
    });
    [customStartDate, customEndDate].forEach(function (field) {
      field?.addEventListener("change", function () {
        if (!updateCustomRangeControls()) {
          window.clearTimeout(revenueChartsFilterTimer);
          revenueChartsFilterTimer = null;
          revenueChartsRequestSequence += 1;
          customEndDate?.reportValidity();
          return;
        }
        window.clearTimeout(revenueChartsFilterTimer);
        revenueChartsRequestSequence += 1;
        revenueChartsFilterTimer = window.setTimeout(function () {
          revenueChartForm.requestSubmit();
        }, 250);
      });
    });
    revenueChartForm
      .querySelectorAll('[name="revenue_chart_period"]')
      .forEach(function (field) {
        field.addEventListener("change", function () {
          window.clearTimeout(revenueChartsFilterTimer);
          revenueChartsRequestSequence += 1;
          revenueChartsFilterTimer = window.setTimeout(function () {
            revenueChartForm.requestSubmit();
          }, 250);
        });
      });
    updateCustomRangeControls();
  }

  const dateFilter = document.getElementById("reportDateFilter");
  const shiftFilter = document.getElementById("reportShiftFilter");
  const statusFilter = document.getElementById("reportStatusFilter");
  const clearFiltersButton = document.getElementById("clearReportFilters");
  const reportCount = document.getElementById("reportCount");
  const reportsBody = document.getElementById("shiftReportsBody");
  const reportPagination = document.getElementById("reportPagination");
  const shiftPerPageSelect = document.getElementById("shiftPerPageSelect");
  const myShiftReportsTrack = document.getElementById("myShiftReportsTrack");
  const myShiftReportCards = Array.from(
    document.querySelectorAll("[data-my-shift-report-id]"),
  );
  const myShiftReportsPrevious = document.getElementById(
    "myShiftReportsPrevious",
  );
  const myShiftReportsNext = document.getElementById("myShiftReportsNext");
  let currentShiftPage = 1;
  let shiftPageSize = 25;

  function updateMyShiftReportsControls() {
    if (!myShiftReportsTrack) return;
    const canScroll =
      myShiftReportsTrack.scrollWidth > myShiftReportsTrack.clientWidth + 2;
    const atStart = myShiftReportsTrack.scrollLeft <= 2;
    const atEnd =
      myShiftReportsTrack.scrollLeft + myShiftReportsTrack.clientWidth >=
      myShiftReportsTrack.scrollWidth - 2;
    if (myShiftReportsPrevious) {
      myShiftReportsPrevious.hidden = !canScroll || atStart;
    }
    if (myShiftReportsNext) {
      myShiftReportsNext.hidden = !canScroll || atEnd;
    }
  }

  function scrollMyShiftReports(direction) {
    if (!myShiftReportsTrack) return;
    const firstCard = myShiftReportsTrack.querySelector(
      ".my-shift-report-card",
    );
    const distance = firstCard
      ? firstCard.getBoundingClientRect().width + 12
      : myShiftReportsTrack.clientWidth * 0.8;
    myShiftReportsTrack.scrollBy({
      left: direction * distance,
      behavior: "smooth",
    });
  }

  myShiftReportsPrevious?.addEventListener("click", function () {
    scrollMyShiftReports(-1);
  });
  myShiftReportsNext?.addEventListener("click", function () {
    scrollMyShiftReports(1);
  });
  myShiftReportsTrack?.addEventListener("scroll", updateMyShiftReportsControls, {
    passive: true,
  });
  window.addEventListener("resize", updateMyShiftReportsControls);
  updateMyShiftReportsControls();

  function getPhilippineDateValue() {
    const parts = new Intl.DateTimeFormat("en", {
      timeZone: "Asia/Manila",
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
    }).formatToParts(new Date());
    const year = parts.find(function (part) {
      return part.type === "year";
    })?.value;
    const month = parts.find(function (part) {
      return part.type === "month";
    })?.value;
    const day = parts.find(function (part) {
      return part.type === "day";
    })?.value;
    return year && month && day ? year + "-" + month + "-" + day : "";
  }

  if (dateFilter && !dateFilter.value) dateFilter.value = getPhilippineDateValue();

  if (shiftPerPageSelect) {
    shiftPageSize = parseInt(shiftPerPageSelect.value, 10) || 25;
    shiftPerPageSelect.addEventListener("change", function () {
      shiftPageSize = parseInt(this.value, 10) || 25;
      currentShiftPage = 1;
      applyReportFilters();
    });
  }

  function renderShiftPagination(totalItems, totalPages) {
    if (!reportPagination) return;
    reportPagination.style.display = "flex";

    if (totalItems === 0) {
      reportPagination.innerHTML =
        '<span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">&lsaquo; Previous</span><span class="btn btn-primary btn-sm" aria-current="page">1</span><span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">Next &rsaquo;</span>';
      return;
    }

    let html = "";
    const hasPrev = currentShiftPage > 1;
    const hasNext = currentShiftPage < totalPages;

    if (hasPrev) {
      html +=
        '<button type="button" class="btn btn-secondary btn-sm" id="prevShiftPage" aria-label="Previous page">&lsaquo; Previous</button>';
    } else {
      html +=
        '<span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">&lsaquo; Previous</span>';
    }

    if (totalPages > 1) {
      const visibleStart = Math.max(
        1,
        Math.min(currentShiftPage - 2, totalPages - 4),
      );
      const visibleEnd = Math.min(totalPages, visibleStart + 4);

      if (visibleStart > 1) {
        html +=
          '<button type="button" class="btn btn-secondary btn-sm" data-shift-page="1" aria-label="Page 1">1</button>';
        if (visibleStart > 2) {
          html +=
            '<span class="pagination-ellipsis" aria-hidden="true">&hellip;</span>';
        }
      }

      for (let i = visibleStart; i <= visibleEnd; i++) {
        if (i === currentShiftPage) {
          html +=
            '<span class="btn btn-primary btn-sm" aria-current="page">' +
            i +
            "</span>";
        } else {
          html +=
            '<button type="button" class="btn btn-secondary btn-sm" data-shift-page="' +
            i +
            '" aria-label="Page ' +
            i +
            '">' +
            i +
            "</button>";
        }
      }

      if (visibleEnd < totalPages) {
        if (visibleEnd < totalPages - 1) {
          html +=
            '<span class="pagination-ellipsis" aria-hidden="true">&hellip;</span>';
        }
        html +=
          '<button type="button" class="btn btn-secondary btn-sm" data-shift-page="' +
          totalPages +
          '" aria-label="Page ' +
          totalPages +
          '">' +
          totalPages +
          "</button>";
      }
    } else {
      html +=
        '<span class="btn btn-primary btn-sm" aria-current="page">1</span>';
    }

    if (hasNext) {
      html +=
        '<button type="button" class="btn btn-secondary btn-sm" id="nextShiftPage" aria-label="Next page">Next &rsaquo;</button>';
    } else {
      html +=
        '<span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">Next &rsaquo;</span>';
    }

    reportPagination.innerHTML = html;

    document
      .getElementById("prevShiftPage")
      ?.addEventListener("click", function () {
        if (currentShiftPage > 1) {
          currentShiftPage--;
          applyReportFilters();
        }
      });

    document
      .getElementById("nextShiftPage")
      ?.addEventListener("click", function () {
        if (currentShiftPage < totalPages) {
          currentShiftPage++;
          applyReportFilters();
        }
      });

    reportPagination
      .querySelectorAll("[data-shift-page]")
      .forEach(function (btn) {
        btn.addEventListener("click", function () {
          const targetP = parseInt(this.dataset.shiftPage, 10);
          if (targetP && targetP !== currentShiftPage) {
            currentShiftPage = targetP;
            applyReportFilters();
          }
        });
      });
  }

  function applyReportFilters() {
    const date = dateFilter?.value || "";
    const shift = shiftFilter?.value || "";
    const status = statusFilter?.value || "";
    const matchingRows = [];

    reportRows.forEach(function (row) {
      const matches =
        (!date || row.dataset.date === date) &&
        (!shift || row.dataset.shift === shift) &&
        (!status || row.dataset.status === status);
      if (matches) {
        matchingRows.push(row);
      } else {
        row.hidden = true;
      }
    });

    const totalMatching = matchingRows.length;
    const totalPages = Math.max(1, Math.ceil(totalMatching / shiftPageSize));
    if (currentShiftPage > totalPages) currentShiftPage = totalPages;
    if (currentShiftPage < 1) currentShiftPage = 1;

    const startIndex = (currentShiftPage - 1) * shiftPageSize;
    const endIndex = startIndex + shiftPageSize;

    matchingRows.forEach(function (row, idx) {
      row.hidden = !(idx >= startIndex && idx < endIndex);
    });

    let emptyRow = reportsBody?.querySelector(".filter-empty-row");
    if (reportsBody && reportRows.length > 0 && !emptyRow) {
      emptyRow = document.createElement("tr");
      emptyRow.className = "filter-empty-row";
      const cell = document.createElement("td");
      cell.colSpan = 9;
      cell.className = "empty-state";
      cell.textContent = "No shift reports match these filters.";
      emptyRow.appendChild(cell);
      reportsBody.appendChild(emptyRow);
    }
    if (emptyRow)
      emptyRow.hidden = reportRows.length === 0 || totalMatching > 0;

    if (reportCount) {
      if (totalMatching > 0) {
        const displayStart = startIndex + 1;
        const displayEnd = Math.min(endIndex, totalMatching);
        reportCount.innerHTML =
          "Showing <strong>" +
          displayStart +
          "</strong>&ndash;<strong>" +
          displayEnd +
          "</strong> of <strong>" +
          totalMatching +
          "</strong> shift reports";
      } else {
        reportCount.textContent = "Showing 0 shift reports";
      }
    }

    renderShiftPagination(totalMatching, totalPages);
  }

  [dateFilter, shiftFilter, statusFilter].forEach(function (filter) {
    filter?.addEventListener("input", function () {
      currentShiftPage = 1;
      applyReportFilters();
    });
    filter?.addEventListener("change", function () {
      currentShiftPage = 1;
      applyReportFilters();
    });
  });

  function clearReportFilters() {
    if (dateFilter) dateFilter.value = getPhilippineDateValue();
    if (shiftFilter) shiftFilter.value = "";
    if (statusFilter) statusFilter.value = "";
    currentShiftPage = 1;
    applyReportFilters();
  }

  clearFiltersButton?.addEventListener("click", clearReportFilters);
  applyReportFilters();

  const notificationUrl = new URL(window.location.href);
  const focusShiftReportId =
    notificationUrl.searchParams.get("focus_shift_report") ||
    (!notificationUrl.searchParams.has("edit") &&
    !notificationUrl.searchParams.has("add")
      ? notificationUrl.searchParams.get("report_id")
      : "");
  if (focusShiftReportId) {
    const targetReportRow = reportRows.find(function (row) {
      return row.dataset.reportId === String(focusShiftReportId);
    });
    if (targetReportRow) {
      const shiftReportsTab = document.getElementById("shiftReportsTab");
      if (shiftReportsTab) activateCollectionView(shiftReportsTab);
      if (dateFilter) dateFilter.value = targetReportRow.dataset.date || "";
      if (shiftFilter) shiftFilter.value = targetReportRow.dataset.shift || "";
      if (statusFilter) statusFilter.value = "";
      const matchingRows = reportRows.filter(function (row) {
        return (
          row.dataset.date === targetReportRow.dataset.date &&
          row.dataset.shift === targetReportRow.dataset.shift
        );
      });
      const targetIndex = matchingRows.indexOf(targetReportRow);
      currentShiftPage = Math.floor(Math.max(0, targetIndex) / shiftPageSize) + 1;
      applyReportFilters();
      window.requestAnimationFrame(function () {
        targetReportRow.scrollIntoView({ behavior: "smooth", block: "center" });
        targetReportRow.classList.add("shift-report-notification-focus");
        window.setTimeout(function () {
          targetReportRow.classList.remove("shift-report-notification-focus");
        }, 9000);
      });
    } else {
      const targetMyShiftReport = myShiftReportCards.find(function (card) {
        return card.dataset.myShiftReportId === String(focusShiftReportId);
      });
      if (targetMyShiftReport && myShiftReportsTrack) {
        const cardLeft = targetMyShiftReport.offsetLeft;
        const cardWidth = targetMyShiftReport.offsetWidth;
        myShiftReportsTrack.scrollTo({
          left: Math.max(
            0,
            cardLeft - (myShiftReportsTrack.clientWidth - cardWidth) / 2,
          ),
          behavior: "smooth",
        });
        window.requestAnimationFrame(function () {
          targetMyShiftReport.classList.add("shift-report-notification-focus");
          window.setTimeout(function () {
            targetMyShiftReport.classList.remove(
              "shift-report-notification-focus",
            );
          }, 9000);
        });
      }
    }
  }

  const reportMode = document.getElementById("reportPeriodMode");
  const rangeFields = document.getElementById("reportDateRangeFields");
  const monthField = document.getElementById("reportMonthField");
  const reportFrom = document.getElementById("reportDateFrom");
  const reportTo = document.getElementById("reportDateTo");
  const reportMonth = document.getElementById("reportMonth");
  const generateButton = document.getElementById("generateReport");
  const reportTodayButton = document.getElementById("reportToday");
  const exportExcelButton = document.getElementById("exportExcel");
  const printButton = document.getElementById("printReport");
  const reportExportToggle = document.getElementById("reportExportToggle");
  const reportExportMenu = document.getElementById("reportExportMenu");
  const reportOutput = document.getElementById("reportOutput");
  const reportGenerationError = document.getElementById(
    "reportGenerationError",
  );
  const reportBody = document.getElementById("reportTableBody");
  const reportPeriod = document.getElementById("reportPeriod");
  const reportTransactions = document.getElementById("reportTransactions");
  let generatedRows = [];
  let hasGeneratedReport = false;
  let generatedTotals = { cash: 0, card: 0, online: 0, total: 0, count: 0 };

  function setReportExportAvailability(available) {
    if (printButton) printButton.disabled = !available;
    if (exportExcelButton) exportExcelButton.disabled = !available;
    if (reportExportToggle) reportExportToggle.disabled = !available;
    if (!available) closeReportExportMenu();
  }

  function resetRevenueReport() {
    generatedRows = [];
    generatedTotals = { cash: 0, card: 0, online: 0, total: 0, count: 0 };
    hasGeneratedReport = false;
    if (reportOutput) reportOutput.hidden = false;
    if (reportBody) reportBody.replaceChildren();
    document.getElementById("reportTableFoot")?.remove();
    if (reportPeriod) reportPeriod.textContent = "All dates";
    if (reportTransactions) reportTransactions.textContent = "0";
    if (reportGenerationError) {
      reportGenerationError.textContent = "";
      reportGenerationError.hidden = true;
    }
    setReportExportAvailability(false);
  }

  function closeReportExportMenu() {
    if (!reportExportMenu || !reportExportToggle) return;
    reportExportMenu.hidden = true;
    reportExportToggle.setAttribute("aria-expanded", "false");
  }

  function markReportForRegeneration() {
    resetRevenueReport();
  }

  function updateReportMode() {
    const useMonth = reportMode?.value === "month";
    if (rangeFields) rangeFields.hidden = useMonth;
    if (monthField) monthField.hidden = !useMonth;
  }

  reportMode?.addEventListener("change", function () {
    updateReportMode();
    markReportForRegeneration();
  });
  updateReportMode();

  [reportMonth, reportFrom, reportTo].forEach(function (filterEl) {
    filterEl?.addEventListener("change", markReportForRegeneration);
    filterEl?.addEventListener("input", markReportForRegeneration);
  });

  function getReportRange() {
    let start = reportFrom?.value || "";
    let end = reportTo?.value || "";
    let label =
      (start ? formatReportDate(start) : "Earliest date") +
      " to " +
      (end ? formatReportDate(end) : "Latest date");

    if (reportMode?.value === "month") {
      const selected = reportMonth?.value || "";
      const match = /^(\d{4})-(\d{2})$/.exec(selected);
      if (!match) return null;
      const year = Number(match[1]);
      const month = Number(match[2]);
      start = selected + "-01";
      end =
        selected +
        "-" +
        String(new Date(year, month, 0).getDate()).padStart(2, "0");
      label = formatReportDate(start) + " to " + formatReportDate(end);
    }
    return { start: start, end: end, label: label };
  }

  function formatReportCurrency(value) {
    const amount = Number(String(value ?? "0").replace(/[^0-9.-]+/g, "")) || 0;
    return (
      "\u20B1" +
      amount.toLocaleString("en-PH", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      })
    );
  }

  function formatReportDate(value) {
    const match = String(value || "").match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!match) return String(value || "");
    const date = new Date(
      Number(match[1]),
      Number(match[2]) - 1,
      Number(match[3]),
    );
    return date.toLocaleDateString("en-US", {
      month: "long",
      day: "numeric",
      year: "numeric",
    });
  }

  function formatReportDescription(cell) {
    const revenueItems = Array.from(
      cell.querySelectorAll("[data-revenue-report-item]"),
    );
    if (revenueItems.length) {
      return revenueItems
        .map(function (item) {
          const controlNumber = item.dataset.controlNumber || "";
          const category = item.dataset.category || "Revenue";
          const numericAmount = reportNumericValue(item.dataset.amount || 0);
          const amount = numericAmount === 0
            ? "—"
            : numericAmount.toLocaleString("en-PH", {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
              });
          return (
            (controlNumber ? "#" + controlNumber + " " : "") +
            category +
            ": " +
            amount
          );
        })
        .join(" | ");
    }

    const items = Array.from(
      cell.querySelectorAll(".cat-breakdown-tags .cat-tag"),
    )
      .map(function (item) {
        return item.innerText.trim().replace(/\s+/g, " ");
      })
      .filter(Boolean);
    return (
      items.length ? items : [cell.innerText.trim().replace(/\s+/g, " ")]
    ).join(" • ");
  }

  function formatReportControlNumber(row, fallback) {
    const revenueItems = Array.from(
      row.querySelectorAll("[data-revenue-report-item]"),
    );
    if (revenueItems.length > 1) return "Multiple";
    if (revenueItems.length === 1) {
      return revenueItems[0].dataset.controlNumber || fallback || "";
    }
    return row.dataset.controlNumber || fallback || "";
  }

  function generateRevenueReport() {
    if (!reportBody) return;
    const range = getReportRange();
    if (!range) {
      if (reportGenerationError) {
        reportGenerationError.textContent =
          "Select a valid report period before generating the report.";
        reportGenerationError.hidden = false;
      }
      return;
    }
    if (range.start && range.end && range.start > range.end) {
      if (reportGenerationError) {
        reportGenerationError.textContent =
          "The start date must be on or before the end date.";
        reportGenerationError.hidden = false;
      }
      return;
    }

    const sourceRows = Array.from(
      document.querySelectorAll("[data-transaction-row], [data-unlinked-row]"),
    );
    const filteredSourceRows = sourceRows.filter(function (row) {
      const rowDate = row.dataset.date || "";
      return (
        (!range.start || rowDate >= range.start) &&
        (!range.end || rowDate <= range.end)
      );
    });

    generatedRows = filteredSourceRows.map(function (row) {
      const cells = Array.from(row.cells).map(function (cell, cellIndex) {
        if (
          (row.hasAttribute("data-unlinked-row") && cellIndex === 2) ||
          (!row.hasAttribute("data-unlinked-row") && cellIndex === 1)
        ) {
          return formatReportDescription(cell);
        }
        return cell.innerText.trim().replace(/\s+/g, " ");
      });
      if (row.hasAttribute("data-unlinked-row")) {
        // [Date, Ctrl, Description, Cash, Card, Online, Total, Remarks, Status]
        return [
          formatReportDate(row.dataset.date || cells[0] || ""),
          formatReportControlNumber(row, cells[1] || ""),
          cells[2] || "",
          formatReportCurrency(cells[3]),
          formatReportCurrency(cells[4]),
          formatReportCurrency(cells[5]),
          formatReportCurrency(cells[6]),
          cells[7] || "",
        ];
      }
      // [Ctrl, Description, Cash, Card, Online, Total, Remarks, Status]
      return [
        formatReportDate(row.dataset.date || ""),
        formatReportControlNumber(row, cells[0] || ""),
        cells[1] || "",
        formatReportCurrency(cells[2]),
        formatReportCurrency(cells[3]),
        formatReportCurrency(cells[4]),
        formatReportCurrency(cells[5]),
        cells[6] || "",
      ];
    });
    hasGeneratedReport = true;
    if (reportGenerationError) {
      reportGenerationError.textContent = "";
      reportGenerationError.hidden = true;
    }
    if (reportOutput) reportOutput.hidden = false;
    reportBody.replaceChildren();

    let postedSum = 0;
    let postedCount = 0;
    let sumCash = 0;
    let sumCard = 0;
    let sumOnline = 0;

    generatedRows.forEach(function (values, index) {
      const tr = document.createElement("tr");
      values.forEach(function (value, cellIndex) {
        const td = document.createElement("td");
        if (cellIndex === 2) {
          String(value)
            .split(" • ")
            .filter(Boolean)
            .forEach(function (entry, entryIndex) {
              if (entryIndex) td.appendChild(document.createTextNode(" | "));
              const span = document.createElement("span");
              span.className = "report-description-item";
              span.textContent = entry;
              td.appendChild(span);
            });
        } else {
          td.textContent = value;
        }
        if (cellIndex >= 3 && cellIndex <= 6) td.className = "numeric";
        tr.appendChild(td);
      });
      reportBody.appendChild(tr);

      if (filteredSourceRows[index]?.dataset.status === "Posted") {
        sumCash +=
          Number(String(values[3] || "0").replace(/[^0-9.-]+/g, "")) || 0;
        sumCard +=
          Number(String(values[4] || "0").replace(/[^0-9.-]+/g, "")) || 0;
        sumOnline +=
          Number(String(values[5] || "0").replace(/[^0-9.-]+/g, "")) || 0;
        postedSum +=
          Number(String(values[6] || "0").replace(/[^0-9.-]+/g, "")) || 0;
        postedCount++;
      }
    });

    // Ensure clean tfoot with bold totals
    let reportFoot = document.getElementById("reportTableFoot");
    if (!reportFoot) {
      reportFoot = document.createElement("tfoot");
      reportFoot.id = "reportTableFoot";
      document.getElementById("reportTable")?.appendChild(reportFoot);
    }
    reportFoot.replaceChildren();

    if (generatedRows.length) {
      const trFoot = document.createElement("tr");
      trFoot.className = "excel-total-row";
      trFoot.innerHTML = `
                <td><strong>TOTALS</strong></td>
                <td><strong>${postedCount} posted</strong></td>
                <td></td>
                <td class="numeric"><strong>${formatReportCurrency(sumCash)}</strong></td>
                <td class="numeric"><strong>${formatReportCurrency(sumCard)}</strong></td>
                <td class="numeric"><strong>${formatReportCurrency(sumOnline)}</strong></td>
                <td class="numeric"><strong>${formatReportCurrency(postedSum)}</strong></td>
                <td></td>
            `;
      reportFoot.appendChild(trFoot);
    }

    if (!generatedRows.length) {
      const tr = document.createElement("tr");
      const td = document.createElement("td");
      td.colSpan = 8;
      td.className = "empty-state";
      td.textContent = "No records found for the selected period.";
      tr.appendChild(td);
      reportBody.appendChild(tr);
    }
    if (reportPeriod) reportPeriod.textContent = range.label;
    if (reportTransactions)
      reportTransactions.textContent = String(postedCount);
    generatedTotals = {
      cash: sumCash,
      card: sumCard,
      online: sumOnline,
      total: postedSum,
      count: postedCount,
    };
    setReportExportAvailability(generatedRows.length > 0);
  }

  generateButton?.addEventListener("click", generateRevenueReport);
  reportTodayButton?.addEventListener("click", function () {
    if (reportMode) reportMode.value = "range";
    updateReportMode();
    const today = getPhilippineDateValue();
    if (reportFrom) reportFrom.value = today;
    if (reportTo) reportTo.value = today;
    generateRevenueReport();
  });

  function reportFilenamePeriod() {
    return (reportPeriod?.textContent || "All dates").replace(
      /[^a-zA-Z0-9_-]+/g,
      "_",
    );
  }

  function reportNumericValue(value) {
    return Number(String(value ?? "0").replace(/[^0-9.-]+/g, "")) || 0;
  }

  function downloadReportBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(function () {
      URL.revokeObjectURL(url);
    }, 1500);
  }

  function getReportRowsWithTotals() {
    return generatedRows.concat([
      [
        "TOTALS",
        generatedTotals.count + " posted",
        "",
        formatReportCurrency(generatedTotals.cash),
        formatReportCurrency(generatedTotals.card),
        formatReportCurrency(generatedTotals.online),
        formatReportCurrency(generatedTotals.total),
        "",
      ],
    ]);
  }

  function xmlEscape(value) {
    return String(value ?? "").replace(/[&<>"']/g, function (character) {
      return {
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&apos;",
      }[character];
    });
  }

  function createStoredZip(files) {
    const encoder = new TextEncoder();
    const crcTable = new Uint32Array(256);
    for (let index = 0; index < 256; index++) {
      let crc = index;
      for (let bit = 0; bit < 8; bit++)
        crc = crc & 1 ? 0xedb88320 ^ (crc >>> 1) : crc >>> 1;
      crcTable[index] = crc >>> 0;
    }
    function crc32(bytes) {
      let crc = 0xffffffff;
      for (const byte of bytes)
        crc = crcTable[(crc ^ byte) & 0xff] ^ (crc >>> 8);
      return (crc ^ 0xffffffff) >>> 0;
    }
    function u8(length) {
      return new Uint8Array(length);
    }
    function set16(view, offset, value) {
      view.setUint16(offset, value, true);
    }
    function set32(view, offset, value) {
      view.setUint32(offset, value >>> 0, true);
    }
    function join(chunks) {
      const output = new Uint8Array(
        chunks.reduce(function (sum, chunk) {
          return sum + chunk.length;
        }, 0),
      );
      let offset = 0;
      chunks.forEach(function (chunk) {
        output.set(chunk, offset);
        offset += chunk.length;
      });
      return output;
    }
    const localParts = [];
    const centralParts = [];
    let localOffset = 0;
    files.forEach(function (file) {
      const name = encoder.encode(file.name);
      const data = encoder.encode(file.content);
      const crc = crc32(data);
      const local = u8(30);
      const localView = new DataView(local.buffer);
      set32(localView, 0, 0x04034b50);
      set16(localView, 4, 20);
      set16(localView, 6, 0);
      set16(localView, 8, 0);
      set16(localView, 10, 0);
      set16(localView, 12, 0x21);
      set32(localView, 14, crc);
      set32(localView, 18, data.length);
      set32(localView, 22, data.length);
      set16(localView, 26, name.length);
      set16(localView, 28, 0);
      localParts.push(local, name, data);

      const central = u8(46);
      const centralView = new DataView(central.buffer);
      set32(centralView, 0, 0x02014b50);
      set16(centralView, 4, 20);
      set16(centralView, 6, 20);
      set16(centralView, 8, 0);
      set16(centralView, 10, 0);
      set16(centralView, 12, 0);
      set16(centralView, 14, 0x21);
      set32(centralView, 16, crc);
      set32(centralView, 20, data.length);
      set32(centralView, 24, data.length);
      set16(centralView, 28, name.length);
      set16(centralView, 30, 0);
      set16(centralView, 32, 0);
      set16(centralView, 34, 0);
      set16(centralView, 36, 0);
      set32(centralView, 38, 0);
      set32(centralView, 42, localOffset);
      centralParts.push(central, name);
      localOffset += local.length + name.length + data.length;
    });
    const centralDirectory = join(centralParts);
    const end = u8(22);
    const endView = new DataView(end.buffer);
    set32(endView, 0, 0x06054b50);
    set16(endView, 4, 0);
    set16(endView, 6, 0);
    set16(endView, 8, files.length);
    set16(endView, 10, files.length);
    set32(endView, 12, centralDirectory.length);
    set32(endView, 16, localOffset);
    set16(endView, 20, 0);
    return join(localParts.concat([centralDirectory, end]));
  }

  function exportReportExcel() {
    if (!hasGeneratedReport || !generatedRows.length) return;
    closeReportExportMenu();
    const headers = [
      "Date",
      "Control Number(s)",
      "Description",
      "Cash (\u20b1)",
      "Card (\u20b1)",
      "Online (\u20b1)",
      "Total (\u20b1)",
    ];
    const rows = getReportRowsWithTotals().map(function (row) {
      return row.slice(0, 7);
    });
    const period = reportPeriod?.textContent || "All dates";
    function columnName(number) {
      let name = "";
      while (number > 0) {
        const remainder = (number - 1) % 26;
        name = String.fromCharCode(65 + remainder) + name;
        number = Math.floor((number - 1) / 26);
      }
      return name;
    }
    function textCell(reference, value, style) {
      return (
        '<c r="' +
        reference +
        '" t="inlineStr"' +
        (style ? ' s="' + style + '"' : "") +
        '><is><t xml:space="preserve">' +
        xmlEscape(value) +
        "</t></is></c>"
      );
    }
    function numericCell(reference, value, style) {
      return (
        '<c r="' +
        reference +
        '"' +
        (style ? ' s="' + style + '"' : "") +
        "><v>" +
        reportNumericValue(value).toFixed(2) +
        "</v></c>"
      );
    }
    let sheetRows =
      '<row r="1" ht="24" customHeight="1">' +
      textCell(
        "A1",
        "Katunggan Cove Resort - Collections & Revenue Report",
        1,
      ) +
      "</row>";
    sheetRows +=
      '<row r="2">' +
      textCell("A2", "Reporting Period: " + period, 2) +
      '</row><row r="3"/>';
    sheetRows +=
      '<row r="4">' +
      headers
        .map(function (header, index) {
          return textCell(columnName(index + 1) + "4", header, 3);
        })
        .join("") +
      "</row>";
    rows.forEach(function (row, rowIndex) {
      const sheetRow = rowIndex + 5;
      const isTotals = rowIndex === rows.length - 1;
      const cells = row
        .map(function (value, columnIndex) {
          const reference = columnName(columnIndex + 1) + sheetRow;
          if (columnIndex >= 3 && columnIndex <= 6) {
            if (!isTotals && reportNumericValue(value) === 0) {
              return textCell(reference, "—");
            }
            return numericCell(reference, value, isTotals ? 7 : 6);
          }
          return textCell(reference, value, isTotals ? 5 : 0);
        })
        .join("");
      sheetRows += '<row r="' + sheetRow + '">' + cells + "</row>";
    });
    const sheetXml =
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' +
      '<sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' +
      '<cols><col min="1" max="1" width="23" customWidth="1"/><col min="2" max="2" width="22" customWidth="1"/><col min="3" max="3" width="52" customWidth="1"/><col min="4" max="7" width="15" customWidth="1"/></cols>' +
      "<sheetData>" +
      sheetRows +
      '</sheetData><mergeCells count="2"><mergeCell ref="A1:H1"/><mergeCell ref="A2:H2"/></mergeCells>' +
      '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup orientation="landscape" paperSize="9"/></worksheet>';
    const files = [
      {
        name: "[Content_Types].xml",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
      },
      {
        name: "_rels/.rels",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      },
      {
        name: "xl/workbook.xml",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Revenue Report" sheetId="1" r:id="rId1"/></sheets></workbook>',
      },
      {
        name: "xl/_rels/workbook.xml.rels",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
      },
      {
        name: "xl/styles.xml",
        content:
          '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="&quot;&#8369;&quot;#,##0.00"/></numFmts><fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="16"/><color rgb="FF12345B"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDCE6F1"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top style="thin"><color rgb="FF8094AA"/></top><bottom style="thin"><color rgb="FF8094AA"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="8"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" applyFont="1" xfId="0"/><xf numFmtId="0" fontId="2" fillId="0" borderId="0" applyFont="1" xfId="0"/><xf numFmtId="0" fontId="2" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1" xfId="0"/><xf numFmtId="164" fontId="2" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyNumberFormat="1" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1" xfId="0"/><xf numFmtId="165" fontId="2" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyNumberFormat="1" xfId="0"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
      },
      { name: "xl/worksheets/sheet1.xml", content: sheetXml },
    ];
    downloadReportBlob(
      new Blob([createStoredZip(files)], {
        type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      }),
      "Katunggan_Collections_" + reportFilenamePeriod() + ".xlsx",
    );
  }

  exportExcelButton?.addEventListener("click", exportReportExcel);

  function exportReportPdf() {
    if (!hasGeneratedReport || !generatedRows.length) return;
    closeReportExportMenu();
    const tableClone = document.getElementById("reportTable").cloneNode(true);
    tableClone.classList.add(
      "report-print-table",
      "collections-revenue-report-print",
    );
    tableClone.querySelectorAll("tbody tr").forEach(function (row) {
      const dateCell = row.cells[0];
      const match = String(dateCell?.textContent || "").match(
        /^(January|February|March|April|May|June|July|August|September|October|November|December) (\d{1,2}), (\d{4})$/,
      );
      if (!match) return;
      const month = String(
        [
          "January",
          "February",
          "March",
          "April",
          "May",
          "June",
          "July",
          "August",
          "September",
          "October",
          "November",
          "December",
        ].indexOf(match[1]) + 1,
      ).padStart(2, "0");
      dateCell.textContent =
        month + "/" + String(match[2]).padStart(2, "0") + "/" + match[3];
    });
    const pdfPeriod = String(reportPeriod?.textContent || "All dates").replace(
      /(January|February|March|April|May|June|July|August|September|October|November|December) (\d{1,2}), (\d{4})/g,
      function (_, monthName, day, year) {
        const month = String(
          [
            "January",
            "February",
            "March",
            "April",
            "May",
            "June",
            "July",
            "August",
            "September",
            "October",
            "November",
            "December",
          ].indexOf(monthName) + 1,
        ).padStart(2, "0");
        return month + "/" + String(day).padStart(2, "0") + "/" + year;
      },
    );
    if (window.KatungganPlainPrint) {
      window.KatungganPlainPrint({
        title: "COLLECTIONS & REVENUE REPORT",
        subtitle: "",
        period: pdfPeriod,
        orientation: "landscape",
        showSystem: false,
        showGenerated: false,
        tableHtml: tableClone.outerHTML,
      });
    }
  }
  printButton?.addEventListener("click", exportReportPdf);
  const receiptSelectionPanel = document.getElementById(
    "receiptSelectionPanel",
  );
  if (receiptSelectionPanel) {
    const receiptSelectionDate = document.getElementById(
      "receiptSelectionDate",
    );
    const receiptSelectionShift = document.getElementById(
      "receiptSelectionShift",
    );
    const receiptSelectionSearch = document.getElementById(
      "receiptSelectionSearch",
    );
    const receiptSelectionRows = document.getElementById(
      "receiptSelectionRows",
    );
    const selectAllMatchingReceipts = document.getElementById(
      "selectAllMatchingReceipts",
    );
    const clearReceiptSelection = document.getElementById(
      "clearReceiptSelection",
    );
    const selectionError = document.getElementById("receiptSelectionError");
    const matchingReceiptCount = document.getElementById(
      "matchingReceiptCount",
    );
    const matchingReceiptTotal = document.getElementById(
      "matchingReceiptTotal",
    );
    const selectedReceiptCount = document.getElementById(
      "selectedReceiptCount",
    );
    const selectedReceiptTotal = document.getElementById(
      "selectedReceiptTotal",
    );
    const selectedReceiptIds = new Set();
    const selectedReceiptAmounts = new Map();
    let receiptLoadSequence = 0;
    let selectedTotalSequence = 0;
    let searchDebounce = null;

    function receiptAmountToCents(amount) {
      const value = Number(amount);
      return Number.isFinite(value) ? Math.round(value * 100) : 0;
    }

    function showSelectionError(message) {
      if (!selectionError) return;
      selectionError.textContent = message;
      selectionError.hidden = !message;
    }

    function updateSelectAllState() {
      if (!selectAllMatchingReceipts || !receiptSelectionRows) return;
      const checkboxes = Array.from(
        receiptSelectionRows.querySelectorAll(".receipt-selection-checkbox"),
      );
      const selectedCount = checkboxes.filter(function (checkbox) {
        return checkbox.checked;
      }).length;
      selectAllMatchingReceipts.disabled = checkboxes.length === 0;
      selectAllMatchingReceipts.checked =
        checkboxes.length > 0 && selectedCount === checkboxes.length;
      selectAllMatchingReceipts.indeterminate =
        selectedCount > 0 && selectedCount < checkboxes.length;
    }

    function updateSelectedSummaryOptimistically() {
      let totalCents = 0;
      selectedReceiptIds.forEach(function (id) {
        totalCents += selectedReceiptAmounts.get(id) || 0;
      });
      if (selectedReceiptCount)
        selectedReceiptCount.textContent = String(selectedReceiptIds.size);
      if (selectedReceiptTotal)
        selectedReceiptTotal.textContent = money(totalCents);
    }

    function syncSelectedReceiptTotal() {
      const requestSequence = ++selectedTotalSequence;
      const ids = Array.from(selectedReceiptIds);
      updateSelectedSummaryOptimistically();

      if (ids.length === 0) return;

      const body = new URLSearchParams();
      body.set("action", "receipt_selection_totals");
      body.set("_auth_csrf", receiptSelectionPanel.dataset.csrfToken || "");
      body.set("receipt_ids", JSON.stringify(ids));

      fetch("collections.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8",
        },
        body: body.toString(),
      })
        .then(function (response) {
          return response.json().then(function (data) {
            if (!response.ok)
              throw new Error(
                data.error || "Unable to calculate selected receipts.",
              );
            return data;
          });
        })
        .then(function (data) {
          if (requestSequence !== selectedTotalSequence) return;
          const validIds = new Set((data.valid_ids || []).map(String));
          selectedReceiptIds.forEach(function (id) {
            if (!validIds.has(id)) {
              selectedReceiptIds.delete(id);
              selectedReceiptAmounts.delete(id);
            }
          });
          if (selectedReceiptCount)
            selectedReceiptCount.textContent = String(data.selected_count || 0);
          if (selectedReceiptTotal) {
            selectedReceiptTotal.textContent = money(
              receiptAmountToCents(data.selected_total),
            );
          }
          receiptSelectionRows
            ?.querySelectorAll(".receipt-selection-checkbox")
            .forEach(function (checkbox) {
              checkbox.checked = selectedReceiptIds.has(
                String(checkbox.dataset.receiptId || ""),
              );
            });
          updateSelectAllState();
          showSelectionError("");
        })
        .catch(function (error) {
          if (requestSequence === selectedTotalSequence) {
            showSelectionError(
              error.message || "Unable to calculate selected receipts.",
            );
          }
        });
    }

    function renderReceiptSelectionRows(receipts) {
      if (!receiptSelectionRows) return;
      receiptSelectionRows.replaceChildren();

      if (!receipts.length) {
        const emptyRow = document.createElement("tr");
        const emptyCell = document.createElement("td");
        emptyCell.colSpan = 6;
        emptyCell.className = "empty-state";
        emptyCell.textContent = "No posted receipts match these filters.";
        emptyRow.appendChild(emptyCell);
        receiptSelectionRows.appendChild(emptyRow);
        updateSelectAllState();
        return;
      }

      receipts.forEach(function (receipt) {
        const id = String(receipt.id);
        const amountCents = receiptAmountToCents(receipt.amount);
        selectedReceiptAmounts.set(id, amountCents);

        const row = document.createElement("tr");
        const selectCell = document.createElement("td");
        const checkbox = document.createElement("input");
        checkbox.type = "checkbox";
        checkbox.className = "receipt-selection-checkbox";
        checkbox.checked = selectedReceiptIds.has(id);
        checkbox.dataset.receiptId = id;
        checkbox.setAttribute(
          "aria-label",
          "Select receipt " + receipt.control_number,
        );
        checkbox.addEventListener("change", function () {
          if (checkbox.checked) {
            selectedReceiptIds.add(id);
            selectedReceiptAmounts.set(id, amountCents);
          } else {
            selectedReceiptIds.delete(id);
            selectedReceiptAmounts.delete(id);
          }
          updateSelectAllState();
          syncSelectedReceiptTotal();
        });
        selectCell.appendChild(checkbox);
        row.appendChild(selectCell);

        [
          receipt.control_number,
          receipt.date,
          receipt.department || "Not recorded",
          receipt.revenue_categories || "—",
        ].forEach(function (value) {
          const cell = document.createElement("td");
          cell.textContent = String(value);
          row.appendChild(cell);
        });

        const amountCell = document.createElement("td");
        amountCell.className = "numeric";
        amountCell.textContent = money(amountCents);
        row.appendChild(amountCell);
        receiptSelectionRows.appendChild(row);
      });
      updateSelectAllState();
    }

    function loadReceiptSelectionData() {
      const requestSequence = ++receiptLoadSequence;
      const params = new URLSearchParams();
      params.set("action", "receipt_selection_data");
      if (receiptSelectionDate?.value)
        params.set("date", receiptSelectionDate.value);
      if (receiptSelectionShift?.value)
        params.set("shift", receiptSelectionShift.value);
      if (receiptSelectionSearch?.value.trim())
        params.set("control_number", receiptSelectionSearch.value.trim());
      if (matchingReceiptCount) matchingReceiptCount.textContent = "…";
      if (matchingReceiptTotal) matchingReceiptTotal.textContent = "…";

      if (receiptSelectionRows) {
        const loadingRow = document.createElement("tr");
        const loadingCell = document.createElement("td");
        loadingCell.colSpan = 6;
        loadingCell.className = "empty-state";
        loadingCell.textContent = "Loading posted receipts...";
        loadingRow.appendChild(loadingCell);
        receiptSelectionRows.replaceChildren(loadingRow);
        updateSelectAllState();
      }

      fetch("collections.php?" + params.toString())
        .then(function (response) {
          return response.json().then(function (data) {
            if (!response.ok)
              throw new Error(
                data.error || "Unable to load receipt selection data.",
              );
            return data;
          });
        })
        .then(function (data) {
          if (requestSequence !== receiptLoadSequence) return;
          if (matchingReceiptCount)
            matchingReceiptCount.textContent = String(data.matching_count || 0);
          if (matchingReceiptTotal) {
            matchingReceiptTotal.textContent = money(
              receiptAmountToCents(data.matching_total),
            );
          }
          renderReceiptSelectionRows(data.receipts || []);
          showSelectionError("");
          if (selectedReceiptIds.size > 0) syncSelectedReceiptTotal();
        })
        .catch(function (error) {
          if (requestSequence !== receiptLoadSequence) return;
          if (matchingReceiptCount) matchingReceiptCount.textContent = "—";
          if (matchingReceiptTotal) matchingReceiptTotal.textContent = "—";
          showSelectionError(
            error.message || "Unable to load receipt selection data.",
          );
          if (receiptSelectionRows) {
            const errorRow = document.createElement("tr");
            const errorCell = document.createElement("td");
            errorCell.colSpan = 6;
            errorCell.className = "empty-state";
            errorCell.textContent = "Receipt data could not be loaded.";
            errorRow.appendChild(errorCell);
            receiptSelectionRows.replaceChildren(errorRow);
          }
        });
    }

    receiptSelectionDate?.addEventListener("change", loadReceiptSelectionData);
    receiptSelectionShift?.addEventListener("change", loadReceiptSelectionData);
    receiptSelectionSearch?.addEventListener("input", function () {
      clearTimeout(searchDebounce);
      searchDebounce = setTimeout(loadReceiptSelectionData, 250);
    });

    selectAllMatchingReceipts?.addEventListener("change", function () {
      receiptSelectionRows
        ?.querySelectorAll(".receipt-selection-checkbox")
        .forEach(function (checkbox) {
          const row = checkbox.closest("tr");
          const id = String(checkbox.dataset.receiptId || "");
          if (!id) return;
          if (selectAllMatchingReceipts.checked) {
            selectedReceiptIds.add(id);
          } else {
            selectedReceiptIds.delete(id);
            selectedReceiptAmounts.delete(id);
          }
          checkbox.checked = selectAllMatchingReceipts.checked;
        });
      updateSelectAllState();
      syncSelectedReceiptTotal();
    });

    clearReceiptSelection?.addEventListener("click", function () {
      selectedReceiptIds.clear();
      selectedReceiptAmounts.clear();
      receiptSelectionRows
        ?.querySelectorAll(".receipt-selection-checkbox")
        .forEach(function (checkbox) {
          checkbox.checked = false;
        });
      updateSelectAllState();
      syncSelectedReceiptTotal();
      showSelectionError("");
    });

    loadReceiptSelectionData();
  }

  // Brief success feedback with a smooth fade-out.
  if (successModal && successModal.classList.contains("show")) {
    let dismissed = false;
    const fadeDuration = Number(successModal.dataset.dismissFadeMs || 300);
    successModal.style.setProperty(
      "--feedback-dismiss-duration",
      fadeDuration + "ms",
    );

    function dismissFeedbackModal() {
      if (dismissed) return;
      dismissed = true;
      successModal.classList.add("is-dismissing");
      setTimeout(function () {
        closeModal(successModal);
      }, fadeDuration);
    }
    setTimeout(
      dismissFeedbackModal,
      Number(successModal.dataset.autoDismissMs || 300),
    );
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (character) {
      return {
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#39;",
      }[character];
    });
  }

  if (addModal?.classList.contains("show")) {
    openModal(addModal);
  }

  try {
    const currentUrl = new URL(window.location.href);
    const paramsToClean = [
      "saved",
      "created",
      "submitted",
      "checked",
      "confirmed",
      "returned",
      "action_failed",
    ];
    let hasParam = false;
    paramsToClean.forEach(function (p) {
      if (currentUrl.searchParams.has(p)) {
        currentUrl.searchParams.delete(p);
        hasParam = true;
      }
    });
    if (hasParam) {
      window.history.replaceState(null, "", currentUrl.toString());
    }
  } catch (e) {}
});

window.openDepositDetailsModal = function (dep, reportId) {
  if (!dep) return;
  const modal = document.getElementById("collectionDepositDetailModal");
  if (!modal) return;

  function formatPeso(val) {
    const num = parseFloat(val) || 0;
    return (
      "₱" +
      num.toLocaleString("en-US", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      })
    );
  }

  const depId = dep.id || "";
  const depNum = dep.deposit_number || "";
  const amtReceived = parseFloat(dep.amount_received) || 0;
  const amtRefunded = parseFloat(dep.refund_actual_amount) || 0;
  const amtRetained =
    parseFloat(dep.retained_amount) || amtReceived - amtRefunded;

  const numEl = document.getElementById("gdmDepositNumber");
  if (numEl) numEl.textContent = depNum || "#" + depId;
  const guestEl = document.getElementById("gdmGuestName");
  if (guestEl) guestEl.textContent = dep.guest_name || "Resort Guest";
  const refEl = document.getElementById("gdmBookingRef");
  if (refEl) refEl.textContent = dep.booking_reference || "—";
  const accEl = document.getElementById("gdmAccommodation");
  if (accEl) accEl.textContent = dep.accommodation_details || "—";
  const datesEl = document.getElementById("gdmDates");
  if (datesEl)
    datesEl.textContent =
      (dep.check_in_date || "—") + " to " + (dep.check_out_date || "—");
  const resTotal = parseFloat(dep.reservation_total) || amtReceived;
  const resTotEl = document.getElementById("gdmReservationTotal");
  if (resTotEl) resTotEl.textContent = formatPeso(resTotal);
  const amtRecEl = document.getElementById("gdmAmountReceived");
  if (amtRecEl) amtRecEl.textContent = formatPeso(amtReceived);
  const remBalEl = document.getElementById("gdmRemainingBalance");
  const remainingBalance = Math.max(0, resTotal - amtReceived);
  if (remBalEl) remBalEl.textContent = formatPeso(remainingBalance);

  const payStatusBadge = document.getElementById("gdmPaymentStatusBadge");
  if (payStatusBadge) {
    payStatusBadge.className = "status-pill";
    if (amtReceived <= 0) {
      payStatusBadge.textContent = "Unpaid";
      payStatusBadge.style.background = "#f1f5f9";
      payStatusBadge.style.color = "#475569";
      payStatusBadge.style.borderColor = "#cbd5e1";
    } else if (resTotal > 0 && amtReceived < resTotal) {
      payStatusBadge.textContent = "Partially Paid";
      payStatusBadge.style.background = "#fef3c7";
      payStatusBadge.style.color = "#92400e";
      payStatusBadge.style.borderColor = "#fde68a";
    } else if (resTotal > 0 && amtReceived >= resTotal) {
      payStatusBadge.textContent = "Fully Paid";
      payStatusBadge.style.background = "#dcfce7";
      payStatusBadge.style.color = "#166534";
      payStatusBadge.style.borderColor = "#86efac";
    } else {
      payStatusBadge.textContent = "Active Deposit";
      payStatusBadge.style.background = "#eff6ff";
      payStatusBadge.style.color = "#1d4ed8";
      payStatusBadge.style.borderColor = "#bfdbfe";
    }
  }

  const seEarnedInput = document.getElementById("gdmSeEarnedAmount");
  const maxEarnable = Math.max(0, amtReceived - amtRefunded);
  if (seEarnedInput) {
    seEarnedInput.max = maxEarnable;
    seEarnedInput.value = maxEarnable > 0 ? maxEarnable.toFixed(2) : "0.00";
  }

  const pmEl = document.getElementById("gdmPaymentMethod");
  if (pmEl) pmEl.textContent = dep.payment_method || "Cash";
  const refAmtEl = document.getElementById("gdmRefundedAmount");
  if (refAmtEl) refAmtEl.textContent = formatPeso(amtRefunded);

  // Badges
  const statusBadge = document.getElementById("gdmStatusBadge");
  if (statusBadge) {
    statusBadge.textContent = dep.status || "Active Deposit";
    statusBadge.className =
      "status-pill " +
      (dep.status === "Service Earned"
        ? "status-report-checked"
        : dep.status === "Cancelled"
          ? "status-cancelled"
          : dep.status === "Refunded"
            ? "status-cancelled"
            : "status-report-cash-received");
  }

  const refundBadge = document.getElementById("gdmRefundBadge");
  if (refundBadge) {
    if (dep.refund_status && dep.refund_status !== "No Refund Requested") {
      refundBadge.style.display = "inline-block";
      refundBadge.textContent = dep.refund_status;
      refundBadge.className =
        "status-pill " +
        (dep.refund_status === "Approved"
          ? "status-report-checked"
          : dep.refund_status === "Pending Review"
            ? "status-report-submitted"
            : dep.refund_status === "Rejected"
              ? "status-cancelled"
              : "status-report-open");
    } else {
      refundBadge.style.display = "none";
    }
  }

  // Set hidden inputs across forms
  [
    "gdmSeDepositId",
    "gdmCancelDepositId",
    "gdmReqDepositId",
    "gdmRevDepositId",
    "gdmPayDepositId",
  ].forEach(function (id) {
    const el = document.getElementById(id);
    if (el) el.value = depId;
  });
  [
    "gdmSeReportId",
    "gdmCancelReportId",
    "gdmReqReportId",
    "gdmRevReportId",
    "gdmPayReportId",
  ].forEach(function (id) {
    const el = document.getElementById(id);
    if (el) el.value = reportId || "";
  });

  // Panels
  const panelSE = document.getElementById("gdmPanelServiceEarned");
  const panelCancel = document.getElementById("gdmPanelCancel");
  const panelReq = document.getElementById("gdmPanelRequestRefund");
  const panelRev = document.getElementById("gdmPanelReviewRefund");
  const panelPay = document.getElementById("gdmPanelDisbursePayout");

  const maxRefundable = amtReceived - amtRefunded;
  const reqAmountInput = document.getElementById("gdmReqAmountInput");
  if (reqAmountInput) {
    reqAmountInput.max = maxRefundable;
    reqAmountInput.value =
      maxRefundable > 0 ? maxRefundable.toFixed(2) : "0.00";
  }

  const isActive = dep.status === "Active Deposit";
  const isPendingReview = dep.refund_status === "Pending Review";
  const isApproved = dep.refund_status === "Approved";
  const isPartiallyRefunded =
    dep.refund_status === "Partially Refunded" &&
    parseFloat(dep.refund_approved_amount) > amtRefunded;

  if (panelSE)
    panelSE.style.display =
      isActive && !isPendingReview && !isApproved ? "block" : "none";
  if (panelCancel)
    panelCancel.style.display =
      isActive && !isPendingReview && !isApproved ? "block" : "none";
  if (panelReq)
    panelReq.style.display =
      isActive &&
      (!dep.refund_status ||
        dep.refund_status === "No Refund Requested" ||
        dep.refund_status === "Rejected")
        ? "block"
        : "none";

  if (panelRev) {
    panelRev.style.display = isPendingReview ? "block" : "none";
    if (isPendingReview) {
      document.getElementById("gdmRevRequester").textContent =
        dep.refund_requested_by || "Staff";
      document.getElementById("gdmRevRequestedAt").textContent =
        dep.refund_requested_at || "—";
      document.getElementById("gdmRevCategory").textContent =
        dep.refund_exception_category || "Exception";
      document.getElementById("gdmRevAmount").textContent = formatPeso(
        dep.refund_requested_amount || 0,
      );
      document.getElementById("gdmRevReason").textContent =
        dep.refund_reason || "—";
      const revAppInput = document.getElementById("gdmRevApprovedAmount");
      if (revAppInput) {
        revAppInput.max = maxRefundable;
        revAppInput.value = (
          parseFloat(dep.refund_requested_amount) || maxRefundable
        ).toFixed(2);
      }
    }
  }

  if (panelPay) {
    panelPay.style.display =
      isApproved || isPartiallyRefunded ? "block" : "none";
    if (isApproved || isPartiallyRefunded) {
      const approvedAmt = parseFloat(dep.refund_approved_amount) || 0;
      const remainingToDisburse = approvedAmt - amtRefunded;
      const payAmtInput = document.getElementById("gdmPayAmount");
      if (payAmtInput) {
        payAmtInput.max = remainingToDisburse;
        payAmtInput.value =
          remainingToDisburse > 0 ? remainingToDisburse.toFixed(2) : "0.00";
      }
    }
  }

  // Audit Trail
  const auditDiv = document.getElementById("gdmAuditTrailDetails");
  if (auditDiv) {
    const trail = [];
    if (dep.created_at)
      trail.push(
        "• Deposit recorded on " +
          dep.created_at +
          (dep.recorded_by ? " by " + dep.recorded_by : ""),
      );
    if (dep.service_earned_date)
      trail.push(
        "• Accommodation service delivered & applied to Room Revenue on " +
          dep.service_earned_date +
          (dep.service_earned_by ? " by " + dep.service_earned_by : ""),
      );
    if (dep.cancellation_date)
      trail.push(
        "• Reservation cancelled on " +
          dep.cancellation_date +
          (dep.cancelled_by ? " by " + dep.cancelled_by : "") +
          (dep.cancellation_reason ? " (" + dep.cancellation_reason + ")" : ""),
      );
    if (dep.refund_requested_at)
      trail.push(
        "• Refund exception requested for " +
          formatPeso(dep.refund_requested_amount) +
          " on " +
          dep.refund_requested_at +
          (dep.refund_requested_by ? " by " + dep.refund_requested_by : ""),
      );
    if (dep.refund_reviewed_at)
      trail.push(
        "• Refund request " +
          (dep.refund_status === "Rejected"
            ? "REJECTED"
            : "APPROVED for " + formatPeso(dep.refund_approved_amount)) +
          " on " +
          dep.refund_reviewed_at +
          (dep.refund_reviewed_by ? " by " + dep.refund_reviewed_by : "") +
          (dep.refund_review_notes
            ? " [Notes: " + dep.refund_review_notes + "]"
            : ""),
      );
    if (dep.refund_paid_at)
      trail.push(
        "• Refund payout of " +
          formatPeso(dep.refund_actual_amount) +
          " disbursed on " +
          dep.refund_paid_at +
          (dep.refund_paid_by ? " by " + dep.refund_paid_by : "") +
          (dep.refund_payment_method
            ? " via " + dep.refund_payment_method
            : "") +
          (dep.refund_payment_reference
            ? " (Ref: " + dep.refund_payment_reference + ")"
            : ""),
      );
    auditDiv.innerHTML =
      trail.length > 0
        ? trail.join("<br>")
        : "No extra lifecycle entries recorded.";
  }

  modal.classList.add("show");
  modal.style.display = "flex";
  modal.setAttribute("aria-hidden", "false");
};
