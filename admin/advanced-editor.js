// Advanced editor: manages settings and admin users sub-tabs.

(function () {
    "use strict";

    const Utils = window.EditorUtils;
    const config = window.EDITOR_CONFIG || {};

    // -----------------------------------------------------------------------
    // Sub-tab switching using the shared initTabSwitcher helper.
    // Scroll arrows are wired via initScrollableNav on the .advanced-tabs nav.
    // -----------------------------------------------------------------------
    var restoreTabs;
    function initTabs() {
        Utils.initScrollableNav(document.querySelector(".advanced-tabs"));
        restoreTabs = Utils.initTabSwitcher({
            btnSelector: ".advanced-tab",
            panelSelector: ".advanced-panel",
            tabAttr: "data-tab",
            panelPrefix: "panel-",
            storageKey: config.storagePrefix + ".advanced.activeTab",
            onSwitch: function (target) {
                if (target === "settings" && !state.settingsLoaded) loadSettings();
                if (target === "theme" && !state.themeInitialized && window.ThemeEditor) {
                    window.ThemeEditor.init();
                    state.themeInitialized = true;
                }
                if (target === "plugins" && !state.pluginsLoaded) loadPlugins();
                if (target === "admins" && !state.adminsLoaded) loadAdmins();
            },
        });
    }

    // -----------------------------------------------------------------------
    // State tracking for lazy-loading
    // -----------------------------------------------------------------------
    const state = {
        settingsLoaded: false,
        themeInitialized: false,
        pluginsLoaded: false,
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
                        if (input.type === "checkbox") {
                            input.checked = !!settings[key];
                        } else {
                            input.value = settings[key];
                        }
                    }
                });
                state.settingsLoaded = true;

                // Load the preview iframe for the Settings tab
                if (window.ThemeEditor && window.ThemeEditor.loadPreview) {
                    window.ThemeEditor.loadPreview("settings-preview-iframe");
                } else {
                    var iframe = document.getElementById("settings-preview-iframe");
                    if (iframe) iframe.src = "../";
                }
            })
            .catch(function (err) {
                alert("Failed to load settings: " + err.message);
            });
    }

    // -----------------------------------------------------------------------
    // Save settings: gather form values and POST to API.
    // -----------------------------------------------------------------------
    function saveSettings() {
        var settings = {};
        document.querySelectorAll("#settings-form [data-key]").forEach(function (input) {
            var key = input.getAttribute("data-key");
            var val;
            if (input.type === "checkbox") {
                val = input.checked ? 1 : 0;
            } else {
                val = input.value;
                // Convert numeric fields
                if (input.type === "number" && val !== "") {
                    val = parseInt(val, 10);
                    if (isNaN(val)) val = input.value;
                }
            }
            settings[key] = val;
        });

        Utils.apiPost("advanced-settings-save", { settings: settings, csrf: config.csrfToken || "" })
            .then(function () {
                // Reload the page so preview iframes pick up the new dark mode setting
                window.location.reload();
            })
            .catch(function (err) {
                alert("Failed to save settings: " + err.message);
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
            })
            .catch(function (err) {
                alert("Failed to load admins: " + err.message);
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
            pwBtn.className = "advanced-btn advanced-btn-smallall";
            pwBtn.textContent = "Change password";
            pwBtn.addEventListener("click", function () {
                changeAdminPassword(admin.username, tdActions);
            });
            tdActions.appendChild(pwBtn);

            // Delete button (only for non-superadmin users)
            if (admin.role !== "superadmin") {
                var delBtn = document.createElement("button");
                delBtn.className = "advanced-btn advanced-btn-smallall advanced-btn-danger";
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
            alert("Username is required.");
            return;
        }
        if (!password) {
            alert("Password is required.");
            return;
        }

        Utils.apiPost("admins-add", {
            username: username,
            password: password,
            role: role,
            csrf: config.csrfToken || "",
        })
            .then(function () {
                // Clear the form
                document.getElementById("admin-new-username").value = "";
                document.getElementById("admin-new-password").value = "";
                document.getElementById("admin-new-role").value = "editor";
                // Reload the list
                loadAdmins();
            })
            .catch(function (err) {
                alert("Failed to add admin: " + err.message);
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
                loadAdmins();
            })
            .catch(function (err) {
                alert("Failed to delete admin: " + err.message);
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
                    restoreUi();
                })
                .catch(function (err) {
                    alert("Failed to update password: " + err.message);
                });
        });
    }

    // ========================================================================
    // Plugins tab
    // ========================================================================

    // -----------------------------------------------------------------------
    // Fetch the plugin list from the API and render the table rows.
    // -----------------------------------------------------------------------
    function loadPlugins() {
        var tbody = document.getElementById("plugins-tbody");
        var emptyMsg = document.getElementById("plugins-empty");
        if (!tbody) return;

        tbody.innerHTML = "<tr><td colspan=\"5\">Loading...</td></tr>";

        Utils.apiGet({ action: "plugin-list" })
            .then(function (data) {
                var plugins = data.plugins || {};
                var slugs = Object.keys(plugins);

                if (slugs.length === 0) {
                    tbody.innerHTML = "";
                    if (emptyMsg) emptyMsg.hidden = false;
                    state.pluginsLoaded = true;
                    return;
                }

                if (emptyMsg) emptyMsg.hidden = true;
                tbody.innerHTML = "";

                slugs.forEach(function (slug) {
                    var p = plugins[slug];
                    var tr = document.createElement("tr");

                    // Name
                    var tdName = document.createElement("td");
                    tdName.textContent = p.name || slug;
                    tdName.setAttribute("data-plugin-slug", slug);
                    tr.appendChild(tdName);

                    // Version
                    var tdVer = document.createElement("td");
                    tdVer.textContent = p.version || "—";
                    tr.appendChild(tdVer);

                    // Description
                    var tdDesc = document.createElement("td");
                    tdDesc.textContent = p.description || "";
                    tr.appendChild(tdDesc);

                    // Status
                    var tdStatus = document.createElement("td");
                    var depsMet = !p.installed && p.dependencies_met && p.dependencies_met.met;
                    if (p.installed) {
                        tdStatus.innerHTML = "<span class=\"plugin-badge plugin-badge--installed\">Installed</span>";
                    } else if (!p.dependencies_met || !p.dependencies_met.met) {
                        tdStatus.innerHTML = "<span class=\"plugin-badge plugin-badge--available\">Requires: " + (p.dependencies_met && p.dependencies_met.missing || []).join(", ") + "</span>";
                    } else {
                        tdStatus.innerHTML = "<span class=\"plugin-badge plugin-badge--available\">Available</span>";
                    }
                    tr.appendChild(tdStatus);

                    // Actions
                    var tdActions = document.createElement("td");
                    if (p.installed) {
                        if (p.can_upgrade) {
                            var upgradeBtn = document.createElement("button");
                            upgradeBtn.className = "advanced-btn advanced-btn-small plugin-action-btn";
                            upgradeBtn.textContent = "Update database";
                            upgradeBtn.addEventListener("click", function () {
                                upgradeBtn.disabled = true;
                                Utils.apiPost("plugin-upgrade", { slug: slug, csrf: config.csrfToken })
                                    .then(function () { window.location.reload(); })
                                    .catch(function (err) { upgradeBtn.disabled = false; alert(err.message); });
                            });
                            tdActions.appendChild(upgradeBtn);
                        }
                        var unBtn = document.createElement("button");
                        unBtn.className = "advanced-btn advanced-btn-danger advanced-btn-small plugin-action-btn";
                        unBtn.textContent = "Uninstall";
                        unBtn.addEventListener("click", function () { showUninstallModal(slug, p.name || slug); });
                        tdActions.appendChild(unBtn);
                    } else {
                        var inBtn = document.createElement("button");
                        inBtn.className = "advanced-btn advanced-btn-small plugin-action-btn";
                        inBtn.textContent = "Install";
                        if (depsMet) {
                            inBtn.classList.add("advanced-btn-primary");
                            var setupFields = p.setup_fields || [];
                            inBtn.addEventListener("click", function () { installPlugin(slug, setupFields); });
                        } else {
                            inBtn.disabled = true;
                        }
                        tdActions.appendChild(inBtn);
                    }
                    tr.appendChild(tdActions);

                    tbody.appendChild(tr);
                });

                state.pluginsLoaded = true;
            })
            .catch(function (err) {
                tbody.innerHTML = "<tr><td colspan=\"5\">Error loading plugins: " + err.message + "</td></tr>";
            });
    }

    // -----------------------------------------------------------------------
    // Install a plugin. If it defines setup_fields, show a form modal first
    // to collect user input before running setup().
    // -----------------------------------------------------------------------
    function installPlugin(slug, setupFields) {
        if (setupFields && setupFields.length > 0) {
            showSetupModal(slug, setupFields);
            return;
        }
        doInstall(slug, {});
    }

    // -----------------------------------------------------------------------
    // Send the install API call with optional setup data.
    // -----------------------------------------------------------------------
    // Used for plugins without setup_fields (e.g. Gallery)
    function doInstall(slug, setupData) {
        Utils.apiPost("plugin-install", { slug: slug, setup_data: setupData, csrf: config.csrfToken })
            .then(function (response) {
                if (response && response.message) {
                    alert(response.message);
                }
                window.location.reload();
            })
            .catch(function (err) {
                alert(err.message || "Installation failed.");
            });
    }

    // -----------------------------------------------------------------------
    // Show a modal form for plugin setup fields, then install on confirm.
    // -----------------------------------------------------------------------
    function showSetupModal(slug, fields) {
        var overlay = document.getElementById("plugin-setup-overlay");
        var nameEl = document.getElementById("plugin-setup-name");
        var form = document.getElementById("plugin-setup-form");
        if (!overlay || !form) return;

        // Find the plugin name from the table
        var pluginName = slug;
        var nameCell = document.querySelector("[data-plugin-slug='" + slug + "']");
        if (nameCell) pluginName = nameCell.textContent;
        nameEl.textContent = pluginName;

        // Build form fields from the setup_fields definition
        form.innerHTML = "";
        fields.forEach(function (field) {
            var row = document.createElement("div");
            row.className = "plugin-setup-row";

            var label = document.createElement("label");
            label.textContent = field.label || field.name;
            label.setAttribute("for", "setup-" + field.name);
            row.appendChild(label);

            var input = document.createElement("input");
            input.type = field.type || "text";
            input.id = "setup-" + field.name;
            input.name = field.name;
            input.value = field.default || "";
            if (field.required) input.required = true;
            row.appendChild(input);

            form.appendChild(row);
        });

        overlay.hidden = false;

        // Wire confirm button — keep modal open on error so user can fix input
        var confirmBtn = document.getElementById("plugin-setup-confirm");
        var handler = function () {
            confirmBtn.removeEventListener("click", handler);
            confirmBtn.disabled = true;
            confirmBtn.textContent = "Installing...";

            // Collect form data
            var setupData = {};
            fields.forEach(function (field) {
                var input = document.getElementById("setup-" + field.name);
                if (input) setupData[field.name] = input.value;
            });

            // Remove any previous error message
            var existingError = form.querySelector(".plugin-setup-error");
            if (existingError) existingError.remove();

            Utils.apiPost("plugin-install", { slug: slug, setup_data: setupData, csrf: config.csrfToken })
                .then(function (response) {
                    // Show success message in the modal before reloading
                    var msg = (response && response.message) || "Plugin installed.";
                    var successEl = document.createElement("p");
                    successEl.className = "plugin-setup-success";
                    successEl.textContent = msg;
                    form.innerHTML = "";
                    form.appendChild(successEl);
                    confirmBtn.hidden = true;
                    var cancelBtn = document.getElementById("plugin-setup-cancel");
                    if (cancelBtn) cancelBtn.textContent = "OK";
                    setTimeout(function () {
                        window.location.reload();
                    }, 2000);
                })
                .catch(function (err) {
                    // Show error inside the modal and let user retry
                    var errorEl = document.createElement("p");
                    errorEl.className = "plugin-setup-error";
                    errorEl.textContent = err.message || "Installation failed.";
                    form.appendChild(errorEl);
                    confirmBtn.disabled = false;
                    confirmBtn.textContent = "Install";
                    confirmBtn.addEventListener("click", handler);
                });
        };
        confirmBtn.addEventListener("click", handler);
    }

    // -----------------------------------------------------------------------
    // Show the uninstall confirmation modal with the cleanup action list.
    // -----------------------------------------------------------------------
    function showUninstallModal(slug, name) {
        var overlay = document.getElementById("plugin-modal-overlay");
        var nameEl = document.getElementById("plugin-modal-name");
        var actionsList = document.getElementById("plugin-modal-actions");
        if (!overlay || !actionsList) return;

        nameEl.textContent = name;
        actionsList.innerHTML = "<li>Loading...</li>";
        overlay.hidden = false;

        // Fetch the uninstall manifest
        Utils.apiPost("plugin-uninstall-manifest", { slug: slug, csrf: config.csrfToken })
            .then(function (data) {
                var actions = data.actions || [];
                actionsList.innerHTML = "";
                if (actions.length === 0) {
                    actionsList.innerHTML = "<li>No cleanup actions.</li>";
                } else {
                    actions.forEach(function (a) {
                        var li = document.createElement("li");
                        li.textContent = a.description;
                        if (a.destructive) {
                            li.className = "plugin-action-destructive";
                        }
                        actionsList.appendChild(li);
                    });
                }

                // Wire confirm button for this specific slug
                var confirmBtn = document.getElementById("plugin-modal-confirm");
                var handler = function () {
                    confirmBtn.removeEventListener("click", handler);
                    overlay.hidden = true;
                    executeUninstall(slug);
                };
                confirmBtn.addEventListener("click", handler);
            })
            .catch(function (err) {
                actionsList.innerHTML = "<li>Error: " + err.message + "</li>";
            });
    }

    // -----------------------------------------------------------------------
    // Run the actual uninstall, then reload the plugin list.
    // -----------------------------------------------------------------------
    function executeUninstall(slug) {
        Utils.apiPost("plugin-uninstall-execute", { slug: slug, csrf: config.csrfToken })
            .then(function () {
                // Full reload so server-rendered nav drops any removed menu items
                window.location.reload();
            });
    }

    // -----------------------------------------------------------------------
    // Wire up event listeners and load the default tab's data.
    // -----------------------------------------------------------------------
    function init() {
        initTabs();

        // Restore the last-active sub-tab, or default to settings
        if (!restoreTabs()) loadSettings();

        // Settings save button
        document.getElementById("settings-save").addEventListener("click", saveSettings);

        // Admins add button (only exists for superadmins)
        var addBtn = document.getElementById("admins-add-btn");
        if (addBtn) {
            addBtn.addEventListener("click", addAdmin);
        }

        // Plugin setup modal: cancel button and overlay click
        var setupOverlay = document.getElementById("plugin-setup-overlay");
        var setupCancel = document.getElementById("plugin-setup-cancel");
        if (setupCancel) {
            setupCancel.addEventListener("click", function () {
                setupOverlay.hidden = true;
            });
        }
        if (setupOverlay) {
            setupOverlay.addEventListener("click", function (e) {
                if (e.target === setupOverlay) setupOverlay.hidden = true;
            });
        }

        // Plugin uninstall modal: cancel button and overlay click
        var modalOverlay = document.getElementById("plugin-modal-overlay");
        var cancelBtn = document.getElementById("plugin-modal-cancel");
        if (cancelBtn) {
            cancelBtn.addEventListener("click", function () {
                modalOverlay.hidden = true;
            });
        }
        if (modalOverlay) {
            modalOverlay.addEventListener("click", function (e) {
                if (e.target === modalOverlay) modalOverlay.hidden = true;
            });
        }

    }

    // Start when DOM is ready
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
