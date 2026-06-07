// ----------------------------------------------------------------------------
// Unit tests for admin/editor-utils.js (window.EditorUtils).
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, setupMockFetch, createEl } = require("./setup");

beforeEach(() => {
    // Reset DOM
    document.body.innerHTML = "";
    // Clean up globals that the IIFE sets
    delete window.EditorUtils;
    delete window.EDITOR_CONFIG;
});

// ============================================================================
// escapeHtml
// ============================================================================
describe("EditorUtils.escapeHtml", () => {
    beforeEach(() => {
        setupEditorConfig();
        loadScripts("editor-utils.js");
    });

    test("escapes HTML special characters", () => {
        expect(window.EditorUtils.escapeHtml('<script>alert("xss")</script>')).toBe(
            "&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;"
        );
    });

    test("escapes ampersands", () => {
        expect(window.EditorUtils.escapeHtml("a & b")).toBe("a &amp; b");
    });

    test("escapes single quotes", () => {
        expect(window.EditorUtils.escapeHtml("it's")).toBe("it&#039;s");
    });

    test("handles empty string", () => {
        expect(window.EditorUtils.escapeHtml("")).toBe("");
    });

    test("coerces non-string values", () => {
        expect(window.EditorUtils.escapeHtml(42)).toBe("42");
        expect(window.EditorUtils.escapeHtml(null)).toBe("null");
        expect(window.EditorUtils.escapeHtml(undefined)).toBe("undefined");
    });
});

// ============================================================================
// formatSize
// ============================================================================
describe("EditorUtils.formatSize", () => {
    beforeEach(() => {
        setupEditorConfig();
        loadScripts("editor-utils.js");
    });

    test("formats bytes", () => {
        expect(window.EditorUtils.formatSize(500)).toBe("500 B");
    });

    test("formats kilobytes", () => {
        expect(window.EditorUtils.formatSize(2048)).toBe("2.0 KB");
    });

    test("formats megabytes", () => {
        expect(window.EditorUtils.formatSize(1572864)).toBe("1.5 MB");
    });

    test("formats zero bytes", () => {
        expect(window.EditorUtils.formatSize(0)).toBe("0 B");
    });
});

// ============================================================================
// handleError
// ============================================================================
describe("EditorUtils.handleError", () => {
    beforeEach(() => {
        setupEditorConfig();
        loadScripts("editor-utils.js");
        jest.spyOn(window, "alert").mockImplementation(() => {});
    });

    test("shows alert with error message", () => {
        window.EditorUtils.handleError(new Error("Something broke."));
        expect(window.alert).toHaveBeenCalledWith("Something broke.");
    });

    test("shows fallback message when error has no message", () => {
        window.EditorUtils.handleError({});
        expect(window.alert).toHaveBeenCalledWith("Unexpected error.");
    });

    test("does not throw when called with null", () => {
        expect(() => window.EditorUtils.handleError(null)).not.toThrow();
    });
});

// ============================================================================
// apiGet
// ============================================================================
describe("EditorUtils.apiGet", () => {
    beforeEach(() => {
        setupEditorConfig({ apiUrl: "/api" });
        loadScripts("editor-utils.js");
    });

    test("calls fetch with correct URL and params", async () => {
        const mockFetch = setupMockFetch({ items: [1, 2] });
        const result = await window.EditorUtils.apiGet({ action: "list", page: "1" });
        expect(mockFetch).toHaveBeenCalledTimes(1);
        const url = mockFetch.mock.calls[0][0];
        expect(url).toContain("/api?");
        expect(url).toContain("action=list");
        expect(url).toContain("page=1");
        expect(result.items).toEqual([1, 2]);
    });

    test("throws on non-ok response", async () => {
        setupMockFetch();
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 500,
            json: () => Promise.resolve({ ok: false, error: "Server error" }),
        });
        await expect(window.EditorUtils.apiGet({ action: "fail" }))
            .rejects.toThrow("Server error");
    });

    test("throws on payload.ok=false", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: () => Promise.resolve({ ok: false, error: "Bad request" }),
        });
        await expect(window.EditorUtils.apiGet({ action: "bad" }))
            .rejects.toThrow("Bad request");
    });
});

// ============================================================================
// apiPost
// ============================================================================
describe("EditorUtils.apiPost", () => {
    beforeEach(() => {
        setupEditorConfig({ apiUrl: "/api" });
        // apiPost calls loadLogTail after each request
        loadScripts("editor-utils.js");
    });

    test("sends JSON POST with correct headers", async () => {
        const mockFetch = setupMockFetch({ saved: true });
        const result = await window.EditorUtils.apiPost("save", { content: "hello" });
        expect(mockFetch).toHaveBeenCalledTimes(1);
        const [url, opts] = mockFetch.mock.calls[0];
        expect(url).toBe("/api?action=save");
        expect(opts.method).toBe("POST");
        expect(opts.headers["Content-Type"]).toBe("application/json");
        expect(JSON.parse(opts.body)).toEqual({ content: "hello" });
        expect(result.saved).toBe(true);
    });

    test("throws on server error", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 400,
            json: () => Promise.resolve({ ok: false, error: "Validation failed" }),
        });
        await expect(window.EditorUtils.apiPost("save", {}))
            .rejects.toThrow("Validation failed");
    });
});

// ============================================================================
// deleteMediaWithCheck
// ============================================================================
describe("EditorUtils.deleteMediaWithCheck", () => {
    beforeEach(() => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createEl("div", "status-message");
        loadScripts("editor-utils.js");
        // Suppress confirm/alert dialogs
        window.confirm = jest.fn().mockReturnValue(true);
        window.alert = jest.fn();
    });

    test("deletes files that pass the reference check", async () => {
        // All checks pass, all deletes succeed
        global.fetch = jest.fn().mockResolvedValue({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
        const deleted = await window.EditorUtils.deleteMediaWithCheck(
            "images", "image", ["a.jpg", "b.jpg"], []
        );
        expect(deleted).toEqual({ files: ["a.jpg", "b.jpg"], folders: [] });
        // 2 checks + 2 deletes = 4 fetch calls
        expect(global.fetch).toHaveBeenCalledTimes(4);
    });

    test("blocks files that are referenced and deletes the rest", async () => {
        let callCount = 0;
        global.fetch = jest.fn().mockImplementation((url) => {
            callCount++;
            // First call: check for a.jpg — blocked
            if (callCount === 1) {
                return Promise.resolve({
                    ok: false, status: 400,
                    json: () => Promise.resolve({ ok: false, error: "a.jpg is used in: index.md" }),
                });
            }
            // All other calls succeed
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true }),
            });
        });

        const deleted = await window.EditorUtils.deleteMediaWithCheck(
            "images", "image", ["a.jpg", "b.jpg"], []
        );
        expect(deleted).toEqual({ files: ["b.jpg"], folders: [] });
        expect(window.alert).toHaveBeenCalledWith(
            expect.stringContaining("a.jpg")
        );
    });

    test("returns nothing deleted when user cancels confirmation", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
        window.confirm = jest.fn().mockReturnValue(false);

        const deleted = await window.EditorUtils.deleteMediaWithCheck(
            "files", "file", ["doc.pdf"], []
        );
        expect(deleted).toEqual({ files: [], folders: [] });
    });

    test("returns nothing deleted for empty paths", async () => {
        const deleted = await window.EditorUtils.deleteMediaWithCheck(
            "images", "image", [], []
        );
        expect(deleted).toEqual({ files: [], folders: [] });
    });

    test("confirmation message includes individual filename for single file", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
        window.confirm = jest.fn().mockReturnValue(true);

        await window.EditorUtils.deleteMediaWithCheck(
            "images", "image", ["photos/hero.jpg"], []
        );

        // Confirm was called with a message containing the filename
        expect(window.confirm).toHaveBeenCalledWith(
            expect.stringContaining("hero.jpg")
        );
    });

    test("confirmation message lists all filenames for multiple files", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
        window.confirm = jest.fn().mockReturnValue(true);

        await window.EditorUtils.deleteMediaWithCheck(
            "images", "image", ["a.jpg", "b.png", "c.gif"], []
        );

        // Confirm message should contain all three filenames
        const confirmMsg = window.confirm.mock.calls[0][0];
        expect(confirmMsg).toContain("a.jpg");
        expect(confirmMsg).toContain("b.png");
        expect(confirmMsg).toContain("c.gif");
        // Should mention the count
        expect(confirmMsg).toContain("3");
    });
});

// ============================================================================
// apiPost CSRF retry logic
// ============================================================================
describe("EditorUtils.apiPost CSRF retry", () => {
    beforeEach(() => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "old-token" });
        createEl("div", "status-message");
        loadScripts("editor-utils.js");
    });

    test("retries with fresh token when server returns 403 with csrf error", async () => {
        let callCount = 0;
        global.fetch = jest.fn().mockImplementation((url) => {
            callCount++;
            // First call: POST that fails with CSRF error
            if (callCount === 1) {
                return Promise.resolve({
                    ok: false, status: 403,
                    json: () => Promise.resolve({ ok: false, error: "Invalid CSRF token." }),
                });
            }
            // Second call: csrf-refresh returns new token
            if (callCount === 2 && url.includes("csrf-refresh")) {
                return Promise.resolve({
                    ok: true, status: 200,
                    json: () => Promise.resolve({ ok: true, csrf: "new-token-123" }),
                });
            }
            // Third call: retried POST succeeds
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, saved: true }),
            });
        });

        const result = await window.EditorUtils.apiPost("save", { content: "hi", csrf: "old-token" });
        expect(result.saved).toBe(true);

        // Should have made 3 fetch calls: original POST, csrf-refresh, retried POST
        expect(global.fetch).toHaveBeenCalledTimes(3);

        // The retried POST should use the new token
        const retriedBody = JSON.parse(global.fetch.mock.calls[2][1].body);
        expect(retriedBody.csrf).toBe("new-token-123");
    });

    test("updates shared EDITOR_CONFIG.csrfToken after refresh", async () => {
        let callCount = 0;
        global.fetch = jest.fn().mockImplementation((url) => {
            callCount++;
            if (callCount === 1) {
                return Promise.resolve({
                    ok: false, status: 403,
                    json: () => Promise.resolve({ ok: false, error: "CSRF mismatch" }),
                });
            }
            if (callCount === 2 && url.includes("csrf-refresh")) {
                return Promise.resolve({
                    ok: true, status: 200,
                    json: () => Promise.resolve({ ok: true, csrf: "refreshed-token" }),
                });
            }
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true }),
            });
        });

        await window.EditorUtils.apiPost("save", { csrf: "old-token" });

        // The shared config should now have the refreshed token
        expect(window.EDITOR_CONFIG.csrfToken).toBe("refreshed-token");
    });

    test("throws friendly message when retry also fails with CSRF error", async () => {
        // Both the original and retried POST fail with CSRF error
        global.fetch = jest.fn().mockImplementation((url) => {
            if (url.includes("csrf-refresh")) {
                return Promise.resolve({
                    ok: true, status: 200,
                    json: () => Promise.resolve({ ok: true, csrf: "new-token" }),
                });
            }
            return Promise.resolve({
                ok: false, status: 403,
                json: () => Promise.resolve({ ok: false, error: "Invalid CSRF token" }),
            });
        });

        await expect(
            window.EditorUtils.apiPost("save", { csrf: "old" })
        ).rejects.toThrow(/session expired/i);
    });

    test("does not retry for non-CSRF 403 errors", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false, status: 403,
            json: () => Promise.resolve({ ok: false, error: "Access denied." }),
        });

        await expect(
            window.EditorUtils.apiPost("save", {})
        ).rejects.toThrow("Access denied.");

        // Only one call — no csrf-refresh attempt
        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    test("does not retry for non-403 errors", async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false, status: 500,
            json: () => Promise.resolve({ ok: false, error: "Server error" }),
        });

        await expect(
            window.EditorUtils.apiPost("save", {})
        ).rejects.toThrow("Server error");

        expect(global.fetch).toHaveBeenCalledTimes(1);
    });
});

// ============================================================================
// formatSize edge cases
// ============================================================================
describe("EditorUtils.formatSize edge cases", () => {
    beforeEach(() => {
        setupEditorConfig();
        loadScripts("editor-utils.js");
    });

    test("formats exactly 1024 bytes as 1.0 KB", () => {
        expect(window.EditorUtils.formatSize(1024)).toBe("1.0 KB");
    });

    test("formats exactly 1 MB (1048576 bytes)", () => {
        expect(window.EditorUtils.formatSize(1048576)).toBe("1.0 MB");
    });

    test("formats 1023 bytes as bytes (not KB)", () => {
        expect(window.EditorUtils.formatSize(1023)).toBe("1023 B");
    });

    test("formats just below 1 MB as KB", () => {
        // 1048575 bytes = 1 byte less than 1 MB
        expect(window.EditorUtils.formatSize(1048575)).toBe("1024.0 KB");
    });

    test("formats large MB values", () => {
        // 10 MB
        expect(window.EditorUtils.formatSize(10485760)).toBe("10.0 MB");
    });
});

// ============================================================================
// Logout button (initUserMenu) — verifies POST + CSRF token to defeat the
// <img src="...?action=logout"> CSRF logout attack.
// ============================================================================
describe("EditorUtils logout button", () => {
    beforeEach(() => {
        setupEditorConfig({ apiUrl: "/admin/api.php", csrfToken: "logout-csrf-123" });
        // initUserMenu() bails unless toggle + dropdown both exist
        createEl("button", "user-menu-toggle");
        createEl("div", "user-menu-dropdown");
        createEl("button", "user-menu-logout");
        // jsdom throws when you assign to window.location.href; stub it so the
        // .finally() handler that navigates to the login page is harmless.
        Object.defineProperty(window, "location", {
            configurable: true,
            value: { href: "" },
        });
        loadScripts("editor-utils.js");
    });

    test("clicking logout sends POST with csrf in JSON body", async () => {
        const mockFetch = setupMockFetch();
        document.getElementById("user-menu-logout").click();
        // Wait one microtask tick so the fetch promise's finally handler resolves
        await Promise.resolve();

        expect(mockFetch).toHaveBeenCalledTimes(1);
        const [url, opts] = mockFetch.mock.calls[0];
        expect(url).toBe("/admin/api.php?action=logout");
        expect(opts.method).toBe("POST");
        expect(opts.headers["Content-Type"]).toBe("application/json");
        expect(JSON.parse(opts.body)).toEqual({ csrf: "logout-csrf-123" });
    });

    test("clicking logout navigates to the login page after the request resolves", async () => {
        setupMockFetch();
        document.getElementById("user-menu-logout").click();
        // Two microtask ticks: one for fetch resolving, one for finally()
        await Promise.resolve();
        await Promise.resolve();
        expect(window.location.href).toBe("login");
    });
});
