// Display saved versions and trash, delegating document updates to its owner.
window.PageEditor = window.PageEditor || {};
window.PageEditor.createHistory = function (options) {
    "use strict";
    const {
        config, getCurrentPath, applyRestoredContent, previewCurrent,
        refreshFileList,
    } = options;
    const { apiGet, apiPost, escapeHtml, formatSize, handleError } = EditorUtils;
    let historyOverlay = null;
    let trashOverlay = null;
    const historyState = { versions: [], selectedIdx: null, viewMode: "markdown", cachedContent: "" };
    // Create the history modal DOM (once, reused across calls).
    function ensureHistoryModal() {
        if (historyOverlay) return;

        // Use the shared modal header and close handling.
        historyOverlay = EditorUtils.createModalOverlay({
            modalClass: "history-modal",
            title: "Versions",
            onClose: closeHistory,
            bodyHtml:
                '<div class="history-list"></div>' +
                '<div class="history-view-toggle" hidden>' +
                    '<button type="button" data-view="markdown" class="active">Markdown</button>' +
                    '<button type="button" data-view="rendered">Rendered</button>' +
                '</div>' +
                '<div class="history-content-wrap" hidden>' +
                    '<pre class="history-content"></pre>' +
                    '<iframe class="history-preview-frame" hidden></iframe>' +
                '</div>' +
                '<div class="history-actions">' +
                    '<button type="button" class="create-modal-btn" data-action="close">Close</button>' +
                    '<button type="button" class="create-modal-btn create-modal-btn-primary history-restore-btn" disabled>Restore</button>' +
                '</div>',
        });

        historyOverlay.querySelector('[data-action="close"]').addEventListener("click", closeHistory);

        // Delegate clicks on version items in the list
        historyOverlay.querySelector(".history-list").addEventListener("click", function (e) {
            const item = e.target.closest(".history-item");
            if (!item) return;
            const idx = parseInt(item.getAttribute("data-idx"), 10);
            if (!isNaN(idx)) viewHistoryVersion(idx);
        });

        // Restore button
        historyOverlay.querySelector(".history-restore-btn").addEventListener("click", function () {
            restoreHistoryVersion();
        });

        // View mode toggle (Markdown / Rendered)
        historyOverlay.querySelector(".history-view-toggle").addEventListener("click", function (e) {
            const btn = e.target.closest("button[data-view]");
            if (!btn) return;
            const mode = btn.getAttribute("data-view");
            if (mode === historyState.viewMode) return;
            setHistoryViewMode(mode);
        });
    }

    // Close the history modal and reset selection state.
    function closeHistory() {
        if (historyOverlay) historyOverlay.hidden = true;
        historyState.versions = [];
        historyState.selectedIdx = null;
        historyState.cachedContent = "";
    }

    // Switch history between Markdown and rendered preview; fetch rendering when needed.
    function setHistoryViewMode(mode) {
        historyState.viewMode = mode;

        // Update toggle button active states
        const toggleBtns = historyOverlay.querySelectorAll(".history-view-toggle button");
        for (let i = 0; i < toggleBtns.length; i++) {
            toggleBtns[i].classList.toggle("active", toggleBtns[i].getAttribute("data-view") === mode);
        }

        const contentEl = historyOverlay.querySelector(".history-content");
        const iframeEl = historyOverlay.querySelector(".history-preview-frame");

        if (mode === "markdown") {
            contentEl.hidden = false;
            iframeEl.hidden = true;
        } else {
            contentEl.hidden = true;
            iframeEl.hidden = false;
            renderHistoryPreview(historyState.cachedContent);
        }
    }

    // Render history with the main preview's HTML wrapper.
    function renderHistoryPreview(markdownContent) {
        const iframeEl = historyOverlay.querySelector(".history-preview-frame");
        iframeEl.srcdoc = "";

        apiPost("preview", { content: markdownContent }).then(function (response) {
            const doc = [
                "<!DOCTYPE html>",
                "<html lang=\"en\">",
                "<head>",
                "<meta charset=\"UTF-8\">",
                "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">",
                "<base href=\"" + escapeHtml(config.previewBaseHref || "../") + "\">",
                "<link rel=\"stylesheet\" href=\"" + escapeHtml(config.previewCssHref || "../core/assets/css/styles.css") + "\">",
                "</head>",
                "<body" + (config.previewDarkMode ? " class=\"theme-dark\"" : "") + ">",
                "<main class=\"main-content\">",
                response.html || "",
                "</main>",
                "</body>",
                "</html>",
            ].join("");
            iframeEl.srcdoc = doc;
        }).catch(function () {
            iframeEl.srcdoc = "<p style='padding:1rem;color:#666'>Could not render preview.</p>";
        });
    }

    // Open the current file's version list, newest first.
    async function openHistory() {
        if (!getCurrentPath()) return;
        ensureHistoryModal();

        historyState.selectedIdx = null;
        const restoreBtn = historyOverlay.querySelector(".history-restore-btn");
        restoreBtn.disabled = true;

        // Update title
        historyOverlay.querySelector(".modal-title").textContent = "Versions \u2014 " + getCurrentPath();

        // Reset view mode to markdown and hide content until a version is selected
        historyState.viewMode = "markdown";
        historyState.cachedContent = "";
        const toggleBtns = historyOverlay.querySelectorAll(".history-view-toggle button");
        for (let i = 0; i < toggleBtns.length; i++) {
            toggleBtns[i].classList.toggle("active", toggleBtns[i].getAttribute("data-view") === "markdown");
        }
        historyOverlay.querySelector(".history-view-toggle").hidden = true;
        const contentWrap = historyOverlay.querySelector(".history-content-wrap");
        contentWrap.hidden = true;

        // Show modal with loading state
        const listEl = historyOverlay.querySelector(".history-list");
        listEl.innerHTML = '<div class="history-empty">Loading\u2026</div>';
        historyOverlay.hidden = false;

        // Fetch versions from API
        try {
            const response = await apiGet({ action: "history-list", path: getCurrentPath() });
            historyState.versions = response.versions || [];
        } catch (err) {
            listEl.innerHTML = '<div class="history-empty">Could not load history.</div>';
            return;
        }

        // Render the list
        if (historyState.versions.length === 0) {
            listEl.innerHTML = '<div class="history-empty">No previous versions found.</div>';
            return;
        }

        // Show the current version first, with event and publish-state tags.
        let html = "";
        for (let i = 0; i < historyState.versions.length; i++) {
            const v = historyState.versions[i];
            let eventTag = "";
            let publishTag = "";
            if (v.current) {
                eventTag = '<span class="history-item-tag history-item-tag--current">current</span>';
                publishTag = v.published
                    ? '<span class="history-item-tag history-item-tag--publish"'
                        + (v.message ? ' title="' + escapeHtml(v.message) + '"' : "") + '>★ Published</span>'
                    : '<span class="history-item-tag history-item-tag--draft">not published yet</span>';
            } else if (v.event === "publish") {
                publishTag = '<span class="history-item-tag history-item-tag--publish"'
                    + (v.message ? ' title="' + escapeHtml(v.message) + '"' : "") + '>★ Published</span>';
            } else if (v.event === "delete") {
                eventTag = '<span class="history-item-tag">deleted</span>';
            } else if (v.event === "rollback") {
                eventTag = '<span class="history-item-tag">before restore</span>';
            } else if (v.event === "restore") {
                eventTag = '<span class="history-item-tag">restored</span>';
            }
            html += '<div class="history-item" data-idx="' + i + '">'
                + '<span class="history-item-date">' + escapeHtml(v.date) + '</span>'
                + '<span class="history-item-col">' + eventTag + '</span>'
                + '<span class="history-item-col">' + publishTag + '</span>'
                + '<span class="history-item-size">' + formatSize(v.size) + '</span>'
                + '</div>';
        }
        listEl.innerHTML = html;
    }

    // Load a history version and highlight it in the read-only viewer.
    async function viewHistoryVersion(idx) {
        const version = historyState.versions[idx];
        if (!version) return;
        historyState.selectedIdx = idx;

        // Highlight the active item
        const items = historyOverlay.querySelectorAll(".history-item");
        for (let i = 0; i < items.length; i++) {
            items[i].classList.toggle("active", items[i].getAttribute("data-idx") === String(idx));
        }

        // Allow restoring older versions and show the view toggle.
        historyOverlay.querySelector(".history-restore-btn").disabled = !!version.current;
        historyOverlay.querySelector(".history-view-toggle").hidden = false;

        // Show content area with loading text
        const contentWrap = historyOverlay.querySelector(".history-content-wrap");
        const contentEl = historyOverlay.querySelector(".history-content");
        const iframeEl = historyOverlay.querySelector(".history-preview-frame");
        contentEl.textContent = "Loading\u2026";
        contentEl.hidden = false;
        iframeEl.hidden = true;
        contentWrap.hidden = false;

        // Load an unstored current version from staging; load stored versions by blob hash.
        try {
            const response = version.event === "current"
                ? await apiGet({ action: "get", path: getCurrentPath() })
                : await apiGet({ action: "history-get", hash: version.hash });
            historyState.cachedContent = response.content || "";
            contentEl.textContent = historyState.cachedContent || "(empty file)";

            // If currently in rendered mode, trigger the render
            if (historyState.viewMode === "rendered") {
                setHistoryViewMode("rendered");
            }
        } catch (err) {
            historyState.cachedContent = "";
            contentEl.textContent = "Could not load this version.";
        }
    }

    // Restore a stored version after recording the current file.
    async function restoreHistoryVersion() {
        const version = historyState.selectedIdx !== null ? historyState.versions[historyState.selectedIdx] : null;
        // The current version cannot be restored onto itself
        if (!getCurrentPath() || !version || version.current) return;

        const confirmed = window.confirm(
            "Restore this version?\n\n" +
            "Your current version will be saved to history first, so nothing is lost."
        );
        if (!confirmed) return;

        try {
            const response = await apiPost("history-restore", {
                path: getCurrentPath(),
                hash: version.hash,
                csrf: config.csrfToken || "",
            });

            // Update the tab's save baseline to match the restored staging content.
            applyRestoredContent(response);
            await previewCurrent();
            loadLogTail();
            closeHistory();
        } catch (err) {
            handleError(err);
        }
    }

    // Open the trash modal and load the deleted-file list from the API.
    async function openTrash() {
        if (!trashOverlay) {
            trashOverlay = EditorUtils.createModalOverlay({
                modalClass: "trash-modal",
                title: "Deleted files",
                onClose: function () { trashOverlay.hidden = true; },
                bodyHtml:
                    '<div class="trash-list"></div>' +
                    '<div class="create-modal-actions">' +
                        '<button type="button" class="create-modal-btn" data-action="close">Close</button>' +
                    '</div>',
            });
            trashOverlay.querySelector('[data-action="close"]').addEventListener("click", function () {
                trashOverlay.hidden = true;
            });

            // Delegated restore-button handler for the whole list
            trashOverlay.querySelector(".trash-list").addEventListener("click", function (e) {
                const btn = e.target.closest(".trash-restore-btn");
                if (!btn) return;
                const item = btn.closest(".trash-item");
                restoreDeletedFile(item.dataset.path, item.dataset.hash, btn).catch(handleError);
            });
        }

        const listEl = trashOverlay.querySelector(".trash-list");
        listEl.innerHTML = '<div class="history-empty">Loading…</div>';
        trashOverlay.hidden = false;

        let deleted;
        try {
            const response = await EditorUtils.apiGet({ action: "deleted-list" });
            deleted = response.deleted || [];
        } catch (err) {
            listEl.innerHTML = '<div class="history-empty">Could not load deleted files.</div>';
            return;
        }

        if (deleted.length === 0) {
            listEl.innerHTML = '<div class="history-empty">No deleted files — the trash is empty.</div>';
            return;
        }

        let html = "";
        for (let i = 0; i < deleted.length; i++) {
            const d = deleted[i];
            html += '<div class="trash-item" data-path="' + escapeHtml(d.path) + '" data-hash="' + escapeHtml(d.hash) + '">'
                + '<span class="trash-item-path">' + escapeHtml(d.path) + '</span>'
                + '<span class="trash-item-date">' + escapeHtml(d.date) + '</span>'
                + '<span class="trash-item-size">' + formatSize(d.size) + '</span>'
                + '<button type="button" class="trash-restore-btn">Restore</button>'
                + '</div>';
        }
        listEl.innerHTML = html;
    }

    // Restore a deleted file, remove its trash row, and refresh files.
    async function restoreDeletedFile(path, hash, btn) {
        btn.disabled = true;
        btn.textContent = "Restoring…";
        try {
            await apiPost("deleted-restore", {
                path: path,
                hash: hash,
                csrf: config.csrfToken || "",
            });
        } catch (err) {
            btn.disabled = false;
            btn.textContent = "Restore";
            throw err;
        }

        const item = btn.closest(".trash-item");
        const listEl = item.parentElement;
        item.remove();
        if (!listEl.querySelector(".trash-item")) {
            listEl.innerHTML = '<div class="history-empty">No deleted files — the trash is empty.</div>';
        }
        loadLogTail();
        refreshFileList().catch(handleError);
    }

    return {
        openHistory, openTrash
    };
};
