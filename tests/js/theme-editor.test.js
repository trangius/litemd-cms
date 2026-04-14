// ----------------------------------------------------------------------------
// Unit tests for admin/theme-editor.js — the IIFE that handles theme
// browsing, design customization, and custom CSS as nested sub-tabs
// inside the Advanced page's Theme panel.
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, createEl } = require("./setup");

// ----------------------------------------------------------------------------
// Build the DOM that theme-editor.js expects: nested .theme-subtab buttons
// and #theme-panel-* containers inside a parent theme panel.
// ----------------------------------------------------------------------------
function createThemeEditorDOM() {
    createEl("div", "status-message");

    // Nested sub-tab buttons
    const themesTab = document.createElement("button");
    themesTab.className = "theme-subtab is-active";
    themesTab.setAttribute("data-subtab", "themes");
    themesTab.textContent = "Themes";
    document.body.appendChild(themesTab);

    const customizeTab = document.createElement("button");
    customizeTab.className = "theme-subtab";
    customizeTab.setAttribute("data-subtab", "customize");
    customizeTab.textContent = "Customize Theme";
    document.body.appendChild(customizeTab);

    const cssTab = document.createElement("button");
    cssTab.className = "theme-subtab";
    cssTab.setAttribute("data-subtab", "css");
    cssTab.textContent = "CSS";
    document.body.appendChild(cssTab);

    // Themes sub-panel (sidebar + preview layout)
    const themesPanel = document.createElement("div");
    themesPanel.className = "theme-subpanel";
    themesPanel.id = "theme-panel-themes";
    themesPanel.innerHTML = `
        <div class="themes-layout">
            <aside class="themes-sidebar">
                <div id="themes-list" class="themes-list"></div>
            </aside>
            <div class="themes-preview" id="themes-preview-container">
                <iframe id="themes-preview-iframe" class="themes-preview-iframe"></iframe>
            </div>
        </div>
    `;
    document.body.appendChild(themesPanel);

    // Customize sub-panel (design)
    const customizePanel = document.createElement("div");
    customizePanel.className = "theme-subpanel";
    customizePanel.id = "theme-panel-customize";
    customizePanel.hidden = true;
    customizePanel.innerHTML = `
        <span id="design-theme-name"></span>
        <div id="design-colors"></div>
        <div id="design-fonts"></div>
        <div id="design-shape"></div>
        <button id="design-save">Save Design</button>
        <button id="design-reset">Reset to Defaults</button>
    `;
    document.body.appendChild(customizePanel);

    // CSS sub-panel
    const cssPanel = document.createElement("div");
    cssPanel.className = "theme-subpanel";
    cssPanel.id = "theme-panel-css";
    cssPanel.hidden = true;
    cssPanel.innerHTML = `
        <textarea id="css-editor"></textarea>
        <button id="css-save">Save CSS</button>
        <iframe id="css-preview-iframe"></iframe>
    `;
    document.body.appendChild(cssPanel);
}

// ----------------------------------------------------------------------------
// Build a mock fetch that responds to theme, design, and CSS API calls.
// ----------------------------------------------------------------------------
function setupThemeFetch(options) {
    const opts = options || {};
    const themes = opts.themes || [
        { name: "papyrus", tokens: { primary_base: "#8b5e3c" } },
        { name: "ocean", tokens: { primary_base: "#0e7490" } },
    ];
    const active = opts.active || "papyrus";
    const css = opts.css || "body { color: red; }";
    const designDefaults = opts.designDefaults || { primary_base: "#8b5e3c" };
    const designOverrides = opts.designOverrides || {};

    global.fetch = jest.fn().mockImplementation((url) => {
        if (url.includes("action=themes-list")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, themes: themes, active: active }),
            });
        }
        if (url.includes("action=advanced-css-get")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, css: css }),
            });
        }
        if (url.includes("action=advanced-design-get")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    theme: active,
                    defaults: designDefaults,
                    overrides: designOverrides,
                    fontOptions: [],
                    googleFonts: {},
                }),
            });
        }
        if (url.includes("action=theme-preview-token")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, token: "test-token-123" }),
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
    delete window.ThemeEditor;
    jest.restoreAllMocks();
});

// ============================================================================
// Tab switching
// ============================================================================
describe("Theme editor: tab switching", () => {
    test("clicking CSS tab hides themes panel and shows CSS panel", async () => {
        setupEditorConfig();
        createThemeEditorDOM();
        setupThemeFetch();
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        document.querySelector('[data-subtab="css"]').click();
        await waitForInit();

        expect(document.getElementById("theme-panel-themes").hidden).toBe(true);
        expect(document.getElementById("theme-panel-css").hidden).toBe(false);
    });

    test("active tab gets is-active class, others lose it", async () => {
        setupEditorConfig();
        createThemeEditorDOM();
        setupThemeFetch();
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        const themesTab = document.querySelector('[data-subtab="themes"]');
        const cssTab = document.querySelector('[data-subtab="css"]');

        expect(themesTab.classList.contains("is-active")).toBe(true);
        expect(cssTab.classList.contains("is-active")).toBe(false);

        cssTab.click();
        expect(cssTab.classList.contains("is-active")).toBe(true);
        expect(themesTab.classList.contains("is-active")).toBe(false);
    });
});

// ============================================================================
// Themes list
// ============================================================================
describe("Theme editor: themes list", () => {
    test("themes are loaded and rendered as cards on init", async () => {
        setupEditorConfig();
        createThemeEditorDOM();
        setupThemeFetch({
            themes: [
                { name: "ocean", tokens: { primary_base: "#0e7490" } },
                { name: "papyrus", tokens: { primary_base: "#8b5e3c" } },
            ],
            active: "papyrus",
        });
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        const cards = document.querySelectorAll(".theme-card");
        expect(cards.length).toBe(2);

        // The active theme card should have the is-active class
        const activeCard = document.querySelector(".theme-card.is-active");
        expect(activeCard).not.toBeNull();
        expect(activeCard.querySelector(".theme-card-name").textContent).toBe("papyrus");
    });

    test("active theme shows Active badge instead of Activate button", async () => {
        setupEditorConfig();
        createThemeEditorDOM();
        setupThemeFetch({ active: "papyrus" });
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        const activeCard = document.querySelector(".theme-card.is-active");
        const badge = activeCard.querySelector(".theme-card-badge");
        expect(badge).not.toBeNull();
        expect(badge.textContent).toBe("Active");
    });
});

// ============================================================================
// CSS load
// ============================================================================
describe("Theme editor: CSS load", () => {
    test("CSS is loaded when CSS tab is first clicked", async () => {
        setupEditorConfig();
        createThemeEditorDOM();
        setupThemeFetch({ css: ".header { display: flex; }" });
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        // CSS hasn't been loaded yet (themes tab was active)
        expect(document.getElementById("css-editor").value).toBe("");

        // Click CSS tab to trigger lazy load
        document.querySelector('[data-subtab="css"]').click();
        await waitForInit();

        expect(document.getElementById("css-editor").value).toBe(".header { display: flex; }");
    });

    test("CSS is not reloaded when switching back to CSS tab", async () => {
        setupEditorConfig();
        createThemeEditorDOM();
        setupThemeFetch({ css: "body { margin: 0; }" });
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        // Click CSS tab (first time — loads)
        document.querySelector('[data-subtab="css"]').click();
        await waitForInit();

        const cssGetCalls1 = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-css-get")
        );
        expect(cssGetCalls1.length).toBe(1);

        // Switch away and back
        document.querySelector('[data-subtab="themes"]').click();
        document.querySelector('[data-subtab="css"]').click();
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
describe("Theme editor: CSS save", () => {
    test("clicking CSS save sends textarea content to API", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createThemeEditorDOM();
        setupThemeFetch();
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        // Switch to CSS tab and wait for it to load
        document.querySelector('[data-subtab="css"]').click();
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

    test("CSS save completes without error", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createThemeEditorDOM();
        setupThemeFetch();
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        // Switch to CSS tab
        document.querySelector('[data-subtab="css"]').click();
        await waitForInit();

        document.getElementById("css-save").click();
        await waitForInit();

        // Verify the POST was made
        const saveCalls = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=advanced-css-save")
        );
        expect(saveCalls.length).toBe(1);
    });

    test("CSS save error shows error status", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createThemeEditorDOM();
        setupThemeFetch();
        loadScripts("editor-utils.js", "theme-editor.js");
        window.ThemeEditor.init();
        await waitForInit();

        // Switch to CSS tab
        document.querySelector('[data-subtab="css"]').click();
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

        jest.spyOn(window, "alert").mockImplementation(() => {});
        document.getElementById("css-save").click();
        await waitForInit();

        expect(window.alert).toHaveBeenCalledWith(expect.stringContaining("Failed to save CSS"));
    });
});
