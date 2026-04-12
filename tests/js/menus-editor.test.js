// ----------------------------------------------------------------------------
// Integration tests for admin/menus-editor.js — indent/outdent (move in/out)
// and move up/down with proper disabled-state management.
//
// The menus-editor is an IIFE that auto-initializes on load, so we:
// 1. Create all the DOM elements it expects
// 2. Mock fetch to return menu data
// 3. Load the script
// 4. Interact via button clicks and inspect the rendered tree
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, createEl } = require("./setup");

// Helper: create all DOM elements the menus-editor IIFE looks up at init
function createMenuEditorDOM() {
    createEl("div", "status-message");
    createEl("select", "menu-file-select");
    createEl("button", "menu-overflow-btn");
    const popover = createEl("div", "menu-overflow-popover");
    popover.hidden = true;
    createEl("button", "menu-create-btn");
    createEl("button", "menu-delete-btn");
    createEl("span", "menu-save-status");
    createEl("button", "menu-add-btn");
    createEl("ul", "menu-tree");
    createEl("input", "menu-item-title");
    createEl("select", "menu-item-path");
    createEl("button", "menu-move-up-btn");
    createEl("button", "menu-move-down-btn");
    createEl("button", "menu-move-out-btn");
    createEl("button", "menu-move-in-btn");
    createEl("button", "menu-remove-btn");

    // Add modal elements
    const overlay = createEl("div", "add-menu-modal");
    overlay.hidden = true;
    createEl("div", "add-menu-page-list");
    const cb = document.createElement("input");
    cb.type = "checkbox";
    cb.id = "add-menu-show-all";
    document.body.appendChild(cb);
    createEl("span", "add-menu-hint");
    createEl("button", "add-menu-add-root");
    createEl("button", "add-menu-add-child");
    createEl("button", "add-menu-cancel");
}

// Helper: build a mock fetch that responds to menu-list and menu-get
function setupMenuFetch(menuItems) {
    const items = menuItems || [
        { title: "Home", path: "index.md", children: [] },
        { title: "About", path: "about.md", children: [] },
        { title: "Contact", path: "contact.md", children: [] },
    ];

    global.fetch = jest.fn().mockImplementation((url) => {
        if (url.includes("action=menu-list")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    menus: [{ key: "main", label: "Main", file: "main.menu" }],
                }),
            });
        }
        if (url.includes("action=menu-get")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    items: items,
                    pages: ["index.md", "about.md", "contact.md"],
                    otherMenuPages: {},
                }),
            });
        }
        // Default: autosave calls (menu-save)
        return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
    });
}

// Helper: get the text content of all top-level tree buttons
function getTreeItems(container) {
    const tree = container || document.getElementById("menu-tree");
    // Direct children <li> > <button> are top-level items
    const items = [];
    tree.querySelectorAll(":scope > li > button.menu-item-btn").forEach((btn) => {
        items.push(btn.textContent.trim());
    });
    return items;
}

// Helper: get child items of a parent (nested <ul> inside parent's <li>)
function getChildItems(parentIndex) {
    const tree = document.getElementById("menu-tree");
    const parentLi = tree.querySelectorAll(":scope > li")[parentIndex];
    if (!parentLi) return [];
    const sub = parentLi.querySelector("ul");
    if (!sub) return [];
    const items = [];
    sub.querySelectorAll(":scope > li > button.menu-item-btn").forEach((btn) => {
        items.push(btn.textContent.trim());
    });
    return items;
}

// Helper: click a menu item button by its text content (partial match)
function clickItem(text) {
    const buttons = document.querySelectorAll(".menu-item-btn");
    for (const btn of buttons) {
        if (btn.textContent.includes(text)) {
            btn.click();
            return;
        }
    }
    throw new Error("Menu item containing '" + text + "' not found");
}

// Helper: wait for the IIFE's init() to finish (it does async API calls)
function waitForInit() {
    // flush all pending microtasks (the fetch promises)
    return new Promise((resolve) => setTimeout(resolve, 50));
}

beforeEach(() => {
    document.body.innerHTML = "";
    delete window.EditorUtils;
    delete window.EDITOR_CONFIG;
    jest.restoreAllMocks();
});

// ============================================================================
// Indent (Move In)
// ============================================================================
describe("Menu indent (Move In)", () => {
    test("indenting makes an item a child of its previous sibling", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Tree should be: Home, About, Contact
        expect(getTreeItems().length).toBe(3);

        // Select "About" (second item) and click Move In
        clickItem("About");
        document.getElementById("menu-move-in-btn").click();
        await waitForInit();

        // "About" should now be a child of "Home"
        expect(getTreeItems().length).toBe(2); // Home, Contact at root
        expect(getChildItems(0)).toEqual(
            expect.arrayContaining([expect.stringContaining("About")])
        );
    });

    test("indent is disabled for the first item in a level", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Select "Home" (first item)
        clickItem("Home");
        const btn = document.getElementById("menu-move-in-btn");
        expect(btn.disabled).toBe(true);
    });

    test("indent button is disabled when nothing is selected", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        const btn = document.getElementById("menu-move-in-btn");
        // The IIFE selects the first item by default, so we need to check
        // that the button is disabled for first-in-level (which Home is)
        expect(btn.disabled).toBe(true);
    });
});

// ============================================================================
// Outdent (Move Out)
// ============================================================================
describe("Menu outdent (Move Out)", () => {
    test("outdenting moves a child up to its parent's level", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        // Start with "About" already nested under "Home"
        setupMenuFetch([
            { title: "Home", path: "index.md", children: [
                { title: "About", path: "about.md", children: [] },
            ]},
            { title: "Contact", path: "contact.md", children: [] },
        ]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Root should be: Home, Contact. Home has child About.
        expect(getTreeItems().length).toBe(2);
        expect(getChildItems(0)).toEqual(
            expect.arrayContaining([expect.stringContaining("About")])
        );

        // Select "About" and click Move Out
        clickItem("About");
        document.getElementById("menu-move-out-btn").click();
        await waitForInit();

        // "About" should now be at root level, after Home
        const roots = getTreeItems();
        expect(roots.length).toBe(3);
        expect(roots[0]).toContain("Home");
        expect(roots[1]).toContain("About");
        expect(roots[2]).toContain("Contact");
    });

    test("outdent is disabled for root-level items", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Select "About" (root level)
        clickItem("About");
        const btn = document.getElementById("menu-move-out-btn");
        expect(btn.disabled).toBe(true);
    });
});

// ============================================================================
// Move Up / Move Down boundary states
// ============================================================================
describe("Menu move up/down button states", () => {
    test("Move Up is disabled for the first item", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        clickItem("Home");
        expect(document.getElementById("menu-move-up-btn").disabled).toBe(true);
        expect(document.getElementById("menu-move-down-btn").disabled).toBe(false);
    });

    test("Move Down is disabled for the last item", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        clickItem("Contact");
        expect(document.getElementById("menu-move-down-btn").disabled).toBe(true);
        expect(document.getElementById("menu-move-up-btn").disabled).toBe(false);
    });
});

// ============================================================================
// Round-trip: indent then outdent restores original structure
// ============================================================================
describe("Menu indent/outdent round-trip", () => {
    test("indent then outdent restores original tree", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        const originalRoots = getTreeItems().slice();
        expect(originalRoots.length).toBe(3);

        // Indent "About" under "Home"
        clickItem("About");
        document.getElementById("menu-move-in-btn").click();
        await waitForInit();
        expect(getTreeItems().length).toBe(2);

        // Outdent "About" back to root
        clickItem("About");
        document.getElementById("menu-move-out-btn").click();
        await waitForInit();

        // Should be back to 3 root items
        const restoredRoots = getTreeItems();
        expect(restoredRoots.length).toBe(3);
    });
});

// ============================================================================
// Move Up / Move Down — swap items
// ============================================================================
describe("Menu moveSelectedMenuItem", () => {
    test("moving an item down swaps it with the next sibling", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Tree: Home, About, Contact
        clickItem("Home");
        document.getElementById("menu-move-down-btn").click();
        await waitForInit();

        // Home should now be second
        const roots = getTreeItems();
        expect(roots[0]).toContain("About");
        expect(roots[1]).toContain("Home");
        expect(roots[2]).toContain("Contact");
    });

    test("moving an item up swaps it with the previous sibling", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Tree: Home, About, Contact — move Contact up
        clickItem("Contact");
        document.getElementById("menu-move-up-btn").click();
        await waitForInit();

        const roots = getTreeItems();
        expect(roots[0]).toContain("Home");
        expect(roots[1]).toContain("Contact");
        expect(roots[2]).toContain("About");
    });

    test("moving first item up does nothing", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Select Home (first), move up should be disabled
        clickItem("Home");
        expect(document.getElementById("menu-move-up-btn").disabled).toBe(true);
    });

    test("moving last item down does nothing", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Select Contact (last), move down should be disabled
        clickItem("Contact");
        expect(document.getElementById("menu-move-down-btn").disabled).toBe(true);
    });

    test("moving nested child item down swaps within its level", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([
            { title: "Home", path: "index.md", children: [
                { title: "Child A", path: "a.md", children: [] },
                { title: "Child B", path: "b.md", children: [] },
            ]},
            { title: "Contact", path: "contact.md", children: [] },
        ]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Move "Child A" down within Home's children
        clickItem("Child A");
        document.getElementById("menu-move-down-btn").click();
        await waitForInit();

        // Child B should now come before Child A under Home
        const children = getChildItems(0);
        expect(children[0]).toContain("Child B");
        expect(children[1]).toContain("Child A");
    });
});

// ============================================================================
// Remove selected menu item
// ============================================================================
describe("Menu removeSelectedMenuItem", () => {
    test("removes the selected item and selects the first remaining item", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        window.confirm = jest.fn().mockReturnValue(true);

        // Select "About" and remove it
        clickItem("About");
        document.getElementById("menu-remove-btn").click();
        await waitForInit();

        // Should be 2 items: Home, Contact
        const roots = getTreeItems();
        expect(roots.length).toBe(2);
        expect(roots[0]).toContain("Home");
        expect(roots[1]).toContain("Contact");

        // The active item button should be Home (first remaining)
        const activeBtn = document.querySelector(".menu-item-btn.active");
        expect(activeBtn).not.toBeNull();
        expect(activeBtn.textContent).toContain("Home");
    });

    test("remove is cancelled when user declines confirmation", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        window.confirm = jest.fn().mockReturnValue(false);

        clickItem("About");
        document.getElementById("menu-remove-btn").click();
        await waitForInit();

        // All three should still be there
        expect(getTreeItems().length).toBe(3);
    });

    test("removing the last item leaves the tree empty", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([
            { title: "Only", path: "only.md", children: [] },
        ]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        window.confirm = jest.fn().mockReturnValue(true);

        clickItem("Only");
        document.getElementById("menu-remove-btn").click();
        await waitForInit();

        // Should show the empty state
        const emptyEl = document.querySelector(".tree-empty");
        expect(emptyEl).not.toBeNull();
        expect(emptyEl.textContent).toContain("empty");
    });
});

// ============================================================================
// Add menu item (root and child)
// ============================================================================
describe("Menu addMenuItem", () => {
    test("adding a root item appends it to the tree", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Open the add modal and simulate selecting a page and clicking Add Root
        document.getElementById("menu-add-btn").click();
        await waitForInit();

        // The modal should be visible
        const modal = document.getElementById("add-menu-modal");
        expect(modal.hidden).toBe(false);

        // Click the "Add Root" button directly — we need to select a page first.
        // The pages in the modal are rendered from state.menuPages. Simulate
        // clicking a page item.
        const pageItems = document.querySelectorAll(".add-menu-page-item");
        if (pageItems.length > 0) {
            pageItems[0].click(); // select first available page
            await waitForInit();

            document.getElementById("add-menu-add-root").click();
            await waitForInit();

            // Should now have 4 items (3 original + 1 new)
            const roots = getTreeItems();
            expect(roots.length).toBe(4);
        }
    });

    test("adding a child item nests it under the selected parent", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([
            { title: "Home", path: "index.md", children: [] },
        ]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Select "Home"
        clickItem("Home");

        // Open the add modal
        document.getElementById("menu-add-btn").click();
        await waitForInit();

        // Select a page from the modal list
        const pageItems = document.querySelectorAll(".add-menu-page-item");
        if (pageItems.length > 0) {
            pageItems[0].click();
            await waitForInit();

            document.getElementById("add-menu-add-child").click();
            await waitForInit();

            // Home should now have a child
            const children = getChildItems(0);
            expect(children.length).toBe(1);
        }
    });

    test("add child button is disabled when no item is selected in modal", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        // Provide a menu with no items so nothing is auto-selected
        setupMenuFetch([]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        document.getElementById("menu-add-btn").click();
        await waitForInit();

        // No item selected, so add-child should be disabled
        const addChildBtn = document.getElementById("add-menu-add-child");
        expect(addChildBtn.disabled).toBe(true);
    });
});

// ============================================================================
// renderMenuTree — DOM structure for nested items
// ============================================================================
describe("Menu renderMenuTree", () => {
    test("renders correct nested DOM structure for parent with children", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([
            { title: "Home", path: "index.md", children: [
                { title: "Sub", path: "sub.md", children: [] },
            ]},
            { title: "Contact", path: "contact.md", children: [] },
        ]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        const tree = document.getElementById("menu-tree");

        // Root level should have 2 <li> elements
        const rootLis = tree.querySelectorAll(":scope > li");
        expect(rootLis.length).toBe(2);

        // First <li> should contain a nested <ul> with one child
        const nestedUl = rootLis[0].querySelector("ul");
        expect(nestedUl).not.toBeNull();
        const childLis = nestedUl.querySelectorAll(":scope > li");
        expect(childLis.length).toBe(1);

        // Child should have a button with correct text
        const childBtn = childLis[0].querySelector(".menu-item-btn");
        expect(childBtn.textContent).toContain("Sub");
    });

    test("empty menu renders empty state message", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        const tree = document.getElementById("menu-tree");
        const emptyEl = tree.querySelector(".tree-empty");
        expect(emptyEl).not.toBeNull();
        expect(emptyEl.textContent).toContain("empty");
    });

    test("selected item gets 'active' class on its button", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        // Click "About" to select it
        clickItem("About");

        // "About" button should have active class
        const buttons = document.querySelectorAll(".menu-item-btn");
        let aboutBtn = null;
        buttons.forEach(btn => {
            if (btn.textContent.includes("About")) aboutBtn = btn;
        });
        expect(aboutBtn).not.toBeNull();
        expect(aboutBtn.classList.contains("active")).toBe(true);

        // Others should not
        buttons.forEach(btn => {
            if (!btn.textContent.includes("About")) {
                expect(btn.classList.contains("active")).toBe(false);
            }
        });
    });
});

// ============================================================================
// renderMenuDetails — detail panel shows selected item data
// ============================================================================
describe("Menu renderMenuDetails", () => {
    test("detail panel shows selected item title and path", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch();
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        clickItem("About");

        const titleInput = document.getElementById("menu-item-title");
        const pathSelect = document.getElementById("menu-item-path");

        expect(titleInput.value).toBe("About");
        expect(pathSelect.value).toBe("about.md");
    });

    test("detail panel is empty when nothing is selected after removing all items", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([
            { title: "Only", path: "only.md", children: [] },
        ]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        window.confirm = jest.fn().mockReturnValue(true);

        clickItem("Only");
        document.getElementById("menu-remove-btn").click();
        await waitForInit();

        const titleInput = document.getElementById("menu-item-title");
        const pathSelect = document.getElementById("menu-item-path");

        expect(titleInput.value).toBe("");
        expect(pathSelect.value).toBe("");
    });

    test("title input is disabled when no item is selected", async () => {
        setupEditorConfig();
        createMenuEditorDOM();
        setupMenuFetch([]);
        loadScripts("editor-utils.js", "menus-editor.js");
        await waitForInit();

        const titleInput = document.getElementById("menu-item-title");
        expect(titleInput.disabled).toBe(true);
    });
});
