// ----------------------------------------------------------------------------
// Unit tests for admin/advanced-editor.js — the IIFE that handles the
// advanced settings tab switching, settings load/save, and admin management.
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, createEl } = require("./setup");

// ----------------------------------------------------------------------------
// Build all DOM elements that the advanced-editor IIFE queries at init time:
// tab buttons, panels, settings form, and save buttons.
// ----------------------------------------------------------------------------
function createAdvancedEditorDOM() {
    createEl("div", "status-message");

    // Tab buttons
    const settingsTab = document.createElement("button");
    settingsTab.className = "advanced-tab is-active";
    settingsTab.setAttribute("data-tab", "settings");
    settingsTab.textContent = "Settings";
    document.body.appendChild(settingsTab);

    const adminsTab = document.createElement("button");
    adminsTab.className = "advanced-tab";
    adminsTab.setAttribute("data-tab", "admins");
    adminsTab.textContent = "Admins";
    document.body.appendChild(adminsTab);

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
        <iframe id="settings-preview-iframe"></iframe>
    `;
    document.body.appendChild(settingsPanel);

    // Admins panel
    const adminsPanel = document.createElement("div");
    adminsPanel.className = "advanced-panel";
    adminsPanel.id = "panel-admins";
    adminsPanel.hidden = true;
    adminsPanel.innerHTML = `
        <tbody id="admins-tbody"></tbody>
    `;
    document.body.appendChild(adminsPanel);
}

// ----------------------------------------------------------------------------
// Build a mock fetch that responds to advanced settings API calls.
// ----------------------------------------------------------------------------
function setupAdvancedFetch(options) {
    const opts = options || {};
    const settings = opts.settings || { site_name: "My Site", tagline: "Welcome", per_page: 10 };

    global.fetch = jest.fn().mockImplementation((url) => {
        if (url.includes("action=advanced-settings-get")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, settings: settings }),
            });
        }
        if (url.includes("action=admins-list")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, admins: [] }),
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
    localStorage.clear();
    delete window.EditorUtils;
    delete window.EDITOR_CONFIG;
    jest.restoreAllMocks();
});

// ============================================================================
// Tab switching
// ============================================================================
describe("Advanced editor: tab switching", () => {
    test("clicking admins tab hides settings panel and shows admins panel", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        const adminsTab = document.querySelector('[data-tab="admins"]');
        adminsTab.click();
        await waitForInit();

        const settingsPanel = document.getElementById("panel-settings");
        const adminsPanel = document.getElementById("panel-admins");

        expect(settingsPanel.hidden).toBe(true);
        expect(adminsPanel.hidden).toBe(false);
    });

    test("clicking settings tab shows settings panel and hides admins panel", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        // First switch to admins
        document.querySelector('[data-tab="admins"]').click();
        await waitForInit();

        // Then switch back to settings
        document.querySelector('[data-tab="settings"]').click();
        await waitForInit();

        expect(document.getElementById("panel-settings").hidden).toBe(false);
        expect(document.getElementById("panel-admins").hidden).toBe(true);
    });

    test("active tab gets is-active class, others lose it", async () => {
        setupEditorConfig();
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        const settingsTab = document.querySelector('[data-tab="settings"]');
        const adminsTab = document.querySelector('[data-tab="admins"]');

        // Initially settings is active
        expect(settingsTab.classList.contains("is-active")).toBe(true);
        expect(adminsTab.classList.contains("is-active")).toBe(false);

        // Click admins tab
        adminsTab.click();
        expect(adminsTab.classList.contains("is-active")).toBe(true);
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

        jest.spyOn(window, "alert").mockImplementation(() => {});
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        expect(window.alert).toHaveBeenCalledWith(expect.stringContaining("Failed to load settings"));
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

    test("successful save completes without error", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createAdvancedEditorDOM();
        setupAdvancedFetch();
        loadScripts("editor-utils.js", "advanced-editor.js");
        await waitForInit();

        document.getElementById("settings-save").click();
        await waitForInit();

        // Verify the POST was made (no error thrown)
        const saveCalls = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-settings-save")
        );
        expect(saveCalls.length).toBe(1);
    });
});
