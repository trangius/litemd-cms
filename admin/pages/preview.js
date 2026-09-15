// Render previews and manage the resizable preview pane.
window.PageEditor = window.PageEditor || {};
window.PageEditor.createPreview = function (options) {
    "use strict";
    const {
        config, view, getCurrentPath, frame,
        splitter, panes, toggleButton,
    } = options;
    const { apiPost, escapeHtml } = EditorUtils;
    const state = { previewVisible: true, paneRatio: 0.5, isDraggingSplitter: false, previewDebounceTimer: null, previewRequestSeq: 0, previewAppliedSeq: 0 };
    // ----------------------------------------------------------------------------
    // Cancel any pending auto-preview timer so it does not fire.
    // ----------------------------------------------------------------------------
    function clearPreviewDebounce() {
        if (state.previewDebounceTimer !== null) {
            clearTimeout(state.previewDebounceTimer);
            state.previewDebounceTimer = null;
        }
    }

    // ----------------------------------------------------------------------------
    // Schedule a debounced auto-preview after the user stops typing (350 ms).
    // Silently renders the current editor content in the preview pane.
    // ----------------------------------------------------------------------------
    function scheduleAutoPreview() {
        if (!getCurrentPath()) {
            return;
        }
        clearPreviewDebounce();
        state.previewDebounceTimer = setTimeout(function () {
            previewCurrent({ silent: true }).catch(function () {});
        }, 350);
    }

    // ----------------------------------------------------------------------------
    // Show or hide the preview pane and re-apply the split-pane grid layout.
    // ----------------------------------------------------------------------------
    function setPreviewVisibility(visible) {
        state.previewVisible = !!visible;
        panes.classList.toggle("preview-hidden", !state.previewVisible);
        toggleButton.querySelector(".toggle-label").textContent = state.previewVisible ? "Hide Preview" : "Show Preview";
        applyPaneSizes();
    }

    // ----------------------------------------------------------------------------
    // Clamp a numeric value between a minimum and maximum.
    // ----------------------------------------------------------------------------
    function clamp(value, min, max) {
        return Math.max(min, Math.min(max, value));
    }

    // ----------------------------------------------------------------------------
    // Return true when the viewport is too narrow for a side-by-side layout
    // (at or below 1000 px).
    // ----------------------------------------------------------------------------
    function isNarrowLayout() {
        return window.matchMedia("(max-width: 1000px)").matches;
    }

    // ----------------------------------------------------------------------------
    // Recalculate and apply the CSS grid-template-columns on the editor panes
    // based on the current pane ratio, enforcing minimum pane widths.
    // ----------------------------------------------------------------------------
    function applyPaneSizes() {
        if (!state.previewVisible || isNarrowLayout()) {
            panes.style.gridTemplateColumns = "1fr";
            return;
        }

        const splitterWidth = 8;
        const minPaneWidth = 260;
        const totalWidth = panes.clientWidth;
        if (!totalWidth || totalWidth <= (minPaneWidth * 2 + splitterWidth)) {
            panes.style.gridTemplateColumns = "1fr " + splitterWidth + "px 1fr";
            return;
        }

        const maxLeft = totalWidth - splitterWidth - minPaneWidth;
        const leftWidth = clamp(totalWidth * state.paneRatio, minPaneWidth, maxLeft);
        state.paneRatio = leftWidth / totalWidth;
        panes.style.gridTemplateColumns = leftWidth + "px " + splitterWidth + "px minmax(" + minPaneWidth + "px, 1fr)";
    }

    // ----------------------------------------------------------------------------
    // Persist the current pane ratio to localStorage so it survives page
    // reloads.
    // ----------------------------------------------------------------------------
    function storePaneRatio() {
        try {
            localStorage.setItem(config.storagePrefix + ".editor.paneRatio", String(state.paneRatio));
        } catch (error) {}
    }

    // ----------------------------------------------------------------------------
    // Restore the pane ratio from localStorage (clamped to 0.25 .. 0.75).
    // ----------------------------------------------------------------------------
    function loadPaneRatio() {
        try {
            const raw = localStorage.getItem(config.storagePrefix + ".editor.paneRatio");
            if (!raw) {
                return;
            }
            const value = parseFloat(raw);
            if (!Number.isNaN(value)) {
                state.paneRatio = clamp(value, 0.25, 0.75);
            }
        } catch (error) {}
    }

    // ----------------------------------------------------------------------------
    // Recalculate the pane ratio from a pointer X position during a splitter
    // drag, then immediately apply and persist the new sizes.
    // ----------------------------------------------------------------------------
    function updatePaneRatioFromPointer(clientX) {
        if (!state.previewVisible || isNarrowLayout()) {
            return;
        }
        const rect = panes.getBoundingClientRect();
        const splitterWidth = 8;
        const minPaneWidth = 260;
        const maxLeft = rect.width - splitterWidth - minPaneWidth;
        const nextLeft = clamp(clientX - rect.left, minPaneWidth, maxLeft);
        state.paneRatio = nextLeft / rect.width;
        applyPaneSizes();
        storePaneRatio();
    }

    // ----------------------------------------------------------------------------
    // Begin a splitter drag — capture the pointer and apply the initial
    // position.
    // ----------------------------------------------------------------------------
    function startSplitterDrag(event) {
        if (!state.previewVisible || isNarrowLayout()) {
            return;
        }
        state.isDraggingSplitter = true;
        splitter.classList.add("is-dragging");
        if (typeof splitter.setPointerCapture === "function") {
            splitter.setPointerCapture(event.pointerId);
        }
        updatePaneRatioFromPointer(event.clientX);
        event.preventDefault();
    }

    // ----------------------------------------------------------------------------
    // Handle pointer-move while the splitter is being dragged — update pane
    // sizes in real time.
    // ----------------------------------------------------------------------------
    function onSplitterDrag(event) {
        if (!state.isDraggingSplitter) {
            return;
        }
        updatePaneRatioFromPointer(event.clientX);
        event.preventDefault();
    }

    // ----------------------------------------------------------------------------
    // End the splitter drag — release pointer capture and clear the dragging
    // flag.
    // ----------------------------------------------------------------------------
    function stopSplitterDrag(event) {
        if (!state.isDraggingSplitter) {
            return;
        }
        state.isDraggingSplitter = false;
        splitter.classList.remove("is-dragging");
        if (event && typeof splitter.releasePointerCapture === "function") {
            try {
                splitter.releasePointerCapture(event.pointerId);
            } catch (error) {}
        }
    }

    // ----------------------------------------------------------------------------
    // Attach pointer and resize event listeners for the split-pane splitter.
    // ----------------------------------------------------------------------------
    function bindSplitterEvents() {
        splitter.addEventListener("pointerdown", startSplitterDrag);
        window.addEventListener("pointermove", onSplitterDrag);
        window.addEventListener("pointerup", stopSplitterDrag);
        window.addEventListener("resize", applyPaneSizes);
    }

    // ----------------------------------------------------------------------------
    // Write a full HTML document into the preview iframe's srcdoc, wrapping the
    // rendered Markdown HTML with the site's stylesheet.
    // ----------------------------------------------------------------------------
    function renderPreview(html, title) {
        const previewTitle = title || getCurrentPath() || "Preview";

        // Build extra <link> tags for theme, site custom, and plugin CSS files
        var extraCssLinks = "";
        if (Array.isArray(config.previewExtraCssHrefs)) {
            for (var i = 0; i < config.previewExtraCssHrefs.length; i++) {
                extraCssLinks += "<link rel=\"stylesheet\" href=\"" + escapeHtml(config.previewExtraCssHrefs[i]) + "\">";
            }
        }

        // Build <script> tags for plugin JS (e.g. glossary tooltips, gallery
        // lightbox) so plugin markup behaves in the preview like on the site
        var pluginScripts = "";
        if (Array.isArray(config.previewPluginJsSrcs)) {
            for (var j = 0; j < config.previewPluginJsSrcs.length; j++) {
                pluginScripts += "<script src=\"" + escapeHtml(config.previewPluginJsSrcs[j]) + "\"><\/script>";
            }
        }

        const previewDoc = [
            "<!DOCTYPE html>",
            "<html lang=\"en\">",
            "<head>",
            "<meta charset=\"UTF-8\">",
            "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">",
            "<title>" + escapeHtml(previewTitle) + "</title>",
            "<base href=\"" + escapeHtml(config.previewBaseHref || "../") + "\">",
            "<link rel=\"stylesheet\" href=\"" + escapeHtml(config.previewCssHref || "../core/assets/css/styles.css") + "\">",
            extraCssLinks,
            "</head>",
            "<body" + (config.previewDarkMode ? " class=\"theme-dark\"" : "") + ">",
            "<main class=\"main-content\">",
            html || "",
            "</main>",
            pluginScripts,
            "</body>",
            "</html>",
        ].join("");
        frame.srcdoc = previewDoc;
    }

    // ----------------------------------------------------------------------------
    // Send the current editor content to the server for Markdown-to-HTML
    // rendering, then display the result in the preview iframe. Uses a
    // sequence counter to discard stale responses.
    // ----------------------------------------------------------------------------
    async function previewCurrent() {
        if (!getCurrentPath()) {
            return;
        }
        const requestSeq = ++state.previewRequestSeq;
        const response = await apiPost("preview", {
            content: view.value,
        });
        if (requestSeq < state.previewAppliedSeq) {
            return;
        }
        state.previewAppliedSeq = requestSeq;
        renderPreview(response.html || "", response.title || getCurrentPath());
    }

    return {
        clearPreviewDebounce, scheduleAutoPreview, setPreviewVisibility, loadPaneRatio, bindSplitterEvents, previewCurrent, isVisible: () => state.previewVisible, clear: () => { frame.srcdoc = ""; }
    };
};
