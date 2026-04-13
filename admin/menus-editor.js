// Menu editor IIFE — manages loading, editing, reordering, and saving of
// site navigation menus via a tree UI and detail panel.
(function () {
    "use strict";

    // Editor configuration supplied by the server-rendered page
    const config = window.EDITOR_CONFIG || {};

    // Cookie name for remembering the last-selected menu
    const MENU_COOKIE = (config.storagePrefix || "litemd") + "_lastMenu";

    // Save the selected menu key to a cookie (30-day expiry)
    function saveMenuCookie(key) {
        var expires = new Date(Date.now() + 30 * 86400000).toUTCString();
        document.cookie = MENU_COOKIE + "=" + encodeURIComponent(key) + ";expires=" + expires + ";path=/;SameSite=Lax";
    }

    // Read the saved menu key from the cookie, or return null
    function readMenuCookie() {
        var match = document.cookie.match(new RegExp("(?:^|; )" + MENU_COOKIE + "=([^;]*)"));
        return match ? decodeURIComponent(match[1]) : null;
    }

    // Centralised mutable state for the menu editor session
    const state = {
        menuKey: "",
        menuItems: [],
        menuSelectedId: null,
        menuPages: [],
        otherMenuPages: {},
        autosaveTimer: null,
        menuIdCounter: 1,
    };

    // Cached references to frequently-accessed DOM elements
    const elements = {
        statusMessage: document.getElementById("status-message"),
        menuFileSelect: document.getElementById("menu-file-select"),
        menuOverflowBtn: document.getElementById("menu-overflow-btn"),
        menuOverflowPopover: document.getElementById("menu-overflow-popover"),
        menuCreateButton: document.getElementById("menu-create-btn"),
        menuDeleteButton: document.getElementById("menu-delete-btn"),
        menuSaveStatus: document.getElementById("menu-save-status"),
        menuAddButton: document.getElementById("menu-add-btn"),
        menuTree: document.getElementById("menu-tree"),
        menuItemTitle: document.getElementById("menu-item-title"),
        menuItemPath: document.getElementById("menu-item-path"),
        menuMoveUpButton: document.getElementById("menu-move-up-btn"),
        menuMoveDownButton: document.getElementById("menu-move-down-btn"),
        menuMoveOutButton: document.getElementById("menu-move-out-btn"),
        menuMoveInButton: document.getElementById("menu-move-in-btn"),
        menuRemoveButton: document.getElementById("menu-remove-btn"),
    };

    // Shared utilities from editor-utils.js
    const setStatus = EditorUtils.setStatus;
    const apiGet = EditorUtils.apiGet;
    const apiPost = EditorUtils.apiPost;
    const handleError = EditorUtils.handleError;

    // ----------------------------------------------------------------------------
    // Synchronise the enabled/disabled state of detail panel buttons based on
    // whether an item is selected.
    // ----------------------------------------------------------------------------
    function updateMenuButtons() {
        const hasSelection = !!state.menuSelectedId;
        elements.menuItemTitle.disabled = !hasSelection;
        elements.menuItemPath.disabled = !hasSelection;

        // Enable/disable move and indent buttons based on the selected item's
        // position in the tree: up/down need room in siblings, in needs a
        // previous sibling to nest under, out needs a parent to escape from.
        const info = hasSelection ? selectedMenuNodeInfo() : null;
        elements.menuMoveUpButton.disabled = !info || info.index === 0;
        elements.menuMoveDownButton.disabled = !info || info.index >= info.siblings.length - 1;
        elements.menuMoveOutButton.disabled = !info || info.parent === null;
        elements.menuMoveInButton.disabled = !info || info.index === 0;
        elements.menuRemoveButton.disabled = !hasSelection;
    }

    // ----------------------------------------------------------------------------
    // Generate a unique client-side ID for a menu item (used for selection
    // tracking, not persisted to the server).
    // ----------------------------------------------------------------------------
    function nextMenuId() {
        const id = "menu-item-" + state.menuIdCounter;
        state.menuIdCounter += 1;
        return id;
    }

    // ----------------------------------------------------------------------------
    // Recursively assign unique client-side IDs to a tree of menu items loaded
    // from the server (which does not include IDs).
    // ----------------------------------------------------------------------------
    function assignMenuIds(items) {
        if (!Array.isArray(items)) {
            return [];
        }
        return items.map(function (item) {
            return {
                id: nextMenuId(),
                title: String(item.title || ""),
                path: String(item.path || ""),
                children: assignMenuIds(item.children || []),
            };
        });
    }

    // ----------------------------------------------------------------------------
    // Deep-clone the menu item tree, stripping client-side IDs so the result
    // is suitable for sending to the server API.
    // ----------------------------------------------------------------------------
    function cloneMenuForApi(items) {
        return items.map(function (item) {
            return {
                title: item.title,
                path: item.path,
                children: cloneMenuForApi(item.children || []),
            };
        });
    }

    // ----------------------------------------------------------------------------
    // Flatten a nested menu tree into a single array (depth-first) for easy
    // iteration.
    // ----------------------------------------------------------------------------
    function flattenMenuItems(items, target) {
        for (let i = 0; i < items.length; i++) {
            target.push(items[i]);
            flattenMenuItems(items[i].children || [], target);
        }
    }

    // ----------------------------------------------------------------------------
    // Search the menu tree for a node by its client-side ID. Returns an object
    // with the node, its parent, its index among siblings, and the siblings
    // array, or null if not found.
    // ----------------------------------------------------------------------------
    function findMenuNode(items, id, parent) {
        for (let i = 0; i < items.length; i++) {
            const node = items[i];
            if (node.id === id) {
                return { node: node, parent: parent, index: i, siblings: items };
            }
            const found = findMenuNode(node.children || [], id, node);
            if (found) {
                return found;
            }
        }
        return null;
    }

    // ----------------------------------------------------------------------------
    // Convenience wrapper: find and return the info object for the currently
    // selected menu item, or null if nothing is selected.
    // ----------------------------------------------------------------------------
    function selectedMenuNodeInfo() {
        if (!state.menuSelectedId) {
            return null;
        }
        return findMenuNode(state.menuItems, state.menuSelectedId, null);
    }

    // ----------------------------------------------------------------------------
    // Derive a human-readable title from a file path by taking the filename,
    // stripping the .md extension, and title-casing words.
    // ----------------------------------------------------------------------------
    function labelFromPath(path) {
        const base = String(path || "").split("/").pop() || "";
        return base.replace(/\.md$/i, "").replace(/[-_]/g, " ").replace(/\b\w/g, function (c) {
            return c.toUpperCase();
        });
    }

    // ----------------------------------------------------------------------------
    // Trigger an autosave. Immediate actions (add, remove, move) call with no
    // delay. Title input calls with debounce to avoid saving on every keystroke.
    // ----------------------------------------------------------------------------
    function triggerAutosave(debounceMs) {
        if (state.autosaveTimer) {
            clearTimeout(state.autosaveTimer);
            state.autosaveTimer = null;
        }
        if (debounceMs) {
            state.autosaveTimer = setTimeout(function () {
                state.autosaveTimer = null;
                doAutosave();
            }, debounceMs);
        } else {
            doAutosave();
        }
    }

    // ----------------------------------------------------------------------------
    // Perform the actual save and show brief status feedback.
    // ----------------------------------------------------------------------------
    async function doAutosave() {
        elements.menuSaveStatus.textContent = "Saving...";
        try {
            await apiPost("menu-save", {
                menu: state.menuKey,
                items: cloneMenuForApi(state.menuItems || []),
                csrf: config.csrfToken || "",
            });
            elements.menuSaveStatus.textContent = "Saved";
            setTimeout(function () {
                if (elements.menuSaveStatus.textContent === "Saved") {
                    elements.menuSaveStatus.textContent = "";
                }
            }, 2000);
        } catch (err) {
            elements.menuSaveStatus.textContent = "";
            handleError(err);
        }
    }

    // ----------------------------------------------------------------------------
    // Populate a <select> element with <option> elements for each available
    // page path. Optionally includes a blank placeholder option.
    // ----------------------------------------------------------------------------
    function fillPageSelectOptions(selectEl, pages, includeBlank) {
        selectEl.innerHTML = "";
        if (includeBlank) {
            const blank = document.createElement("option");
            blank.value = "";
            blank.textContent = "Select page...";
            selectEl.appendChild(blank);
        }
        pages.forEach(function (page) {
            const option = document.createElement("option");
            option.value = page;
            option.textContent = page;
            selectEl.appendChild(option);
        });
    }

    // ----------------------------------------------------------------------------
    // Ensure a <select> contains an <option> for the given value, adding one
    // dynamically if it is missing (handles paths not in the page list).
    // ----------------------------------------------------------------------------
    function ensureSelectHasValue(selectEl, value) {
        const target = String(value || "");
        if (target === "") {
            return;
        }
        const options = Array.from(selectEl.options || []);
        const found = options.some(function (opt) {
            return opt.value === target;
        });
        if (!found) {
            const option = document.createElement("option");
            option.value = target;
            option.textContent = target;
            selectEl.appendChild(option);
        }
    }

    // ----------------------------------------------------------------------------
    // Rebuild the menu tree DOM from state.menuItems, highlighting the
    // currently selected item. Uses a recursive inner renderLevel function.
    // ----------------------------------------------------------------------------
    function renderMenuTree() {
        elements.menuTree.innerHTML = "";
        if (!Array.isArray(state.menuItems) || state.menuItems.length === 0) {
            const li = document.createElement("li");
            li.className = "tree-empty";
            li.textContent = "This menu is empty.";
            elements.menuTree.appendChild(li);
            return;
        }

        function renderLevel(items, container) {
            items.forEach(function (item) {
                const li = document.createElement("li");
                const button = document.createElement("button");
                button.type = "button";
                button.className = "menu-item-btn";
                if (item.id === state.menuSelectedId) {
                    button.classList.add("active");
                }
                button.textContent = item.title + "  (" + item.path + ")";
                button.addEventListener("click", function () {
                    state.menuSelectedId = item.id;
                    renderMenuTree();
                    renderMenuDetails();
                    updateMenuButtons();
                });
                li.appendChild(button);
                if (item.children && item.children.length > 0) {
                    const sub = document.createElement("ul");
                    renderLevel(item.children, sub);
                    li.appendChild(sub);
                }
                container.appendChild(li);
            });
        }

        renderLevel(state.menuItems, elements.menuTree);
    }

    // ----------------------------------------------------------------------------
    // Populate the detail panel (title input, path select) with the currently
    // selected menu item's data, or clear it if nothing is selected.
    // ----------------------------------------------------------------------------
    function renderMenuDetails() {
        const info = selectedMenuNodeInfo();
        if (!info) {
            elements.menuItemTitle.value = "";
            elements.menuItemPath.value = "";
            updateMenuButtons();
            return;
        }
        elements.menuItemTitle.value = info.node.title || "";
        ensureSelectHasValue(elements.menuItemPath, info.node.path || "");
        elements.menuItemPath.value = info.node.path || "";
        updateMenuButtons();
    }

    // ----------------------------------------------------------------------------
    // Fetch the selected menu from the server, assign client-side IDs, populate
    // the page selects, and render the tree and detail views.
    // ----------------------------------------------------------------------------
    async function loadCurrentMenu() {
        elements.menuFileSelect.value = state.menuKey;
        // Loading menu silently
        const response = await apiGet({
            action: "menu-get",
            menu: state.menuKey,
        });
        state.menuItems = assignMenuIds(response.items || []);
        state.menuPages = Array.isArray(response.pages) ? response.pages : [];
        state.otherMenuPages = response.otherMenuPages || {};
        state.menuSelectedId = state.menuItems[0] ? state.menuItems[0].id : null;
        fillPageSelectOptions(elements.menuItemPath, state.menuPages, false);
        elements.menuSaveStatus.textContent = "";
        renderMenuTree();
        renderMenuDetails();
        // Menu loaded
    }

    // ----------------------------------------------------------------------------
    // Save the current menu tree to the server via the API, stripping
    // client-side IDs before sending. Used by create/delete flows.
    // ----------------------------------------------------------------------------
    async function saveCurrentMenu() {
        await apiPost("menu-save", {
            menu: state.menuKey,
            items: cloneMenuForApi(state.menuItems || []),
            csrf: config.csrfToken || "",
        });
        loadLogTail();
    }

    // ----------------------------------------------------------------------------
    // Add a new menu item using the currently selected page path. When
    // `asChild` is true, the item is appended as a child of the selected node;
    // otherwise it is added at the root level.
    // ----------------------------------------------------------------------------
    function addMenuItem(asChild, path) {
        if (!path || path === "") {
            return;
        }

        const newItem = {
            id: nextMenuId(),
            title: labelFromPath(path),
            path: path,
            children: [],
        };

        if (asChild) {
            const info = selectedMenuNodeInfo();
            if (!info) {
                return;
            }
            info.node.children = info.node.children || [];
            info.node.children.push(newItem);
        } else {
            state.menuItems.push(newItem);
        }

        state.menuSelectedId = newItem.id;
        triggerAutosave();
        renderMenuTree();
        renderMenuDetails();
    }

    // ----------------------------------------------------------------------------
    // Remove the currently selected menu item (and all its children) after
    // user confirmation, then re-select the first remaining item.
    // ----------------------------------------------------------------------------
    function removeSelectedMenuItem() {
        const info = selectedMenuNodeInfo();
        if (!info) {
            return;
        }
        if (!window.confirm("Remove this menu item and all its children?")) {
            return;
        }
        info.siblings.splice(info.index, 1);
        state.menuSelectedId = null;
        const flattened = [];
        flattenMenuItems(state.menuItems, flattened);
        if (flattened[0]) {
            state.menuSelectedId = flattened[0].id;
        }
        triggerAutosave();
        renderMenuTree();
        renderMenuDetails();
    }

    // ----------------------------------------------------------------------------
    // Swap the selected menu item with its adjacent sibling in the given
    // direction (-1 = up, +1 = down) within the same nesting level.
    // ----------------------------------------------------------------------------
    function moveSelectedMenuItem(direction) {
        const info = selectedMenuNodeInfo();
        if (!info) {
            return;
        }
        const targetIndex = info.index + direction;
        if (targetIndex < 0 || targetIndex >= info.siblings.length) {
            return;
        }
        const temp = info.siblings[info.index];
        info.siblings[info.index] = info.siblings[targetIndex];
        info.siblings[targetIndex] = temp;
        triggerAutosave();
        renderMenuTree();
    }

    // ----------------------------------------------------------------------------
    // Indent (move in) the selected menu item: make it the last child of its
    // previous sibling. Only possible when the item is not first among siblings.
    // ----------------------------------------------------------------------------
    function indentSelectedMenuItem() {
        const info = selectedMenuNodeInfo();
        if (!info || info.index === 0) {
            return;
        }
        const prevSibling = info.siblings[info.index - 1];
        info.siblings.splice(info.index, 1);
        if (!prevSibling.children) {
            prevSibling.children = [];
        }
        prevSibling.children.push(info.node);
        triggerAutosave();
        renderMenuTree();
        renderMenuDetails();
    }

    // ----------------------------------------------------------------------------
    // Outdent (move out) the selected menu item: move it up one nesting level,
    // inserting it right after its current parent in the parent's siblings array.
    // Only possible when the item has a parent (is not at root level).
    // ----------------------------------------------------------------------------
    function outdentSelectedMenuItem() {
        const info = selectedMenuNodeInfo();
        if (!info || info.parent === null) {
            return;
        }
        const parentInfo = findMenuNode(state.menuItems, info.parent.id, null);
        if (!parentInfo) {
            return;
        }
        info.siblings.splice(info.index, 1);
        parentInfo.siblings.splice(parentInfo.index + 1, 0, info.node);
        triggerAutosave();
        renderMenuTree();
        renderMenuDetails();
    }

    // ===================================
    // Add Menu Item Modal
    // ===================================
    const addModal = {
        overlay: document.getElementById("add-menu-modal"),
        pageList: document.getElementById("add-menu-page-list"),
        showAllCheckbox: document.getElementById("add-menu-show-all"),
        hint: document.getElementById("add-menu-hint"),
        addRootBtn: document.getElementById("add-menu-add-root"),
        addChildBtn: document.getElementById("add-menu-add-child"),
        cancelBtn: document.getElementById("add-menu-cancel"),
        selectedPath: null,
    };

    // ----------------------------------------------------------------------------
    // Collect all page paths currently referenced anywhere in the menu tree.
    // ----------------------------------------------------------------------------
    function collectMenuPaths(items, set) {
        for (let i = 0; i < items.length; i++) {
            if (items[i].path) set[items[i].path] = true;
            if (items[i].children) collectMenuPaths(items[i].children, set);
        }
        return set;
    }

    // ----------------------------------------------------------------------------
    // Open the add-menu-item modal: reset state, render page list, show overlay.
    // ----------------------------------------------------------------------------
    function openAddModal() {
        addModal.selectedPath = null;
        addModal.hint.textContent = "";
        addModal.showAllCheckbox.checked = false;
        renderAddModalPages();
        updateAddModalButtons();
        addModal.overlay.hidden = false;
    }

    // ----------------------------------------------------------------------------
    // Close the add-menu-item modal without doing anything.
    // ----------------------------------------------------------------------------
    function closeAddModal() {
        addModal.overlay.hidden = true;
    }

    // ----------------------------------------------------------------------------
    // Update the enabled/disabled state of the Add Root and Add Child buttons.
    // ----------------------------------------------------------------------------
    function updateAddModalButtons() {
        const hasPage = !!addModal.selectedPath;
        addModal.addRootBtn.disabled = !hasPage;
        addModal.addChildBtn.disabled = !hasPage || !state.menuSelectedId;
    }

    // ----------------------------------------------------------------------------
    // Render the scrollable page list inside the modal, filtering out pages
    // already in the menu unless the "show all" checkbox is ticked.
    // ----------------------------------------------------------------------------
    function renderAddModalPages() {
        const inCurrentMenu = collectMenuPaths(state.menuItems, {});
        const inOtherMenus = state.otherMenuPages || {};
        const showAll = addModal.showAllCheckbox.checked;

        const pages = state.menuPages.filter(function (page) {
            // Hide special/internal pages that should never be in a menu
            const basename = page.split("/").pop();
            if (basename === "404.md" || basename.charAt(0) === "_") return false;

            if (showAll) return true;
            return !inCurrentMenu[page] && !inOtherMenus[page];
        });

        let html = "";
        if (pages.length === 0) {
            html = '<div class="add-menu-empty">No pages available to add.</div>';
        } else {
            pages.forEach(function (page) {
                const isSelected = addModal.selectedPath === page;
                const inAnyMenu = inCurrentMenu[page] || inOtherMenus[page];
                const inMenuClass = inAnyMenu ? " in-menu" : "";
                html += '<div class="add-menu-page-item' + (isSelected ? " selected" : "") + inMenuClass + '" data-path="' + page + '">';
                html += '<svg class="add-menu-page-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
                html += '<span>' + page + '</span>';
                if (inAnyMenu) html += '<span class="add-menu-in-menu-badge">in menu</span>';
                html += '</div>';
            });
        }

        addModal.pageList.innerHTML = html;

        // Bind click handlers to page items
        addModal.pageList.querySelectorAll(".add-menu-page-item").forEach(function (item) {
            item.addEventListener("click", function () {
                addModal.selectedPath = item.getAttribute("data-path");
                renderAddModalPages();
                updateAddModalButtons();
            });
        });
    }

    // ----------------------------------------------------------------------------
    // Submit: add the selected page as a root or child menu item, then close.
    // ----------------------------------------------------------------------------
    function submitAddModal(asChild) {
        if (!addModal.selectedPath) {
            addModal.hint.textContent = "Please select a page first.";
            return;
        }
        addMenuItem(asChild, addModal.selectedPath);
        closeAddModal();
    }

    // ----------------------------------------------------------------------------
    // Bind all add-modal event listeners.
    // ----------------------------------------------------------------------------
    function bindAddModalEvents() {
        addModal.cancelBtn.addEventListener("click", closeAddModal);

        addModal.addRootBtn.addEventListener("click", function () {
            submitAddModal(false);
        });

        addModal.addChildBtn.addEventListener("click", function () {
            submitAddModal(true);
        });

        addModal.showAllCheckbox.addEventListener("change", function () {
            addModal.selectedPath = null;
            renderAddModalPages();
            updateAddModalButtons();
        });

        addModal.overlay.addEventListener("click", function (e) {
            if (e.target === addModal.overlay) closeAddModal();
        });

        document.addEventListener("keydown", function (e) {
            if (e.key === "Escape" && !addModal.overlay.hidden) {
                closeAddModal();
            }
        });
    }

    // ----------------------------------------------------------------------------
    // Wire up all DOM event listeners: menu file selector, reload/save buttons,
    // add/remove/move item buttons, and inline title/path editing.
    // ----------------------------------------------------------------------------
    function bindEvents() {
        // Toggle the overflow popover (kebab menu)
        elements.menuOverflowBtn.addEventListener("click", function (e) {
            e.stopPropagation();
            const open = elements.menuOverflowPopover.hidden;
            elements.menuOverflowPopover.hidden = !open;
            elements.menuOverflowBtn.setAttribute("aria-expanded", String(open));
        });

        // Close overflow popover when clicking outside
        document.addEventListener("click", function () {
            elements.menuOverflowPopover.hidden = true;
            elements.menuOverflowBtn.setAttribute("aria-expanded", "false");
        });

        elements.menuFileSelect.addEventListener("change", function () {
            state.menuKey = elements.menuFileSelect.value || "";
            saveMenuCookie(state.menuKey);
            elements.menuDeleteButton.hidden = (state.menuKey === "main");
            loadCurrentMenu().catch(handleError);
        });

        // Create a new sidebar menu
        elements.menuCreateButton.addEventListener("click", function () {
            elements.menuOverflowPopover.hidden = true;
            let name = window.prompt("New menu name (e.g. tutorials):");
            if (!name || name.trim() === "") return;
            name = name.trim().toLowerCase().replace(/[^a-z0-9-]/g, "-").replace(/-+/g, "-").replace(/^-|-$/g, "");
            if (name === "" || name === "main") {
                window.alert("Invalid menu name.");
                return;
            }
            apiPost("menu-create", { name: name, csrf: config.csrfToken || "" })
                .then(function () {
                    state.menuKey = name;
                    saveMenuCookie(name);
                    return populateMenuDropdown();
                })
                .then(function () { return loadCurrentMenu(); })
                .catch(handleError);
        });

        // Delete the current sidebar menu (not allowed for main)
        elements.menuDeleteButton.addEventListener("click", function () {
            elements.menuOverflowPopover.hidden = true;
            if (state.menuKey === "main") return;
            if (!window.confirm("Delete the \"" + state.menuKey + "\" menu? This cannot be undone.")) return;
            apiPost("menu-delete", { key: state.menuKey, csrf: config.csrfToken || "" })
                .then(function () {
                    state.menuKey = "main";
                    saveMenuCookie("main");
                    return populateMenuDropdown();
                })
                .then(function () { return loadCurrentMenu(); })
                .catch(handleError);
        });



        elements.menuAddButton.addEventListener("click", openAddModal);

        elements.menuRemoveButton.addEventListener("click", removeSelectedMenuItem);
        elements.menuMoveUpButton.addEventListener("click", function () {
            moveSelectedMenuItem(-1);
        });
        elements.menuMoveDownButton.addEventListener("click", function () {
            moveSelectedMenuItem(1);
        });
        elements.menuMoveInButton.addEventListener("click", indentSelectedMenuItem);
        elements.menuMoveOutButton.addEventListener("click", outdentSelectedMenuItem);

        elements.menuItemTitle.addEventListener("input", function () {
            const info = selectedMenuNodeInfo();
            if (!info) {
                return;
            }
            info.node.title = elements.menuItemTitle.value;
            triggerAutosave(500);
            renderMenuTree();
        });

        elements.menuItemPath.addEventListener("change", function () {
            const info = selectedMenuNodeInfo();
            if (!info) {
                return;
            }
            info.node.path = elements.menuItemPath.value;
            triggerAutosave();
            renderMenuTree();
        });
    }

    // ----------------------------------------------------------------------------
    // handleError provided by EditorUtils

    // ----------------------------------------------------------------------------
    // Initialise the menu editor: bind events, set initial button states, and
    // load the default menu from the server.
    // ----------------------------------------------------------------------------
    // ----------------------------------------------------------------------------
    // Fetch configured menus from the API and populate the dropdown select.
    // ----------------------------------------------------------------------------
    async function populateMenuDropdown() {
        const response = await apiGet({ action: "menu-list" });
        const menus = response.menus || [];
        elements.menuFileSelect.innerHTML = "";
        menus.forEach(function (menu) {
            const option = document.createElement("option");
            option.value = menu.key;
            option.textContent = menu.label + " (" + menu.file + ")";
            elements.menuFileSelect.appendChild(option);
        });
        // Restore last-used menu from cookie, or default to first available
        if (menus.length > 0 && !state.menuKey) {
            var saved = readMenuCookie();
            var validKeys = menus.map(function (m) { return m.key; });
            state.menuKey = (saved && validKeys.indexOf(saved) !== -1) ? saved : menus[0].key;
        }
        // Select current menu in dropdown and hide delete for main menu
        elements.menuFileSelect.value = state.menuKey;
        elements.menuDeleteButton.hidden = (state.menuKey === "main");
    }

    async function init() {
        bindEvents();
        bindAddModalEvents();
        updateMenuButtons();
        try {
            await populateMenuDropdown();
            await loadCurrentMenu();
        } catch (error) {
            handleError(error);
        }
    }

    init();
})();
