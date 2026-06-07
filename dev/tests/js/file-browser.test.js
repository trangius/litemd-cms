// ----------------------------------------------------------------------------
// Unit tests for admin/file-browser.js (window.FileBrowser).
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, setupMockFetch, createEl } = require("./setup");

beforeEach(() => {
    document.body.innerHTML = "";
    delete window.EditorUtils;
    delete window.FileBrowser;
    delete window.EDITOR_CONFIG;

    // FileBrowser depends on EditorUtils
    setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
    setupMockFetch();
    createEl("div", "status-message");
    loadScripts("editor-utils.js", "file-browser.js");
});

// Helper: create a FileBrowser instance with sensible defaults
function createBrowser(overrides) {
    const container = createEl("div", "test-browser");
    return new window.FileBrowser(Object.assign({
        containerEl: container,
        rootLabel: "content",
        apiUrl: "/api",
        primaryAction: "new",
        primaryLabel: "+ New",
        createFolderAction: "create-folder",
        deleteFolderAction: "delete-folder",
        onFileClick: jest.fn(),
        onSelectionChange: jest.fn(),
        onRefresh: jest.fn(),
    }, overrides || {}));
}

// ============================================================================
// Construction and rendering
// ============================================================================
describe("FileBrowser construction", () => {
    test("builds toolbar with expected buttons", () => {
        const container = createEl("div", "browser-container");
        new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            primaryAction: "new",
            primaryLabel: "+ New",
        });
        expect(container.querySelector(".fb-toolbar")).not.toBeNull();
        expect(container.querySelector(".fb-folder-btn")).not.toBeNull();
    });

    test("renders empty grid when no data set", () => {
        const browser = createBrowser();
        browser.render();
        const container = document.getElementById("test-browser");
        const grid = container.querySelector(".fb-grid");
        expect(grid).not.toBeNull();
    });
});

// ============================================================================
// File rendering and selection
// ============================================================================
describe("FileBrowser file rendering", () => {
    test("renders file items from data", () => {
        const browser = createBrowser();
        browser.setData(
            [{ name: "page.md", path: "page.md", size: 100 }],
            []
        );
        browser.render();
        const container = document.getElementById("test-browser");
        const items = container.querySelectorAll(".fb-file-item");
        expect(items.length).toBe(1);
        expect(items[0].textContent).toContain("page.md");
    });

    test("renders folders from data", () => {
        const browser = createBrowser();
        browser.setData(
            [],
            ["subfolder"]
        );
        browser.render();
        const container = document.getElementById("test-browser");
        const folders = container.querySelectorAll(".fb-folder-item");
        expect(folders.length).toBe(1);
    });

    test("getSelectedPaths returns empty array initially", () => {
        const browser = createBrowser();
        expect(browser.getSelectedPaths()).toEqual([]);
    });

    test("setSelectedPaths updates selection", () => {
        const browser = createBrowser();
        browser.setSelectedPaths(["a.md", "b.md"]);
        expect(browser.getSelectedPaths()).toEqual(["a.md", "b.md"]);
    });

    test("clearSelection empties the selection", () => {
        const browser = createBrowser();
        browser.setSelectedPaths(["a.md"]);
        browser.clearSelection();
        expect(browser.getSelectedPaths()).toEqual([]);
    });
});

// ============================================================================
// Delete button
// ============================================================================
describe("FileBrowser delete button", () => {
    test("delete button exists in toolbar when onDelete is provided", () => {
        const container = createEl("div", "del-browser");
        new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            onDelete: jest.fn(),
        });
        const btn = container.querySelector(".fb-delete-btn");
        expect(btn).not.toBeNull();
    });

    test("delete button is disabled when nothing is selected", () => {
        const container = createEl("div", "del-browser2");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            onDelete: jest.fn(),
        });
        browser.setData([{ name: "a.md", path: "a.md", size: 10 }], []);
        browser.render();
        const btn = container.querySelector(".fb-delete-btn");
        expect(btn.disabled).toBe(true);
    });

    test("delete button calls onDelete with selected paths when clicked", () => {
        const onDelete = jest.fn();
        const container = createEl("div", "del-browser3");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            onDelete: onDelete,
        });
        browser.setData(
            [{ name: "a.md", path: "a.md", size: 10 }],
            []
        );
        browser.setSelectedPaths(["a.md"]);
        browser.render();
        const btn = container.querySelector(".fb-delete-btn");
        btn.click();
        expect(onDelete).toHaveBeenCalledWith(["a.md"], []);
    });
});

// ============================================================================
// Folder navigation
// ============================================================================
describe("FileBrowser folder navigation", () => {
    test("getCurrentFolder returns empty string at root", () => {
        const browser = createBrowser();
        expect(browser.getCurrentFolder()).toBe("");
    });

    test("navigateTo changes current folder", () => {
        const onRefresh = jest.fn();
        const browser = createBrowser({ onRefresh });
        // Folders must be registered via setData before navigating — render()
        // drops a current folder that is not in the known folder list (that is
        // how a remembered-but-deleted folder falls back to the root)
        browser.setData([], ["subfolder"]);
        browser.navigateTo("subfolder");
        expect(browser.getCurrentFolder()).toBe("subfolder");
    });
});

// ============================================================================
// Delete folder button visibility
// ============================================================================
describe("FileBrowser delete folder button", () => {
    test("delete folder button is hidden at root", () => {
        const container = createEl("div", "folder-del-browser");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            deleteFolderAction: "delete-folder",
        });
        browser.setData([], []);
        browser.render();
        const btn = container.querySelector(".fb-delete-folder-btn");
        expect(btn.hidden).toBe(true);
    });

    test("delete folder button shows in subfolder", () => {
        const container = createEl("div", "folder-del-browser2");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            deleteFolderAction: "delete-folder",
            onRefresh: jest.fn(),
        });
        browser.setData([], ["sub"]);
        browser.navigateTo("sub");
        browser.render();
        const btn = container.querySelector(".fb-delete-folder-btn");
        expect(btn.hidden).toBe(false);
    });
});

// ============================================================================
// Multi-select with setSelectedPaths and getSelectedPaths
// ============================================================================
describe("FileBrowser multi-select", () => {
    test("setSelectedPaths supports multiple files", () => {
        const browser = createBrowser();
        browser.setSelectedPaths(["a.md", "b.md", "c.md"]);
        expect(browser.getSelectedPaths()).toEqual(["a.md", "b.md", "c.md"]);
    });

    test("setSelectedPaths makes a defensive copy", () => {
        const browser = createBrowser();
        const paths = ["a.md", "b.md"];
        browser.setSelectedPaths(paths);

        // Modifying the original array should not affect internal state
        paths.push("c.md");
        expect(browser.getSelectedPaths()).toEqual(["a.md", "b.md"]);
    });

    test("getSelectedPaths returns a copy, not the internal array", () => {
        const browser = createBrowser();
        browser.setSelectedPaths(["a.md"]);

        const result = browser.getSelectedPaths();
        result.push("b.md");

        // Internal state should be unchanged
        expect(browser.getSelectedPaths()).toEqual(["a.md"]);
    });

    test("clearSelection after multi-select empties everything", () => {
        const browser = createBrowser();
        browser.setSelectedPaths(["a.md", "b.md", "c.md"]);
        browser.clearSelection();
        expect(browser.getSelectedPaths()).toEqual([]);
    });

    test("setSelectedPaths with non-array value defaults to empty", () => {
        const browser = createBrowser();
        browser.setSelectedPaths(null);
        expect(browser.getSelectedPaths()).toEqual([]);
    });
});

// ============================================================================
// Breadcrumb rendering at root vs subfolder
// ============================================================================
describe("FileBrowser breadcrumb rendering", () => {
    test("breadcrumb shows only root label at root folder", () => {
        const browser = createBrowser({ rootLabel: "content" });
        browser.setData([], []);
        browser.render();

        const container = document.getElementById("test-browser");
        const breadcrumb = container.querySelector(".fb-breadcrumb");
        const items = breadcrumb.querySelectorAll(".breadcrumb-item");

        expect(items.length).toBe(1);
        expect(items[0].textContent).toBe("content");
        expect(items[0].getAttribute("data-folder")).toBe("");
    });

    test("breadcrumb shows root and subfolder name in subfolder", () => {
        const browser = createBrowser({ rootLabel: "content", onRefresh: jest.fn() });
        browser.setData([], ["docs"]);
        browser.navigateTo("docs");
        browser.render();

        const container = document.getElementById("test-browser");
        const breadcrumb = container.querySelector(".fb-breadcrumb");
        const items = breadcrumb.querySelectorAll(".breadcrumb-item");

        // Should show: content / docs
        expect(items.length).toBe(2);
        expect(items[0].textContent).toBe("content");
        expect(items[1].textContent).toBe("docs");
    });

    test("breadcrumb shows full path for nested subfolder", () => {
        const browser = createBrowser({ rootLabel: "content", onRefresh: jest.fn() });
        browser.setData([], ["docs", "docs/api", "docs/api/v2"]);
        browser.navigateTo("docs/api/v2");
        browser.render();

        const container = document.getElementById("test-browser");
        const items = container.querySelectorAll(".breadcrumb-item");

        // Should show: content / docs / api / v2
        expect(items.length).toBe(4);
        expect(items[0].textContent).toBe("content");
        expect(items[1].textContent).toBe("docs");
        expect(items[2].textContent).toBe("api");
        expect(items[3].textContent).toBe("v2");
    });

    test("clicking breadcrumb root navigates back to root", () => {
        const onRefresh = jest.fn();
        const browser = createBrowser({ rootLabel: "content", onRefresh });
        browser.setData([], ["docs"]);
        browser.navigateTo("docs");
        browser.render();

        const container = document.getElementById("test-browser");
        const rootItem = container.querySelector('.breadcrumb-item[data-folder=""]');
        rootItem.click();

        expect(browser.getCurrentFolder()).toBe("");
    });

    test("breadcrumb separator exists between items", () => {
        const browser = createBrowser({ rootLabel: "content", onRefresh: jest.fn() });
        browser.setData([], ["docs"]);
        browser.navigateTo("docs");
        browser.render();

        const container = document.getElementById("test-browser");
        const seps = container.querySelectorAll(".breadcrumb-sep");
        expect(seps.length).toBe(1);
        expect(seps[0].textContent).toBe("/");
    });
});

// ============================================================================
// View mode toggle (when showViewToggle is true)
// ============================================================================
describe("FileBrowser view mode toggle", () => {
    test("view toggle buttons are rendered when showViewToggle is true", () => {
        const container = createEl("div", "view-toggle-browser");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "images",
            showViewToggle: true,
        });
        const toggleBtns = container.querySelectorAll(".view-toggle-btn");
        expect(toggleBtns.length).toBe(2);
    });

    test("view toggle buttons are not rendered when showViewToggle is false", () => {
        const container = createEl("div", "no-view-toggle-browser");
        new window.FileBrowser({
            containerEl: container,
            rootLabel: "content",
            showViewToggle: false,
        });
        const toggleBtns = container.querySelectorAll(".view-toggle-btn");
        expect(toggleBtns.length).toBe(0);
    });

    test("clicking thumbs toggle changes view mode", () => {
        const container = createEl("div", "view-mode-browser");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "images",
            showViewToggle: true,
        });

        // Default view mode is list
        expect(browser.getViewMode()).toBe("list");

        // Click the thumbs button
        const thumbsBtn = container.querySelector('[data-view="thumbs"]');
        thumbsBtn.click();

        expect(browser.getViewMode()).toBe("thumbs");

        // The thumbs button should be active, list button should not
        expect(thumbsBtn.classList.contains("active")).toBe(true);
        const listBtn = container.querySelector('[data-view="list"]');
        expect(listBtn.classList.contains("active")).toBe(false);
    });

    test("switching back to list mode works", () => {
        const container = createEl("div", "view-mode-browser2");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "images",
            showViewToggle: true,
        });

        // Switch to thumbs, then back to list
        container.querySelector('[data-view="thumbs"]').click();
        container.querySelector('[data-view="list"]').click();

        expect(browser.getViewMode()).toBe("list");
    });
});

// ============================================================================
// Folder click navigation (clicking a folder item calls goInto)
// ============================================================================
describe("FileBrowser folder click navigation", () => {
    test("clicking a folder navigates into it", () => {
        const onRefresh = jest.fn();
        const browser = createBrowser({ onRefresh });
        browser.setData(
            [],
            ["docs"]
        );
        browser.render();

        const container = document.getElementById("test-browser");
        const folderItem = container.querySelector('.fb-folder-item[data-folder="docs"]');
        expect(folderItem).not.toBeNull();
        folderItem.click();

        expect(browser.getCurrentFolder()).toBe("docs");
    });

    test("clicking a nested folder navigates to its full path", () => {
        const onRefresh = jest.fn();
        const browser = createBrowser({ onRefresh });

        // Navigate to "docs" — folders must use full paths because
        // getCurrentContents() filters by prefix to find subfolders
        browser.setData([], ["docs", "docs/api"]);
        browser.navigateTo("docs");
        browser.render();

        const container = document.getElementById("test-browser");
        const folderItem = container.querySelector('.fb-folder-item[data-folder="api"]');
        folderItem.click();

        expect(browser.getCurrentFolder()).toBe("docs/api");
    });
});

// ============================================================================
// Parent (..) navigation
// ============================================================================
describe("FileBrowser parent (..) navigation", () => {
    test("parent item is shown in subfolders", () => {
        const browser = createBrowser({ onRefresh: jest.fn() });
        browser.setData([], ["docs"]);
        browser.navigateTo("docs");
        browser.render();

        const container = document.getElementById("test-browser");
        const parentItem = container.querySelector(".fb-parent-item");
        expect(parentItem).not.toBeNull();
        expect(parentItem.textContent).toContain("..");
    });

    test("parent item is not shown at root", () => {
        const browser = createBrowser();
        browser.setData([], []);
        browser.render();

        const container = document.getElementById("test-browser");
        const parentItem = container.querySelector(".fb-parent-item");
        expect(parentItem).toBeNull();
    });

    test("clicking parent (..) navigates to parent folder", () => {
        const onRefresh = jest.fn();
        const browser = createBrowser({ onRefresh });
        browser.setData([], ["docs", "docs/api"]);
        browser.navigateTo("docs/api");
        browser.render();

        const container = document.getElementById("test-browser");
        const parentItem = container.querySelector(".fb-parent-item");
        parentItem.click();

        expect(browser.getCurrentFolder()).toBe("docs");
    });

    test("clicking parent (..) from one-deep folder returns to root", () => {
        const onRefresh = jest.fn();
        const browser = createBrowser({ onRefresh });
        browser.setData([], ["docs"]);
        browser.navigateTo("docs");
        browser.render();

        const container = document.getElementById("test-browser");
        const parentItem = container.querySelector(".fb-parent-item");
        parentItem.click();

        expect(browser.getCurrentFolder()).toBe("");
    });
});

// ============================================================================
// Delete button disabled state updates after selection changes
// ============================================================================
describe("FileBrowser delete button state after selection changes", () => {
    test("delete button is enabled after selecting files and re-rendering", () => {
        const onDelete = jest.fn();
        const container = createEl("div", "del-state-browser");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            onDelete: onDelete,
        });
        browser.setData(
            [
                { name: "a.md", path: "a.md", size: 10 },
                { name: "b.md", path: "b.md", size: 20 },
            ],
            []
        );

        // Select files and render
        browser.setSelectedPaths(["a.md"]);
        browser.render();

        const btn = container.querySelector(".fb-delete-btn");
        expect(btn.disabled).toBe(false);
    });

    test("delete button becomes disabled after clearing selection and re-rendering", () => {
        const onDelete = jest.fn();
        const container = createEl("div", "del-state-browser2");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            onDelete: onDelete,
        });
        browser.setData(
            [{ name: "a.md", path: "a.md", size: 10 }],
            []
        );

        // Select, render, then clear and render again
        browser.setSelectedPaths(["a.md"]);
        browser.render();
        browser.clearSelection();
        browser.render();

        const btn = container.querySelector(".fb-delete-btn");
        expect(btn.disabled).toBe(true);
    });

    test("delete button disabled state reflects current selection count", () => {
        const onDelete = jest.fn();
        const container = createEl("div", "del-state-browser3");
        const browser = new window.FileBrowser({
            containerEl: container,
            rootLabel: "files",
            onDelete: onDelete,
        });
        browser.setData(
            [
                { name: "a.md", path: "a.md", size: 10 },
                { name: "b.md", path: "b.md", size: 20 },
            ],
            []
        );

        // No selection -> disabled
        browser.render();
        expect(container.querySelector(".fb-delete-btn").disabled).toBe(true);

        // Select one -> enabled
        browser.setSelectedPaths(["a.md"]);
        browser.render();
        expect(container.querySelector(".fb-delete-btn").disabled).toBe(false);

        // Select two -> still enabled
        browser.setSelectedPaths(["a.md", "b.md"]);
        browser.render();
        expect(container.querySelector(".fb-delete-btn").disabled).toBe(false);

        // Clear -> disabled again
        browser.clearSelection();
        browser.render();
        expect(container.querySelector(".fb-delete-btn").disabled).toBe(true);
    });
});
