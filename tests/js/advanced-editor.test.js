// ----------------------------------------------------------------------------
// Unit tests for admin/advanced-editor.js — the IIFE that handles the
// advanced settings tab switching, settings load/save, and CSS load/save.
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, createEl } = require("./setup");

// ----------------------------------------------------------------------------
// Build all DOM elements that the advanced-editor IIFE queries at init time:
// tab buttons, panels, settings form, CSS editor textarea, and save buttons.
// ----------------------------------------------------------------------------
function createAdvancedEditorDOM() {
    createEl("div", "status-message");

    // Tab buttons
    const settingsTab = document.createElement("button");
    settingsTab.className = "advanced-tab is-active";
    settingsTab.setAttribute("data-tab", "settings");
    settingsTab.textContent = "Settings";
    document.body.appendChild(settingsTab);

    const cssTab = document.createElement("button");
    cssTab.className = "advanced-tab";
    cssTab.setAttribute("data-tab", "css");
    cssTab.textContent = "CSS";
    document.body.appendChild(cssTab);

    // Settings panel with form
    const settingsPanel = document.createElement("div");
    settingsPanel.className = "advanced-panel";
    settingsPanel.id = "panel-settings";
    settingsPanel.innerHTML = `
        <form id="settings-form">
            <input data-key="site_name" value="">
            <input data-key="tagline" value="">
            <input data-key="per_page" type="number" value="">
        </form>
        <button id="settings-save">Save Settings</button>
    `;
    document.body.appendChild(settingsPanel);

    // CSS panel
    const cssPanel = document.createElement("div");
    cssPanel.className = "advanced-panel";
    cssPanel.id = "panel-css";
    cssPanel.hidden = true;
    cssPanel.innerHTML = `
        <textarea id="css-editor"></textarea>
        <button id="css-save">Save CSS</button>
    `;
    document.body.appendChild(cssPanel);
}

// ----------------------------------------------------------------------------
// Build a mock fetch that responds to advanced settings and CSS API calls.
// ----------------------------------------------------------------------------
function setupAdvancedFetch(options) {
    const opts = options || {};
    const settings = opts.settings || { site_name: "My Site", tagline: "Welcome", per_page: 10 };
    const css = opts.css || "body { color: red; }";

    global.fetch = jest.fn().mockImplementation((url) => {
        if (url.includes("action=advanced-settings-get")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, settings: settings }),
            });
        }
        if (url.includes("action=advanced-css-get")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, css: css }),
            });
        }
        // Default: POST actions succeed
        return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
    });
}

// Helper: wait for the IIFE's init() to finish async API calls
function waitForInit() {
    return new Promise((resolve) => setTimeout(resolve, 50));
}

beforeEach(() => {
    document.body.innerHTML = "";
    delete window.EditorUtils;
    delete window.EDITOR_CONFIG;
    jest.restoreAllMocks();
});

// ============================================================================
// Tab switching
// ============================================================================
describe("Advanced editor: tab switching", () => {
    test("clicking CSS tab hides settings panel and shows CSS panel", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        const cssTab = document.querySelector('[data-tab="css"]');
        cssTab.click();
        await waitForInit();

        const settingsPanel = document.getElementById("panel-settings");
        const cssPanel = document.getElementById("panel-css");

        expect(settingsPanel.hidden).toBe(true);
        expect(cssPanel.hidden).toBe(false);
    });

    test("clicking settings tab shows settings panel and hides CSS panel", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // First switch to CSS
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        // Then switch back to settings
        document.querySelector('[data-tab="settings"]').click();
        await waitForInit();

        expect(document.getElementById("panel-settings").hidden).toBe(false);
        expect(document.getElementById("panel-css").hidden).toBe(true);
    });

    test("active tab gets is-active class, others lose it", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        const settingsTab = document.querySelector('[data-tab="settings"]');
        const cssTab = document.querySelector('[data-tab="css"]');

        // Initially settings is active
        expect(settingsTab.classList.contains("is-active")).toBe(true);
        expect(cssTab.classList.contains("is-active")).toBe(false);

        // Click CSS tab
        cssTab.click();
        expect(cssTab.classList.contains("is-active")).toBe(true);
        expect(settingsTab.classList.contains("is-active")).toBe(false);
    });
});

// ============================================================================
// Settings load
// ============================================================================
describe("Advanced editor: settings load", () => {
    test("settings are loaded and populated into form fields on init", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch({
            settings: { site_name: "Test Site", tagline: "Hello World", per_page: 25 },
        });
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        expect(document.querySelector('[data-key="site_name"]').value).toBe("Test Site");
        expect(document.querySelector('[data-key="tagline"]').value).toBe("Hello World");
        expect(document.querySelector('[data-key="per_page"]').value).toBe("25");
    });

    test("empty settings leave form fields at their defaults", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch({ settings: {} });
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // Fields should remain empty (their initial DOM value)
        expect(document.querySelector('[data-key="site_name"]').value).toBe("");
        expect(document.querySelector('[data-key="tagline"]').value).toBe("");
    });

    test("settings load error shows status message", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();

        global.fetch = jest.fn().mockImplementation(() => {
            return Promise.resolve({
                ok: false, status: 500,
                json: () => Promise.resolve({ ok: false, error: "DB error" }),
            });
        });

        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        const statusEl = document.getElementById("status-message");
        expect(statusEl.textContent).toContain("Failed to load settings");
    });
});

// ============================================================================
// Settings save
// ============================================================================
describe("Advanced editor: settings save", () => {
    test("clicking save sends form values to API", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // Populate form fields
        document.querySelector('[data-key="site_name"]').value = "New Name";
        document.querySelector('[data-key="tagline"]').value = "New Tag";
        document.querySelector('[data-key="per_page"]').value = "15";

        // Click save
        document.getElementById("settings-save").click();
        await waitForInit();

        // Find the POST call for settings save
        const saveCalls = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-settings-save")
        );
        expect(saveCalls.length).toBe(1);

        const body = JSON.parse(saveCalls[0][1].body);
        expect(body.settings.site_name).toBe("New Name");
        expect(body.settings.tagline).toBe("New Tag");
        // Number fields are parsed as integers
        expect(body.settings.per_page).toBe(15);
    });

    test("successful save shows status message", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        document.getElementById("settings-save").click();
        await waitForInit();

        const statusEl = document.getElementById("status-message");
        expect(statusEl.textContent).toContain("Settings saved");
    });
});

// ============================================================================
// CSS load
// ============================================================================
describe("Advanced editor: CSS load", () => {
    test("CSS is loaded when CSS tab is first clicked", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch({ css: ".header { display: flex; }" });
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // CSS hasn't been loaded yet (only settings tab was active)
        expect(document.getElementById("css-editor").value).toBe("");

        // Click CSS tab to trigger lazy load
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        expect(document.getElementById("css-editor").value).toBe(".header { display: flex; }");
    });

    test("CSS is not reloaded when switching back to CSS tab", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch({ css: "body { margin: 0; }" });
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // Click CSS tab (first time — loads)
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        const cssGetCalls1 = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-css-get")
        );
        expect(cssGetCalls1.length).toBe(1);

        // Switch away and back
        document.querySelector('[data-tab="settings"]').click();
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        // Should not have made another css-get call
        const cssGetCalls2 = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-css-get")
        );
        expect(cssGetCalls2.length).toBe(1);
    });
});

// ============================================================================
// CSS save
// ============================================================================
describe("Advanced editor: CSS save", () => {
    test("clicking CSS save sends textarea content to API", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // Switch to CSS tab and wait for it to load
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        // Modify CSS content
        document.getElementById("css-editor").value = "h1 { color: blue; }";

        // Click save
        document.getElementById("css-save").click();
        await waitForInit();

        // Find the POST call for CSS save
        const saveCalls = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-css-save")
        );
        expect(saveCalls.length).toBe(1);

        const body = JSON.parse(saveCalls[0][1].body);
        expect(body.css).toBe("h1 { color: blue; }");
    });

    test("CSS save success shows status message", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // Switch to CSS tab
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        document.getElementById("css-save").click();
        await waitForInit();

        const statusEl = document.getElementById("status-message");
        expect(statusEl.textContent).toContain("Custom CSS saved");
    });

    test("CSS save error shows error status", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // Switch to CSS tab
        document.querySelector('[data-tab="css"]').click();
        await waitForInit();

        // Override fetch to fail on save
        const originalFetch = global.fetch;
        global.fetch = jest.fn().mockImplementation((url) => {
            if (url.includes("action=advanced-css-save")) {
                return Promise.resolve({
                    ok: false, status: 500,
                    json: () => Promise.resolve({ ok: false, error: "Write failed" }),
                });
            }
            return originalFetch(url);
        });

        document.getElementById("css-save").click();
        await waitForInit();

        const statusEl = document.getElementById("status-message");
        expect(statusEl.textContent).toContain("Failed to save CSS");
    });
});
