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

                // Remember which sub-tab is active across page reloads
                try { localStorage.setItem(config.storagePrefix + ".advanced.activeTab", target); } catch (e) {}

                // Lazy-load data when a tab is first shown
                if (target === "settings" && !state.settingsLoaded) loadSettings();
                if (target === "css" && !state.cssLoaded) loadCSS();
                if (target === "design" && !state.designLoaded) loadDesign();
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
        designLoaded: false,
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
    // Design tab
    // ========================================================================

    // Token definitions: key (matches config/design.json), label for the UI
    var DESIGN_COLORS = [
        { key: "primary_base",   label: "Primary" },
        { key: "primary_dark",   label: "Primary Dark" },
        { key: "primary_light",  label: "Primary Light" },
        { key: "text",           label: "Text" },
        { key: "text_light",     label: "Text Light" },
        { key: "background",     label: "Background" },
        { key: "background_alt", label: "Background Alt" },
        { key: "border",         label: "Border" },
    ];

    // Design tab state: theme defaults, user overrides, Google Font map,
    // and font options list (all loaded from the API — PHP is the single
    // source of truth for the font list, see Theme::$FONT_OPTIONS).
    var designDefaults = {};
    var designOverrides = {};
    var googleFontMap = {};
    var fontOptions = [];

    // -----------------------------------------------------------------------
    // Load design tokens from the API: theme defaults, user overrides, and
    // the Google Font map for preview loading.
    // -----------------------------------------------------------------------
    function loadDesign() {
        Utils.apiGet({ action: "advanced-design-get" })
            .then(function (data) {
                designDefaults = data.defaults || {};
                designOverrides = data.overrides || {};
                fontOptions = data.fontOptions || [];
                googleFontMap = data.googleFonts || {};

                // Show the active theme name
                var themeLabel = document.getElementById("design-theme-name");
                if (themeLabel) {
                    themeLabel.textContent = data.theme
                        ? "Active theme: " + data.theme
                        : "No theme active (using site defaults).";
                }

                renderDesignColors();
                renderDesignFonts();
                renderDesignShape();
                state.designLoaded = true;
                Utils.setStatus("Design loaded.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load design: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Build color picker + hex input for each color token. Shows a "custom"
    // badge when the value differs from the theme default, and a hint with
    // the theme's default color.
    // -----------------------------------------------------------------------
    function renderDesignColors() {
        var container = document.getElementById("design-colors");
        if (!container) return;
        container.innerHTML = "";

        DESIGN_COLORS.forEach(function (token) {
            var current = designOverrides[token.key] || designDefaults[token.key] || "#000000";
            var isOverridden = token.key in designOverrides;

            var field = document.createElement("div");
            field.className = "design-color-field";

            var label = document.createElement("label");
            label.className = "advanced-label";
            label.textContent = token.label;
            field.appendChild(label);

            var row = document.createElement("div");
            row.className = "design-color-row";

            // Native color picker
            var picker = document.createElement("input");
            picker.type = "color";
            picker.className = "design-color-picker";
            picker.value = current;
            picker.dataset.key = token.key;
            row.appendChild(picker);

            // Hex text input for manual entry
            var hex = document.createElement("input");
            hex.type = "text";
            hex.className = "advanced-input design-color-hex";
            hex.value = current;
            hex.dataset.key = token.key;
            hex.maxLength = 7;
            row.appendChild(hex);

            // Override indicator badge
            var indicator = document.createElement("span");
            indicator.className = "design-override-indicator";
            indicator.textContent = isOverridden ? "custom" : "";
            indicator.dataset.key = token.key;
            row.appendChild(indicator);

            field.appendChild(row);

            // Hint showing the theme default value
            if (designDefaults[token.key]) {
                var hint = document.createElement("span");
                hint.className = "advanced-hint";
                hint.textContent = "Default: " + designDefaults[token.key];
                field.appendChild(hint);
            }

            container.appendChild(field);

            // Keep the color picker and hex input in sync
            picker.addEventListener("input", function () {
                hex.value = picker.value;
                markOverride(token.key, picker.value);
            });
            hex.addEventListener("change", function () {
                var v = hex.value.trim();
                if (/^#[0-9a-fA-F]{6}$/.test(v)) {
                    picker.value = v;
                    markOverride(token.key, v);
                }
            });
        });
    }

    // -----------------------------------------------------------------------
    // Build font dropdown for heading and body fonts. Each dropdown has a
    // preview line rendered in the selected font, and loads Google Font
    // stylesheets on the fly for preview.
    // -----------------------------------------------------------------------
    function renderDesignFonts() {
        var container = document.getElementById("design-fonts");
        if (!container) return;
        container.innerHTML = "";

        var fontTokens = [
            { key: "font_heading", label: "Heading Font" },
            { key: "font_body",    label: "Body Font" },
        ];

        fontTokens.forEach(function (token) {
            var current = designOverrides[token.key] || designDefaults[token.key] || "";
            var isOverridden = token.key in designOverrides;

            var field = document.createElement("div");
            field.className = "design-font-field";

            var label = document.createElement("label");
            label.className = "advanced-label";
            label.textContent = token.label;
            field.appendChild(label);

            // Dropdown with curated font options
            var select = document.createElement("select");
            select.className = "advanced-input design-font-select";
            select.dataset.key = token.key;

            fontOptions.forEach(function (opt) {
                var option = document.createElement("option");
                option.value = opt.value;
                option.textContent = opt.label;
                if (opt.value === current || fontNamesMatch(opt.value, current)) {
                    option.selected = true;
                }
                select.appendChild(option);
            });

            field.appendChild(select);

            // Preview text rendered in the selected font
            var preview = document.createElement("div");
            preview.className = "design-font-preview";
            preview.textContent = "The quick brown fox jumps over the lazy dog";
            preview.style.fontFamily = current;
            preview.dataset.key = token.key;
            field.appendChild(preview);

            // Override indicator
            var indicator = document.createElement("span");
            indicator.className = "design-override-indicator";
            indicator.textContent = isOverridden ? "custom" : "";
            indicator.dataset.key = token.key;
            field.appendChild(indicator);

            container.appendChild(field);

            // Load Google Font for the initial value if needed
            loadGoogleFontForPreview(current);

            // Update preview and mark override on change
            select.addEventListener("change", function () {
                preview.style.fontFamily = select.value;
                markOverride(token.key, select.value);
                loadGoogleFontForPreview(select.value);
            });
        });
    }

    // -----------------------------------------------------------------------
    // Build border-radius slider with a live preview box that shows the
    // current radius applied to its corners.
    // -----------------------------------------------------------------------
    function renderDesignShape() {
        var container = document.getElementById("design-shape");
        if (!container) return;
        container.innerHTML = "";

        var current = designOverrides["border_radius"] || designDefaults["border_radius"] || "4px";
        var numVal = parseInt(current, 10) || 0;
        var isOverridden = "border_radius" in designOverrides;

        var field = document.createElement("div");
        field.className = "design-shape-field";

        var label = document.createElement("label");
        label.className = "advanced-label";
        label.textContent = "Border Radius";
        field.appendChild(label);

        var row = document.createElement("div");
        row.className = "design-shape-row";

        // Range slider 0–24px
        var slider = document.createElement("input");
        slider.type = "range";
        slider.className = "design-radius-slider";
        slider.min = "0";
        slider.max = "24";
        slider.value = numVal;
        slider.dataset.key = "border_radius";
        row.appendChild(slider);

        // Current value label
        var valueDisplay = document.createElement("span");
        valueDisplay.className = "design-radius-value";
        valueDisplay.textContent = numVal + "px";
        row.appendChild(valueDisplay);

        // Live preview box
        var previewBox = document.createElement("div");
        previewBox.className = "design-radius-preview";
        previewBox.style.borderRadius = current;
        row.appendChild(previewBox);

        field.appendChild(row);

        // Override indicator
        var indicator = document.createElement("span");
        indicator.className = "design-override-indicator";
        indicator.textContent = isOverridden ? "custom" : "";
        indicator.dataset.key = "border_radius";
        field.appendChild(indicator);

        container.appendChild(field);

        // Update preview and value label as the slider moves
        slider.addEventListener("input", function () {
            var v = slider.value + "px";
            valueDisplay.textContent = v;
            previewBox.style.borderRadius = v;
            markOverride("border_radius", v);
        });
    }

    // -----------------------------------------------------------------------
    // Mark a token key as overridden in the local state and update its badge.
    // -----------------------------------------------------------------------
    function markOverride(key, value) {
        designOverrides[key] = value;
        var ind = document.querySelector('.design-override-indicator[data-key="' + key + '"]');
        if (ind) ind.textContent = "custom";
    }

    // -----------------------------------------------------------------------
    // Compare two font-family values by their first font name, ignoring
    // quotes and fallback fonts. This handles cases where the theme default
    // is "Lora", Georgia, serif but the dropdown stores "Lora", Georgia, serif
    // with slightly different quoting.
    // -----------------------------------------------------------------------
    function fontNamesMatch(a, b) {
        function firstName(v) {
            return v.replace(/"/g, "").split(",")[0].trim().toLowerCase();
        }
        return firstName(a) === firstName(b);
    }

    // -----------------------------------------------------------------------
    // Inject a Google Fonts <link> tag into <head> for live font preview in
    // the admin. Each font only loads once (deduped by element id).
    // -----------------------------------------------------------------------
    function loadGoogleFontForPreview(fontValue) {
        for (var name in googleFontMap) {
            if (fontValue.indexOf(name) !== -1) {
                var linkId = "gf-preview-" + name.replace(/\s+/g, "-").toLowerCase();
                if (!document.getElementById(linkId)) {
                    var link = document.createElement("link");
                    link.id = linkId;
                    link.rel = "stylesheet";
                    link.href = "https://fonts.googleapis.com/css2?" + googleFontMap[name] + "&display=swap";
                    document.head.appendChild(link);
                }
                return;
            }
        }
    }

    // -----------------------------------------------------------------------
    // Save design overrides: collect only values that differ from theme
    // defaults and POST them to the API.
    // -----------------------------------------------------------------------
    function saveDesign() {
        var overridesToSave = {};
        for (var key in designOverrides) {
            if (designOverrides[key] !== designDefaults[key]) {
                overridesToSave[key] = designOverrides[key];
            }
        }

        Utils.apiPost("advanced-design-save", {
            overrides: overridesToSave,
            csrf: config.csrfToken || "",
        })
            .then(function () {
                Utils.setStatus("Design saved.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save design: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Reset all design overrides to theme defaults by deleting design.json,
    // then re-render the controls with default values.
    // -----------------------------------------------------------------------
    function resetDesign() {
        if (!window.confirm("Reset all design overrides to theme defaults?")) {
            return;
        }

        Utils.apiPost("advanced-design-reset", {
            csrf: config.csrfToken || "",
        })
            .then(function () {
                designOverrides = {};
                renderDesignColors();
                renderDesignFonts();
                renderDesignShape();
                Utils.setStatus("Design reset to theme defaults.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to reset design: " + err.message, "error");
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

        // Restore the last-active sub-tab from localStorage, or default to settings
        var restored = false;
        try {
            var saved = localStorage.getItem(config.storagePrefix + ".advanced.activeTab");
            if (saved) {
                var btn = document.querySelector('.advanced-tab[data-tab="' + saved + '"]');
                if (btn) { btn.click(); restored = true; }
            }
        } catch (e) {}
        if (!restored) loadSettings();

        // Settings save button
        document.getElementById("settings-save").addEventListener("click", saveSettings);

        // CSS save button
        document.getElementById("css-save").addEventListener("click", saveCSS);

        // Design save and reset buttons
        document.getElementById("design-save").addEventListener("click", saveDesign);
        document.getElementById("design-reset").addEventListener("click", resetDesign);

        // Admins add button (only exists for superadmins)
        var addBtn = document.getElementById("admins-add-btn");
        if (addBtn) {
            addBtn.addEventListener("click", addAdmin);
        }

    }

    // Start when DOM is ready
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
