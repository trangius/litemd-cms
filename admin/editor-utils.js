// Shared utility functions used by all admin editor pages.
// Loaded before page-specific scripts. Exposes globals on window.EditorUtils.

(function () {
    "use strict";

    const config = window.EDITOR_CONFIG || {};

    // ----------------------------------------------------------------------------
    // Escape a string for safe insertion into HTML.
    // ----------------------------------------------------------------------------
    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    // ----------------------------------------------------------------------------
    // Display a status message in the status bar, prepending to the top.
    // ----------------------------------------------------------------------------
    function setStatus(message, type) {
        const el = document.getElementById("status-message");
        if (!el) return;
        const line = document.createElement("div");
        line.textContent = message;
        if (type === "error") line.className = "status-error";
        else if (type === "ok") line.className = "status-ok";
        el.insertBefore(line, el.firstChild);
        el.scrollTop = 0;
    }

    // ----------------------------------------------------------------------------
    // Perform a GET request to the editor API. Returns parsed JSON or throws.
    // ----------------------------------------------------------------------------
    async function apiGet(params) {
        const searchParams = new URLSearchParams(params);
        const response = await fetch(config.apiUrl + "?" + searchParams.toString(), {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        });
        const payload = await response.json().catch(function () {
            return { ok: false, error: "Invalid response from server." };
        });
        if (!response.ok || !payload.ok) {
            throw new Error(payload.error || "Request failed.");
        }
        return payload;
    }

    // ----------------------------------------------------------------------------
    // Perform a POST request to the editor API. Refreshes the log after every
    // call. Returns parsed JSON or throws.
    // ----------------------------------------------------------------------------
    async function apiPost(action, body) {
        const response = await fetch(config.apiUrl + "?action=" + encodeURIComponent(action), {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
            },
            body: JSON.stringify(body || {}),
        });
        const payload = await response.json().catch(function () {
            return { ok: false, error: "Invalid response from server." };
        });
        if (typeof loadLogTail === "function") loadLogTail();
        if (!response.ok || !payload.ok) {
            throw new Error(payload.error || "Request failed.");
        }
        return payload;
    }

    // ----------------------------------------------------------------------------
    // Generic error handler — displays error message in the status bar.
    // ----------------------------------------------------------------------------
    function handleError(error) {
        const message = error && error.message ? error.message : "Unexpected error.";
        setStatus(message, "error");
    }

    // ----------------------------------------------------------------------------
    // Format file size in human-readable units.
    // ----------------------------------------------------------------------------
    function formatSize(bytes) {
        if (bytes < 1024) return bytes + " B";
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + " KB";
        return (bytes / (1024 * 1024)).toFixed(1) + " MB";
    }

    // Expose as globals
    window.EditorUtils = {
        escapeHtml: escapeHtml,
        setStatus: setStatus,
        apiGet: apiGet,
        apiPost: apiPost,
        handleError: handleError,
        formatSize: formatSize,
    };
})();
