// ----------------------------------------------------------------------------
// Shared test setup for JS unit tests.
// Provides helpers to load IIFE scripts into the jsdom environment and
// set up common mocks (fetch, DOM elements, EDITOR_CONFIG).
// ----------------------------------------------------------------------------

const fs = require("fs");
const path = require("path");

const ADMIN_DIR = path.resolve(__dirname, "../../../admin");

/**
 * Load one or more JS files into the current jsdom global scope.
 * Files are evaluated in order, so dependencies must come first.
 *
 * Usage:
 *   loadScripts("editor-utils.js");
 *   loadScripts("editor-utils.js", "file-browser.js");
 */
function loadScripts(...filenames) {
    for (const filename of filenames) {
        const filepath = path.join(ADMIN_DIR, filename);
        const code = fs.readFileSync(filepath, "utf-8");
        // Use indirect eval so the code runs in global scope
        const indirectEval = eval;
        indirectEval(code);
    }
}

/**
 * Set up a minimal EDITOR_CONFIG on window before loading scripts.
 * Merges any overrides with sensible defaults.
 */
function setupEditorConfig(overrides) {
    window.EDITOR_CONFIG = Object.assign({
        apiUrl: "/admin/api.php",
        csrfToken: "test-csrf-token",
    }, overrides || {});
}

/**
 * Set up a mock fetch that returns configurable responses.
 * Returns the mock function so tests can inspect calls.
 *
 * Usage:
 *   const mockFetch = setupMockFetch({ ok: true, data: [...] });
 *   // ... run code that calls fetch ...
 *   expect(mockFetch).toHaveBeenCalledTimes(1);
 */
function setupMockFetch(defaultPayload) {
    const mockFetch = jest.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: () => Promise.resolve(Object.assign({ ok: true }, defaultPayload || {})),
    });
    global.fetch = mockFetch;
    return mockFetch;
}

/**
 * Create a minimal DOM element with an id, append it to document.body.
 * Returns the element.
 */
function createEl(tag, id) {
    const el = document.createElement(tag);
    if (id) el.id = id;
    document.body.appendChild(el);
    return el;
}

module.exports = {
    loadScripts,
    setupEditorConfig,
    setupMockFetch,
    createEl,
    ADMIN_DIR,
};
