// Advanced editor: manages settings, custom CSS, and admin users sub-tabs.

(function () {
    "use strict";

    const Utils = window.EditorUtils;
    const config = window.EDITOR_CONFIG || {};

    // -----------------------------------------------------------------------
    // Sub-tab switching: toggle active tab button and show/hide panels.
    // -----------------------------------------------------------------------
    function initTabs() {
        const tabButtons = document.querySelectorAll(".advanced-tab");
        tabButtons.forEach(function (btn) {
            btn.addEventListener("click", function () {
                const target = btn.getAttribute("data-tab");

                // Update active button
                tabButtons.forEach(function (b) { b.classList.remove("is-active"); });
                btn.classList.add("is-active");

                // Show/hide panels
                document.querySelectorAll(".advanced-panel").forEach(function (panel) {
                    panel.hidden = panel.id !== "panel-" + target;
                });

                // Lazy-load data when a tab is first shown
                if (target === "settings" && !state.settingsLoaded) loadSettings();
                if (target === "css" && !state.cssLoaded) loadCSS();
                if (target === "admins" && !state.adminsLoaded) loadAdmins();
            });
        });
    }

    // -----------------------------------------------------------------------
    // State tracking for lazy-loading
    // -----------------------------------------------------------------------
    const state = {
        settingsLoaded: false,
        cssLoaded: false,
        adminsLoaded: false,
    };

    // ========================================================================
    // Settings tab
    // ========================================================================

    // -----------------------------------------------------------------------
    // Load current settings from the API and populate form fields.
    // -----------------------------------------------------------------------
    function loadSettings() {
        Utils.apiGet({ action: "advanced-settings-get" })
            .then(function (data) {
                var settings = data.settings || {};
                document.querySelectorAll("#settings-form [data-key]").forEach(function (input) {
                    var key = input.getAttribute("data-key");
                    if (settings[key] !== undefined && settings[key] !== null) {
                        input.value = settings[key];
                    }
                });
                state.settingsLoaded = true;
                Utils.setStatus("Settings loaded.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load settings: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Save settings: gather form values and POST to API.
    // -----------------------------------------------------------------------
    function saveSettings() {
        var settings = {};
        document.querySelectorAll("#settings-form [data-key]").forEach(function (input) {
            var key = input.getAttribute("data-key");
            var val = input.value;
            // Convert numeric fields
            if (input.type === "number" && val !== "") {
                val = parseInt(val, 10);
                if (isNaN(val)) val = input.value;
            }
            settings[key] = val;
        });

        Utils.apiPost("advanced-settings-save", { settings: settings, csrf: config.csrfToken || "" })
            .then(function () {
                Utils.setStatus("Settings saved.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save settings: " + err.message, "error");
            });
    }

    // ========================================================================
    // CSS tab
    // ========================================================================

    // -----------------------------------------------------------------------
    // Load custom CSS content from the API.
    // -----------------------------------------------------------------------
    function loadCSS() {
        Utils.apiGet({ action: "advanced-css-get" })
            .then(function (data) {
                document.getElementById("css-editor").value = data.css || "";
                state.cssLoaded = true;
                Utils.setStatus("Custom CSS loaded.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load CSS: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Save custom CSS content via the API.
    // -----------------------------------------------------------------------
    function saveCSS() {
        var css = document.getElementById("css-editor").value;
        Utils.apiPost("advanced-css-save", { css: css, csrf: config.csrfToken || "" })
            .then(function () {
                Utils.setStatus("Custom CSS saved.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save CSS: " + err.message, "error");
            });
    }

    // ========================================================================
    // Admins tab (superadmin only)
    // ========================================================================

    // -----------------------------------------------------------------------
    // Load the admin user list from the API and render the table rows.
    // -----------------------------------------------------------------------
    function loadAdmins() {
        var tbody = document.getElementById("admins-tbody");
        if (!tbody) return;

        Utils.apiGet({ action: "admins-list" })
            .then(function (data) {
                var admins = data.admins || [];
                renderAdminsTable(admins);
                state.adminsLoaded = true;
                Utils.setStatus("Admin list loaded.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load admins: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Render the admins table body from the given admin list. Each row shows
    // username, role, and action buttons (change password, delete). Superadmin
    // users cannot be deleted.
    // -----------------------------------------------------------------------
    function renderAdminsTable(admins) {
        var tbody = document.getElementById("admins-tbody");
        if (!tbody) return;

        tbody.innerHTML = "";
        admins.forEach(function (admin) {
            var tr = document.createElement("tr");

            // Username cell
            var tdName = document.createElement("td");
            tdName.textContent = admin.username;
            tr.appendChild(tdName);

            // Role cell
            var tdRole = document.createElement("td");
            tdRole.textContent = admin.role;
            tr.appendChild(tdRole);

            // Actions cell
            var tdActions = document.createElement("td");

            // Change password button
            var pwBtn = document.createElement("button");
            pwBtn.className = "advanced-btn advanced-btn-small";
            pwBtn.textContent = "Change password";
            pwBtn.addEventListener("click", function () {
                changeAdminPassword(admin.username, tdActions);
            });
            tdActions.appendChild(pwBtn);

            // Delete button (only for non-superadmin users)
            if (admin.role !== "superadmin") {
                var delBtn = document.createElement("button");
                delBtn.className = "advanced-btn advanced-btn-small advanced-btn-danger";
                delBtn.textContent = "Delete";
                delBtn.addEventListener("click", function () {
                    deleteAdmin(admin.username);
                });
                tdActions.appendChild(delBtn);
            }

            tr.appendChild(tdActions);
            tbody.appendChild(tr);
        });
    }

    // -----------------------------------------------------------------------
    // Add a new admin from the form fields, then reload the table.
    // -----------------------------------------------------------------------
    function addAdmin() {
        var username = document.getElementById("admin-new-username").value.trim();
        var password = document.getElementById("admin-new-password").value;
        var role = document.getElementById("admin-new-role").value;

        if (!username) {
            Utils.setStatus("Username is required.", "error");
            return;
        }
        if (!password) {
            Utils.setStatus("Password is required.", "error");
            return;
        }

        Utils.apiPost("admins-add", {
            username: username,
            password: password,
            role: role,
            csrf: config.csrfToken || "",
        })
            .then(function () {
                Utils.setStatus("Admin '" + username + "' added.", "ok");
                // Clear the form
                document.getElementById("admin-new-username").value = "";
                document.getElementById("admin-new-password").value = "";
                document.getElementById("admin-new-role").value = "editor";
                // Reload the list
                loadAdmins();
            })
            .catch(function (err) {
                Utils.setStatus("Failed to add admin: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Delete an admin after confirmation, then reload the table.
    // -----------------------------------------------------------------------
    function deleteAdmin(username) {
        if (!window.confirm('Delete admin "' + username + '"? This cannot be undone.')) {
            return;
        }

        Utils.apiPost("admins-delete", {
            username: username,
            csrf: config.csrfToken || "",
        })
            .then(function () {
                Utils.setStatus("Admin '" + username + "' deleted.", "ok");
                loadAdmins();
            })
            .catch(function (err) {
                Utils.setStatus("Failed to delete admin: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Show an inline password input in the actions cell using the shared
    // renderPasswordInput helper from EditorUtils.
    // -----------------------------------------------------------------------
    function changeAdminPassword(username, actionsCell) {
        Utils.renderPasswordInput(actionsCell, function (newPass, restoreUi) {
            Utils.apiPost("admins-update-password", {
                username: username,
                password: newPass,
                csrf: config.csrfToken || "",
            })
                .then(function () {
                    Utils.setStatus("Password updated for '" + username + "'.", "ok");
                    restoreUi();
                })
                .catch(function (err) {
                    Utils.setStatus("Failed to update password: " + err.message, "error");
                });
        });
    }

    // -----------------------------------------------------------------------
    // Wire up event listeners and load the default tab's data.
    // -----------------------------------------------------------------------
    function init() {
        initTabs();

        // Settings save button
        document.getElementById("settings-save").addEventListener("click", saveSettings);

        // CSS save button
        document.getElementById("css-save").addEventListener("click", saveCSS);

        // Admins add button (only exists for superadmins)
        var addBtn = document.getElementById("admins-add-btn");
        if (addBtn) {
            addBtn.addEventListener("click", addAdmin);
        }

        // Load settings on initial load (first visible tab)
        loadSettings();
    }

    // Start when DOM is ready
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
