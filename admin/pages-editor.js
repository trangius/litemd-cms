// Page editor IIFE — manages the markdown file editor, live preview, syntax
// highlighting, file tree, and resizable split-pane layout.
(function () {
    "use strict";

    // Editor configuration supplied by the server-rendered page
    const config = window.EDITOR_CONFIG || {};

    // Centralised mutable state for the editor session
    //
    // Multiple files can be open at once, each shown as a tab. Every tab keeps
    // its own CodeMirror EditorState (so doc, cursor, scroll and undo history
    // are preserved when switching), plus the server `baseline` (for draft
    // comparison) and a `dirty` flag. `currentPath` and `dirty` below are
    // kept as mirrors of the active tab so the rest of the editor code, which
    // reads them, keeps working unchanged.
    const state = {
        files: [],
        tabs: [],          // [{ path, baseline, baseHash, cmState, dirty }]
        activeTab: null,   // path of the active tab, or null when none open
        currentPath: null,
        dirty: false,
        previewVisible: true,
        paneRatio: 0.5,
        isDraggingSplitter: false,
        previewDebounceTimer: null,
        previewRequestSeq: 0,
        previewAppliedSeq: 0,
        draftDebounceTimer: null,
    };

    // Re-evaluates the tab strip's shared scroll arrows; set by initScrollableNav
    // in bindEvents. No-op until then so early renderTabs calls are harmless.
    let tabScrollUpdate = function () {};

    // Cached references to frequently-accessed DOM elements
    const elements = {
        currentFile: document.getElementById("current-file"),
        dirtyIndicator: document.getElementById("dirty-indicator"),
        statusMessage: document.getElementById("status-message"),
        editorHighlight: null,
        editorText: null, // set below after CodeMirror init
        editorPanes: document.querySelector(".editor-panes"),
        paneSplitter: document.getElementById("pane-splitter"),
        previewFrame: document.getElementById("preview-frame"),
        togglePreviewButton: document.getElementById("toggle-preview-btn"),
        historyButton: document.getElementById("history-btn"),
        saveButton: document.getElementById("save-btn"),
    };

    // ----------------------------------------------------------------------------
    // Initialize CodeMirror 6 in place of the textarea. Creates a wrapper object
    // on elements.editorText that mimics the textarea API so existing code works.
    // ----------------------------------------------------------------------------
    // ----------------------------------------------------------------------------
    // The shared markdown editing extensions (highlighting, custom tags, front
    // matter, line wrapping). Used by both the main editor and the conflict
    // dialog's merge pane so the two stay visually identical.
    // ----------------------------------------------------------------------------
    function markdownBaseExtensions() {
        const CM = window.CM;
        return [
            CM.basicSetup,
            CM.markdown({ base: { parser: CM.mdParserNoHTML }, completeHTMLTags: false }),
            CM.syntaxHighlighting(CM.mdHighlight),
            CM.createCustomTagPlugin(config.customTagNames || []),
            CM.frontMatterPlugin,
            CM.EditorView.lineWrapping,
        ];
    }

    // ----------------------------------------------------------------------------
    // Build a fresh CodeMirror EditorState for a document. Each open tab owns one
    // of these, so the single shared view can swap between them (preserving each
    // tab's cursor, scroll and undo history). Adds the main editor's dirty/preview
    // listener and the Mod-s save shortcut on top of the shared base extensions.
    // ----------------------------------------------------------------------------
    function makeEditorState(doc) {
        const CM = window.CM;
        return CM.EditorState.create({
            doc: doc || "",
            extensions: markdownBaseExtensions().concat([
                CM.EditorView.updateListener.of(function (update) {
                    if (update.docChanged && state.currentPath) {
                        setDirty(true);
                        updateEditorButtons();
                        scheduleAutoPreview();
                        scheduleDraftSave();
                    }
                }),
                CM.keymap.of([{
                    key: "Mod-s",
                    run: function () {
                        clearPreviewDebounce();
                        saveCurrent().catch(handleError);
                        return true;
                    }
                }]),
            ]),
        });
    }

    // ----------------------------------------------------------------------------
    (function initCodeMirror() {
        const textarea = document.getElementById("editor-text");
        const container = textarea.parentNode;
        const CM = window.CM;

        const cmView = new CM.EditorView({
            state: makeEditorState(""),
            parent: container,
        });

        // Hide the original textarea
        textarea.style.display = "none";

        // Create a wrapper that mimics textarea API for existing code
        elements.editorText = {
            _cm: cmView,
            get value() { return cmView.state.doc.toString(); },
            set value(text) {
                cmView.dispatch({
                    changes: { from: 0, to: cmView.state.doc.length, insert: text || "" }
                });
            },
            get selectionStart() { return cmView.state.selection.main.from; },
            get selectionEnd() { return cmView.state.selection.main.to; },
            set selectionStart(pos) {
                cmView.dispatch({ selection: { anchor: pos, head: cmView.state.selection.main.to } });
            },
            set selectionEnd(pos) {
                cmView.dispatch({ selection: { anchor: cmView.state.selection.main.from, head: pos } });
            },
            focus: function () { cmView.focus(); },
            setRangeText: function (text, start, end, mode) {
                cmView.dispatch({ changes: { from: start, to: end, insert: text } });
                if (mode === "end") {
                    const newPos = start + text.length;
                    cmView.dispatch({ selection: { anchor: newPos } });
                } else if (mode === "select") {
                    cmView.dispatch({ selection: { anchor: start, head: start + text.length } });
                }
            },
            dispatchEvent: function () {
                // No-op — CodeMirror handles its own events via updateListener
            },
            addEventListener: function () {
                // No-op — input/scroll events handled by CodeMirror
            },
        };
    })();

    // Shared utilities from editor-utils.js
    const escapeHtml = EditorUtils.escapeHtml;
    const handleError = EditorUtils.handleError;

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
        if (!state.currentPath) {
            return;
        }
        clearPreviewDebounce();
        state.previewDebounceTimer = setTimeout(function () {
            previewCurrent({ silent: true }).catch(function () {});
        }, 350);
    }

    const apiGet = EditorUtils.apiGet;
    const apiPost = EditorUtils.apiPost;

    // ----------------------------------------------------------------------------
    // Mark or clear the editor's "dirty" flag and update the UI to reflect
    // whether there are unsaved changes.
    // ----------------------------------------------------------------------------
    function setDirty(isDirty) {
        state.dirty = isDirty;
        // Mirror the flag onto the active tab and re-render the tab strip only
        // when the dirty state actually flips (so we don't rebuild it on every
        // keystroke while it stays dirty).
        const tab = getActiveTab();
        const changed = tab && tab.dirty !== isDirty;
        if (tab) {
            tab.dirty = isDirty;
        }
        elements.dirtyIndicator.textContent = isDirty ? "Unsaved changes" : "";
        elements.saveButton.disabled = !state.currentPath || !isDirty;
        if (changed) {
            renderTabs();
        }
    }

    // ----------------------------------------------------------------------------
    // Synchronise the enabled/disabled state and labels of the toolbar buttons
    // (toggle preview, history, save) with the current editor state.
    // ----------------------------------------------------------------------------
    function updateEditorButtons() {
        const hasFile = !!state.currentPath;
        elements.togglePreviewButton.disabled = !hasFile;
        elements.togglePreviewButton.querySelector(".toggle-label").textContent = state.previewVisible ? "Hide Preview" : "Show Preview";
        elements.historyButton.disabled = !hasFile;
        elements.saveButton.disabled = !hasFile || !state.dirty || !!(getActiveTab() && getActiveTab().saving);
    }

    // ----------------------------------------------------------------------------
    // Show or hide the preview pane and re-apply the split-pane grid layout.
    // ----------------------------------------------------------------------------
    function setPreviewVisibility(visible) {
        state.previewVisible = !!visible;
        elements.editorPanes.classList.toggle("preview-hidden", !state.previewVisible);
        elements.togglePreviewButton.querySelector(".toggle-label").textContent = state.previewVisible ? "Hide Preview" : "Show Preview";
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
            elements.editorPanes.style.gridTemplateColumns = "1fr";
            return;
        }

        const splitterWidth = 8;
        const minPaneWidth = 260;
        const totalWidth = elements.editorPanes.clientWidth;
        if (!totalWidth || totalWidth <= (minPaneWidth * 2 + splitterWidth)) {
            elements.editorPanes.style.gridTemplateColumns = "1fr " + splitterWidth + "px 1fr";
            return;
        }

        const maxLeft = totalWidth - splitterWidth - minPaneWidth;
        const leftWidth = clamp(totalWidth * state.paneRatio, minPaneWidth, maxLeft);
        state.paneRatio = leftWidth / totalWidth;
        elements.editorPanes.style.gridTemplateColumns = leftWidth + "px " + splitterWidth + "px minmax(" + minPaneWidth + "px, 1fr)";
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
        const rect = elements.editorPanes.getBoundingClientRect();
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
        elements.paneSplitter.classList.add("is-dragging");
        if (typeof elements.paneSplitter.setPointerCapture === "function") {
            elements.paneSplitter.setPointerCapture(event.pointerId);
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
        elements.paneSplitter.classList.remove("is-dragging");
        if (event && typeof elements.paneSplitter.releasePointerCapture === "function") {
            try {
                elements.paneSplitter.releasePointerCapture(event.pointerId);
            } catch (error) {}
        }
    }

    // ----------------------------------------------------------------------------
    // Attach pointer and resize event listeners for the split-pane splitter.
    // ----------------------------------------------------------------------------
    function bindSplitterEvents() {
        elements.paneSplitter.addEventListener("pointerdown", startSplitterDrag);
        window.addEventListener("pointermove", onSplitterDrag);
        window.addEventListener("pointerup", stopSplitterDrag);
        window.addEventListener("resize", applyPaneSizes);
    }

    // ----------------------------------------------------------------------------
    // Apply syntax-highlighting spans to inline Markdown tokens (code, bold,
    // italic, links, and HTML tags) within a single already-escaped HTML line.
    // Uses placeholders to prevent nested replacements from interfering.
    // ----------------------------------------------------------------------------
    function applyInlineMarkdownTokens(lineHtml) {
        const placeholders = [];
        lineHtml = lineHtml.replace(/`([^`]+)`/g, function (match, code) {
            const token = "%%CODE" + placeholders.length + "%%";
            placeholders.push('<span class="md-code-inline">`' + code + "`</span>");
            return token;
        });
        lineHtml = lineHtml.replace(/(\*\*\*|___)(.+?)\1/g, '<span class="md-bold md-italic">$1$2$1</span>');
        lineHtml = lineHtml.replace(/(\*\*|__)(.+?)\1/g, '<span class="md-bold">$1$2$1</span>');
        lineHtml = lineHtml.replace(/(\*|_)([^*_][^\n]*?)\1/g, '<span class="md-italic">$1$2$1</span>');
        lineHtml = lineHtml.replace(/\[([^\]]+)\]\(([^)]+)\)/g, function (match, text, url) {
            return '<span class="md-link-bracket">[</span><span class="md-link-text">' + text + '</span><span class="md-link-bracket">]</span><span class="md-link-paren">(</span><span class="md-link-url">' + url + '</span><span class="md-link-paren">)</span>';
        });
        lineHtml = lineHtml.replace(/(&lt;\/?[a-zA-Z][\w:-]*(?:\s+[^&<>]*?)?\/?&gt;)/g, '<span class="md-tag">$1</span>');
        lineHtml = lineHtml.replace(/%%CODE(\d+)%%/g, function (match, idx) {
            return placeholders[Number(idx)] || match;
        });
        return lineHtml;
    }

    // ----------------------------------------------------------------------------
    // Convert raw Markdown text into syntax-highlighted HTML for the overlay
    // editor. Handles fenced code blocks, headings, blockquotes, lists,
    // horizontal rules, and inline tokens.
    // ----------------------------------------------------------------------------
    function highlightMarkdown(markdown) {
        const lines = String(markdown || "").replace(/\r\n?/g, "\n").split("\n");
        const rendered = [];
        let inFence = false;
        for (let i = 0; i < lines.length; i++) {
            const escaped = escapeHtml(lines[i]);
            if (/^\s*```/.test(lines[i])) {
                inFence = !inFence;
                rendered.push('<span class="md-code-fence">' + escaped + "</span>");
                continue;
            }
            if (inFence) {
                rendered.push('<span class="md-code-line">' + escaped + "</span>");
                continue;
            }
            if (/^\s*([-*_])(?:\s*\1){2,}\s*$/.test(lines[i])) {
                rendered.push('<span class="md-hr">' + escaped + "</span>");
                continue;
            }
            const headingMatch = escaped.match(/^(\s{0,3})(#{1,6})(\s+)(.*)$/);
            if (headingMatch) {
                const lvl = headingMatch[2].length;
                rendered.push(headingMatch[1] + '<span class="md-hash">' + headingMatch[2] + "</span>" + headingMatch[3] + '<span class="md-heading-' + lvl + '">' + applyInlineMarkdownTokens(headingMatch[4]) + "</span>");
                continue;
            }
            const quoteMatch = escaped.match(/^(\s*)(>+)(\s?)(.*)$/);
            if (quoteMatch) {
                rendered.push(quoteMatch[1] + '<span class="md-quote-marker">' + quoteMatch[2] + "</span>" + quoteMatch[3] + applyInlineMarkdownTokens(quoteMatch[4]));
                continue;
            }
            const listMatch = escaped.match(/^(\s*)([-*+]|\d+\.)(\s+)(.*)$/);
            if (listMatch) {
                rendered.push(listMatch[1] + '<span class="md-list-marker">' + listMatch[2] + "</span>" + listMatch[3] + applyInlineMarkdownTokens(listMatch[4]));
                continue;
            }
            rendered.push(applyInlineMarkdownTokens(escaped));
        }
        return rendered.join("\n");
    }


    // ----------------------------------------------------------------------------
    // Create the shared file browser for the sidebar. Handles folder navigation,
    // breadcrumb, drag & drop, multi-select, and folder create/delete.
    // ----------------------------------------------------------------------------
    const fileBrowser = new FileBrowser({
        containerEl: document.getElementById("pages-browser-container"),
        rootLabel: "content",
        apiUrl: config.apiUrl,
        primaryAction: "new",
        primaryLabel: "Page",
        moveAction: "page-move",
        moveFolderAction: "page-move-folder",
        moveButton: true,
        createFolderAction: "page-create-folder",
        deleteFolderAction: "page-delete-folder",
        renameFolderAction: "page-rename-folder",
        sortStorageKey: config.storagePrefix + ".editor.pagesSort",
        folderStorageKey: config.storagePrefix + ".editor.pagesFolder",
        renderFileItem: function (file, isSelected, viewMode, isActive) {
            let cls = "fb-file-item";
            if (isSelected) cls += " selected";
            if (isActive) cls += " active";
            // Small menu-lines sign on pages that appear in at least one menu.
            // menuRank is a number for pages in a menu, null otherwise (set in
            // refreshFileList from the list API's per-file menuRank).
            const inMenu = typeof file.menuRank === "number"
                ? '<svg class="fb-menu-sign" width="12" height="12" viewBox="0 0 20 20" aria-hidden="true"><title>In a menu</title><line x1="4" y1="6" x2="16" y2="6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><line x1="4" y1="10" x2="16" y2="10" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><line x1="4" y1="14" x2="16" y2="14" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>'
                : '';
            return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
                + '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>'
                + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
                + inMenu
                + EditorUtils.unpublishedDot(file)
                + '</div>';
        },
        onFileClick: function (file) {
            openFile(file.path).catch(handleError);
        },
        onPrimaryAction: function (folder) {
            createNewFile().catch(handleError);
        },
        onSelectionChange: function () {},
        onFolderChange: function () {},
        onDelete: function (files, folders) {
            deleteSelectedPages(files, folders).catch(handleError);
        },
        onRename: function (path) {
            renameSelectedPage(path).catch(handleError);
        },
        onDuplicate: function (path) {
            // refreshFileList (not loadFiles) so the open file isn't reopened
            EditorUtils.duplicateFile("page-duplicate", path, fileBrowser, refreshFileList);
        },
        onFileMoved: function (fromPath, toPath) {
            // Re-point the open tab (and its draft) if the moved file was open,
            // preserving its unsaved content.
            rekeyTab(fromPath, toPath);
        },
        onFolderMoved: function (fromFolder, toFolder) {
            // Remap every open tab that lived inside the moved folder. Snapshot
            // the paths first since rekeyTab mutates state.tabs.
            const affected = state.tabs
                .filter(function (t) { return t.path.indexOf(fromFolder + "/") === 0; })
                .map(function (t) { return t.path; });
            affected.forEach(function (from) {
                rekeyTab(from, toFolder + from.substring(fromFolder.length));
            });
        },
        onRefresh: function () {
            loadFiles().catch(handleError);
            if (typeof loadLogTail === "function") loadLogTail();
        },
    });

    // ----------------------------------------------------------------------------
    // Re-render the file browser with current data.
    // ----------------------------------------------------------------------------
    function renderFileList() {
        fileBrowser.render();
    }

    // ----------------------------------------------------------------------------
    // Write a full HTML document into the preview iframe's srcdoc, wrapping the
    // rendered Markdown HTML with the site's stylesheet.
    // ----------------------------------------------------------------------------
    function renderPreview(html, title) {
        const previewTitle = title || state.currentPath || "Preview";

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
        elements.previewFrame.srcdoc = previewDoc;
    }

    // ----------------------------------------------------------------------------
    // Choose the best file to open by default: "index.md" at the root, then
    // any nested index.md, then the first file in the list.
    // ----------------------------------------------------------------------------
    function preferredDefaultFile(files) {
        if (!Array.isArray(files) || files.length === 0) {
            return null;
        }
        if (files.indexOf("index.md") !== -1) {
            return "index.md";
        }
        for (let i = 0; i < files.length; i++) {
            if (/\/index\.md$/i.test(files[i])) {
                return files[i];
            }
        }
        return files[0];
    }

    // ----------------------------------------------------------------------------
    // Fetch the file list from the API and push it into the file browser, then
    // re-render. Refreshes the created/modified timestamps so date-based sorting
    // reflects the latest save. Does NOT touch the open file — safe to call after
    // a save to make the just-edited page jump to the top of an "Edited" sort.
    // ----------------------------------------------------------------------------
    async function refreshFileList() {
        const response = await apiGet({ action: "list" });
        state.files = Array.isArray(response.files) ? response.files : [];
        const pageFolders = Array.isArray(response.folders) ? response.folders : [];
        const nonEmptyFolders = Array.isArray(response.nonEmptyFolders) ? response.nonEmptyFolders : [];
        // Per-file sort metadata (modified time + menu rank) for the sort dropdown
        const fileTimes = response.times || {};
        fileBrowser.setData(
            state.files.map(function (f) {
                const times = fileTimes[f] || {};
                return {
                    path: f,
                    name: f.split("/").pop(),
                    modified: times.modified || 0,
                    menuRank: typeof times.menuRank === "number" ? times.menuRank : null,
                    published: times.published,
                };
            }),
            pageFolders,
            nonEmptyFolders
        );
        renderFileList();
    }

    // ----------------------------------------------------------------------------
    // Refresh the file tree, drop any open tabs whose file no longer exists, and
    // optionally open a specific file. When asked to select nothing and there are
    // no tabs open, fall back to opening a sensible default file.
    // ----------------------------------------------------------------------------
    async function loadFiles(selectPath) {
        await refreshFileList();
        reconcileTabs();

        if (selectPath && state.files.indexOf(selectPath) !== -1) {
            await openFile(selectPath);
            return;
        }
        if (state.tabs.length === 0) {
            const def = preferredDefaultFile(state.files);
            if (def) {
                await openFile(def);
            } else {
                showEmptyEditor();
                elements.currentFile.textContent = "No markdown files found";
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Close any open tabs whose underlying file has disappeared from the file
    // list (e.g. deleted elsewhere). Drafts are left untouched here — explicit
    // deletes clear their own drafts.
    // ----------------------------------------------------------------------------
    function reconcileTabs() {
        const gone = state.tabs
            .filter(function (t) { return state.files.indexOf(t.path) === -1; })
            .map(function (t) { return t.path; });
        gone.forEach(function (p) { removeTab(p); });
    }

    // ----------------------------------------------------------------------------
    // Find an open tab by path, or its index, or the active tab. Path is the
    // unique key for a tab (a file can only be open once).
    // ----------------------------------------------------------------------------
    function findTab(path) {
        for (let i = 0; i < state.tabs.length; i++) {
            if (state.tabs[i].path === path) {
                return state.tabs[i];
            }
        }
        return null;
    }
    function indexOfTab(path) {
        for (let i = 0; i < state.tabs.length; i++) {
            if (state.tabs[i].path === path) {
                return i;
            }
        }
        return -1;
    }
    function getActiveTab() {
        return findTab(state.activeTab);
    }

    // ----------------------------------------------------------------------------
    // Build a tab object for a path. `serverContent` is kept as the baseline (the
    // published/saved version, for later diffing). If a local draft exists and
    // differs from it, the draft is silently restored into the tab's editor state
    // and the tab starts dirty — so a restored tab shows its unsaved dot right
    // away, without waiting to be clicked. A stale draft equal to the server is
    // cleaned up.
    // ----------------------------------------------------------------------------
    function buildTab(path, serverContent, serverHash) {
        let content = serverContent;
        let dirty = false;
        const draft = loadDraft(path);
        if (draft && draft.content !== serverContent) {
            content = draft.content;
            dirty = true;
        } else if (draft) {
            clearDraft(path);
        }
        return {
            path: path,
            baseline: dirty ? (typeof draft.baseline === "string" ? draft.baseline : null) : serverContent,
            // sha1 of the server version this tab is based on; sent back on save
            // so the server can detect a conflict (see saveCurrent).
            baseHash: dirty ? (draft.baseHash || "unknown-draft-base") : (serverHash || ""),
            cmState: makeEditorState(content),
            dirty: dirty,
        };
    }

    // ----------------------------------------------------------------------------
    // Open a file in a tab: if it is already open just activate that tab.
    // Otherwise fetch the file, create a new tab, and activate it. Switching
    // between already-open tabs never discards anything.
    // ----------------------------------------------------------------------------
    async function openFile(path) {
        if (!path) {
            return;
        }
        const existing = findTab(path);
        if (existing) {
            activateTab(existing.path);
            return;
        }

        // Loading file silently — no status message needed
        const response = await apiGet({ action: "get", path: path });
        const tab = buildTab(response.path, response.content || "", response.contentHash);
        state.tabs.push(tab);
        activateTab(tab.path);
    }

    // ----------------------------------------------------------------------------
    // Make a tab the active one: stash the outgoing tab's live editor state,
    // swap the shared view to the target's state, sync the mirror fields and UI
    // (toolbar path, dirty indicator, sidebar highlight), render the strip, and
    // refresh the preview. Finally offer to restore a draft the first time a tab
    // is activated.
    // ----------------------------------------------------------------------------
    function activateTab(path) {
        // Re-activating the current tab is a no-op. Crucially, it must NOT run
        // the setState below, which would replace the live editor with the tab's
        // last-stashed state and discard unsaved edits made since.
        if (state.activeTab === path) {
            return;
        }
        const target = findTab(path);
        if (!target) {
            return;
        }
        const cm = elements.editorText._cm;

        // Save the live state back into the tab we are leaving (if it still
        // exists — a closed/removed active tab clears state.activeTab first) and
        // flush its draft so edits within the debounce window are not lost.
        const outgoing = getActiveTab();
        if (outgoing && outgoing.path !== path) {
            outgoing.cmState = cm.state;
            flushDraft(outgoing, cm.state.doc.toString());
        }

        state.activeTab = path;
        cm.setState(target.cmState);
        state.currentPath = path;
        state.dirty = target.dirty;
        elements.currentFile.textContent = path;
        elements.dirtyIndicator.textContent = target.dirty ? "Unsaved changes" : "";
        fileBrowser.setActivePath(path);
        fileBrowser.setSelectedPaths([path]);
        renderFileList();
        updateEditorButtons();
        renderTabs();
        scrollActiveTabIntoView();
        saveOpenTabs();
        previewCurrent().catch(handleError);
    }

    // ----------------------------------------------------------------------------
    // Close a tab. If it has unsaved changes, confirm first. Closing a tab is a
    // deliberate action, so we throw the local draft away — drafts are only a
    // safety net for accidental loss (browser/tab killed), not deliberate closes.
    // ----------------------------------------------------------------------------
    function closeTab(path) {
        const tab = findTab(path);
        if (!tab) {
            return;
        }
        if (tab.dirty && !window.confirm("Discard unsaved changes to \"" + path + "\"?")) {
            return;
        }
        clearDraft(path);
        removeTab(path);
    }

    // ----------------------------------------------------------------------------
    // Remove a tab without prompting (used by closeTab after confirmation, and
    // when the underlying file is deleted/renamed away). Activates the left
    // neighbour if the active tab was removed, or shows the empty editor when no
    // tabs remain.
    // ----------------------------------------------------------------------------
    function removeTab(path) {
        const idx = indexOfTab(path);
        if (idx === -1) {
            return;
        }
        const wasActive = state.activeTab === path;
        state.tabs.splice(idx, 1);
        if (wasActive) {
            // Clear activeTab so activateTab does not try to stash into the
            // tab we just removed.
            state.activeTab = null;
            if (state.tabs.length) {
                activateTab(state.tabs[Math.max(0, idx - 1)].path);
            } else {
                showEmptyEditor();
            }
        } else {
            renderTabs();
            saveOpenTabs();
        }
    }

    // ----------------------------------------------------------------------------
    // Reset the editor to the "nothing open" state (no tabs left).
    // ----------------------------------------------------------------------------
    function showEmptyEditor() {
        state.activeTab = null;
        state.currentPath = null;
        state.dirty = false;
        elements.editorText._cm.setState(makeEditorState(""));
        elements.currentFile.textContent = "No file selected";
        elements.dirtyIndicator.textContent = "";
        fileBrowser.setActivePath(null);
        renderFileList();
        updateEditorButtons();
        renderTabs();
        elements.previewFrame.srcdoc = "";
        saveOpenTabs();
    }

    // ----------------------------------------------------------------------------
    // Re-point an open tab (and its stored draft) at a new path after a rename
    // or move, keeping the active-tab mirror fields in sync.
    // ----------------------------------------------------------------------------
    function rekeyTab(fromPath, toPath) {
        const tab = findTab(fromPath);
        if (!tab) {
            return;
        }
        tab.path = toPath;
        // Carry any unsaved draft over to the new path.
        const draft = loadDraft(fromPath);
        if (draft) {
            try {
                localStorage.setItem(draftKey(toPath), JSON.stringify(draft));
            } catch (e) {}
            clearDraft(fromPath);
        }
        if (state.activeTab === fromPath) {
            state.activeTab = toPath;
            state.currentPath = toPath;
            elements.currentFile.textContent = toPath;
            fileBrowser.setActivePath(toPath);
        }
        renderTabs();
        saveOpenTabs();
    }

    // ----------------------------------------------------------------------------
    // Render the tab strip from state.tabs, marking the active and dirty tabs.
    // ----------------------------------------------------------------------------
    function renderTabs() {
        const strip = document.getElementById("tab-strip");
        if (!strip) {
            return;
        }
        let html = "";
        for (let i = 0; i < state.tabs.length; i++) {
            const t = state.tabs[i];
            const name = t.path.split("/").pop();
            let cls = "editor-tab";
            if (t.path === state.activeTab) cls += " active";
            if (t.dirty) cls += " dirty";
            html += '<div class="' + cls + '" data-path="' + escapeHtml(t.path) + '" title="' + escapeHtml(t.path) + '">'
                + '<span class="tab-dirty-dot" aria-hidden="true"></span>'
                + '<span class="tab-name">' + escapeHtml(name) + '</span>'
                + '<button type="button" class="tab-close" aria-label="Close ' + escapeHtml(name) + '">&times;</button>'
                + '</div>';
        }
        strip.innerHTML = html;
        // Re-evaluate the shared scroll arrows now the tab set changed.
        tabScrollUpdate();
    }

    // ----------------------------------------------------------------------------
    // Scroll the active tab into view within the strip (e.g. after switching to
    // a tab that is currently scrolled off-screen).
    // ----------------------------------------------------------------------------
    function scrollActiveTabIntoView() {
        const strip = document.getElementById("tab-strip");
        if (!strip) {
            return;
        }
        const el = strip.querySelector(".editor-tab.active");
        if (el && el.scrollIntoView) {
            el.scrollIntoView({ inline: "nearest", block: "nearest" });
        }
    }

    // ----------------------------------------------------------------------------
    // Create a tab for a path by fetching its server content, WITHOUT activating
    // it. Used when restoring the saved set of open tabs on load.
    // ----------------------------------------------------------------------------
    async function createTabFromServer(path) {
        if (findTab(path)) {
            return;
        }
        const response = await apiGet({ action: "get", path: path });
        state.tabs.push(buildTab(response.path, response.content || "", response.contentHash));
        renderTabs();
    }

    // ----------------------------------------------------------------------------
    // Save the current file's content to the server via the API. The server
    // records the previous version in the version store before overwriting.
    // Sends the tab's baseHash so the server can detect a mid-air collision; on a
    // 409 conflict we hand off to the resolution dialog instead of clobbering.
    // ----------------------------------------------------------------------------
    function tabContent(tab) {
        return getActiveTab() === tab ? elements.editorText.value : tab.cmState.doc.toString();
    }

    async function saveCurrent() {
        const savedTab = getActiveTab();
        if (!savedTab || savedTab.saving) return;
        const savedPath = savedTab.path;
        const savedContent = tabContent(savedTab);
        savedTab.saving = true;
        updateEditorButtons();
        let response, error;
        try {
            response = await apiPost("save", {
                path: savedPath,
                content: savedContent,
                baseHash: savedTab.baseHash,
                csrf: config.csrfToken || "",
            });
        } catch (err) {
            error = err;
        } finally {
            savedTab.saving = false;
            updateEditorButtons();
        }
        // A closed, moved, or replaced tab no longer owns this response.
        if (findTab(savedPath) !== savedTab) return;
        const latestContent = tabContent(savedTab);
        if (error) {
            if (error.status === 409 && error.payload && error.payload.conflict) {
                handleSaveConflict(savedTab, error.payload, latestContent);
                return;
            }
            throw error;
        }
        savedTab.baseline = savedContent;
        savedTab.baseHash = response.contentHash || savedTab.baseHash;
        savedTab.dirty = latestContent !== savedContent;
        if (savedTab.dirty) {
            writeDraft(savedPath, latestContent);
        } else {
            clearDraft(savedPath);
        }
        if (getActiveTab() === savedTab) {
            setDirty(savedTab.dirty);
            updateEditorButtons();
        }
        renderTabs();
        if (response.unchanged) return;
        refreshFileList().catch(handleError);
        loadLogTail();
    }

    let conflictOverlay = null;
    let conflict = null;

    // ----------------------------------------------------------------------------
    // Build the 3-pane merge editor once (reused across conflicts). Top: your
    // version and the server's, each clash line group carrying a checkbox to send
    // it into the result. Bottom: the assembled Result, with per-clash
    // yours/server/both buttons and editable slots. Listeners are delegated.
    // ----------------------------------------------------------------------------
    function ensureMergeModal() {
        if (conflictOverlay) {
            return;
        }
        conflictOverlay = EditorUtils.createModalOverlay({
            modalClass: "conflict-modal",
            title: "This page was changed while you were editing",
            onClose: closeConflict,
            bodyHtml:
                '<p class="conflict-intro">Someone else saved changes to this page. '
                + 'Their changes to lines you didn’t touch are kept by default — untick any you don’t want. '
                + 'Where you both edited the same lines, pick which to keep (or both). '
                + 'Everything flows into the Result below, which you can also edit. Then Save.</p>'
                + '<div class="merge3-top">'
                + '<div class="merge3-col"><div class="merge3-label">Your version</div>'
                + '<div class="merge3-pane" id="merge3-yours"></div></div>'
                + '<div class="merge3-col"><div class="merge3-label">Server’s version</div>'
                + '<div class="merge3-pane" id="merge3-server"></div></div>'
                + '</div>'
                + '<div class="merge3-label">Result (editable)</div>'
                + '<div class="merge3-pane merge3-result" id="merge3-result"></div>'
                + '<div class="create-modal-actions">'
                + '<button type="button" class="create-modal-btn" data-action="cancel">Cancel</button>'
                + '<button type="button" class="create-modal-btn create-modal-btn-primary" data-action="save">Save</button>'
                + '</div>',
        });

        // Footer Cancel / Save.
        conflictOverlay.querySelector(".create-modal-actions").addEventListener("click", function (e) {
            const btn = e.target.closest("button[data-action]");
            if (!btn) return;
            if (btn.getAttribute("data-action") === "save") resolveConflictSave();
            else closeConflict();
        });

        // A clash checkbox in a top pane toggles whether that side feeds the result.
        function onSideToggle(e) {
            const cb = e.target.closest(".merge3-check");
            if (!cb || !conflict) return;
            const c = conflict.clashes[parseInt(cb.getAttribute("data-clash"), 10)];
            c.edited = null;
            if (cb.getAttribute("data-side") === "mine") c.takeMine = cb.checked;
            else c.takeServer = cb.checked;
            renderResultPane();
        }
        conflictOverlay.querySelector("#merge3-yours").addEventListener("change", onSideToggle);
        conflictOverlay.querySelector("#merge3-server").addEventListener("change", onSideToggle);

        // Result pane: per-clash yours/server/both buttons, and editable slots.
        const resultEl = conflictOverlay.querySelector("#merge3-result");
        resultEl.addEventListener("click", function (e) {
            const btn = e.target.closest(".merge3-take");
            if (!btn || !conflict) return;
            const c = conflict.clashes[parseInt(btn.getAttribute("data-clash"), 10)];
            const which = btn.getAttribute("data-take");
            c.edited = null;
            c.takeMine = which === "mine" || which === "both";
            c.takeServer = which === "server" || which === "both";
            renderResultPane();
            syncSideChecks();
        });
        resultEl.addEventListener("input", function (e) {
            const slot = e.target.closest(".merge3-slot[contenteditable]");
            if (!slot || !conflict) return;
            // innerText preserves line breaks; null stays null only until edited.
            conflict.clashes[parseInt(slot.getAttribute("data-clash"), 10)].edited = slot.innerText;
        });

        // Mirror vertical scrolling between the two top panes (parallel views).
        const yoursEl = conflictOverlay.querySelector("#merge3-yours");
        const serverEl = conflictOverlay.querySelector("#merge3-server");
        let syncing = false;
        function mirror(from, to) {
            return function () {
                if (syncing) return;
                syncing = true;
                to.scrollTop = from.scrollTop;
                syncing = false;
            };
        }
        yoursEl.addEventListener("scroll", mirror(yoursEl, serverEl));
        serverEl.addEventListener("scroll", mirror(serverEl, yoursEl));
    }

    // ----------------------------------------------------------------------------
    // Open the 3-pane editor for a tab: build per-clash state from the merge
    // regions (default to your version), render all three panes, and show it.
    // ----------------------------------------------------------------------------
    function openMergeEditor(tab, serverHash, regions, serverContent) {
        ensureMergeModal();
        const clashes = [];
        for (let i = 0; i < regions.length; i++) {
            if (regions[i].clash) {
                // Incoming = only the server changed these lines (you didn't), so
                // default to keeping it (matches the old silent auto-merge); a real
                // clash defaults to keeping yours so their version is opt-in.
                const incoming = regions[i].incoming === true;
                clashes.push({
                    mine: regions[i].clash.mine,
                    server: regions[i].clash.server,
                    takeMine: !incoming,
                    takeServer: incoming,
                    incoming: incoming,
                    edited: null,
                });
            }
        }
        conflict = { tab: tab, serverHash: serverHash, serverContent: serverContent, regions: regions, clashes: clashes };
        renderSidePane("mine");
        renderSidePane("server");
        renderResultPane();
        conflictOverlay.hidden = false;
    }

    // The resolved lines for clash k: the manual edit if any, else the checked
    // sides joined (yours then server).
    function clashResolvedLines(k) {
        const c = conflict.clashes[k];
        if (c.edited !== null) return c.edited === "" ? [] : c.edited.split("\n");
        const out = [];
        if (c.takeMine) for (let i = 0; i < c.mine.length; i++) out.push(c.mine[i]);
        if (c.takeServer) for (let i = 0; i < c.server.length; i++) out.push(c.server[i]);
        return out;
    }

    function ctxLineHtml(line) {
        return '<div class="merge3-line merge3-line--ctx">' + escapeHtml(line) + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Render one top pane (side = "mine" | "server"): the full content for that
    // side — agreed lines as context, each clash's lines as a highlighted group
    // with a checkbox that sends them into the result.
    // ----------------------------------------------------------------------------
    function renderSidePane(side) {
        const el = conflictOverlay.querySelector(side === "mine" ? "#merge3-yours" : "#merge3-server");
        let html = "", k = -1;
        for (let r = 0; r < conflict.regions.length; r++) {
            const region = conflict.regions[r];
            if (region.ok) {
                // Show this side's actual lines (server/mine can differ from the
                // merged result where only one side changed those lines).
                const okLines = side === "mine" ? region.mine : region.server;
                for (let i = 0; i < okLines.length; i++) html += ctxLineHtml(okLines[i]);
                continue;
            }
            k++;
            const c = conflict.clashes[k];
            const lines = side === "mine" ? c.mine : c.server;
            const checked = side === "mine" ? c.takeMine : c.takeServer;
            html += '<div class="merge3-clash">'
                + '<label class="merge3-clash-head"><input type="checkbox" class="merge3-check" data-clash="'
                + k + '" data-side="' + side + '"' + (checked ? " checked" : "") + '> use these lines</label>';
            for (let i = 0; i < lines.length; i++) {
                html += '<div class="merge3-line merge3-line--clash">' + escapeHtml(lines[i]) + '</div>';
            }
            html += '</div>';
        }
        el.innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Render the Result pane: agreed lines as context, each clash as an editable
    // slot (filled from the checked sides) with yours/server/both buttons.
    // ----------------------------------------------------------------------------
    function renderResultPane() {
        const el = conflictOverlay.querySelector("#merge3-result");
        let html = "", k = -1;
        for (let r = 0; r < conflict.regions.length; r++) {
            const region = conflict.regions[r];
            if (region.ok) {
                for (let i = 0; i < region.ok.length; i++) html += ctxLineHtml(region.ok[i]);
                continue;
            }
            k++;
            const c = conflict.clashes[k];
            const auto = c.edited === null;
            const onMine = auto && c.takeMine && !c.takeServer ? " is-on" : "";
            const onServer = auto && c.takeServer && !c.takeMine ? " is-on" : "";
            const onBoth = auto && c.takeMine && c.takeServer ? " is-on" : "";
            html += '<div class="merge3-slot-wrap">'
                + '<div class="merge3-region-label merge3-region-label--' + (c.incoming ? 'incoming' : 'clash') + '">'
                + (c.incoming ? 'Incoming change — someone else edited these lines' : 'You both edited these lines')
                + '</div>'
                + '<div class="merge3-take-bar">take: '
                + '<button type="button" class="merge3-take' + onMine + '" data-clash="' + k + '" data-take="mine">yours</button>'
                + '<button type="button" class="merge3-take' + onServer + '" data-clash="' + k + '" data-take="server">server</button>'
                + '<button type="button" class="merge3-take' + onBoth + '" data-clash="' + k + '" data-take="both">both</button>'
                + '</div>'
                + '<div class="merge3-slot" contenteditable="true" data-clash="' + k + '">'
                + escapeHtml(clashResolvedLines(k).join("\n")) + '</div>'
                + '</div>';
        }
        el.innerHTML = html;
    }

    // Reflect the current take state onto the top-pane checkboxes without a full
    // re-render (keeps their scroll position).
    function syncSideChecks() {
        if (!conflict) return;
        const checks = conflictOverlay.querySelectorAll(".merge3-check");
        for (let i = 0; i < checks.length; i++) {
            const cb = checks[i];
            const c = conflict.clashes[parseInt(cb.getAttribute("data-clash"), 10)];
            cb.checked = cb.getAttribute("data-side") === "mine" ? c.takeMine : c.takeServer;
        }
    }

    // ----------------------------------------------------------------------------
    // Longest-common-subsequence of two line arrays, returned as matched [i,j]
    // index pairs (the unchanged anchor lines). A common prefix/suffix is trimmed
    // first and a guard caps the DP table so very large files degrade gracefully.
    // ----------------------------------------------------------------------------
    function lcsPairs(A, B) {
        const n = A.length, m = B.length;
        const pairs = [];
        let s = 0;
        const maxS = Math.min(n, m);
        while (s < maxS && A[s] === B[s]) { pairs.push([s, s]); s++; }
        let ea = n, eb = m;
        const suffix = [];
        while (ea > s && eb > s && A[ea - 1] === B[eb - 1]) { ea--; eb--; suffix.push([ea, eb]); }
        const midN = ea - s, midM = eb - s;
        if (midN > 0 && midM > 0 && midN * midM <= 1000000) {
            const dp = [];
            for (let i = 0; i <= midN; i++) dp.push(new Uint32Array(midM + 1));
            for (let i = midN - 1; i >= 0; i--) {
                for (let j = midM - 1; j >= 0; j--) {
                    dp[i][j] = A[s + i] === B[s + j]
                        ? dp[i + 1][j + 1] + 1
                        : Math.max(dp[i + 1][j], dp[i][j + 1]);
                }
            }
            let i = 0, j = 0;
            while (i < midN && j < midM) {
                if (A[s + i] === B[s + j]) { pairs.push([s + i, s + j]); i++; j++; }
                else if (dp[i + 1][j] >= dp[i][j + 1]) i++;
                else j++;
            }
        }
        suffix.reverse();
        for (let k = 0; k < suffix.length; k++) pairs.push(suffix[k]);
        return pairs;
    }

    // ----------------------------------------------------------------------------
    // Shallow array equality (line arrays).
    // ----------------------------------------------------------------------------
    function arraysEqual(x, y) {
        if (x.length !== y.length) return false;
        for (let i = 0; i < x.length; i++) {
            if (x[i] !== y[i]) return false;
        }
        return true;
    }

    // ----------------------------------------------------------------------------
    // Three-way line merge of base (the version you started from), server (current
    // on disk), and mine (your edits). Lines unchanged in both base→server and
    // base→mine are stable anchors; between anchors, if only one side changed we
    // take that side, and if both changed differently it is a clash. A segment
    // only the server changed (you left those lines as the base) is also returned
    // as a clash, flagged `incoming: true` (with mine === the base lines), so it
    // can be reviewed rather than merged in silently. Returns an array of regions:
    // { ok: [lines] } or { clash: { server: [lines], mine: [lines] }, incoming? }.
    // ----------------------------------------------------------------------------
    function diff3(baseText, serverText, mineText) {
        const O = baseText.split("\n");
        const A = serverText.split("\n");
        const B = mineText.split("\n");
        const oToA = {}, oToB = {};
        lcsPairs(O, A).forEach(function (p) { oToA[p[0]] = p[1]; });
        lcsPairs(O, B).forEach(function (p) { oToB[p[0]] = p[1]; });

        const regions = [];
        // An ok region carries the agreed result plus what each side actually has
        // there. They differ when only one side changed those lines: e.g. a
        // line only you changed has result = your line but server = the base
        // line — so the side panes must render server/mine, not ok, to show each
        // version truthfully.
        function pushOk(resultLines, serverLines, mineLines) {
            if (resultLines.length === 0 && serverLines.length === 0 && mineLines.length === 0) return;
            const last = regions[regions.length - 1];
            if (last && last.ok) {
                for (let i = 0; i < resultLines.length; i++) last.ok.push(resultLines[i]);
                for (let i = 0; i < serverLines.length; i++) last.server.push(serverLines[i]);
                for (let i = 0; i < mineLines.length; i++) last.mine.push(mineLines[i]);
            } else {
                regions.push({ ok: resultLines.slice(), server: serverLines.slice(), mine: mineLines.slice() });
            }
        }
        let prevO = -1, prevA = -1, prevB = -1;
        function emitSegment(nextO, nextA, nextB) {
            const oSeg = O.slice(prevO + 1, nextO);
            const aSeg = A.slice(prevA + 1, nextA);
            const bSeg = B.slice(prevB + 1, nextB);
            if (aSeg.length === 0 && bSeg.length === 0) return;
            if (arraysEqual(aSeg, oSeg)) pushOk(bSeg, aSeg, bSeg);   // only you changed → result=yours; server still has aSeg (= base)
            else if (arraysEqual(bSeg, oSeg)) regions.push({ clash: { server: aSeg, mine: bSeg }, incoming: true }); // only the server changed these lines — surface it for review (mine === base)
            else if (arraysEqual(aSeg, bSeg)) pushOk(aSeg, aSeg, bSeg);  // same change both sides
            else regions.push({ clash: { server: aSeg, mine: bSeg } });
        }
        // Stable anchors: base lines unchanged in BOTH server and mine.
        for (let oi = 0; oi < O.length; oi++) {
            if (Object.prototype.hasOwnProperty.call(oToA, oi)
                && Object.prototype.hasOwnProperty.call(oToB, oi)) {
                emitSegment(oi, oToA[oi], oToB[oi]);
                pushOk([O[oi]], [O[oi]], [O[oi]]);   // an anchor line is identical on all sides
                prevO = oi; prevA = oToA[oi]; prevB = oToB[oi];
            }
        }
        emitSegment(O.length, A.length, B.length);
        return regions;
    }

    // ----------------------------------------------------------------------------
    // True if the merge has any clash region needing manual resolution.
    // ----------------------------------------------------------------------------
    function regionsHaveClash(regions) {
        for (let i = 0; i < regions.length; i++) {
            if (regions[i].clash) return true;
        }
        return false;
    }

    // ----------------------------------------------------------------------------
    // Save the given content for a tab against the server's current version: adopt
    // the server hash as the new base so the save passes the conflict check, then
    // save (the server records its prior version in history first).
    // ----------------------------------------------------------------------------
    function saveResolved(tab, content, serverHash, serverContent) {
        activateTab(tab.path);
        elements.editorText.value = content;
        tab.baseHash = serverHash;
        tab.baseline = serverContent;
        writeDraft(tab.path, content);
        saveCurrent().catch(handleError);
    }

    // ----------------------------------------------------------------------------
    // Handle a save conflict (the server's 409 payload). Three-way merge base +
    // server + yours: if nothing overlaps, apply and save silently; otherwise open
    // the 3-pane resolver.
    // ----------------------------------------------------------------------------
    function handleSaveConflict(tab, payload, mine) {
        if (!tab) return;
        // Legacy drafts lack a trustworthy ancestor; require an explicit choice.
        const regions = typeof tab.baseline !== "string"
            ? [{ clash: { mine: mine.split("\n"), server: (payload.serverContent || "").split("\n") } }]
            : diff3(tab.baseline, payload.serverContent || "", mine || "");
        if (!regionsHaveClash(regions)) {
            // Non-overlapping — merge the server's changes in and save quietly.
            const out = [];
            for (let i = 0; i < regions.length; i++) {
                for (let j = 0; j < regions[i].ok.length; j++) out.push(regions[i].ok[j]);
            }
            saveResolved(tab, out.join("\n"), payload.serverHash, payload.serverContent);
            return;
        }
        openMergeEditor(tab, payload.serverHash, regions, payload.serverContent);
    }

    function closeConflict() {
        if (conflictOverlay) {
            conflictOverlay.hidden = true;
        }
        conflict = null;
    }

    // ----------------------------------------------------------------------------
    // Assemble the final text from the regions and each clash's resolution, then
    // save it against the server's version.
    // ----------------------------------------------------------------------------
    function resolveConflictSave() {
        if (!conflict) {
            closeConflict();
            return;
        }
        const out = [];
        let k = -1;
        for (let r = 0; r < conflict.regions.length; r++) {
            const region = conflict.regions[r];
            if (region.ok) {
                for (let i = 0; i < region.ok.length; i++) out.push(region.ok[i]);
            } else {
                k++;
                const lines = clashResolvedLines(k);
                for (let i = 0; i < lines.length; i++) out.push(lines[i]);
            }
        }
        const tab = conflict.tab;
        const serverHash = conflict.serverHash;
        const serverContent = conflict.serverContent;
        closeConflict();
        saveResolved(tab, out.join("\n"), serverHash, serverContent);
    }

    // ----------------------------------------------------------------------------
    // Send the current editor content to the server for Markdown-to-HTML
    // rendering, then display the result in the preview iframe. Uses a
    // sequence counter to discard stale responses.
    // ----------------------------------------------------------------------------
    async function previewCurrent(options) {
        const opts = options || {};
        if (!state.currentPath) {
            return;
        }
        const requestSeq = ++state.previewRequestSeq;
        const response = await apiPost("preview", {
            content: elements.editorText.value,
        });
        if (requestSeq < state.previewAppliedSeq) {
            return;
        }
        state.previewAppliedSeq = requestSeq;
        renderPreview(response.html || "", response.title || state.currentPath);
    }

    // ----------------------------------------------------------------------------
    // Extract a "file" query-string parameter from the current URL so the
    // editor can open a specific file on load.
    // ----------------------------------------------------------------------------
    function parseInitialFileFromUrl() {
        const params = new URLSearchParams(window.location.search);
        const file = params.get("file");
        return file && file.trim() !== "" ? file.trim() : null;
    }

    // ----------------------------------------------------------------------------
    // Persist the set of open tab paths and the active tab to localStorage so the
    // whole working set is reopened on the next visit (surviving tab close and
    // logout/login). The per-file draft store keeps the unsaved content itself.
    // ----------------------------------------------------------------------------
    function saveOpenTabs() {
        try {
            const paths = state.tabs.map(function (t) { return t.path; });
            localStorage.setItem(config.storagePrefix + ".editor.openTabs", JSON.stringify(paths));
            if (state.activeTab) {
                localStorage.setItem(config.storagePrefix + ".editor.activeTab", state.activeTab);
            } else {
                localStorage.removeItem(config.storagePrefix + ".editor.activeTab");
            }
        } catch (e) {}
    }

    // ----------------------------------------------------------------------------
    // Read the saved open-tab paths and active path from localStorage.
    // ----------------------------------------------------------------------------
    function readSavedTabs() {
        try {
            const raw = localStorage.getItem(config.storagePrefix + ".editor.openTabs");
            let paths = raw ? JSON.parse(raw) : [];
            if (!Array.isArray(paths)) {
                paths = [];
            }
            const active = localStorage.getItem(config.storagePrefix + ".editor.activeTab") || null;
            return { paths: paths, active: active };
        } catch (e) {
            return { paths: [], active: null };
        }
    }

    // ----------------------------------------------------------------------------
    // Reopen the saved set of tabs (filtered to files that still exist), then
    // activate the saved active tab. A `?file=` URL param forces that file open
    // and active. Falls back to a sensible default file when nothing is saved.
    // ----------------------------------------------------------------------------
    async function restoreOpenTabs(urlFile) {
        const saved = readSavedTabs();
        let paths = saved.paths.filter(function (p) { return state.files.indexOf(p) !== -1; });
        if (urlFile && state.files.indexOf(urlFile) !== -1 && paths.indexOf(urlFile) === -1) {
            paths.push(urlFile);
        }

        // Nothing remembered (or none of it still exists): open a default file.
        if (paths.length === 0) {
            const def = (urlFile && state.files.indexOf(urlFile) !== -1) ? urlFile : preferredDefaultFile(state.files);
            if (def) {
                paths = [def];
                saved.active = def;
            }
        }
        if (paths.length === 0) {
            elements.currentFile.textContent = "No markdown files found";
            showEmptyEditor();
            return;
        }

        // Build a tab per path without activating, then activate one of them.
        for (let i = 0; i < paths.length; i++) {
            await createTabFromServer(paths[i]);
        }
        let activePath = (urlFile && findTab(urlFile)) ? urlFile
            : (saved.active && findTab(saved.active)) ? saved.active
            : state.tabs[0].path;
        state.activeTab = null;
        activateTab(activePath);
    }

    // ----------------------------------------------------------------------------
    // localStorage key for a per-file unsaved draft. Drafts are kept in the
    // browser only (never sent to the server) so accidentally closing the tab
    // does not lose edits; they are offered back when the file is reopened.
    // ----------------------------------------------------------------------------
    function draftKey(path) {
        return config.storagePrefix + ".editor.draft." + path;
    }

    // ----------------------------------------------------------------------------
    // Write a draft for a path immediately. The timestamp lets the restore prompt
    // tell the user how recent the recovered draft is.
    // ----------------------------------------------------------------------------
    function writeDraft(path, content) {
        const tab = findTab(path);
        try {
            localStorage.setItem(draftKey(path), JSON.stringify({
                content: content,
                baseline: tab ? tab.baseline : null,
                baseHash: tab ? tab.baseHash : "unknown-draft-base",
                savedAt: Date.now(),
            }));
        } catch (e) {}
    }

    // ----------------------------------------------------------------------------
    // Persist the active tab's content as a local draft, debounced so we are not
    // hitting localStorage on every keystroke. Only writes while there are
    // genuine unsaved changes.
    // ----------------------------------------------------------------------------
    function scheduleDraftSave() {
        if (state.draftDebounceTimer) {
            clearTimeout(state.draftDebounceTimer);
        }
        state.draftDebounceTimer = setTimeout(function () {
            state.draftDebounceTimer = null;
            if (!state.currentPath || !state.dirty) {
                return;
            }
            writeDraft(state.currentPath, elements.editorText.value);
        }, 500);
    }

    // ----------------------------------------------------------------------------
    // Immediately flush a dirty tab's current content to its draft, bypassing the
    // debounce. Used when switching away from a tab or before the page unloads so
    // the last few hundred ms of edits cannot be lost.
    // ----------------------------------------------------------------------------
    function flushDraft(tab, content) {
        if (tab && tab.dirty) {
            writeDraft(tab.path, content);
        }
    }

    // ----------------------------------------------------------------------------
    // Read a stored draft for the given path, or null if none/invalid.
    // ----------------------------------------------------------------------------
    function loadDraft(path) {
        try {
            const raw = localStorage.getItem(draftKey(path));
            if (!raw) return null;
            const draft = JSON.parse(raw);
            return (draft && typeof draft.content === "string") ? draft : null;
        } catch (e) {
            return null;
        }
    }

    // ----------------------------------------------------------------------------
    // Remove the stored draft for the given path (called once it is saved to
    // the server or the user chooses to discard it).
    // ----------------------------------------------------------------------------
    function clearDraft(path) {
        try {
            localStorage.removeItem(draftKey(path));
        } catch (e) {}
    }

    // ----------------------------------------------------------------------------
    // Prompt for a file name, create a new .md file in the current folder,
    // and open it in the editor.
    // ----------------------------------------------------------------------------
    async function createNewFile() {
        let name = window.prompt("New page name (e.g. my-page.md):");
        if (!name || name.trim() === "") return;

        name = name.trim();
        if (!/\.md$/i.test(name)) name += ".md";

        // Sanitize
        const safeName = name.replace(/\.md$/i, "").replace(/[^a-zA-Z0-9_-]/g, "-").replace(/-+/g, "-").replace(/^-|-$/g, "");
        if (safeName === "") return;
        name = safeName + ".md";

        const folder = fileBrowser.getCurrentFolder();
        const fullPath = folder ? folder + "/" + name : name;

        try {
            const response = await apiPost("create", {
                path: fullPath,
                csrf: config.csrfToken || "",
            });
            await loadFiles(response.path);
            if (typeof loadLogTail === "function") loadLogTail();
        } catch (error) {
            window.alert(error.message || "Could not create file.");
        }
    }

    // ----------------------------------------------------------------------------
    // Delete the currently open file after confirming with the user. The API
    // will reject deletion if the file is referenced in a menu.
    // ----------------------------------------------------------------------------
    async function deleteCurrent() {
        if (!state.currentPath) {
            return;
        }

        // Pre-check: ask the API if this file can be deleted (menu reference check)
        try {
            await apiPost("delete-check", {
                path: state.currentPath,
                csrf: config.csrfToken || "",
            });
        } catch (error) {
            window.alert(error.message || "Could not delete file.");
            return;
        }

        // File is safe to delete — ask for confirmation
        const confirmed = window.confirm(
            "Are you sure you want to delete \"" + state.currentPath + "\"?\n\n" +
            "The page will be removed from the site, but kept in history."
        );
        if (!confirmed) {
            return;
        }

        // Proceed with actual deletion
        try {
            const response = await apiPost("delete", {
                path: state.currentPath,
                csrf: config.csrfToken || "",
            });
        } catch (error) {
            window.alert(error.message || "Could not delete file.");
            return;
        }
        loadLogTail();

        // Drop the local draft and close the tab for the now-deleted file, then
        // refresh the list (removeTab activates a neighbour or empties the editor).
        const deletedPath = state.currentPath;
        clearDraft(deletedPath);
        removeTab(deletedPath);
        await refreshFileList();
    }

    // ----------------------------------------------------------------------------
    // Delete the selected pages and folders from the file browser. Uses the
    // shared deleteWithCheck flow, then clears the editor if the open file was
    // deleted — directly or as part of a deleted folder.
    // ----------------------------------------------------------------------------
    async function deleteSelectedPages(files, folders) {
        var deleted = await EditorUtils.deleteWithCheck({
            checkAction: "delete-check",
            deleteAction: "delete",
            folderCheckAction: "page-folder-delete-check",
            folderDeleteAction: "page-delete-folder",
            files: files,
            folders: folders,
            label: "page",
            confirmNote: "Deleted pages are kept in history.",
        });
        if (deleted.files.length === 0 && deleted.folders.length === 0) return;

        // Close (and clear the draft of) every open tab whose file was deleted —
        // either directly or as part of a deleted folder.
        const gonePaths = state.tabs
            .filter(function (t) {
                return deleted.files.indexOf(t.path) !== -1
                    || deleted.folders.some(function (f) { return t.path.indexOf(f + "/") === 0; });
            })
            .map(function (t) { return t.path; });
        gonePaths.forEach(function (p) {
            clearDraft(p);
            removeTab(p);
        });

        fileBrowser.clearSelection();
        await refreshFileList();
        if (typeof loadLogTail === "function") loadLogTail();
    }

    // ----------------------------------------------------------------------------
    // Rename the selected page. Prompts for a new filename, calls the
    // page-rename API, and updates the editor state if the currently open
    // file was renamed. Menu references are updated server-side.
    // ----------------------------------------------------------------------------
    async function renameSelectedPage(path) {
        var currentName = path.split("/").pop();
        var nameWithoutExt = currentName.replace(/\.md$/i, "");

        var newName = window.prompt("Rename page:", nameWithoutExt);
        if (newName === null || newName.trim() === "") return;
        newName = newName.trim();

        // Ensure .md extension
        if (!/\.md$/i.test(newName)) {
            newName = newName + ".md";
        }

        // No change
        var parts = path.split("/");
        parts[parts.length - 1] = newName;
        if (parts.join("/") === path) return;

        var result = await apiPost("page-rename", {
            path: path,
            newName: newName,
            csrf: config.csrfToken || ""
        });

        // If the renamed file was open in a tab, re-point it (and its draft).
        if (result.to) {
            rekeyTab(path, result.to);
        }

        var msg = "Renamed to " + (result.to || newName);
        if (result.updatedMenus && result.updatedMenus.length > 0) {
            msg += " (updated " + result.updatedMenus.length + " menu" + (result.updatedMenus.length > 1 ? "s" : "") + ")";
        }
        fileBrowser.clearSelection();
        await refreshFileList();
        if (typeof loadLogTail === "function") loadLogTail();
    }

    // ----------------------------------------------------------------------------
    // Insert text at the cursor position, wrapping any selected text.
    // If there's a selection, it replaces it with before + selection + after.
    // If no selection, inserts before + placeholder + after and selects placeholder.
    // ----------------------------------------------------------------------------
    function insertAtCursor(before, after, placeholder) {
        const ta = elements.editorText;
        const start = ta.selectionStart;
        const end = ta.selectionEnd;
        const selected = ta.value.substring(start, end);
        const text = selected || placeholder || "";
        const insert = before + text + after;

        ta.focus();
        ta.setRangeText(insert, start, end, "select");

        // Select just the placeholder/text part so user can type over it
        ta.selectionStart = start + before.length;
        ta.selectionEnd = start + before.length + text.length;

        ta.dispatchEvent(new Event("input"));
    }

    // ----------------------------------------------------------------------------
    // Insert a prefix at the beginning of the current line (for headings, lists).
    // ----------------------------------------------------------------------------
    function insertLinePrefix(prefix) {
        const ta = elements.editorText;
        const start = ta.selectionStart;
        const lineStart = ta.value.lastIndexOf("\n", start - 1) + 1;

        ta.focus();
        ta.setRangeText(prefix, lineStart, lineStart, "end");
        ta.dispatchEvent(new Event("input"));
    }

    // ----------------------------------------------------------------------------
    // Insert a block of text at the cursor position.
    // ----------------------------------------------------------------------------
    function insertBlock(text) {
        const ta = elements.editorText;
        const start = ta.selectionStart;

        // Ensure we're on a new line
        if (start > 0 && ta.value[start - 1] !== "\n") {
            text = "\n" + text;
        }

        ta.focus();
        ta.setRangeText(text, start, ta.selectionEnd, "end");
        ta.dispatchEvent(new Event("input"));
    }

    // ----------------------------------------------------------------------------
    // Handle formatting toolbar button clicks via delegation.
    // ----------------------------------------------------------------------------
    function bindFormatToolbar() {
        const toolbar = document.getElementById("format-toolbar");
        if (!toolbar) return;

        toolbar.addEventListener("click", function (e) {
            const btn = e.target.closest("button[data-action]");
            if (!btn || !state.currentPath) return;

            const action = btn.getAttribute("data-action");
            switch (action) {
                case "bold":
                    insertAtCursor("**", "**", "bold text");
                    break;
                case "italic":
                    insertAtCursor("*", "*", "italic text");
                    break;
                case "link":
                    insertAtCursor("[", "](https://)", "link text");
                    break;
                case "image":
                    openMediaPicker({
                        title: "Insert Image",
                        rootLabel: "images",
                        listAction: "images-list",
                        listKey: "images",
                        baseUrl: config.imagesBaseUrl,
                        showThumbnails: true,
                        showWidth: true,
                        defaultWidth: "250px",
                        moveAction: "image-move",
                        moveFolderAction: "image-move-folder",
                        createFolderAction: "image-create-folder",
                        deleteFolderAction: "image-delete-folder",
                        buttons: [
                            {
                                label: "Image",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>',
                                callback: function (path, desc, width) {
                                    // With width: append as colon suffix — ![alt](src:300px)
                                    // ParsedownExtended strips it from src and applies style="width:...".
                                    var suffix = width ? ":" + width : "";
                                    insertBlock("![" + (desc || "image") + "](images/" + path + suffix + ")\n");
                                }
                            },
                            {
                                label: "Center",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><line x1="1" y1="3" x2="19" y2="3" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><rect x="6" y="6" width="8" height="9" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><line x1="1" y1="18" x2="19" y2="18" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>',
                                callback: function (path, desc, width) {
                                    // Center variant has no side text — desc is ignored
                                    insertBlock('\n<centerimage src="images/' + path + '" width="' + (width || "250px") + '"></centerimage>\n');
                                }
                            },
                            {
                                label: "Left",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><rect x="1" y="4" width="8" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><line x1="12" y1="6" x2="19" y2="6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="12" y1="9" x2="19" y2="9" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="12" y1="12" x2="17" y2="12" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>',
                                callback: function (path, desc, width) {
                                    insertBlock('\n<leftimage src="images/' + path + '" width="' + (width || "250px") + '">\n' + (desc || "Description") + '\n</leftimage>\n');
                                }
                            },
                            {
                                label: "Right",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><line x1="1" y1="6" x2="8" y2="6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="1" y1="9" x2="8" y2="9" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="1" y1="12" x2="6" y2="12" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><rect x="11" y="4" width="8" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/></svg>',
                                callback: function (path, desc, width) {
                                    insertBlock('\n<rightimage src="images/' + path + '" width="' + (width || "250px") + '">\n' + (desc || "Description") + '\n</rightimage>\n');
                                }
                            },
                        ],
                    });
                    break;
                case "file":
                    openMediaPicker({
                        title: "Insert File Link",
                        rootLabel: "files",
                        listAction: "files-list",
                        listKey: "files",
                        baseUrl: config.filesBaseUrl,
                        showThumbnails: false,
                        moveAction: "file-move",
                        moveFolderAction: "file-move-folder",
                        createFolderAction: "file-create-folder",
                        deleteFolderAction: "file-delete-folder",
                        buttons: [
                            {
                                label: "Insert",
                                icon: '',
                                callback: function (path, desc) {
                                    insertAtCursor("[" + (desc || "Download") + "](files/" + path + ")", "", "");
                                }
                            },
                        ],
                    });
                    break;
                case "heading":
                    insertLinePrefix("## ");
                    break;
                case "list":
                    insertLinePrefix("- ");
                    break;
                case "hr":
                    insertBlock("\n---\n");
                    break;
                case "hero":
                    insertBlock("\n<hero>\n# Title\nSubtitle text\n</hero>\n");
                    break;
                case "cards":
                    insertBlock("\n<cards>\n\n<card>\n### Card Title\nCard description.\n</card>\n\n<card>\n### Card Title\nCard description.\n</card>\n\n</cards>\n");
                    break;
                case "btn":
                    insertAtCursor('<btn href="/">', "</btn>", "Button Text");
                    break;
            }
        });
    }

    // ========================================================================
    // Versions Modal (per-file history) — shows stored versions for the current file,
    // lets the user preview old content and restore a previous version.
    // ========================================================================

    let historyOverlay = null;
    // selectedIdx indexes into versions[] — the "current" entry can share its
    // hash with a publish checkpoint, so a hash alone is not a unique key
    const historyState = { versions: [], selectedIdx: null, viewMode: "markdown", cachedContent: "" };
    const formatSize = EditorUtils.formatSize;

    // ----------------------------------------------------------------------------
    // Create the history modal DOM (once, reused across calls).
    // ----------------------------------------------------------------------------
    function ensureHistoryModal() {
        if (historyOverlay) return;

        // Shared modal scaffold wires the header and all close paths
        // (× button, backdrop click, Escape)
        historyOverlay = EditorUtils.createModalOverlay({
            modalClass: "history-modal",
            title: "Versions",
            onClose: closeHistory,
            bodyHtml:
                '<div class="history-list"></div>' +
                '<div class="history-view-toggle" hidden>' +
                    '<button type="button" data-view="markdown" class="active">Markdown</button>' +
                    '<button type="button" data-view="rendered">Rendered</button>' +
                '</div>' +
                '<div class="history-content-wrap" hidden>' +
                    '<pre class="history-content"></pre>' +
                    '<iframe class="history-preview-frame" hidden></iframe>' +
                '</div>' +
                '<div class="history-actions">' +
                    '<button type="button" class="create-modal-btn" data-action="close">Close</button>' +
                    '<button type="button" class="create-modal-btn create-modal-btn-primary history-restore-btn" disabled>Restore</button>' +
                '</div>',
        });

        historyOverlay.querySelector('[data-action="close"]').addEventListener("click", closeHistory);

        // Delegate clicks on version items in the list
        historyOverlay.querySelector(".history-list").addEventListener("click", function (e) {
            const item = e.target.closest(".history-item");
            if (!item) return;
            const idx = parseInt(item.getAttribute("data-idx"), 10);
            if (!isNaN(idx)) viewHistoryVersion(idx);
        });

        // Restore button
        historyOverlay.querySelector(".history-restore-btn").addEventListener("click", function () {
            restoreHistoryVersion();
        });

        // View mode toggle (Markdown / Rendered)
        historyOverlay.querySelector(".history-view-toggle").addEventListener("click", function (e) {
            const btn = e.target.closest("button[data-view]");
            if (!btn) return;
            const mode = btn.getAttribute("data-view");
            if (mode === historyState.viewMode) return;
            setHistoryViewMode(mode);
        });
    }

    // ----------------------------------------------------------------------------
    // Close the history modal and reset selection state.
    // ----------------------------------------------------------------------------
    function closeHistory() {
        if (historyOverlay) historyOverlay.hidden = true;
        historyState.versions = [];
        historyState.selectedIdx = null;
        historyState.cachedContent = "";
    }

    // ----------------------------------------------------------------------------
    // Switch the history content view between raw markdown and rendered preview.
    // Renders via the preview API when switching to "rendered" mode.
    // ----------------------------------------------------------------------------
    function setHistoryViewMode(mode) {
        historyState.viewMode = mode;

        // Update toggle button active states
        const toggleBtns = historyOverlay.querySelectorAll(".history-view-toggle button");
        for (let i = 0; i < toggleBtns.length; i++) {
            toggleBtns[i].classList.toggle("active", toggleBtns[i].getAttribute("data-view") === mode);
        }

        const contentEl = historyOverlay.querySelector(".history-content");
        const iframeEl = historyOverlay.querySelector(".history-preview-frame");

        if (mode === "markdown") {
            contentEl.hidden = false;
            iframeEl.hidden = true;
        } else {
            contentEl.hidden = true;
            iframeEl.hidden = false;
            renderHistoryPreview(historyState.cachedContent);
        }
    }

    // ----------------------------------------------------------------------------
    // Render markdown content into the history preview iframe using the same
    // HTML wrapper as the main editor preview.
    // ----------------------------------------------------------------------------
    function renderHistoryPreview(markdownContent) {
        const iframeEl = historyOverlay.querySelector(".history-preview-frame");
        iframeEl.srcdoc = "";

        apiPost("preview", { content: markdownContent }).then(function (response) {
            const doc = [
                "<!DOCTYPE html>",
                "<html lang=\"en\">",
                "<head>",
                "<meta charset=\"UTF-8\">",
                "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">",
                "<base href=\"" + escapeHtml(config.previewBaseHref || "../") + "\">",
                "<link rel=\"stylesheet\" href=\"" + escapeHtml(config.previewCssHref || "../core/assets/css/styles.css") + "\">",
                "</head>",
                "<body" + (config.previewDarkMode ? " class=\"theme-dark\"" : "") + ">",
                "<main class=\"main-content\">",
                response.html || "",
                "</main>",
                "</body>",
                "</html>",
            ].join("");
            iframeEl.srcdoc = doc;
        }).catch(function () {
            iframeEl.srcdoc = "<p style='padding:1rem;color:#666'>Could not render preview.</p>";
        });
    }

    // ----------------------------------------------------------------------------
    // Open the history modal for the current file: fetch stored versions from
    // the API and render them as a list sorted newest-first.
    // ----------------------------------------------------------------------------
    async function openHistory() {
        if (!state.currentPath) return;
        ensureHistoryModal();

        historyState.selectedIdx = null;
        const restoreBtn = historyOverlay.querySelector(".history-restore-btn");
        restoreBtn.disabled = true;

        // Update title
        historyOverlay.querySelector(".modal-title").textContent = "Versions \u2014 " + state.currentPath;

        // Reset view mode to markdown and hide content until a version is selected
        historyState.viewMode = "markdown";
        historyState.cachedContent = "";
        const toggleBtns = historyOverlay.querySelectorAll(".history-view-toggle button");
        for (let i = 0; i < toggleBtns.length; i++) {
            toggleBtns[i].classList.toggle("active", toggleBtns[i].getAttribute("data-view") === "markdown");
        }
        historyOverlay.querySelector(".history-view-toggle").hidden = true;
        const contentWrap = historyOverlay.querySelector(".history-content-wrap");
        contentWrap.hidden = true;

        // Show modal with loading state
        const listEl = historyOverlay.querySelector(".history-list");
        listEl.innerHTML = '<div class="history-empty">Loading\u2026</div>';
        historyOverlay.hidden = false;

        // Fetch versions from API
        try {
            const response = await apiGet({ action: "history-list", path: state.currentPath });
            historyState.versions = response.versions || [];
        } catch (err) {
            listEl.innerHTML = '<div class="history-empty">Could not load history.</div>';
            return;
        }

        // Render the list
        if (historyState.versions.length === 0) {
            listEl.innerHTML = '<div class="history-empty">No previous versions found.</div>';
            return;
        }

        // The current version leads the list, tagged with its publish state
        // (when it equals the newest stored version, the server tags that row
        // via v.current instead of duplicating it). Tags render in two
        // fixed-width columns so the badges line up across rows: column 1
        // holds the event tag (current, deleted, restored, before restore),
        // column 2 the publish state (★ Published with the publish message
        // as tooltip, or "not published yet" for a pending draft)
        let html = "";
        for (let i = 0; i < historyState.versions.length; i++) {
            const v = historyState.versions[i];
            let eventTag = "";
            let publishTag = "";
            if (v.current) {
                eventTag = '<span class="history-item-tag history-item-tag--current">current</span>';
                publishTag = v.published
                    ? '<span class="history-item-tag history-item-tag--publish"'
                        + (v.message ? ' title="' + escapeHtml(v.message) + '"' : "") + '>★ Published</span>'
                    : '<span class="history-item-tag history-item-tag--draft">not published yet</span>';
            } else if (v.event === "publish") {
                publishTag = '<span class="history-item-tag history-item-tag--publish"'
                    + (v.message ? ' title="' + escapeHtml(v.message) + '"' : "") + '>★ Published</span>';
            } else if (v.event === "delete") {
                eventTag = '<span class="history-item-tag">deleted</span>';
            } else if (v.event === "rollback") {
                eventTag = '<span class="history-item-tag">before restore</span>';
            } else if (v.event === "restore") {
                eventTag = '<span class="history-item-tag">restored</span>';
            }
            html += '<div class="history-item" data-idx="' + i + '">'
                + '<span class="history-item-date">' + escapeHtml(v.date) + '</span>'
                + '<span class="history-item-col">' + eventTag + '</span>'
                + '<span class="history-item-col">' + publishTag + '</span>'
                + '<span class="history-item-size">' + formatSize(v.size) + '</span>'
                + '</div>';
        }
        listEl.innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Fetch and display the content of a selected version by its list index.
    // Highlights the active item and shows the content in a read-only preview.
    // ----------------------------------------------------------------------------
    async function viewHistoryVersion(idx) {
        const version = historyState.versions[idx];
        if (!version) return;
        historyState.selectedIdx = idx;

        // Highlight the active item
        const items = historyOverlay.querySelectorAll(".history-item");
        for (let i = 0; i < items.length; i++) {
            items[i].classList.toggle("active", items[i].getAttribute("data-idx") === String(idx));
        }

        // Enable restore button (pointless for the current version \u2014 it is
        // already the file) and show the view toggle
        historyOverlay.querySelector(".history-restore-btn").disabled = !!version.current;
        historyOverlay.querySelector(".history-view-toggle").hidden = false;

        // Show content area with loading text
        const contentWrap = historyOverlay.querySelector(".history-content-wrap");
        const contentEl = historyOverlay.querySelector(".history-content");
        const iframeEl = historyOverlay.querySelector(".history-preview-frame");
        contentEl.textContent = "Loading\u2026";
        contentEl.hidden = false;
        iframeEl.hidden = true;
        contentWrap.hidden = false;

        // Fetch content. An unmerged current row is the live staging file
        // (its content may not be in the blob store yet), so it loads via the
        // normal get action; everything else — including a stored version
        // merely tagged as current — has a blob and uses history-get.
        try {
            const response = version.event === "current"
                ? await apiGet({ action: "get", path: state.currentPath })
                : await apiGet({ action: "history-get", hash: version.hash });
            historyState.cachedContent = response.content || "";
            contentEl.textContent = historyState.cachedContent || "(empty file)";

            // If currently in rendered mode, trigger the render
            if (historyState.viewMode === "rendered") {
                setHistoryViewMode("rendered");
            }
        } catch (err) {
            historyState.cachedContent = "";
            contentEl.textContent = "Could not load this version.";
        }
    }

    // ----------------------------------------------------------------------------
    // Restore the selected stored version: records the current file in the
    // version store first, then overwrites it with the old version's content.
    // ----------------------------------------------------------------------------
    async function restoreHistoryVersion() {
        const version = historyState.selectedIdx !== null ? historyState.versions[historyState.selectedIdx] : null;
        // The current version cannot be restored onto itself
        if (!state.currentPath || !version || version.current) return;

        const confirmed = window.confirm(
            "Restore this version?\n\n" +
            "Your current version will be saved to history first, so nothing is lost."
        );
        if (!confirmed) return;

        try {
            const response = await apiPost("history-restore", {
                path: state.currentPath,
                hash: version.hash,
                csrf: config.csrfToken || "",
            });

            // Load the restored content into the editor. The staging file now
            // holds this content, so update the tab's conflict baseline too —
            // otherwise the next save would see a stale baseHash and report a
            // false conflict.
            elements.editorText.value = response.content || "";
            setDirty(false);
            updateEditorButtons();
            const tab = getActiveTab();
            if (tab) {
                tab.baseline = response.content || "";
                if (response.contentHash) {
                    tab.baseHash = response.contentHash;
                }
                clearDraft(tab.path);
            }
            await previewCurrent();
            loadLogTail();
            closeHistory();
        } catch (err) {
            handleError(err);
        }
    }

    // ========================================================================
    // Deleted Files (Trash) Modal — lists files whose latest version-store
    // event is a delete, and restores them to their original path.
    // ========================================================================

    let trashOverlay = null;

    // ----------------------------------------------------------------------------
    // Open the trash modal and load the deleted-file list from the API.
    // ----------------------------------------------------------------------------
    async function openTrash() {
        if (!trashOverlay) {
            trashOverlay = EditorUtils.createModalOverlay({
                modalClass: "trash-modal",
                title: "Deleted files",
                onClose: function () { trashOverlay.hidden = true; },
                bodyHtml:
                    '<div class="trash-list"></div>' +
                    '<div class="create-modal-actions">' +
                        '<button type="button" class="create-modal-btn" data-action="close">Close</button>' +
                    '</div>',
            });
            trashOverlay.querySelector('[data-action="close"]').addEventListener("click", function () {
                trashOverlay.hidden = true;
            });

            // Delegated restore-button handler for the whole list
            trashOverlay.querySelector(".trash-list").addEventListener("click", function (e) {
                const btn = e.target.closest(".trash-restore-btn");
                if (!btn) return;
                const item = btn.closest(".trash-item");
                restoreDeletedFile(item.dataset.path, item.dataset.hash, btn).catch(handleError);
            });
        }

        const listEl = trashOverlay.querySelector(".trash-list");
        listEl.innerHTML = '<div class="history-empty">Loading…</div>';
        trashOverlay.hidden = false;

        let deleted;
        try {
            const response = await EditorUtils.apiGet({ action: "deleted-list" });
            deleted = response.deleted || [];
        } catch (err) {
            listEl.innerHTML = '<div class="history-empty">Could not load deleted files.</div>';
            return;
        }

        if (deleted.length === 0) {
            listEl.innerHTML = '<div class="history-empty">No deleted files — the trash is empty.</div>';
            return;
        }

        let html = "";
        for (let i = 0; i < deleted.length; i++) {
            const d = deleted[i];
            html += '<div class="trash-item" data-path="' + escapeHtml(d.path) + '" data-hash="' + escapeHtml(d.hash) + '">'
                + '<span class="trash-item-path">' + escapeHtml(d.path) + '</span>'
                + '<span class="trash-item-date">' + escapeHtml(d.date) + '</span>'
                + '<span class="trash-item-size">' + formatSize(d.size) + '</span>'
                + '<button type="button" class="trash-restore-btn">Restore</button>'
                + '</div>';
        }
        listEl.innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Restore one deleted file to its original path, remove its row, and
    // refresh the page list so a restored page shows up immediately.
    // ----------------------------------------------------------------------------
    async function restoreDeletedFile(path, hash, btn) {
        btn.disabled = true;
        btn.textContent = "Restoring…";
        try {
            await apiPost("deleted-restore", {
                path: path,
                hash: hash,
                csrf: config.csrfToken || "",
            });
        } catch (err) {
            btn.disabled = false;
            btn.textContent = "Restore";
            throw err;
        }

        const item = btn.closest(".trash-item");
        const listEl = item.parentElement;
        item.remove();
        if (!listEl.querySelector(".trash-item")) {
            listEl.innerHTML = '<div class="history-empty">No deleted files — the trash is empty.</div>';
        }
        loadLogTail();
        refreshFileList().catch(handleError);
    }

    // ----------------------------------------------------------------------------
    // Wire up all DOM event listeners: editor input, scroll syncing, toolbar
    // buttons, keyboard shortcuts, and the splitter.
    // ----------------------------------------------------------------------------
    function bindEvents() {
        elements.editorText.addEventListener("input", function () {
            if (!state.currentPath) {
                return;
            }
            setDirty(true);
            updateEditorButtons();
            scheduleAutoPreview();
        });

        elements.historyButton.addEventListener("click", function () {
            if (!state.currentPath) return;
            openHistory().catch(handleError);
        });

        // Trash button at the bottom of the page browser sidebar
        const deletedFilesBtn = document.getElementById("deleted-files-btn");
        if (deletedFilesBtn) {
            deletedFilesBtn.addEventListener("click", function () {
                openTrash().catch(handleError);
            });
        }

        // Tab strip: click a tab to activate it, click its × to close it.
        const tabStrip = document.getElementById("tab-strip");
        if (tabStrip) {
            tabStrip.addEventListener("click", function (e) {
                const tabEl = e.target.closest(".editor-tab");
                if (!tabEl) return;
                const path = tabEl.getAttribute("data-path");
                if (e.target.closest(".tab-close")) {
                    closeTab(path);
                } else if (path !== state.activeTab) {
                    activateTab(path);
                }
            });
        }

        // The overflow arrows (and their scroll/resize handling) are the shared
        // scrollable-nav mechanism; keep the returned updater so renderTabs can
        // re-evaluate arrow visibility when the tab set changes.
        tabScrollUpdate = EditorUtils.initScrollableNav(document.getElementById("editor-tabs"));

        elements.togglePreviewButton.addEventListener("click", function () {
            if (!state.currentPath) {
                return;
            }
            setPreviewVisibility(!state.previewVisible);
        });

        elements.saveButton.addEventListener("click", function () {
            clearPreviewDebounce();
            saveCurrent().catch(handleError);
        });

        window.addEventListener("beforeunload", function () {
            // Flush the active tab's latest content to its draft (the others were
            // already flushed when switched away) so nothing in the debounce
            // window is lost. No "leave site?" prompt: unsaved edits are kept as
            // local drafts and silently restored on return, so leaving costs
            // nothing — the dirty dot already signals what isn't saved to the server.
            flushDraft(getActiveTab(), elements.editorText.value);
        });

        bindSplitterEvents();
    }

    // handleError provided by EditorUtils

    // ----------------------------------------------------------------------------
    // Initialise the page editor: restore saved pane ratio, bind events, set
    // default UI state, load the file list, and reopen the saved set of tabs.
    // ----------------------------------------------------------------------------
    async function init() {
        loadPaneRatio();
        bindEvents();
        bindFormatToolbar();
        setPreviewVisibility(true);
        updateEditorButtons();
        try {
            await refreshFileList();
            await restoreOpenTabs(parseInitialFileFromUrl());
        } catch (error) {
            handleError(error);
        }
    }

    init();
})();
