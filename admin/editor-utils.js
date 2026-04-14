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
        // Remove any previous status lines so only the latest shows
        el.querySelectorAll("[data-status]").forEach(function (n) { n.remove(); });
        const line = document.createElement("div");
        line.textContent = message;
        line.setAttribute("data-status", "1");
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
            throw new Error(errorMessage);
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

    // ----------------------------------------------------------------------------
    // Generic delete-with-safety-check flow. Checks each path via a safety-check
    // API action, alerts about blocked ones, confirms with the user, then deletes
    // the safe ones. Returns the array of successfully deleted paths.
    //
    //   checkAction:       API action for the pre-delete safety check
    //   deleteAction:      API action for the actual delete
    //   paths:             array of relative paths to delete
    //   label:             human-readable noun for messages (e.g. "page", "image")
    //   confirmNote:       text shown after the file list (e.g. "A backup will be created.")
    //   extraCheckPayload: optional object merged into the check payload (e.g. { subdir: "images" })
    // ----------------------------------------------------------------------------
    async function deleteWithCheck(checkAction, deleteAction, paths, label, confirmNote, extraCheckPayload) {
        if (!paths || paths.length === 0) return [];

        // Phase 1: check each path for references
        var blocked = [];
        var safe = [];
        for (var i = 0; i < paths.length; i++) {
            try {
                var payload = { path: paths[i], csrf: config.csrfToken || "" };
                if (extraCheckPayload) Object.assign(payload, extraCheckPayload);
                await apiPost(checkAction, payload);
                safe.push(paths[i]);
            } catch (err) {
                blocked.push(paths[i].split("/").pop() + ": " + (err.message || "Cannot delete"));
            }
        }

        // Notify about blocked files
        if (blocked.length > 0) {
            window.alert("Cannot delete:\n" + blocked.join("\n"));
        }
        if (safe.length === 0) return [];

        // Phase 2: confirm deletion of safe files
        var noun = safe.length === 1 ? label : label + "s";
        var names = safe.map(function (p) { return p.split("/").pop(); });
        var note = confirmNote || "This cannot be undone.";
        var msg = safe.length === 1
            ? "Delete \"" + names[0] + "\"? " + note
            : "Delete " + safe.length + " " + noun + "?\n\n" + names.join("\n") + "\n\n" + note;
        if (!window.confirm(msg)) return [];

        // Phase 3: delete each safe file
        var deleted = [];
        for (var j = 0; j < safe.length; j++) {
            try {
                await apiPost(deleteAction, { path: safe[j], csrf: config.csrfToken || "" });
                deleted.push(safe[j]);
            } catch (err) {
                window.alert("Could not delete " + safe[j] + ": " + (err.message || "Unknown error"));
            }
        }

        return deleted;
    }

    // ----------------------------------------------------------------------------
    // Convenience wrapper for media files (images and generic files).
    // ----------------------------------------------------------------------------
    function deleteMediaWithCheck(subdir, deleteAction, paths, label) {
        return deleteWithCheck("media-delete-check", deleteAction, paths, label, "This cannot be undone.", { subdir: subdir });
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
                setStatus("Password cannot be empty.", "error");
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
                            setStatus("Your password has been updated.", "ok");
                            restoreUi();
                            pwBtn.hidden = false;
                            dropdown.classList.remove("is-open");
                        })
                        .catch(function (err) {
                            setStatus("Failed to change password: " + err.message, "error");
                        });
                }, function () {
                    pwBtn.hidden = false;
                });
            });
        }

        // Logout — clear session then force a 401 to reset HTTP Basic credentials
        var logoutBtn = document.getElementById("user-menu-logout");
        if (logoutBtn) {
            logoutBtn.addEventListener("click", function () {
                // Send a request with deliberately wrong credentials to clear the
                // browser's cached HTTP Basic auth for this realm
                var fakeAuth = "Basic " + btoa("_logout_:_logout_");
                fetch(config.apiUrl + "?action=logout", {
                    headers: { "Authorization": fakeAuth },
                }).finally(function () {
                    window.location.reload();
                });
            });
        }
    }

    // ----------------------------------------------------------------------------
    // Initialize overflow detection and scroll arrows for any scrollable nav.
    // Takes a container element that must contain .scroll-track, .scroll-arrow--left,
    // and .scroll-arrow--right. Shows/hides arrow buttons based on the track's
    // scroll position. Attaches listeners for scroll, resize, and click events.
    // Used by the top nav, advanced sub-tabs, and theme sub-sub-tabs.
    // ----------------------------------------------------------------------------
    function initScrollableNav(container) {
        if (!container) return;

        var track = container.querySelector(".scroll-track");
        if (!track) return;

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
            + '<span class="fb-file-size">' + formatSize(file.size) + '</span>'
            + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Render an image thumbnail item. Used by the images editor and the media
    // picker when showing thumbnails.
    // ----------------------------------------------------------------------------
    function renderThumbItem(file, isSelected, isActive, baseUrl) {
        var cls = "image-thumb-item";
        if (isSelected) cls += " selected";
        if (isActive) cls += " active";
        return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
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

    // Expose as globals
    window.EditorUtils = {
        escapeHtml: escapeHtml,
        setStatus: setStatus,
        apiGet: apiGet,
        apiPost: apiPost,
        handleError: handleError,
        formatSize: formatSize,
        deleteWithCheck: deleteWithCheck,
        deleteMediaWithCheck: deleteMediaWithCheck,
        renameMediaFile: renameMediaFile,
        uploadMedia: uploadMedia,
        renderDocListItem: renderDocListItem,
        renderThumbItem: renderThumbItem,
        bindModalClose: bindModalClose,
        renderPasswordInput: renderPasswordInput,
        initTabSwitcher: initTabSwitcher,
        initScrollableNav: initScrollableNav,
    };
})();
