(function (window, document) {
  'use strict';

  const css = `
    .system-message-stack{position:fixed;z-index:2200;top:20px;right:20px;display:grid;gap:10px;width:min(440px,calc(100vw - 32px));pointer-events:none}
    .system-message{display:grid;grid-template-columns:30px minmax(0,1fr) 30px;align-items:start;gap:10px;padding:14px 14px 14px 16px;border:1px solid #cbd8eb;border-left:4px solid #166534;border-radius:9px;background:#fff;color:#0f172a;box-shadow:0 8px 24px rgba(15,23,42,.14);font:600 13px/1.5 Poppins,'Segoe UI',Arial,sans-serif;pointer-events:auto;animation:system-message-in .16s ease-out}
    .system-message[data-kind=error]{border-color:#fecaca;border-left-color:#b91c1c}.system-message[data-kind=warning]{border-color:#fde68a;border-left-color:#b45309}.system-message[data-kind=info]{border-color:#bfdbfe;border-left-color:#1d4ed8}
    .system-message-icon{display:grid;place-items:center;width:26px;height:26px;border-radius:50%;background:#dcfce7;color:#166534;font-size:16px;font-weight:700}.system-message[data-kind=error] .system-message-icon{background:#fee2e2;color:#b91c1c}.system-message[data-kind=warning] .system-message-icon{background:#fef3c7;color:#b45309}.system-message[data-kind=info] .system-message-icon{background:#dbeafe;color:#1d4ed8}
    .system-message-close{width:28px;height:28px;border:0;border-radius:6px;background:transparent;color:#64748b;font-size:20px;line-height:1;cursor:pointer}.system-message-close:hover{background:#f1f5f9;color:#0f172a}.system-message.is-hiding{opacity:0;transform:translateY(-5px);transition:opacity .18s ease,transform .18s ease}@keyframes system-message-in{from{opacity:0;transform:translateY(-5px)}to{opacity:1;transform:translateY(0)}}
    .system-confirm-backdrop{position:fixed;inset:0;z-index:2300;display:grid;place-items:center;padding:20px;background:rgba(15,23,42,.48)}.system-confirm-card{width:min(100%,430px);padding:26px 28px;border:1px solid #dbe3ec;border-radius:14px;background:#fff;box-shadow:0 20px 55px rgba(15,23,42,.22);font:500 14px/1.55 Poppins,'Segoe UI',Arial,sans-serif}.system-confirm-card h2{margin:0 0 8px;color:#0f172a;font-size:20px;font-weight:700}.system-confirm-card p{margin:0;color:#475569;font-size:14px;line-height:1.55}.system-confirm-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:22px}.system-confirm-actions button{min-height:40px;padding:8px 16px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#334155;font:inherit;font-size:13px;font-weight:600;cursor:pointer}.system-confirm-actions .system-confirm-accept{border-color:#08306B;background:#08306B;color:#fff}
    .system-confirm-actions{flex-wrap:wrap}.system-confirm-actions .system-confirm-danger{border-color:#b91c1c;background:#b91c1c;color:#fff}.system-confirm-input{display:block;width:100%;min-height:100px;margin-top:8px;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;color:#0f172a;font:inherit;resize:vertical}.system-confirm-error{margin-top:6px;color:#b91c1c;font-size:12px}
    @media(max-width:560px){.system-message-stack{top:12px;right:12px;width:calc(100vw - 24px)}}`;
  const style = document.createElement('style');
  style.dataset.systemMessages = 'true';
  style.textContent = css;
  document.head.appendChild(style);

  let stack;
  function getStack() {
    if (stack?.isConnected) return stack;
    stack = document.createElement('div');
    stack.className = 'system-message-stack';
    stack.setAttribute('aria-live', 'polite');
    stack.setAttribute('aria-relevant', 'additions');
    document.body.appendChild(stack);
    return stack;
  }

  function show(message, kind, options) {
    const text = String(message ?? '').trim();
    if (!text) return null;
    const type = ['success', 'error', 'warning', 'info'].includes(kind) ? kind : 'info';
    const item = document.createElement('div');
    item.className = 'system-message';
    item.dataset.kind = type;
    item.setAttribute('role', type === 'error' ? 'alert' : 'status');
    const icon = document.createElement('span');
    icon.className = 'system-message-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = type === 'success' ? '✓' : type === 'error' ? '!' : type === 'warning' ? '!' : 'i';
    const body = document.createElement('span');
    body.textContent = text;
    const close = document.createElement('button');
    close.className = 'system-message-close';
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss message');
    close.textContent = '×';
    let timer = 0;
    const dismiss = function () {
      window.clearTimeout(timer);
      item.classList.add('is-hiding');
      window.setTimeout(function () { item.remove(); }, 180);
    };
    close.addEventListener('click', dismiss);
    item.append(icon, body, close);
    getStack().appendChild(item);
    const duration = options?.duration ?? (type === 'success' ? 5000 : type === 'error' ? 9000 : 6500);
    if (duration > 0) timer = window.setTimeout(dismiss, duration);
    return item;
  }

  window.KatungganMessage = { show };
  window.alert = function (message) { show(message, 'error', { duration: 9000 }); };

  function confirmAction(message) {
    return new Promise(function (resolve) {
      const backdrop = document.createElement('div');
      backdrop.className = 'system-confirm-backdrop';
      backdrop.setAttribute('role', 'presentation');
      const dialog = document.createElement('section');
      dialog.className = 'system-confirm-card';
      dialog.setAttribute('role', 'dialog');
      dialog.setAttribute('aria-modal', 'true');
      dialog.setAttribute('aria-labelledby', 'systemConfirmTitle');
      dialog.innerHTML = '<h2 id="systemConfirmTitle">Confirm Action</h2><p></p><div class="system-confirm-actions"><button type="button" data-system-cancel>Cancel</button><button type="button" class="system-confirm-accept" data-system-accept>Continue</button></div>';
      dialog.querySelector('p').textContent = String(message || 'Are you sure you want to continue?');
      backdrop.appendChild(dialog);
      document.body.appendChild(backdrop);
      let onKey = null;
      const cancel = function (value) {
        if (onKey) document.removeEventListener('keydown', onKey);
        backdrop.remove();
        resolve(value);
      };
      dialog.querySelector('[data-system-cancel]').addEventListener('click', function () { cancel(false); });
      dialog.querySelector('[data-system-accept]').addEventListener('click', function () { cancel(true); });
      backdrop.addEventListener('click', function (event) { if (event.target === backdrop) cancel(false); });
      onKey = function (event) {
        if (event.key === 'Escape') cancel(false);
      };
      document.addEventListener('keydown', onKey);
      dialog.querySelector('[data-system-cancel]').focus();
    });
  }

  window.KatungganMessage.confirm = confirmAction;
  window.KatungganMessage.choose = function (options) {
    options = options || {};
    return new Promise(function (resolve) {
      const backdrop = document.createElement('div');
      backdrop.className = 'system-confirm-backdrop';
      const dialog = document.createElement('section');
      dialog.className = 'system-confirm-card';
      dialog.setAttribute('role', 'dialog');
      dialog.setAttribute('aria-modal', 'true');
      const title = document.createElement('h2');
      title.textContent = options.title || 'Choose an action';
      const description = document.createElement('p');
      description.textContent = options.message || '';
      const actions = document.createElement('div');
      actions.className = 'system-confirm-actions';
      let onKey;
      function finish(value) {
        if (onKey) document.removeEventListener('keydown', onKey);
        backdrop.remove();
        resolve(value);
      }
      (options.actions || []).forEach(function (action) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = action.label;
        if (action.primary) button.classList.add('system-confirm-accept');
        if (action.danger) button.classList.add('system-confirm-danger');
        button.addEventListener('click', function () { finish(action.value); });
        actions.appendChild(button);
      });
      dialog.append(title, description, actions);
      backdrop.appendChild(dialog);
      document.body.appendChild(backdrop);
      backdrop.addEventListener('click', function (event) { if (event.target === backdrop) finish(null); });
      onKey = function (event) { if (event.key === 'Escape') finish(null); };
      document.addEventListener('keydown', onKey);
      actions.querySelector('button')?.focus();
    });
  };
  window.KatungganMessage.requestText = function (options) {
    options = options || {};
    return new Promise(function (resolve) {
      const backdrop = document.createElement('div');
      backdrop.className = 'system-confirm-backdrop';
      const dialog = document.createElement('section');
      dialog.className = 'system-confirm-card';
      dialog.setAttribute('role', 'dialog');
      dialog.setAttribute('aria-modal', 'true');
      const title = document.createElement('h2');
      title.textContent = options.title || 'Enter details';
      const description = document.createElement('p');
      description.textContent = options.message || '';
      const label = document.createElement('label');
      label.textContent = options.label || 'Details';
      const input = document.createElement('textarea');
      input.className = 'system-confirm-input';
      input.maxLength = options.maxLength || 2000;
      input.setAttribute('aria-label', options.label || 'Details');
      const error = document.createElement('div');
      error.className = 'system-confirm-error';
      error.setAttribute('role', 'alert');
      error.hidden = true;
      label.appendChild(input);
      const actions = document.createElement('div');
      actions.className = 'system-confirm-actions';
      const cancelButton = document.createElement('button');
      cancelButton.type = 'button';
      cancelButton.textContent = options.cancelLabel || 'Cancel';
      const confirmButton = document.createElement('button');
      confirmButton.type = 'button';
      confirmButton.className = 'system-confirm-accept';
      confirmButton.textContent = options.confirmLabel || 'Confirm';
      actions.append(cancelButton, confirmButton);
      dialog.append(title, description, label, error, actions);
      backdrop.appendChild(dialog);
      document.body.appendChild(backdrop);
      let onKey;
      function finish(value) {
        if (onKey) document.removeEventListener('keydown', onKey);
        backdrop.remove();
        resolve(value);
      }
      cancelButton.addEventListener('click', function () { finish(null); });
      confirmButton.addEventListener('click', function () {
        if (options.required !== false && !input.value.trim()) {
          error.textContent = options.requiredMessage || 'Please enter a reason to continue.';
          error.hidden = false;
          input.focus();
          return;
        }
        finish(input.value);
      });
      backdrop.addEventListener('click', function (event) { if (event.target === backdrop) finish(null); });
      onKey = function (event) { if (event.key === 'Escape') finish(null); };
      document.addEventListener('keydown', onKey);
      input.focus();
    });
  };
  document.addEventListener('submit', function (event) {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || (!form.hasAttribute('data-system-confirm') && !form.hasAttribute('data-confirm-message'))) return;
    if (form.dataset.systemConfirmApproved === 'true') {
      delete form.dataset.systemConfirmApproved;
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    const submitter = event.submitter;
    confirmAction(form.dataset.systemConfirm || form.dataset.confirmMessage).then(function (confirmed) {
      if (!confirmed || !form.isConnected) return;
      form.dataset.systemConfirmApproved = 'true';
      if (form.requestSubmit) submitter?.form === form ? form.requestSubmit(submitter) : form.requestSubmit();
      else form.submit();
    });
  }, true);

  document.addEventListener('DOMContentLoaded', function () {
    function present(node) {
      if (!(node instanceof Element) || node.hidden || node.closest('.modal') || node.classList.contains('system-message')) return;
      if (!node.matches('.purchase-toast, .notice-success, .notice-error, .notice-info, .general-settings-toast, .revenue-validation-toast, .settings-notice.settings-error')) return;
      if (node.closest('.modal')) return;
      const kind = node.classList.contains('purchase-toast-error') || node.classList.contains('notice-error') ? 'error'
        : node.classList.contains('revenue-validation-toast') || node.classList.contains('settings-error') ? 'error'
        : node.classList.contains('notice-info') ? 'info'
        : node.classList.contains('general-settings-toast') ? 'info'
        : node.classList.contains('purchase-toast-success') || node.classList.contains('notice-success') ? 'success' : 'info';
      const messageNode = node.querySelector(':scope > span') || node;
      show(messageNode.textContent, kind);
      node.remove();
    }
    document.querySelectorAll('.purchase-toast, .notice-success, .notice-error, .notice-info, .general-settings-toast, .revenue-validation-toast, .settings-notice.settings-error').forEach(present);
    const observer = new MutationObserver(function (mutations) {
      mutations.forEach(function (mutation) {
        mutation.addedNodes.forEach(function (node) {
          present(node);
          node.querySelectorAll?.('.purchase-toast, .notice-success, .notice-error, .notice-info, .general-settings-toast, .revenue-validation-toast, .settings-notice.settings-error').forEach(present);
        });
      });
    });
    observer.observe(document.body, { childList: true, subtree: true });
  });
})(window, document);
