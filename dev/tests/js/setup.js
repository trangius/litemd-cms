// Shared jsdom helpers for loading scripts, building controls, and mocking API calls.

const fs = require("fs");
const path = require("path");

const ADMIN_DIR = path.resolve(__dirname, "../../../admin");

/** Evaluate admin scripts in order; pass dependencies first. */
function loadScripts(...filenames) {
    for (const filename of filenames) {
        const filepath = path.join(ADMIN_DIR, filename);
        const code = fs.readFileSync(filepath, "utf-8");
        // Use indirect eval so the code runs in global scope
        const indirectEval = eval;
        indirectEval(code);
    }
}

/** Set window.EDITOR_CONFIG with optional overrides. */
function setupEditorConfig(overrides) {
    window.EDITOR_CONFIG = Object.assign({
        apiUrl: "/admin/api.php",
        csrfToken: "test-csrf-token",
    }, overrides || {});
}

/** Mock fetch with a default payload; return the mock for call assertions. */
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
