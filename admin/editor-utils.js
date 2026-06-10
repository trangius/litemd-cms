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
    // Low-level POST to the editor API. Returns [response, payload] without
    // any error throwing, so callers can inspect the status before deciding
    // whether to retry.
    // ----------------------------------------------------------------------------
    async function rawApiPost(action, body) {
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
        return [response, payload];
    }

    // ----------------------------------------------------------------------------
    // Perform a POST request to the editor API. Refreshes the log after every
    // call. If the server rejects the request with an Invalid CSRF token error
    // (can happen when the editor tab has been idle long enough for the
    // session-stored token to be rotated or GC'd), transparently fetch a fresh
    // token, update the request body and the shared EDITOR_CONFIG, and retry
    // the call once so the user never loses their draft. Returns parsed JSON
    // or throws.
    // ----------------------------------------------------------------------------
    async function apiPost(action, body) {
        const requestBody = body || {};
        let [response, payload] = await rawApiPost(action, requestBody);

        // Detect a stale CSRF token and try to recover transparently
        const looksLikeCsrfFailure = response.status === 403
            && payload && typeof payload.error === "string"
            && /csrf/i.test(payload.error);

        if (looksLikeCsrfFailure) {
            try {
                const refresh = await fetch(config.apiUrl + "?action=csrf-refresh", {
                    credentials: "same-origin",
                    headers: { Accept: "application/json" },
                });
                const refreshPayload = await refresh.json().catch(function () { return null; });
                if (refresh.ok && refreshPayload && refreshPayload.ok && refreshPayload.csrf) {
                    // Update shared config so all future requests use the new token
                    config.csrfToken = refreshPayload.csrf;
                    if (Object.prototype.hasOwnProperty.call(requestBody, "csrf")) {
                        requestBody.csrf = refreshPayload.csrf;
                    }
                    [response, payload] = await rawApiPost(action, requestBody);
                }
            } catch (e) {
                // Fall through to the normal error handling below
            }
        }

        if (typeof loadLogTail === "function") loadLogTail();
        if (!response.ok || !payload.ok) {
            let errorMessage = payload.error || "Request failed.";
            // Friendlier message if the retry also failed — the draft is still
            // in the editor, so we tell the user it's safe to refresh
            if (response.status === 403 && /csrf/i.test(errorMessage)) {
                errorMessage = "Your session expired. Refresh the page to continue — your draft is still in the editor, so copy it first if you want to be safe.";
            }
            // Attach the HTTP status and parsed body so callers can branch on
            // specific outcomes (e.g. a 409 save conflict) instead of only the
            // message. Existing callers that read err.message keep working.
            const err = new Error(errorMessage);
            err.status = response.status;
            err.payload = payload;
            throw err;
        }
        return payload;
    }

    // ----------------------------------------------------------------------------
    // Generic error handler — shows an alert with the error message.
    // ----------------------------------------------------------------------------
    function handleError(error) {
        alert(error && error.message ? error.message : "Unexpected error.");
    }

    // ----------------------------------------------------------------------------
    // Format file size in human-readable units.
    // ----------------------------------------------------------------------------
    function formatSize(bytes) {
        if (bytes < 1024) return bytes + " B";
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + " KB";
        return (bytes / (1024 * 1024)).toFixed(1) + " MB";
    }

    // ----------------------------------------------------------------------------
    // Generic delete-with-safety-check flow for files and folders. Checks each
    // item via its safety-check API action, alerts about blocked ones, confirms
    // with the user, then deletes the safe ones. Returns the successfully
    // deleted paths as { files: [...], folders: [...] }.
    //
    // opts:
    //   checkAction:        API action for the per-file pre-delete check
    //   deleteAction:       API action for the actual file delete
    //   folderCheckAction:  API action for the per-folder pre-delete check
    //   folderDeleteAction: API action for the actual folder delete
    //   files:              array of relative file paths to delete
    //   folders:            array of relative folder paths to delete
    //   label:              human-readable noun for messages (e.g. "page", "image")
    //   confirmNote:        text shown after the item list
    //   extraCheckPayload:  optional object merged into the file-check payload
    //                       (e.g. { subdir: "images" })
    // ----------------------------------------------------------------------------
    async function deleteWithCheck(opts) {
        var files = opts.files || [];
        var folders = opts.folders || [];
        if (files.length === 0 && folders.length === 0) return { files: [], folders: [] };

        // Phase 1: check every file and folder for references
        var blocked = [];
        var safeFiles = [];
        var safeFolders = [];
        for (var i = 0; i < files.length; i++) {
            try {
                var payload = { path: files[i], csrf: config.csrfToken || "" };
                if (opts.extraCheckPayload) Object.assign(payload, opts.extraCheckPayload);
                await apiPost(opts.checkAction, payload);
                safeFiles.push(files[i]);
            } catch (err) {
                blocked.push(files[i].split("/").pop() + ": " + (err.message || "Cannot delete"));
            }
        }
        for (var f = 0; f < folders.length; f++) {
            try {
                await apiPost(opts.folderCheckAction, { path: folders[f], csrf: config.csrfToken || "" });
                safeFolders.push(folders[f]);
            } catch (err) {
                blocked.push(folders[f].split("/").pop() + "/: " + (err.message || "Cannot delete"));
            }
        }

        // Notify about blocked items
        if (blocked.length > 0) {
            window.alert("Cannot delete:\n" + blocked.join("\n"));
        }
        var safeTotal = safeFiles.length + safeFolders.length;
        if (safeTotal === 0) return { files: [], folders: [] };

        // Phase 2: confirm deletion of the safe items. Folder names carry a
        // trailing slash; a mixed selection is counted in "items".
        var noun = safeFolders.length > 0 ? "item" : opts.label;
        var names = safeFolders.map(function (p) { return p.split("/").pop() + "/"; })
            .concat(safeFiles.map(function (p) { return p.split("/").pop(); }));
        var note = opts.confirmNote || "This cannot be undone.";
        var msg = safeTotal === 1
            ? "Delete \"" + names[0] + "\"? " + note
            : "Delete " + safeTotal + " " + noun + "s?\n\n" + names.join("\n") + "\n\n" + note;
        if (!window.confirm(msg)) return { files: [], folders: [] };

        // Phase 3: delete each safe item
        var deleted = { files: [], folders: [] };
        for (var j = 0; j < safeFiles.length; j++) {
            try {
                await apiPost(opts.deleteAction, { path: safeFiles[j], csrf: config.csrfToken || "" });
                deleted.files.push(safeFiles[j]);
            } catch (err) {
                window.alert("Could not delete " + safeFiles[j] + ": " + (err.message || "Unknown error"));
            }
        }
        for (var k = 0; k < safeFolders.length; k++) {
            try {
                await apiPost(opts.folderDeleteAction, { path: safeFolders[k], csrf: config.csrfToken || "" });
                deleted.folders.push(safeFolders[k]);
            } catch (err) {
                window.alert("Could not delete " + safeFolders[k] + "/: " + (err.message || "Unknown error"));
            }
        }

        return deleted;
    }

    // ----------------------------------------------------------------------------
    // Convenience wrapper for media items (images and generic files), deriving
    // the four API action names from the singular noun.
    // ----------------------------------------------------------------------------
    function deleteMediaWithCheck(subdir, singular, files, folders) {
        return deleteWithCheck({
            checkAction: "media-delete-check",
            deleteAction: singular + "-delete",
            folderCheckAction: singular + "-folder-delete-check",
            folderDeleteAction: singular + "-delete-folder",
            files: files,
            folders: folders,
            label: singular,
            confirmNote: "Deleted files are kept in history.",
            extraCheckPayload: { subdir: subdir },
        });
    }

    // ----------------------------------------------------------------------------
    // Shared rename flow for media files (images and generic files). Prompts for
    // a new filename, calls the rename API, clears the browser selection, reloads
    // the file list, and re-selects the renamed file. Returns null if the user
    // cancels, or the API result on success.
    //
    //   subdir:       "images" or "files"
    //   renameAction: API action name (e.g. "image-rename")
    //   path:         relative path of the file to rename
    //   label:        human-readable noun for messages (e.g. "image", "file")
    //   browser:      FileBrowser instance (for selection management)
    //   reloadFn:     async function to reload the file list after rename
    // ----------------------------------------------------------------------------
    async function renameMediaFile(subdir, renameAction, path, label, browser, reloadFn) {
        var currentName = path.split("/").pop();
        var dotIndex = currentName.lastIndexOf(".");
        var nameWithoutExt = dotIndex > 0 ? currentName.substring(0, dotIndex) : currentName;
        var ext = dotIndex > 0 ? currentName.substring(dotIndex) : "";

        var newName = window.prompt("Rename " + label + ":", nameWithoutExt);
        if (newName === null || newName.trim() === "") return null;
        newName = newName.trim();

        // Re-append the original extension if the user didn't include one
        if (ext && newName.indexOf(".") === -1) {
            newName = newName + ext;
        }

        // Build the full new filename for comparison
        var parts = path.split("/");
        parts[parts.length - 1] = newName;
        var newPath = parts.join("/");
        if (newPath === path) return null;

        try {
            var result = await apiPost(renameAction, {
                path: path,
                newName: newName,
                csrf: config.csrfToken || ""
            });

            // Refresh the browser and re-select the renamed file
            browser.clearSelection();
            await reloadFn();
            if (result.to) {
                browser.setSelectedPaths([result.to]);
                browser.setActivePath(result.to);
                browser.render();
            }

            return result;
        } catch (err) {
            window.alert("Could not rename " + label + ": " + (err.message || "Unknown error"));
            return null;
        }
    }

    // ----------------------------------------------------------------------------
    // Shared duplicate flow for a file (page or media). Calls the duplicate API,
    // reloads the list via reloadFn, then selects — but does not open/activate —
    // the new copy, so it's highlighted next to the original while the editor's
    // open file (pages) or preview (media) stays put. Returns the API result, or
    // null on failure (after alerting).
    //
    //   action:   API action name (e.g. "page-duplicate", "image-duplicate")
    //   path:     relative path of the file to duplicate
    //   browser:  FileBrowser instance (for selection)
    //   reloadFn: async function that reloads the list and re-renders
    // ----------------------------------------------------------------------------
    async function duplicateFile(action, path, browser, reloadFn) {
        try {
            var result = await apiPost(action, { path: path, csrf: config.csrfToken || "" });
            await reloadFn();
            if (result.to) {
                browser.setSelectedPaths([result.to]);
                browser.render();
            }
            return result;
        } catch (err) {
            window.alert("Could not duplicate file: " + (err.message || "Unknown error"));
            return null;
        }
    }

    // ----------------------------------------------------------------------------
    // Render a masked password input with Save and Cancel buttons inside the
    // given container. Clears the container first and restores its previous
    // content on cancel. Used by both the admins table and the user menu.
    //
    //   container:  DOM element to render into
    //   onSave:     function(password) — called with the new password
    //   onCancel:   (optional) function() — called when Cancel is clicked
    // ----------------------------------------------------------------------------
    function renderPasswordInput(container, onSave, onCancel) {
        var original = container.innerHTML;

        container.innerHTML = "";

        var input = document.createElement("input");
        input.type = "password";
        input.className = "advanced-input advanced-input-inline";
        input.placeholder = "New password";
        container.appendChild(input);

        var saveBtn = document.createElement("button");
        saveBtn.className = "advanced-btn advanced-btn-small advanced-btn-primary";
        saveBtn.textContent = "Save";
        saveBtn.addEventListener("click", function () {
            var newPass = input.value;
            if (!newPass) {
                alert("Password cannot be empty.");
                return;
            }
            onSave(newPass, function () {
                container.innerHTML = original;
            });
        });
        container.appendChild(saveBtn);

        var cancelBtn = document.createElement("button");
        cancelBtn.className = "advanced-btn advanced-btn-small";
        cancelBtn.textContent = "Cancel";
        cancelBtn.addEventListener("click", function () {
            container.innerHTML = original;
            if (typeof onCancel === "function") onCancel();
        });
        container.appendChild(cancelBtn);

        input.focus();
    }

    // ----------------------------------------------------------------------------
    // Initialize the user menu dropdown in the header. Handles toggling the
    // dropdown, changing own password, and logging out.
    // ----------------------------------------------------------------------------
    function initUserMenu() {
        var toggle = document.getElementById("user-menu-toggle");
        var dropdown = document.getElementById("user-menu-dropdown");
        if (!toggle || !dropdown) return;

        // Toggle dropdown on click
        toggle.addEventListener("click", function (e) {
            e.stopPropagation();
            dropdown.classList.toggle("is-open");
        });

        // Close dropdown when clicking outside
        document.addEventListener("click", function () {
            dropdown.classList.remove("is-open");
        });
        dropdown.addEventListener("click", function (e) {
            e.stopPropagation();
        });

        // Change own password
        var pwBtn = document.getElementById("user-menu-change-pw");
        var pwContainer = document.getElementById("user-menu-pw-form");
        if (pwBtn && pwContainer) {
            pwBtn.addEventListener("click", function () {
                pwBtn.hidden = true;
                renderPasswordInput(pwContainer, function (newPass, restoreUi) {
                    apiPost("change-own-password", {
                        password: newPass,
                        csrf: config.csrfToken || "",
                    })
                        .then(function () {
                            // Success logged server-side, log window refreshes via loadLogTail
                            restoreUi();
                            pwBtn.hidden = false;
                            dropdown.classList.remove("is-open");
                        })
                        .catch(function (err) {
                            alert("Failed to change password: " + err.message);
                        });
                }, function () {
                    pwBtn.hidden = false;
                });
            });
        }

        // Logout — clear the server session, then navigate to the login page.
        // POST + CSRF is required server-side so a third-party page cannot
        // force-logout an admin via a cross-origin request.
        var logoutBtn = document.getElementById("user-menu-logout");
        if (logoutBtn) {
            logoutBtn.addEventListener("click", function () {
                fetch(config.apiUrl + "?action=logout", {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({ csrf: config.csrfToken || "" }),
                }).finally(function () {
                    // Relative "login" resolves to /admin/login regardless of
                    // which admin page we were on (all share /admin/ as base).
                    window.location.href = "login";
                });
            });
        }
    }

    // ----------------------------------------------------------------------------
    // Initialize overflow detection and scroll arrows for any scrollable nav.
    // Takes a container element that must contain .scroll-track, .scroll-arrow--left,
    // and .scroll-arrow--right. Shows/hides arrow buttons based on the track's
    // scroll position. Attaches listeners for scroll, resize, and click events.
    // Used by the top nav, advanced sub-tabs, theme sub-sub-tabs, and the editor
    // file tabs. Returns its updateArrows function so callers that change the
    // track's contents dynamically (e.g. opening/closing editor tabs) can
    // re-evaluate arrow visibility without a scroll/resize event.
    // ----------------------------------------------------------------------------
    function initScrollableNav(container) {
        if (!container) return function () {};

        var track = container.querySelector(".scroll-track");
        if (!track) return function () {};

        var leftBtn = container.querySelector(".scroll-arrow--left");
        var rightBtn = container.querySelector(".scroll-arrow--right");
        if (!leftBtn || !rightBtn) return;

        var scrollAmount = 150;

        // Show or hide each arrow based on the track's current scroll position
        function updateArrows() {
            var scrollLeft = Math.round(track.scrollLeft);
            var maxScroll = track.scrollWidth - track.clientWidth;
            leftBtn.hidden = scrollLeft <= 1;
            rightBtn.hidden = maxScroll - scrollLeft <= 1;
        }

        leftBtn.addEventListener("click", function () {
            track.scrollBy({ left: -scrollAmount, behavior: "smooth" });
        });

        rightBtn.addEventListener("click", function () {
            track.scrollBy({ left: scrollAmount, behavior: "smooth" });
        });

        track.addEventListener("scroll", updateArrows, { passive: true });

        // Debounced resize handler — viewport changes can affect overflow
        var resizeTimer;
        window.addEventListener("resize", function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(updateArrows, 100);
        });

        updateArrows();
        return updateArrows;
    }

    // ----------------------------------------------------------------------------
    // Initialize the dark/light theme toggle. Reads the saved preference from
    // localStorage and toggles the data-theme attribute on <html>. The inline
    // script in <head> already applies the initial value to prevent flicker.
    // ----------------------------------------------------------------------------
    function initThemeToggle() {
        var btn = document.getElementById("theme-toggle");
        if (!btn) return;

        btn.addEventListener("click", function () {
            var isDark = document.documentElement.getAttribute("data-theme") === "dark";
            var next = isDark ? "light" : "dark";
            document.documentElement.setAttribute("data-theme", next);
            try { localStorage.setItem("admin-theme", next); } catch (e) {}
        });
    }

    // Run auto-init functions when DOM is ready
    function onReady() {
        initUserMenu();
        initScrollableNav(document.querySelector(".editor-topnav"));
        initThemeToggle();
    }
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", onReady);
    } else {
        onReady();
    }

    // -----------------------------------------------------------------------
    // Generic tab switcher. Binds click handlers to buttons matching
    // btnSelector, toggles panels matching panelSelector by id convention,
    // and persists the active tab to localStorage. Returns a function that
    // restores the last-active tab (or returns false if none was saved).
    //
    // Parameters:
    //   btnSelector   — CSS selector for tab buttons (e.g. ".advanced-tab")
    //   panelSelector — CSS selector for panels (e.g. ".advanced-panel")
    //   tabAttr       — data attribute on buttons (e.g. "data-tab")
    //   panelPrefix   — id prefix on panels (e.g. "panel-")
    //   storageKey    — localStorage key for persisting the active tab
    //   onSwitch      — callback(target) called after each tab switch
    // -----------------------------------------------------------------------
    function initTabSwitcher(opts) {
        var tabButtons = document.querySelectorAll(opts.btnSelector);
        tabButtons.forEach(function (btn) {
            btn.addEventListener("click", function () {
                var target = btn.getAttribute(opts.tabAttr);

                tabButtons.forEach(function (b) { b.classList.remove("is-active"); });
                btn.classList.add("is-active");

                document.querySelectorAll(opts.panelSelector).forEach(function (panel) {
                    panel.hidden = panel.id !== opts.panelPrefix + target;
                });

                try { localStorage.setItem(opts.storageKey, target); } catch (e) {}

                if (opts.onSwitch) opts.onSwitch(target);
            });
        });

        // Return a restore function that clicks the last-saved tab
        return function restore() {
            try {
                var saved = localStorage.getItem(opts.storageKey);
                if (saved) {
                    var btn = document.querySelector(opts.btnSelector + "[" + opts.tabAttr + '="' + saved + '"]');
                    if (btn) { btn.click(); return true; }
                }
            } catch (e) {}
            return false;
        };
    }

    // ----------------------------------------------------------------------------
    // Upload a file via FormData to the editor API. Used by the media editors
    // and the media picker to avoid duplicating the fetch+FormData pattern.
    //
    //   action:    API action name (e.g. "image-upload", "file-upload")
    //   fieldName: form field name for the file (e.g. "image", "file")
    //   fileObj:   the File object to upload
    //   folder:    target folder path (empty string for root)
    //
    // Returns the parsed JSON payload on success, or throws on failure.
    // ----------------------------------------------------------------------------
    async function uploadMedia(action, fieldName, fileObj, folder) {
        var formData = new FormData();
        formData.append(fieldName, fileObj);
        formData.append("folder", folder);
        formData.append("csrf", config.csrfToken || "");
        var response = await fetch(config.apiUrl + "?action=" + encodeURIComponent(action), {
            method: "POST", credentials: "same-origin", body: formData,
        });
        var payload = await response.json().catch(function () { return { ok: false, error: "Invalid response." }; });
        if (!response.ok || !payload.ok) {
            throw new Error(payload.error || "Upload failed.");
        }
        return payload;
    }

    // ----------------------------------------------------------------------------
    // Small amber up-arrow marking a file whose staging content is not what the
    // last publish put live (i.e. it still needs publishing). The arrow shape
    // keeps it distinct from the neutral "unsaved changes" dot on editor tabs.
    // Returns "" for published files (and for listings that carry no publish
    // state at all).
    // ----------------------------------------------------------------------------
    function unpublishedDot(file) {
        return file.published === false
            ? '<svg class="fb-unpub-arrow" width="12" height="12" viewBox="0 0 20 20" aria-hidden="true"><title>Not published yet</title><path d="M10 16V5M5 10l5-5 5 5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            : "";
    }

    // ----------------------------------------------------------------------------
    // Render a file list item with a document icon. Used by the files editor
    // and the media picker's list view for non-image files.
    // ----------------------------------------------------------------------------
    function renderDocListItem(file, isSelected, isActive) {
        var cls = "fb-file-item";
        if (isSelected) cls += " selected";
        if (isActive) cls += " active";
        return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
            + '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>'
            + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
            + unpublishedDot(file)
            + '<span class="fb-file-size">' + formatSize(file.size) + '</span>'
            + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Render an image thumbnail item. Used by the images editor and the media
    // picker when showing thumbnails. The unpublished dot floats over the
    // thumbnail's top-right corner (positioned via CSS).
    // ----------------------------------------------------------------------------
    function renderThumbItem(file, isSelected, isActive, baseUrl) {
        var cls = "image-thumb-item";
        if (isSelected) cls += " selected";
        if (isActive) cls += " active";
        return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
            + unpublishedDot(file)
            + '<img src="' + escapeHtml(baseUrl + file.path) + '" alt="' + escapeHtml(file.name) + '" loading="lazy">'
            + '<span class="image-thumb-name">' + escapeHtml(file.name) + '</span>'
            + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Bind standard modal-close behaviour to an overlay element: clicking the
    // overlay background or pressing Escape closes the modal. Centralises the
    // pattern shared by media-picker and menus-editor modals.
    // ----------------------------------------------------------------------------
    function bindModalClose(overlayEl, closeFn) {
        overlayEl.addEventListener("click", function (e) {
            if (e.target === overlayEl) closeFn();
        });
        document.addEventListener("keydown", function (e) {
            if (e.key === "Escape" && !overlayEl.hidden) closeFn();
        });
    }

    // ----------------------------------------------------------------------------
    // Build a modal overlay with the standard header (title + × close button),
    // append it to the body, and wire every close path (× button, backdrop
    // click, Escape). Returns the overlay element. Callers fill in behavior
    // via bodyHtml and set a per-open title through the .modal-title element.
    // Used by the publish modal, the file history modal, and the media picker.
    //
    //   opts.overlayClass — extra class(es) on the overlay (optional)
    //   opts.modalClass   — extra class(es) on the dialog box (optional)
    //   opts.title        — initial header title text
    //   opts.bodyHtml     — markup placed after the header
    //   opts.onClose      — called for all close paths
    // ----------------------------------------------------------------------------
    function createModalOverlay(opts) {
        var overlay = document.createElement("div");
        overlay.className = "create-modal-overlay" + (opts.overlayClass ? " " + opts.overlayClass : "");
        overlay.hidden = true;
        overlay.innerHTML =
            '<div class="create-modal' + (opts.modalClass ? " " + opts.modalClass : "") + '">' +
                '<div class="modal-header">' +
                    '<h3 class="modal-title">' + escapeHtml(opts.title || "") + '</h3>' +
                    '<button type="button" class="modal-close">&times;</button>' +
                '</div>' +
                (opts.bodyHtml || "") +
            '</div>';
        document.body.appendChild(overlay);

        overlay.querySelector(".modal-close").addEventListener("click", opts.onClose);
        bindModalClose(overlay, opts.onClose);
        return overlay;
    }

    // ----------------------------------------------------------------------------
    // Render line-diff rows (as returned by the server's publish_text_diff:
    // [{t:'ctx'|'add'|'del', s:line}]) into the .diff-line HTML used by the
    // publishes diff viewer and the save-conflict dialog.
    // ----------------------------------------------------------------------------
    function renderDiffRows(rows) {
        var html = "";
        for (var i = 0; i < rows.length; i++) {
            var marker = rows[i].t === "add" ? "+" : (rows[i].t === "del" ? "−" : " ");
            html += '<div class="diff-line diff-line--' + rows[i].t + '">'
                + '<span class="diff-line-marker">' + marker + '</span>'
                + escapeHtml(rows[i].s) + '</div>';
        }
        return html;
    }

    // ----------------------------------------------------------------------------
    // Publish modal (opened from the topnav button on every admin page).
    // Shows what changed since the last publish as a color-coded file list,
    // takes an optional message, runs the publish, and shows the result —
    // all in one dialog. A full history browser comes later.
    // ----------------------------------------------------------------------------
    var publishOverlay = null;

    // ----------------------------------------------------------------------------
    // Create the publish modal DOM (once, reused across opens).
    // ----------------------------------------------------------------------------
    function ensurePublishModal() {
        if (publishOverlay) return;

        publishOverlay = createModalOverlay({
            modalClass: "publish-modal",
            title: "Publish to public site",
            onClose: closePublishModal,
            bodyHtml:
                '<div class="publish-last" hidden></div>' +
                '<div class="publish-list"></div>' +
                '<div class="publish-message-wrap">' +
                    '<label class="create-modal-label" for="publish-message-input">Message (optional)</label>' +
                    '<input type="text" class="create-modal-input" id="publish-message-input" placeholder="Describe this publish" maxlength="200">' +
                '</div>' +
                '<div class="publish-result" hidden></div>' +
                '<p class="create-modal-hint publish-error"></p>' +
                '<div class="create-modal-actions">' +
                    '<button type="button" class="create-modal-btn publish-cancel-btn">Cancel</button>' +
                    '<button type="button" class="create-modal-btn create-modal-btn-primary publish-confirm-btn" disabled>Publish</button>' +
                '</div>',
        });

        publishOverlay.querySelector(".publish-cancel-btn").addEventListener("click", closePublishModal);
        publishOverlay.querySelector(".publish-confirm-btn").addEventListener("click", runPublish);

        // Enter in the message field publishes (same as clicking the button)
        publishOverlay.querySelector("#publish-message-input").addEventListener("keydown", function (e) {
            if (e.key === "Enter" && !publishOverlay.querySelector(".publish-confirm-btn").disabled) {
                runPublish();
            }
        });
    }

    function closePublishModal() {
        if (publishOverlay) publishOverlay.hidden = true;
    }

    // ----------------------------------------------------------------------------
    // Render one changed-file line. kind is "added", "modified", or "deleted" —
    // it picks the badge character and color class. With clickable=true the
    // line carries data attributes and a hover style so a page can attach a
    // click handler (the publish history page opens diffs this way). When menus
    // is an array, a trailing tag shows which menu(s) the page is in (or "No
    // menu" when empty); pass undefined to omit it (non-page files, history
    // page). Used by the publish modal and the publish history page.
    // ----------------------------------------------------------------------------
    function renderChangeLine(kind, path, clickable, menus) {
        var badge = { added: "+", modified: "~", deleted: "−" }[kind];
        var menuHtml = "";
        if (Array.isArray(menus)) {
            menuHtml = menus.length
                ? '<span class="publish-item-menu" title="In menu: ' + escapeHtml(menus.join(", ")) + '">' + escapeHtml(menus.join(", ")) + '</span>'
                : '<span class="publish-item-menu publish-item-menu--none" title="Not in any menu">No menu</span>';
        }
        return '<div class="publish-item publish-item--' + kind + (clickable ? ' publish-item--clickable' : '') + '"'
            + (clickable ? ' data-kind="' + escapeHtml(kind) + '" data-path="' + escapeHtml(path) + '"' : '') + '>'
            + '<span class="publish-item-badge">' + badge + '</span>'
            + '<span class="publish-item-path">' + escapeHtml(path) + '</span>'
            + menuHtml
            + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Open the modal and load the publish status: last publish info plus the
    // color-coded list of changes that would go live.
    // ----------------------------------------------------------------------------
    async function openPublishModal() {
        ensurePublishModal();

        var listEl = publishOverlay.querySelector(".publish-list");
        var lastEl = publishOverlay.querySelector(".publish-last");
        var resultEl = publishOverlay.querySelector(".publish-result");
        var messageWrap = publishOverlay.querySelector(".publish-message-wrap");
        var messageInput = publishOverlay.querySelector("#publish-message-input");
        var errorEl = publishOverlay.querySelector(".publish-error");
        var confirmBtn = publishOverlay.querySelector(".publish-confirm-btn");
        var cancelBtn = publishOverlay.querySelector(".publish-cancel-btn");

        // Reset to the status view in a loading state
        lastEl.hidden = true;
        resultEl.hidden = true;
        listEl.hidden = false;
        messageWrap.hidden = false;
        messageInput.value = "";
        errorEl.textContent = "";
        confirmBtn.hidden = false;
        confirmBtn.disabled = true;
        confirmBtn.textContent = "Publish";
        cancelBtn.textContent = "Cancel";
        listEl.innerHTML = '<div class="history-empty">Checking for changes…</div>';
        publishOverlay.hidden = false;

        var status;
        try {
            status = await apiGet({ action: "publish-status" });
        } catch (err) {
            listEl.innerHTML = '<div class="history-empty">Could not load publish status.</div>';
            return;
        }

        // Last publish summary line (hidden when nothing was published yet)
        var last = status.lastPublish;
        if (last) {
            lastEl.textContent = "Last published " + last.date + " by " + last.author
                + (last.message ? " — “" + last.message + "”" : "");
            lastEl.hidden = false;
        }

        var c = status.changes || { added: [], modified: [], deleted: [] };
        var total = c.added.length + c.modified.length + c.deleted.length;

        if (total === 0) {
            // Nothing new — offer a re-sync, which repairs the public copy
            // if it has somehow drifted out of step
            listEl.innerHTML = '<div class="history-empty">No changes since the last publish.</div>';
            messageWrap.hidden = true;
            confirmBtn.textContent = "Re-sync public site";
            confirmBtn.disabled = false;
            return;
        }

        // menus maps each changed .md page to the menu(s) it appears in; non-md
        // files (and pages in no menu) are handled inside renderChangeLine.
        var menus = status.menus || {};
        var html = "";
        c.added.forEach(function (p) { html += renderChangeLine("added", p, false, menus[p]); });
        c.modified.forEach(function (p) { html += renderChangeLine("modified", p, false, menus[p]); });
        c.deleted.forEach(function (p) { html += renderChangeLine("deleted", p, false, menus[p]); });
        listEl.innerHTML = html;

        confirmBtn.textContent = "Publish " + total + " change" + (total === 1 ? "" : "s");
        confirmBtn.disabled = false;
        messageInput.focus();
    }

    // ----------------------------------------------------------------------------
    // Run the publish and swap the modal body to a result summary.
    // ----------------------------------------------------------------------------
    async function runPublish() {
        var listEl = publishOverlay.querySelector(".publish-list");
        var lastEl = publishOverlay.querySelector(".publish-last");
        var resultEl = publishOverlay.querySelector(".publish-result");
        var messageWrap = publishOverlay.querySelector(".publish-message-wrap");
        var errorEl = publishOverlay.querySelector(".publish-error");
        var confirmBtn = publishOverlay.querySelector(".publish-confirm-btn");
        var cancelBtn = publishOverlay.querySelector(".publish-cancel-btn");

        errorEl.textContent = "";
        confirmBtn.disabled = true;
        confirmBtn.textContent = "Publishing…";

        var result;
        try {
            result = await apiPost("publish", {
                message: publishOverlay.querySelector("#publish-message-input").value.trim(),
                csrf: config.csrfToken || "",
            });
        } catch (err) {
            errorEl.textContent = err.message || "Publish failed.";
            confirmBtn.disabled = false;
            confirmBtn.textContent = "Publish";
            return;
        }

        // Result view: counts + a link to see the live site
        var rc = result.changes || { added: [], modified: [], deleted: [] };
        var summary = result.noChanges
            ? "Public site verified — already in sync."
            : rc.added.length + " added, " + rc.modified.length + " modified, " + rc.deleted.length + " deleted.";
        resultEl.innerHTML =
            '<div class="publish-result-check">✓</div>' +
            '<div class="publish-result-title">' + (result.noChanges ? "In sync" : "Published") + '</div>' +
            '<div class="publish-result-summary">' + escapeHtml(summary) + '</div>' +
            '<a href="../" target="_blank" rel="noopener" class="publish-result-link">View site ↗</a>';

        lastEl.hidden = true;
        listEl.hidden = true;
        messageWrap.hidden = true;
        resultEl.hidden = false;
        confirmBtn.hidden = true;
        cancelBtn.textContent = "Close";
    }

    // ----------------------------------------------------------------------------
    // Wire the topnav Publish button to the modal.
    // ----------------------------------------------------------------------------
    function initPublishButton() {
        var btn = document.getElementById("topnav-publish-btn");
        if (!btn) return;
        btn.addEventListener("click", function () {
            openPublishModal().catch(handleError);
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initPublishButton);
    } else {
        initPublishButton();
    }

    // Expose as globals
    window.EditorUtils = {
        escapeHtml: escapeHtml,
        apiGet: apiGet,
        apiPost: apiPost,
        handleError: handleError,
        formatSize: formatSize,
        deleteWithCheck: deleteWithCheck,
        deleteMediaWithCheck: deleteMediaWithCheck,
        renameMediaFile: renameMediaFile,
        duplicateFile: duplicateFile,
        uploadMedia: uploadMedia,
        unpublishedDot: unpublishedDot,
        renderDocListItem: renderDocListItem,
        renderThumbItem: renderThumbItem,
        bindModalClose: bindModalClose,
        createModalOverlay: createModalOverlay,
        renderDiffRows: renderDiffRows,
        renderChangeLine: renderChangeLine,
        renderPasswordInput: renderPasswordInput,
        initTabSwitcher: initTabSwitcher,
        initScrollableNav: initScrollableNav,
    };
})();
