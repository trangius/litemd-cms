// Compose the page editor; document and feature state live in their owners.
window.PageEditor = window.PageEditor || {};
window.PageEditor.create = function () {
    "use strict";
    const config = window.EDITOR_CONFIG || {};
    let files = [];
    let tabScrollUpdate = function () {};
    const elements = {
        currentFile: document.getElementById("current-file"),
        dirtyIndicator: document.getElementById("dirty-indicator"),
        statusMessage: document.getElementById("status-message"),
        editorPanes: document.querySelector(".editor-panes"),
        paneSplitter: document.getElementById("pane-splitter"),
        previewFrame: document.getElementById("preview-frame"),
        togglePreviewButton: document.getElementById("toggle-preview-btn"),
        historyButton: document.getElementById("history-btn"),
        saveButton: document.getElementById("save-btn"),
    };
    const { apiGet, apiPost, escapeHtml, handleError } = EditorUtils;
    const getCurrentPath = () => documents.getCurrentPath();
    const view = PageEditor.createView({ config, textarea: document.getElementById("editor-text"),
        onChange() {
            if (!getCurrentPath()) return;
            documents.setDirty(true);
            updateEditorButtons();
            preview.scheduleAutoPreview();
            documents.scheduleDraftSave();
        },
        onSave() { preview.clearPreviewDebounce(); documents.saveCurrent().catch(handleError); },
    });
    const preview = PageEditor.createPreview({ config, view, getCurrentPath,
        frame: elements.previewFrame, splitter: elements.paneSplitter,
        panes: elements.editorPanes, toggleButton: elements.togglePreviewButton,
    });
    const merge = PageEditor.createMerge({ onResolved: (...args) => documents.saveResolved(...args) });
    const documents = PageEditor.createDocuments({ config, view,
        currentFile: elements.currentFile, dirtyIndicator: elements.dirtyIndicator, saveButton: elements.saveButton,
        getFiles: () => files, preferredDefaultFile,
        onActivate(path) {
            fileBrowser.setActivePath(path);
            fileBrowser.setSelectedPaths([path]);
            renderFileList();
            preview.previewCurrent().catch(handleError);
        },
        onEmpty() { fileBrowser.setActivePath(null); renderFileList(); preview.clear(); },
        onChange: updateEditorButtons,
        onSaved() { refreshFileList().catch(handleError); loadLogTail(); },
        onConflict: merge.handleSaveConflict,
        onTabsRendered: () => tabScrollUpdate(),
    });
    const history = PageEditor.createHistory({ config, getCurrentPath,
        applyRestoredContent: documents.applyRestoredContent,
        previewCurrent: preview.previewCurrent, refreshFileList,
    });
    const toolbar = PageEditor.createToolbar({ config, view, getCurrentPath });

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
            documents.openFile(file.path).catch(handleError);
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
            documents.rekeyTab(fromPath, toPath);
        },
        onFolderMoved: function (fromFolder, toFolder) {
            // Remap every open tab that lived inside the moved folder. Snapshot
            // the paths first since documents.rekeyTab mutates documents.listTabs().
            const affected = documents.listTabs()
                .filter(function (t) { return t.path.indexOf(fromFolder + "/") === 0; })
                .map(function (t) { return t.path; });
            affected.forEach(function (from) {
                documents.rekeyTab(from, toFolder + from.substring(fromFolder.length));
            });
        },
        onRefresh: function () {
            loadFiles().catch(handleError);
            if (typeof loadLogTail === "function") loadLogTail();
        },
    });

    // ----------------------------------------------------------------------------
    // Synchronise the enabled/disabled state and labels of the toolbar buttons
    // (toggle preview, history, save) with the current editor state.
    // ----------------------------------------------------------------------------
    function updateEditorButtons() {
        const hasFile = !!getCurrentPath();
        elements.togglePreviewButton.disabled = !hasFile;
        elements.togglePreviewButton.querySelector(".toggle-label").textContent = preview.isVisible() ? "Hide Preview" : "Show Preview";
        elements.historyButton.disabled = !hasFile;
        elements.saveButton.disabled = !hasFile || !documents.isDirty() || !!(documents.getActiveTab() && documents.getActiveTab().saving);
    }

    // ----------------------------------------------------------------------------
    // Re-render the file browser with current data.
    // ----------------------------------------------------------------------------
    function renderFileList() {
        fileBrowser.render();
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
        files = Array.isArray(response.files) ? response.files : [];
        const pageFolders = Array.isArray(response.folders) ? response.folders : [];
        const nonEmptyFolders = Array.isArray(response.nonEmptyFolders) ? response.nonEmptyFolders : [];
        // Per-file sort metadata (modified time + menu rank) for the sort dropdown
        const fileTimes = response.times || {};
        fileBrowser.setData(
            files.map(function (f) {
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
        documents.reconcileTabs();

        if (selectPath && files.indexOf(selectPath) !== -1) {
            await documents.openFile(selectPath);
            return;
        }
        if (documents.listTabs().length === 0) {
            const def = preferredDefaultFile(files);
            if (def) {
                await documents.openFile(def);
            } else {
                documents.showEmptyEditor();
                elements.currentFile.textContent = "No markdown files found";
            }
        }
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
        if (!getCurrentPath()) {
            return;
        }

        // Pre-check: ask the API if this file can be deleted (menu reference check)
        try {
            await apiPost("delete-check", {
                path: getCurrentPath(),
                csrf: config.csrfToken || "",
            });
        } catch (error) {
            window.alert(error.message || "Could not delete file.");
            return;
        }

        // File is safe to delete — ask for confirmation
        const confirmed = window.confirm(
            "Are you sure you want to delete \"" + getCurrentPath() + "\"?\n\n" +
            "The page will be removed from the site, but kept in history."
        );
        if (!confirmed) {
            return;
        }

        // Proceed with actual deletion
        try {
            const response = await apiPost("delete", {
                path: getCurrentPath(),
                csrf: config.csrfToken || "",
            });
        } catch (error) {
            window.alert(error.message || "Could not delete file.");
            return;
        }
        loadLogTail();

        // Drop the local draft and close the tab for the now-deleted file, then
        // refresh the list (documents.removeTab activates a neighbour or empties the editor).
        const deletedPath = getCurrentPath();
        documents.clearDraft(deletedPath);
        documents.removeTab(deletedPath);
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
        const gonePaths = documents.listTabs()
            .filter(function (t) {
                return deleted.files.indexOf(t.path) !== -1
                    || deleted.folders.some(function (f) { return t.path.indexOf(f + "/") === 0; });
            })
            .map(function (t) { return t.path; });
        gonePaths.forEach(function (p) {
            documents.clearDraft(p);
            documents.removeTab(p);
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
            documents.rekeyTab(path, result.to);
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
    // Wire up all DOM event listeners: editor input, scroll syncing, toolbar
    // buttons, keyboard shortcuts, and the splitter.
    // ----------------------------------------------------------------------------
    function bindEvents() {
        elements.historyButton.addEventListener("click", function () {
            if (!getCurrentPath()) return;
            history.openHistory().catch(handleError);
        });

        // Trash button at the bottom of the page browser sidebar
        const deletedFilesBtn = document.getElementById("deleted-files-btn");
        if (deletedFilesBtn) {
            deletedFilesBtn.addEventListener("click", function () {
                history.openTrash().catch(handleError);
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
                    documents.closeTab(path);
                } else if (path !== getCurrentPath()) {
                    documents.activateTab(path);
                }
            });
        }

        // The overflow arrows (and their scroll/resize handling) are the shared
        // scrollable-nav mechanism; keep the returned updater so documents.renderTabs can
        // re-evaluate arrow visibility when the tab set changes.
        tabScrollUpdate = EditorUtils.initScrollableNav(document.getElementById("editor-tabs"));

        elements.togglePreviewButton.addEventListener("click", function () {
            if (!getCurrentPath()) {
                return;
            }
            preview.setPreviewVisibility(!preview.isVisible());
        });

        elements.saveButton.addEventListener("click", function () {
            preview.clearPreviewDebounce();
            documents.saveCurrent().catch(handleError);
        });

        window.addEventListener("beforeunload", function () {
            // Flush the active tab's latest content to its draft (the others were
            // already flushed when switched away) so nothing in the debounce
            // window is lost. No "leave site?" prompt: unsaved edits are kept as
            // local drafts and silently restored on return, so leaving costs
            // nothing — the dirty dot already signals what isn't saved to the server.
            documents.flushDraft(documents.getActiveTab(), view.value);
        });

        preview.bindSplitterEvents();
    }

    // handleError provided by EditorUtils

    // ----------------------------------------------------------------------------
    // Initialise the page editor: restore saved pane ratio, bind events, set
    // default UI state, load the file list, and reopen the saved set of tabs.
    // ----------------------------------------------------------------------------
    async function init() {
        preview.loadPaneRatio();
        bindEvents();
        toolbar.bindFormatToolbar();
        preview.setPreviewVisibility(true);
        updateEditorButtons();
        try {
            await refreshFileList();
            await documents.restoreOpenTabs(parseInitialFileFromUrl());
        } catch (error) {
            handleError(error);
        }
    }

    return { init, documents, view, merge, preview };
};

// This entry script is deferred by the admin layout.
document.addEventListener("DOMContentLoaded", function () {
    PageEditor.create().init();
}, { once: true });
