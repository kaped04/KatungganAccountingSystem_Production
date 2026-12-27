(function () {
  function getMenuItems(menu) {
    return Array.from(
      menu.querySelectorAll(
        'button[role="menuitem"]:not(:disabled):not([hidden]), a[role="menuitem"]:not([hidden])',
      ),
    ).filter(function (item) {
      return item.getAttribute("aria-disabled") !== "true";
    });
  }

  function closeMenu(toggle, menu, restoreFocus) {
    menu.hidden = true;
    menu.style.position = "";
    menu.style.top = "";
    menu.style.right = "";
    menu.style.left = "";
    toggle.setAttribute("aria-expanded", "false");
    if (restoreFocus) toggle.focus();
  }

  function closeAllMenus(exceptToggle) {
    document
      .querySelectorAll('.report-export-toggle[aria-controls]')
      .forEach(function (toggle) {
        if (toggle === exceptToggle) return;
        const menu = document.getElementById(
          toggle.getAttribute("aria-controls"),
        );
        if (menu && !menu.hidden) closeMenu(toggle, menu, false);
      });
  }

  document.addEventListener("click", function (event) {
    const toggle = event.target.closest?.(
      '.report-export-toggle[aria-controls]',
    );
    if (toggle) {
      const menu = document.getElementById(
        toggle.getAttribute("aria-controls"),
      );
      if (!menu || toggle.disabled) return;
      const shouldOpen = menu.hidden;
      closeAllMenus(toggle);
      menu.hidden = !shouldOpen;
      toggle.setAttribute("aria-expanded", shouldOpen ? "true" : "false");
      if (shouldOpen) {
        const rect = toggle.getBoundingClientRect();
        menu.style.position = "fixed";
        menu.style.top = rect.bottom + 6 + "px";
        menu.style.right = Math.max(8, window.innerWidth - rect.right) + "px";
        menu.style.left = "auto";
        const menuRect = menu.getBoundingClientRect();
        if (menuRect.bottom > window.innerHeight - 8) {
          menu.style.top = Math.max(8, rect.top - menuRect.height - 6) + "px";
        }
        getMenuItems(menu)[0]?.focus();
      }
      return;
    }

    const item = event.target.closest?.('[role="menuitem"]');
    if (item) {
      const menu = item.closest('[role="menu"]');
      const owner = menu && document.querySelector(
        '.report-export-toggle[aria-controls="' + menu.id + '"]',
      );
      if (menu && owner) closeMenu(owner, menu, false);
      return;
    }

    closeAllMenus(null);
  });

  document.addEventListener("keydown", function (event) {
    const focusedToggle = event.target.closest?.(
      '.report-export-toggle[aria-controls]',
    );
    if (event.key === "ArrowDown" && focusedToggle) {
      const focusedMenu = document.getElementById(
        focusedToggle.getAttribute("aria-controls"),
      );
      if (focusedMenu?.hidden && !focusedToggle.disabled) {
        event.preventDefault();
        focusedToggle.click();
        return;
      }
    }

    const openToggle = Array.from(
      document.querySelectorAll('.report-export-toggle[aria-controls]'),
    ).find(function (toggle) {
      const menu = document.getElementById(
        toggle.getAttribute("aria-controls"),
      );
      return menu && !menu.hidden;
    });
    if (!openToggle) return;
    const menu = document.getElementById(
      openToggle.getAttribute("aria-controls"),
    );

    if (event.key === "Escape") {
      event.preventDefault();
      closeMenu(openToggle, menu, true);
      return;
    }

    const items = getMenuItems(menu);
    if (!items.length) return;
    if (event.key === "ArrowDown" && event.target === openToggle) {
      event.preventDefault();
      items[0].focus();
      return;
    }
    if (!menu.contains(event.target)) return;
    if (!["ArrowDown", "ArrowUp", "Home", "End"].includes(event.key))
      return;

    event.preventDefault();
    const currentIndex = items.indexOf(document.activeElement);
    let nextIndex = currentIndex;
    if (event.key === "Home") nextIndex = 0;
    else if (event.key === "End") nextIndex = items.length - 1;
    else if (event.key === "ArrowDown")
      nextIndex = (currentIndex + 1 + items.length) % items.length;
    else nextIndex = (currentIndex - 1 + items.length) % items.length;
    items[nextIndex]?.focus();
  });
})();
