// Advanced editor: manages settings and custom CSS sub-tabs.

(function () {
    "use strict";

    const Utils = window.EditorUtils;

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
            });
        });
    }

    // -----------------------------------------------------------------------
    // State tracking for lazy-loading
    // -----------------------------------------------------------------------
    const state = {
        settingsLoaded: false,
        cssLoaded: false,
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
                const settings = data.settings || {};
                document.querySelectorAll("#settings-form [data-key]").forEach(function (input) {
                    const key = input.getAttribute("data-key");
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
        const settings = {};
        document.querySelectorAll("#settings-form [data-key]").forEach(function (input) {
            const key = input.getAttribute("data-key");
            let val = input.value;
            // Convert numeric fields
            if (input.type === "number" && val !== "") {
                val = parseInt(val, 10);
                if (isNaN(val)) val = input.value;
            }
            settings[key] = val;
        });

        Utils.apiPost("advanced-settings-save", { settings: settings, csrf: (window.EDITOR_CONFIG || {}).csrfToken || "" })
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
        const css = document.getElementById("css-editor").value;
        Utils.apiPost("advanced-css-save", { css: css, csrf: (window.EDITOR_CONFIG || {}).csrfToken || "" })
            .then(function () {
                Utils.setStatus("Custom CSS saved.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save CSS: " + err.message, "error");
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
