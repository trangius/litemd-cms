// Publish history page: lists every publish, expands one to show its
// added/modified/deleted files, opens diffs for text files, and restores a
// published state back into staging for review and re-publishing.

(function () {
    "use strict";

    const config = window.EDITOR_CONFIG || {};
    const apiGet = EditorUtils.apiGet;
    const apiPost = EditorUtils.apiPost;
    const escapeHtml = EditorUtils.escapeHtml;
    const renderChangeLine = EditorUtils.renderChangeLine;

    const listEl = document.getElementById("publishes-list");

    // Extensions the server can diff — everything else shows as binary
    const TEXT_EXTENSIONS = ["md", "menu", "txt", "json", "css", "js", "svg", "html"];

    let diffOverlay = null;
    let confirmOverlay = null;

    // ----------------------------------------------------------------------------
    // Load and render the publish list, newest first.
    // ----------------------------------------------------------------------------
    async function loadPublishes() {
        let publishes;
        try {
            const response = await apiGet({ action: "publish-list" });
            publishes = response.publishes || [];
        } catch (err) {
            listEl.innerHTML = '<div class="history-empty">Could not load publish history.</div>';
            return;
        }

        if (publishes.length === 0) {
            listEl.innerHTML = '<div class="history-empty">Nothing published yet.</div>';
            return;
        }

        let html = "";
        for (let i = 0; i < publishes.length; i++) {
            const p = publishes[i];
            const counts = p.counts || {};
            html += '<div class="publish-row" data-id="' + escapeHtml(p.id) + '">'
                + '<button type="button" class="publish-row-head">'
                +   '<span class="publish-row-toggle">▸</span>'
                +   '<span class="publish-row-date">' + escapeHtml(p.date) + '</span>'
                +   '<span class="publish-row-author">' + escapeHtml(p.author) + '</span>'
                +   '<span class="publish-row-message">' + escapeHtml(p.message || "") + '</span>'
                +   '<span class="publish-row-counts">'
                +     (counts.added ? '<span class="publish-count publish-count--added">+' + counts.added + '</span>' : '')
                +     (counts.modified ? '<span class="publish-count publish-count--modified">~' + counts.modified + '</span>' : '')
                +     (counts.deleted ? '<span class="publish-count publish-count--deleted">−' + counts.deleted + '</span>' : '')
                +   '</span>'
                + '</button>'
                + '<div class="publish-row-body" hidden></div>'
                + '</div>';
        }
        listEl.innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Expand or collapse one publish row. The change lists load lazily on
    // first expand and are kept in the DOM afterwards.
    // ----------------------------------------------------------------------------
    async function toggleRow(row) {
        const body = row.querySelector(".publish-row-body");
        const toggle = row.querySelector(".publish-row-toggle");
        if (!body.hidden) {
            body.hidden = true;
            toggle.textContent = "▸";
            return;
        }

        body.hidden = false;
        toggle.textContent = "▾";
        if (body.dataset.loaded) return;

        body.innerHTML = '<div class="history-empty">Loading…</div>';
        let changes;
        try {
            const response = await apiGet({ action: "publish-get", id: row.dataset.id });
            changes = response.changes || {};
        } catch (err) {
            body.innerHTML = '<div class="history-empty">Could not load this publish.</div>';
            return;
        }

        // Text files are clickable (open a diff); media files are plain lines
        let html = '<div class="publish-list publish-row-files">';
        ["added", "modified", "deleted"].forEach(function (kind) {
            (changes[kind] || []).forEach(function (path) {
                const ext = path.split(".").pop().toLowerCase();
                html += renderChangeLine(kind, path, TEXT_EXTENSIONS.indexOf(ext) !== -1);
            });
        });
        html += '</div>'
            + '<div class="publish-row-actions">'
            + '<button type="button" class="create-modal-btn publish-restore-btn">Restore this version to staging…</button>'
            + '</div>';
        body.innerHTML = html;
        body.dataset.loaded = "1";
    }

    // ----------------------------------------------------------------------------
    // Open the diff modal for one file in one publish (vs its predecessor).
    // ----------------------------------------------------------------------------
    async function openDiff(publishId, path, kind) {
        if (!diffOverlay) {
            diffOverlay = EditorUtils.createModalOverlay({
                modalClass: "diff-modal",
                title: "",
                onClose: function () { diffOverlay.hidden = true; },
                bodyHtml:
                    '<div class="diff-body"></div>' +
                    '<div class="create-modal-actions">' +
                        '<button type="button" class="create-modal-btn" data-action="close">Close</button>' +
                    '</div>',
            });
            diffOverlay.querySelector('[data-action="close"]').addEventListener("click", function () {
                diffOverlay.hidden = true;
            });
        }

        const bodyEl = diffOverlay.querySelector(".diff-body");
        diffOverlay.querySelector(".modal-title").textContent = path;
        bodyEl.innerHTML = '<div class="history-empty">Loading diff…</div>';
        diffOverlay.hidden = false;

        let response;
        try {
            response = await apiGet({ action: "publish-diff", id: publishId, path: path });
        } catch (err) {
            bodyEl.innerHTML = '<div class="history-empty">Could not load the diff.</div>';
            return;
        }

        if (response.binary) {
            bodyEl.innerHTML = '<div class="history-empty">Binary file — '
                + escapeHtml(kind === "deleted" ? "removed in this publish." : "no text diff available.") + '</div>';
            return;
        }

        const rows = response.rows || [];
        if (rows.length === 0) {
            bodyEl.innerHTML = '<div class="history-empty">No differences.</div>';
            return;
        }
        let html = "";
        for (let i = 0; i < rows.length; i++) {
            const marker = rows[i].t === "add" ? "+" : (rows[i].t === "del" ? "−" : " ");
            html += '<div class="diff-line diff-line--' + rows[i].t + '">'
                + '<span class="diff-line-marker">' + marker + '</span>'
                + escapeHtml(rows[i].s) + '</div>';
        }
        bodyEl.innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Confirm and run a rollback: staging is overwritten with the selected
    // published state (current staging versions are kept in page history),
    // then the admin reviews in the preview and publishes.
    // ----------------------------------------------------------------------------
    function openRollbackConfirm(publishId, dateLabel) {
        if (!confirmOverlay) {
            confirmOverlay = EditorUtils.createModalOverlay({
                modalClass: "rollback-modal",
                title: "Restore to staging",
                onClose: function () { confirmOverlay.hidden = true; },
                bodyHtml:
                    '<p class="rollback-text"></p>' +
                    '<p class="create-modal-hint rollback-error"></p>' +
                    '<div class="create-modal-actions">' +
                        '<button type="button" class="create-modal-btn" data-action="close">Cancel</button>' +
                        '<button type="button" class="create-modal-btn create-modal-btn-primary rollback-confirm-btn">Restore</button>' +
                    '</div>',
            });
            confirmOverlay.querySelector('[data-action="close"]').addEventListener("click", function () {
                confirmOverlay.hidden = true;
            });
        }

        const textEl = confirmOverlay.querySelector(".rollback-text");
        const errorEl = confirmOverlay.querySelector(".rollback-error");
        const confirmBtn = confirmOverlay.querySelector(".rollback-confirm-btn");
        textEl.innerHTML = "Staging will be restored to the state published <strong>" + escapeHtml(dateLabel) + "</strong>. "
            + "Your current staging versions are kept in each page's history, so nothing is lost. "
            + "The public site is not touched — review the result in the preview, then publish.";
        errorEl.textContent = "";
        confirmBtn.disabled = false;
        confirmBtn.textContent = "Restore";
        confirmOverlay.hidden = false;

        confirmBtn.onclick = async function () {
            confirmBtn.disabled = true;
            confirmBtn.textContent = "Restoring…";
            try {
                const result = await apiPost("publish-rollback", {
                    id: publishId,
                    csrf: config.csrfToken || "",
                });
                textEl.innerHTML = "Done — " + result.restored + " file" + (result.restored === 1 ? "" : "s") + " restored"
                    + (result.deleted ? ", " + result.deleted + " deleted" : "") + ". "
                    + '<a href="staging/" target="_blank" rel="noopener">Open the staging preview</a> to review, then publish.';
                confirmBtn.hidden = true;
                confirmOverlay.querySelector('[data-action="close"]').textContent = "Close";
            } catch (err) {
                errorEl.textContent = err.message || "Restore failed.";
                confirmBtn.disabled = false;
                confirmBtn.textContent = "Restore";
            }
        };

        // Reset button state hidden by a previous successful run
        confirmBtn.hidden = false;
        confirmOverlay.querySelector('[data-action="close"]').textContent = "Cancel";
    }

    // ----------------------------------------------------------------------------
    // One delegated click handler for the whole list: row headers expand,
    // clickable file lines open diffs, restore buttons confirm a rollback.
    // ----------------------------------------------------------------------------
    listEl.addEventListener("click", function (e) {
        const row = e.target.closest(".publish-row");
        if (!row) return;

        const fileLine = e.target.closest(".publish-item--clickable");
        if (fileLine) {
            openDiff(row.dataset.id, fileLine.dataset.path, fileLine.dataset.kind).catch(EditorUtils.handleError);
            return;
        }
        if (e.target.closest(".publish-restore-btn")) {
            openRollbackConfirm(row.dataset.id, row.querySelector(".publish-row-date").textContent);
            return;
        }
        if (e.target.closest(".publish-row-head")) {
            toggleRow(row).catch(EditorUtils.handleError);
        }
    });

    loadPublishes().catch(EditorUtils.handleError);
})();
