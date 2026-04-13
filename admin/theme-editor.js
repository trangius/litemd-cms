// Theme editor: manages theme browser, design customization, and custom CSS.
// Loaded on the Advanced page and initialized lazily by advanced-editor.js
// when the "Theme" sub-tab is first shown.

(function () {
    "use strict";

    var Utils = window.EditorUtils;
    var config = window.EDITOR_CONFIG || {};

    // -----------------------------------------------------------------------
    // Nested sub-tab switching using the shared initTabSwitcher helper.
    // Uses .theme-subtab buttons and #theme-panel-* containers to avoid
    // conflicts with the parent advanced-editor tab system.
    // -----------------------------------------------------------------------
    var restoreSubtabs;
    function initSubtabs() {
        Utils.initScrollableNav(document.querySelector(".theme-subtabs"));
        restoreSubtabs = Utils.initTabSwitcher({
            btnSelector: ".theme-subtab",
            panelSelector: ".theme-subpanel",
            tabAttr: "data-subtab",
            panelPrefix: "theme-panel-",
            storageKey: config.storagePrefix + ".theme.activeTab",
            onSwitch: function (target) {
                if (target === "themes") loadThemes();
                if (target === "customize" && !state.designLoaded) loadDesign();
                if (target === "css" && !state.cssLoaded) loadCSS();

                // Reload the preview iframe in the newly-visible panel so it
                // always reflects the latest on-disk theme CSS
                var panel = document.getElementById("theme-panel-" + target);
                if (panel) {
                    var iframe = panel.querySelector(".themes-preview-iframe");
                    if (iframe && iframe.src && iframe.contentWindow) {
                        iframe.contentWindow.location.reload();
                    }
                }
            },
        });
    }

    // -----------------------------------------------------------------------
    // State tracking for lazy-loading
    // -----------------------------------------------------------------------
    var state = {
        themesLoaded: false,
        designLoaded: false,
        cssLoaded: false,
    };

    // Track which theme is currently active (updated after activation)
    var activeThemeName = "";
    // Track which theme is being previewed
    var previewThemeName = "";

    // ========================================================================
    // Themes tab
    // ========================================================================

    // -----------------------------------------------------------------------
    // Load installed themes from the API and render the card grid.
    // -----------------------------------------------------------------------
    function loadThemes() {
        Utils.apiGet({ action: "themes-list" })
            .then(function (data) {
                activeThemeName = data.active || "";
                renderThemeCards(data.themes || []);
                state.themesLoaded = true;

                // Auto-preview the active theme so the iframe isn't empty
                if (activeThemeName) {
                    previewTheme(activeThemeName);
                }
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load themes: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Render a card for each installed theme showing name, color swatches,
    // and an Active badge. Clicking a card previews it in the iframe.
    // -----------------------------------------------------------------------
    function renderThemeCards(themes) {
        var container = document.getElementById("themes-list");
        if (!container) return;
        container.innerHTML = "";

        // Put the active theme first so it always appears at the top
        var sorted = themes.slice().sort(function (a, b) {
            if (a.name === activeThemeName) return -1;
            if (b.name === activeThemeName) return 1;
            return 0;
        });

        sorted.forEach(function (theme) {
            var isActive = theme.name === activeThemeName;

            var card = document.createElement("div");
            card.className = "theme-card" + (isActive ? " is-active" : "");
            card.dataset.theme = theme.name;

            // Click the card to preview this theme
            card.addEventListener("click", function () {
                previewTheme(theme.name);
            });

            // Theme name
            var name = document.createElement("div");
            name.className = "theme-card-name";
            name.textContent = theme.name;
            card.appendChild(name);

            // Theme description
            if (theme.description) {
                var desc = document.createElement("div");
                desc.className = "theme-card-desc";
                desc.textContent = theme.description;
                card.appendChild(desc);
            }

            // Light mode swatches
            var swatchKeys = ["primary_base", "text", "background", "background_alt", "border"];

            var lightRow = document.createElement("div");
            lightRow.className = "theme-card-swatches";
            var lightLabel = document.createElement("span");
            lightLabel.className = "theme-card-swatch-label";
            lightLabel.textContent = "Light:";
            lightRow.appendChild(lightLabel);
            swatchKeys.forEach(function (key) {
                var color = (theme.tokens && theme.tokens[key]) || "#ccc";
                var swatch = document.createElement("div");
                swatch.className = "theme-card-swatch";
                swatch.style.backgroundColor = color;
                swatch.title = key.replace(/_/g, " ");
                lightRow.appendChild(swatch);
            });
            card.appendChild(lightRow);

            // Dark mode swatches (or "none" if no dark tokens)
            var darkRow = document.createElement("div");
            darkRow.className = "theme-card-swatches";
            var darkLabel = document.createElement("span");
            darkLabel.className = "theme-card-swatch-label";
            darkLabel.textContent = "Dark:";
            darkRow.appendChild(darkLabel);

            var hasDark = theme.dark && Object.keys(theme.dark).length > 0;
            if (hasDark) {
                swatchKeys.forEach(function (key) {
                    var color = theme.dark[key] || "#ccc";
                    var swatch = document.createElement("div");
                    swatch.className = "theme-card-swatch";
                    swatch.style.backgroundColor = color;
                    swatch.title = key.replace(/_/g, " ") + " (dark)";
                    darkRow.appendChild(swatch);
                });
            } else {
                var noneLabel = document.createElement("span");
                noneLabel.className = "theme-card-swatch-none";
                noneLabel.textContent = "none";
                darkRow.appendChild(noneLabel);
            }
            card.appendChild(darkRow);

            // Action row: Active badge or Activate button (same width)
            var actions = document.createElement("div");
            actions.className = "theme-card-actions";

            if (isActive) {
                var badge = document.createElement("span");
                badge.className = "theme-card-badge";
                badge.innerHTML = '<svg width="14" height="14" viewBox="0 0 20 20" style="vertical-align:-2px;margin-right:4px"><path d="M5 10l3 3 7-7" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Active';
                actions.appendChild(badge);
            } else {
                var activateBtn = document.createElement("button");
                activateBtn.className = "advanced-btn advanced-btn-small";
                activateBtn.innerHTML = '<svg width="14" height="14" viewBox="0 0 20 20" style="vertical-align:-2px;margin-right:4px"><circle cx="10" cy="10" r="7" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M7 10l2.5 2.5L13 8" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Activate';
                activateBtn.addEventListener("click", function (e) {
                    e.stopPropagation();
                    activateTheme(theme.name);
                });
                actions.appendChild(activateBtn);
            }

            card.appendChild(actions);
            container.appendChild(card);
        });
    }

    // -----------------------------------------------------------------------
    // Load the public site into an iframe with a given theme applied. Fetches
    // a short-lived preview token, then sets the iframe src. Used by both
    // the Themes browser and the Customize tab.
    // -----------------------------------------------------------------------
    // After a preview iframe loads, force theme-dark on or off based on the
    // preview_dark_mode setting so it doesn't inherit the visitor's preference.
    // Uses { once: true } so repeated loadPreview calls don't stack listeners.
    function syncPreviewDarkMode(iframe) {
        if (!iframe) return;
        iframe.addEventListener("load", function () {
            try {
                var body = iframe.contentDocument && iframe.contentDocument.body;
                if (body) {
                    body.classList.toggle("theme-dark", !!config.previewDarkMode);
                }
            } catch (e) { /* cross-origin — ignore */ }
        }, { once: true });
    }

    function loadPreview(iframeId, themeName) {
        // Skip if no theme name — avoids "Invalid theme name" API error
        if (!themeName) {
            var iframe = document.getElementById(iframeId);
            if (iframe) { syncPreviewDarkMode(iframe); iframe.src = "../"; }
            return;
        }
        Utils.apiGet({ action: "theme-preview-token", theme: themeName })
            .then(function (data) {
                var iframe = document.getElementById(iframeId);
                if (iframe) {
                    syncPreviewDarkMode(iframe);
                    iframe.src = "../?_preview_theme=" + encodeURIComponent(themeName) + "&_pt=" + encodeURIComponent(data.token);
                }
            })
            .catch(function () {
                var iframe = document.getElementById(iframeId);
                if (iframe) { syncPreviewDarkMode(iframe); iframe.src = "../"; }
            });
    }

    // -----------------------------------------------------------------------
    // Preview a theme in the Themes browser. Loads the preview and highlights
    // the card being previewed.
    // -----------------------------------------------------------------------
    function previewTheme(themeName) {
        previewThemeName = themeName;

        loadPreview("themes-preview-iframe", themeName);

        // Highlight the previewing card
        document.querySelectorAll(".theme-card").forEach(function (c) {
            c.classList.toggle("is-previewing", c.dataset.theme === themeName);
        });

    }

    // -----------------------------------------------------------------------
    // Activate a theme by calling the API, then refresh the card list.
    // -----------------------------------------------------------------------
    function activateTheme(themeName) {
        Utils.apiPost("theme-activate", { theme: themeName, csrf: config.csrfToken || "" })
            .then(function () {
                activeThemeName = themeName;
                // Force the Customize tab to reload with the new theme's defaults
                state.designLoaded = false;

                // Animate the activated card sliding to the top before re-rendering
                var card = document.querySelector('.theme-card[data-theme="' + themeName + '"]');
                var container = document.getElementById("themes-list");
                if (card && container && container.firstElementChild !== card) {
                    var cardRect = card.getBoundingClientRect();
                    var firstRect = container.firstElementChild.getBoundingClientRect();
                    var dy = cardRect.top - firstRect.top;

                    // Slide the activated card up
                    card.style.transition = "transform 0.35s ease";
                    card.style.transform = "translateY(-" + dy + "px)";
                    card.style.zIndex = "1";
                    card.style.position = "relative";

                    // Push the cards above it down to make room
                    var siblings = Array.from(container.children);
                    var cardIndex = siblings.indexOf(card);
                    for (var i = 0; i < cardIndex; i++) {
                        var sib = siblings[i];
                        var sibHeight = sib.getBoundingClientRect().height;
                        var gap = parseFloat(getComputedStyle(container).gap) || 0;
                        sib.style.transition = "transform 0.35s ease";
                        sib.style.transform = "translateY(" + (cardRect.height + gap) + "px)";
                    }

                    // After animation, re-render with new order
                    setTimeout(function () {
                        loadThemes();
                    }, 380);
                } else {
                    loadThemes();
                }

            })
            .catch(function (err) {
                Utils.setStatus("Failed to activate theme: " + err.message, "error");
            });
    }

    // ========================================================================
    // Customize Theme tab (design tokens)
    // ========================================================================

    // All preview iframe IDs across the admin. Used by reloadAllPreviews()
    // to refresh every iframe after a design save or reset.
    var ALL_PREVIEW_IFRAMES = [
        "themes-preview-iframe",
        "customize-preview-iframe",
        "css-preview-iframe",
        "settings-preview-iframe",
    ];

    // -----------------------------------------------------------------------
    // Reload all preview iframes with a fresh preview token. Called after
    // design save/reset so every tab reflects the latest state.
    // -----------------------------------------------------------------------
    function reloadAllPreviews() {
        if (!activeThemeName) return;
        ALL_PREVIEW_IFRAMES.forEach(function (id) {
            loadPreview(id, activeThemeName);
        });
    }

    // Maps design token keys to CSS custom property names for live preview
    var TOKEN_TO_CSS = {
        primary_base: "--primary-base", primary_dark: "--primary-dark",
        primary_light: "--primary-light", text: "--text", text_light: "--text-light",
        background: "--background", background_alt: "--background-alt",
        border: "--border", font_heading: "--font-heading", font_body: "--font-body",
        border_radius: "--border-radius",
    };

    // Token definitions paired by row for the two-column layout
    var DESIGN_COLOR_ROWS = [
        [{ key: "primary_base",   label: "Primary" },       { key: "primary_dark",   label: "Primary Dark" }],
        [{ key: "primary_light",  label: "Primary Light" },  { key: "border",         label: "Border" }],
        [{ key: "text",           label: "Text" },           { key: "text_light",     label: "Text Light" }],
        [{ key: "background",     label: "Background" },     { key: "background_alt", label: "Background Alt" }],
    ];

    // Design tab state: theme defaults (light + dark), user overrides
    // (light + dark), Google Font map, and font options list (all loaded
    // from the API — PHP is the single source of truth for the font list).
    var designDefaults = {};
    var designOverrides = {};
    var darkDefaults = {};
    var darkOverrides = {};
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
                darkDefaults = data.darkDefaults || {};
                darkOverrides = data.darkOverrides || {};
                fontOptions = data.fontOptions || [];
                googleFontMap = data.googleFonts || {};

                // Set activeThemeName in case we got here before loadThemes ran
                if (data.theme && !activeThemeName) {
                    activeThemeName = data.theme;
                }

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
                loadPreview("customize-preview-iframe", activeThemeName);
                state.designLoaded = true;
            })
            .catch(function (err) {
                Utils.setStatus("Failed to load design: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Build a single color picker + hex input row for a token. Returns the
    // field element. The onchange callback receives (key, value).
    // -----------------------------------------------------------------------
    function buildColorField(token, defaults, overrides, onchange) {
        var current = overrides[token.key] || defaults[token.key] || "#000000";
        var isOverridden = token.key in overrides;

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
        row.appendChild(picker);

        // Hex text input for manual entry
        var hex = document.createElement("input");
        hex.type = "text";
        hex.className = "advanced-input design-color-hex";
        hex.value = current;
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
        if (defaults[token.key]) {
            var hint = document.createElement("span");
            hint.className = "advanced-hint";
            hint.textContent = "Default: " + defaults[token.key];
            field.appendChild(hint);
        }

        // Keep the color picker and hex input in sync
        picker.addEventListener("input", function () {
            hex.value = picker.value;
            onchange(token.key, picker.value);
        });
        hex.addEventListener("change", function () {
            var v = hex.value.trim();
            if (/^#[0-9a-fA-F]{6}$/.test(v)) {
                picker.value = v;
                onchange(token.key, v);
            }
        });

        return field;
    }

    // -----------------------------------------------------------------------
    // Render the color section: light mode on top, dark mode below. Each
    // section renders two color fields per row using DESIGN_COLOR_ROWS.
    // Dark mode section only appears if the theme has dark tokens.
    // -----------------------------------------------------------------------
    function renderDesignColors() {
        var container = document.getElementById("design-colors");
        if (!container) return;
        container.innerHTML = "";

        // Builds a grid from DESIGN_COLOR_ROWS with two fields per row
        function buildGrid(defaults, overrides, onchange) {
            var grid = document.createElement("div");
            grid.className = "design-color-grid";
            DESIGN_COLOR_ROWS.forEach(function (row) {
                var rowEl = document.createElement("div");
                rowEl.className = "design-color-pair";
                row.forEach(function (token) {
                    rowEl.appendChild(buildColorField(token, defaults, overrides, onchange));
                });
                grid.appendChild(rowEl);
            });
            return grid;
        }

        // Light mode section (heading inside the box)
        var lightSection = document.createElement("div");
        lightSection.className = "design-light-section";
        var lightHeading = document.createElement("div");
        lightHeading.className = "design-mode-heading";
        lightHeading.textContent = "Light Mode";
        lightSection.appendChild(lightHeading);
        lightSection.appendChild(buildGrid(designDefaults, designOverrides, markOverride));
        container.appendChild(lightSection);

        // Dark mode section (only if the theme defines dark tokens)
        var hasDark = Object.keys(darkDefaults).length > 0;
        if (hasDark) {
            var darkSection = document.createElement("div");
            darkSection.className = "design-dark-section";
            var darkHeading = document.createElement("div");
            darkHeading.className = "design-mode-heading";
            darkHeading.textContent = "Dark Mode";
            darkSection.appendChild(darkHeading);
            darkSection.appendChild(buildGrid(darkDefaults, darkOverrides, markDarkOverride));
            container.appendChild(darkSection);
        }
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

        // Range slider 0-24px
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
    // Mark a light mode token as overridden and push to the preview iframe.
    // -----------------------------------------------------------------------
    function markOverride(key, value) {
        designOverrides[key] = value;
        var cssVar = TOKEN_TO_CSS[key];
        if (cssVar) {
            try {
                var iframe = document.getElementById("customize-preview-iframe");
                if (iframe && iframe.contentDocument && iframe.contentDocument.documentElement) {
                    iframe.contentDocument.documentElement.style.setProperty(cssVar, value);
                }
            } catch (e) {}
        }
    }

    // -----------------------------------------------------------------------
    // Mark a dark mode token as overridden and push to the preview iframe
    // by injecting/updating a <style> element with body.theme-dark overrides.
    // -----------------------------------------------------------------------
    function markDarkOverride(key, value) {
        darkOverrides[key] = value;
        pushDarkTokensToPreview();
    }

    // -----------------------------------------------------------------------
    // Build a body.theme-dark { ... } style block from all dark overrides
    // and inject it into the customize preview iframe.
    // -----------------------------------------------------------------------
    function pushDarkTokensToPreview() {
        try {
            var iframe = document.getElementById("customize-preview-iframe");
            if (!iframe || !iframe.contentDocument) return;
            var doc = iframe.contentDocument;

            // Merge dark defaults with dark overrides
            var merged = {};
            for (var k in darkDefaults) merged[k] = darkDefaults[k];
            for (var k2 in darkOverrides) merged[k2] = darkOverrides[k2];

            // Build CSS declarations
            var decls = [];
            for (var key in merged) {
                var cssVar = TOKEN_TO_CSS[key];
                if (cssVar && merged[key]) {
                    decls.push(cssVar + ": " + merged[key]);
                }
            }

            // Inject or update the style element
            var styleId = "dark-preview-overrides";
            var styleEl = doc.getElementById(styleId);
            if (!styleEl) {
                styleEl = doc.createElement("style");
                styleEl.id = styleId;
                doc.head.appendChild(styleEl);
            }
            styleEl.textContent = decls.length
                ? "body.theme-dark { " + decls.join("; ") + "; }"
                : "";
        } catch (e) {}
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
                var href = "https://fonts.googleapis.com/css2?" + googleFontMap[name] + "&display=swap";
                var linkId = "gf-preview-" + name.replace(/\s+/g, "-").toLowerCase();

                // Load in the admin page for the control preview text
                if (!document.getElementById(linkId)) {
                    var link = document.createElement("link");
                    link.id = linkId;
                    link.rel = "stylesheet";
                    link.href = href;
                    document.head.appendChild(link);
                }

                // Also load in the customize preview iframe
                try {
                    var iframe = document.getElementById("customize-preview-iframe");
                    if (iframe && iframe.contentDocument) {
                        var iframeLinkId = "gf-" + name.replace(/\s+/g, "-").toLowerCase();
                        if (!iframe.contentDocument.getElementById(iframeLinkId)) {
                            var iframeLink = iframe.contentDocument.createElement("link");
                            iframeLink.id = iframeLinkId;
                            iframeLink.rel = "stylesheet";
                            iframeLink.href = href;
                            iframe.contentDocument.head.appendChild(iframeLink);
                        }
                    }
                } catch (e) {}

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

        // Light mode overrides
        for (var key in designOverrides) {
            if (designOverrides[key] !== designDefaults[key]) {
                overridesToSave[key] = designOverrides[key];
            }
        }

        // Dark mode overrides (stored with dark_ prefix)
        for (var dk in darkOverrides) {
            if (darkOverrides[dk] !== darkDefaults[dk]) {
                overridesToSave["dark_" + dk] = darkOverrides[dk];
            }
        }

        Utils.apiPost("advanced-design-save", {
            overrides: overridesToSave,
            csrf: config.csrfToken || "",
        })
            .then(function () {
                reloadAllPreviews();
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save design: " + err.message, "error");
            });
    }

    // -----------------------------------------------------------------------
    // Reset all design overrides to theme defaults by deleting design-overrides.css,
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
                darkOverrides = {};
                renderDesignColors();
                renderDesignFonts();
                renderDesignShape();
                loadPreview("customize-preview-iframe", activeThemeName);
                reloadAllPreviews();
            })
            .catch(function (err) {
                Utils.setStatus("Failed to reset design: " + err.message, "error");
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
                loadPreview("css-preview-iframe", activeThemeName);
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
            })
            .catch(function (err) {
                Utils.setStatus("Failed to save CSS: " + err.message, "error");
            });
    }

    // ========================================================================
    // Initialization
    // ========================================================================

    // -----------------------------------------------------------------------
    // Wire up event listeners and load the default tab's data.
    // -----------------------------------------------------------------------
    function init() {
        initSubtabs();

        // Restore the last-active sub-sub-tab, or default to themes
        if (!restoreSubtabs()) loadThemes();

        // CSS save button
        document.getElementById("css-save").addEventListener("click", saveCSS);

        // Design save and reset buttons
        document.getElementById("design-save").addEventListener("click", saveDesign);
        document.getElementById("design-reset").addEventListener("click", resetDesign);

    }

    // Expose init so advanced-editor.js can call it when the Theme tab is shown
    window.ThemeEditor = {
        init: init,
        loadPreview: function (iframeId) { loadPreview(iframeId, activeThemeName); },
        reloadAllPreviews: reloadAllPreviews,
    };
})();
