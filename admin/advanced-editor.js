// Advanced editor: manages settings, custom CSS, and custom tags sub-tabs.

(function () {
    "use strict";

    var Utils = window.EditorUtils;

    // -----------------------------------------------------------------------
    // Sub-tab switching: toggle active tab button and show/hide panels.
    // -----------------------------------------------------------------------
    function initTabs() {
        var tabButtons = document.querySelectorAll(".advanced-tab");
        tabButtons.forEach(function (btn) {
            btn.addEventListener("click", function () {
                var target = btn.getAttribute("data-tab");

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
                if (target === "custom-tags" && !state.tagsLoaded) loadTags();
            });
        });
    }

    // -----------------------------------------------------------------------
    // State tracking for lazy-loading
    // -----------------------------------------------------------------------
    var state = {
        settingsLoaded: false,
        cssLoaded: false,
        tagsLoaded: false,
        tags: [],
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

        Utils.apiPost("advanced-settings-save", { settings: settings })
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
        Utils.apiPost("advanced-css-save", { css: css })
            .then(function () {
                Utils.setStatus("Custom CSS saved.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save CSS: " + err.message, "error");
            });
    }

    // ========================================================================
    // Custom Tags tab
    // ========================================================================

    // -----------------------------------------------------------------------
    // Load custom tags from the API and render the list.
    // -----------------------------------------------------------------------
    function loadTags() {
        Utils.apiGet({ action: "advanced-tags-get" })
            .then(function (data) {
                state.tags = data.tags || [];
                state.tagsLoaded = true;
                renderTags();
                Utils.setStatus("Custom tags loaded.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load tags: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Render the custom tags list as editable cards.
    // -----------------------------------------------------------------------
    function renderTags() {
        var container = document.getElementById("custom-tags-list");
        if (state.tags.length === 0) {
            container.innerHTML = '<p class="advanced-empty">No custom tags defined yet.</p>';
            return;
        }

        var html = "";
        state.tags.forEach(function (tag, index) {
            html += '<div class="custom-tag-card" data-index="' + index + '">'
                + '<div class="custom-tag-row">'
                +   '<label class="advanced-field custom-tag-field">'
                +     '<span class="advanced-label">Tag Name</span>'
                +     '<input type="text" class="advanced-input" data-prop="name" value="' + Utils.escapeHtml(tag.name || "") + '" placeholder="e.g. highlight">'
                +   '</label>'
                +   '<button class="advanced-btn advanced-btn-danger custom-tag-remove" title="Remove tag">&times;</button>'
                + '</div>'
                + '<label class="advanced-field">'
                +   '<span class="advanced-label">Opening HTML</span>'
                +   '<input type="text" class="advanced-input" data-prop="open" value="' + Utils.escapeHtml(tag.open || "") + '" placeholder=\'e.g. <div class="highlight">\'>'
                + '</label>'
                + '<label class="advanced-field">'
                +   '<span class="advanced-label">Closing HTML</span>'
                +   '<input type="text" class="advanced-input" data-prop="close" value="' + Utils.escapeHtml(tag.close || "") + '" placeholder="e.g. </div>">'
                + '</label>'
                + '</div>';
        });
        container.innerHTML = html;
    }

    // -----------------------------------------------------------------------
    // Read tag values back from the DOM into state.tags before saving.
    // -----------------------------------------------------------------------
    function syncTagsFromDOM() {
        var cards = document.querySelectorAll(".custom-tag-card");
        state.tags = [];
        cards.forEach(function (card) {
            var name = card.querySelector('[data-prop="name"]').value.trim();
            var open = card.querySelector('[data-prop="open"]').value;
            var close = card.querySelector('[data-prop="close"]').value;
            if (name !== "") {
                state.tags.push({ name: name, open: open, close: close });
            }
        });
    }

    // -----------------------------------------------------------------------
    // Save custom tags via the API.
    // -----------------------------------------------------------------------
    function saveTags() {
        syncTagsFromDOM();
        Utils.apiPost("advanced-tags-save", { tags: state.tags })
            .then(function () {
                Utils.setStatus("Custom tags saved.", "ok");
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save tags: " + err.message, "error");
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

        // Custom tags: add, remove, save
        document.getElementById("custom-tag-add").addEventListener("click", function () {
            syncTagsFromDOM();
            state.tags.push({ name: "", open: "", close: "" });
            renderTags();
        });

        document.getElementById("custom-tags-list").addEventListener("click", function (e) {
            if (e.target.classList.contains("custom-tag-remove")) {
                var card = e.target.closest(".custom-tag-card");
                var index = parseInt(card.getAttribute("data-index"), 10);
                syncTagsFromDOM();
                state.tags.splice(index, 1);
                renderTags();
            }
        });

        document.getElementById("custom-tags-save").addEventListener("click", saveTags);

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
