// Shared file browser module — provides a full sidebar UI with toolbar
// buttons, breadcrumb navigation, folder browsing, multi-select (Ctrl/Shift),
// drag & drop between folders, and folder create/delete.
//
// Usage:
//   var browser = new FileBrowser({
//       containerEl:      document.getElementById("my-sidebar"),
//       rootLabel:        "content",
//       apiUrl:           "api",
//       primaryAction:    "new",     // "new" = prompt for name, "upload" = file picker
//       primaryLabel:     "+ New",
//       fileAccept:       "image/*", // only for "upload" mode
//       selectionMode:    "multiple", // optional picker mode: toggle clicks, keep selection across folders; "single" selects one
//       showViewToggle:   false,     // show thumbs/list toggle
//       sortStorageKey:   "key",     // show a sort dropdown (name/modified/menu)
//                                    // and persist the choice in localStorage
//                                    // (files need .modified and .menuRank)
//       moveAction:       "page-move",
//       createFolderAction: "page-create-folder",
//       deleteFolderAction: "page-delete-folder",
//       renderFileItem:   function(file, isSelected, viewMode) { return "<html>"; },
//       onFileClick:      function(file) { ... },
//       onPrimaryAction:  function(name, folder) { ... }, // "new" mode: called with entered name
//       onUpload:         function(fileObj, folder) { return Promise; }, // "upload" mode: must return a Promise
//       onSelectionChange: function(selectedPaths) { ... },
//       onFolderChange:   function(folder, contents) { ... }, // called after navigating to a folder
//       onFileMoved:      function(fromPath, toPath) { ... }, // called after each successful move
//       onDelete:         function(selectedPaths) { ... },
//       onRefresh:        function() { ... },
//   });
//   browser.setData(files, folders);
//   browser.render();

function FileBrowser(config) {
    "use strict";

    const self = this;
    const cleanup = [];
    function listenGlobal(target, event, callback) {
        target.addEventListener(event, callback);
        cleanup.push(function () { target.removeEventListener(event, callback); });
    }

    // State
    let files = [];
    let folders = [];
    // Folders that contain entries the browser doesn't list (typically
    // plugin-managed data files). Used to hide the delete-folder button —
    // the OS would reject rmdir on these even though the grid looks empty.
    let nonEmptyFolders = [];
    let currentFolder = "";
    let selectedPaths = [];
    // Folders added to the selection via Ctrl/Cmd-click (full paths relative
    // to the browser root) — moved and deleted together with selected files
    let selectedFolders = [];
    let lastClickedPath = null;
    let activePath = null;
    let viewMode = "list";
    let uploading = false;
    let sortMode = "name";
    // Case-insensitive search query; when set, results come from the whole tree
    let searchQuery = "";
    // Right-click context menu element, created lazily and reused
    let contextMenuEl = null;

    // Config
    const containerEl = config.containerEl;
    const rootLabel = config.rootLabel || "files";
    const apiUrl = config.apiUrl || "api";
    const primaryAction = config.primaryAction || "new";
    const primaryLabel = config.primaryLabel || "+ New";
    const fileAccept = config.fileAccept || "*/*";
    const showViewToggle = config.showViewToggle || false;
    const sortStorageKey = config.sortStorageKey || null;
    const folderStorageKey = config.folderStorageKey || null;
    const moveAction = config.moveAction || null;
    const moveFolderAction = config.moveFolderAction || null;
    const showMoveButton = config.moveButton || false;
    const createFolderAction = config.createFolderAction || null;
    const deleteFolderAction = config.deleteFolderAction || null;
    const renameFolderAction = config.renameFolderAction || null;
    const onDuplicate = config.onDuplicate || null;
    const onFolderMoved = config.onFolderMoved || function () {};
    const renderFileItem = config.renderFileItem || defaultRenderFileItem;
    const onFileClick = config.onFileClick || function () {};
    const onPrimaryAction = config.onPrimaryAction || function () {};
    const onUpload = config.onUpload || function () {};
    const onSelectionChange = config.onSelectionChange || function () {};
    const onDelete = config.onDelete || function () {};
    const onRename = config.onRename || null;
    const onRefresh = config.onRefresh || function () {};
    const onFileMoved = config.onFileMoved || function () {};

    // Restore the last-used sort order from localStorage (when persistence is enabled)
    if (sortStorageKey) {
        try {
            const savedSort = localStorage.getItem(sortStorageKey);
            if (savedSort === "name" || savedSort === "modified" || savedSort === "menu") {
                sortMode = savedSort;
            }
        } catch (e) {}
    }

    // Restore the last-open folder from localStorage so a refresh keeps the user
    // in the folder they were working in. Validated against the real folder list
    // in render() — a folder that was since deleted falls back to the root.
    if (folderStorageKey) {
        try {
            const savedFolder = localStorage.getItem(folderStorageKey);
            if (savedFolder) {
                currentFolder = savedFolder;
            }
        } catch (e) {}
    }

    // DOM references (created in buildUI)
    let breadcrumbEl, gridEl, deleteFolderBtn, deleteBtnEl, renameBtnEl, moveBtnEl, uploadInput, hintEl, searchInput;

    const folderSvgSmall = '<svg width="14" height="14" viewBox="0 0 20 20"><path d="M2 5a1 1 0 0 1 1-1h5l2 2h7a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V5z" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
    const fileSvgSmall = '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';

    const escapeHtml = window.EditorUtils.escapeHtml;

    function defaultRenderFileItem(file, isSelected) {
        return '<div class="fb-file-item' + (isSelected ? " selected" : "") + '" data-path="' + escapeHtml(file.path) + '">'
            + fileSvgSmall
            + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
            + window.EditorUtils.unpublishedDot(file)
            + '</div>';
    }

    const apiPost = window.EditorUtils ? window.EditorUtils.apiPost : async function () {};

    // ----------------------------------------------------------------------------
    // Build the static UI skeleton inside the container.
    // ----------------------------------------------------------------------------
    function buildUI() {
        let html = '';

        // Toolbar row
        html += '<div class="fb-toolbar">';

        // Primary action button (New or Upload)
        if (primaryAction === "upload") {
            html += '<label class="sidebar-action-btn fb-primary-btn" data-hint="Upload">';
            html += '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M10 14V4M6 8l4-4 4 4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M3 14v2a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
            html += '<input type="file" class="fb-upload-input" accept="' + escapeHtml(fileAccept) + '" multiple hidden>';
            html += '</label>';
        } else {
            html += '<button type="button" class="sidebar-action-btn fb-new-btn" data-hint="New ' + escapeHtml(primaryLabel).toLowerCase() + '">'
                + '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="10" y1="10" x2="10" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="7.5" y1="12.5" x2="12.5" y2="12.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
                + '</button>';
        }

        // New folder button
        html += '<button type="button" class="sidebar-action-btn fb-folder-btn" data-hint="New folder">';
        html += '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M2 5a1 1 0 0 1 1-1h5l2 2h7a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V5z" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="10" y1="8" x2="10" y2="14" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="7" y1="11" x2="13" y2="11" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';
        html += '</button>';

        // Delete folder button (only shown in empty subfolders)
        html += '<button type="button" class="sidebar-action-btn fb-delete-folder-btn" data-hint="Delete this folder" hidden>';
        html += '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M1 4a1 1 0 0 1 1-1h4l1.5 1.5H13a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V4z" fill="none" stroke="currentColor" stroke-width="1.3"/><path d="M13 14h4l-.7 4H13.7L13 14z" fill="none" stroke="currentColor" stroke-width="1.3"/><line x1="11" y1="14" x2="19" y2="14" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><path d="M14.5 14v-1.5a.75.75 0 0 1 .75-.75h1.5a.75.75 0 0 1 .75.75V14" fill="none" stroke="currentColor" stroke-width="1.3"/></svg>';
        html += '</button>';

        // Delete selected files button (disabled until files are selected)
        html += '<button type="button" class="sidebar-action-btn fb-delete-btn" data-hint="Delete selected" disabled>';
        html += '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M5 6h10l-1 11H6L5 6z" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="3" y1="6" x2="17" y2="6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M8 6V4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
        html += '</button>';

        // Rename button: renames a single selected file (onRename) or a single
        // selected folder (renameFolderAction). Shown if either is configured;
        // enabled per-selection in renderGrid.
        if (onRename || renameFolderAction) {
            html += '<button type="button" class="sidebar-action-btn fb-rename-btn" data-hint="Rename" disabled>';
            html += '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M13.586 3.586a2 2 0 1 1 2.828 2.828l-9.5 9.5-3.5 1 1-3.5 9.172-9.172z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>';
            html += '</button>';
        }

        // Move-selected button (opens a folder picker to move the selection
        // anywhere in the tree). Disabled until something is selected.
        if (showMoveButton && moveAction) {
            html += '<button type="button" class="sidebar-action-btn fb-move-btn" data-hint="Move selected" disabled>';
            html += '<svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M10 16H4a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h4l2 2h6a1 1 0 0 1 1 1v2" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M10 14h7M14 11l3 3-3 3" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
            html += '</button>';
        }

        // View toggle (optional, for images)
        if (showViewToggle) {
            html += '<div class="fb-view-toggle">';
            html += '<button type="button" class="view-toggle-btn" data-view="thumbs" data-hint="Thumbnail view"><svg width="14" height="14" viewBox="0 0 20 20"><rect x="2" y="2" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="11" y="2" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="2" y="11" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="11" y="11" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/></svg></button>';
            html += '<button type="button" class="view-toggle-btn active" data-view="list" data-hint="List view"><svg width="14" height="14" viewBox="0 0 20 20"><line x1="3" y1="5" x2="17" y2="5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="10" x2="17" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="15" x2="17" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg></button>';
            html += '</div>';
        }

        html += '</div>';

        // Hint bar — shows data-hint text on hover, sits below the toolbar
        html += '<div class="fb-toolbar-hint"></div>';

        // Breadcrumb row: the path on the left, the sort dropdown (when
        // enabled) on the right. The sort control lives here, not in the icon
        // toolbar, so the toolbar stays on one line.
        html += '<div class="fb-breadcrumb-row">';
        html += '<div class="fb-breadcrumb images-breadcrumb"></div>';
        if (sortStorageKey) {
            html += '<select class="fb-sort-select" data-hint="Sort order">';
            html += '<option value="name"' + (sortMode === "name" ? " selected" : "") + '>Name</option>';
            html += '<option value="modified"' + (sortMode === "modified" ? " selected" : "") + '>Modified</option>';
            html += '<option value="menu"' + (sortMode === "menu" ? " selected" : "") + '>Menu</option>';
            html += '</select>';
        }
        html += '</div>';

        // Search input: empty = browse the current folder; non-empty = search
        // every file in the whole tree by path
        html += '<input type="text" class="fb-search" placeholder="Search files…" aria-label="Search files">';

        // Grid
        html += '<div class="fb-grid editor-file-list"></div>';

        containerEl.innerHTML = html;

        // Cache references
        breadcrumbEl = containerEl.querySelector('.fb-breadcrumb');
        gridEl = containerEl.querySelector('.fb-grid');
        deleteFolderBtn = containerEl.querySelector('.fb-delete-folder-btn');
        deleteBtnEl = containerEl.querySelector('.fb-delete-btn');
        renameBtnEl = containerEl.querySelector('.fb-rename-btn');
        moveBtnEl = containerEl.querySelector('.fb-move-btn');
        uploadInput = containerEl.querySelector('.fb-upload-input');
        hintEl = containerEl.querySelector('.fb-toolbar-hint');
        searchInput = containerEl.querySelector('.fb-search');

        // Search the whole tree as the user types; Escape clears it
        if (searchInput) {
            searchInput.addEventListener('input', function () {
                searchQuery = searchInput.value;
                renderGrid();
            });
            searchInput.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && searchInput.value !== '') {
                    // Stop the document Escape handler (it closes the context
                    // menu) from also acting; here Escape just clears the filter
                    e.stopPropagation();
                    searchInput.value = '';
                    searchQuery = '';
                    renderGrid();
                }
            });
        }

        // Show data-hint text on hover for toolbar buttons (suppressed during uploads)
        containerEl.querySelector('.fb-toolbar').addEventListener('mouseover', function (e) {
            if (uploading) return;
            var btn = e.target.closest('[data-hint]');
            hintEl.textContent = btn ? btn.getAttribute('data-hint') : '';
        });
        containerEl.querySelector('.fb-toolbar').addEventListener('mouseleave', function () {
            if (uploading) return;
            hintEl.textContent = '';
        });

        // Bind static events
        const newBtn = containerEl.querySelector('.fb-new-btn');
        if (newBtn) {
            newBtn.addEventListener('click', function () { onPrimaryAction(currentFolder); });
        }

        // Handle file selection — supports multiple files, uploads sequentially
        // and shows progress in the hint bar ("Uploading 2 of 5...")
        if (uploadInput) {
            uploadInput.addEventListener('change', async function () {
                if (uploading) return;
                var fileList = uploadInput.files;
                if (!fileList || fileList.length === 0) return;

                // Snapshot selected files before clearing the input
                var filesToUpload = Array.prototype.slice.call(fileList);
                uploadInput.value = "";

                uploading = true;
                var total = filesToUpload.length;
                var folder = currentFolder;
                var failed = [];

                for (var i = 0; i < total; i++) {
                    // Show progress in the hint bar
                    hintEl.textContent = total > 1
                        ? "Uploading " + (i + 1) + " of " + total + "..."
                        : "Uploading...";

                    try {
                        await onUpload(filesToUpload[i], folder);
                    } catch (err) {
                        failed.push(filesToUpload[i].name + ": " + (err.message || "Upload failed."));
                    }
                }

                uploading = false;
                hintEl.textContent = "";

                // Report any failures after the batch completes
                if (failed.length > 0) {
                    window.alert("Some uploads failed:\n" + failed.join("\n"));
                }
            });
        }

        containerEl.querySelector('.fb-folder-btn').addEventListener('click', function () {
            self.createFolder();
        });

        deleteFolderBtn.addEventListener('click', function () {
            self.deleteCurrentFolder();
        });

        deleteBtnEl.addEventListener('click', function () {
            onDelete(selectedPaths.slice(), selectedFolders.slice());
        });

        if (renameBtnEl) {
            renameBtnEl.addEventListener('click', function () {
                // renderGrid only enables this for exactly one file (no folders)
                // or exactly one folder (no files), so just dispatch on which.
                if (selectedFolders.length === 1 && selectedPaths.length === 0 && renameFolderAction) {
                    renameFolder(selectedFolders[0]);
                } else if (selectedPaths.length === 1 && onRename) {
                    onRename(selectedPaths[0]);
                }
            });
        }

        if (moveBtnEl) {
            moveBtnEl.addEventListener('click', function () {
                openMovePicker();
            });
        }

        // Sort dropdown — re-render the grid and remember the choice
        const sortSelect = containerEl.querySelector('.fb-sort-select');
        if (sortSelect) {
            sortSelect.addEventListener('change', function () {
                sortMode = sortSelect.value;
                try { localStorage.setItem(sortStorageKey, sortMode); } catch (e) {}
                renderGrid();
            });
        }

        // View toggle
        if (showViewToggle) {
            containerEl.querySelectorAll('.view-toggle-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    viewMode = btn.getAttribute('data-view');
                    containerEl.querySelectorAll('.view-toggle-btn').forEach(function (b) {
                        b.classList.toggle('active', b === btn);
                    });
                    renderGrid();
                });
            });
            // Default to list view
            viewMode = "list";
        }

        // Clicking anywhere that isn't a file, folder, or the ".." row clears
        // the current selection — inside the grid's empty space or anywhere
        // else on the page. Those items have their own click handlers (which
        // run first, during bubbling), so the closest() guard skips them; the
        // selection-using toolbar buttons read the selection synchronously
        // before this fires, so they still act on it. Bound at the document
        // level so a click outside the file explorer deselects too.
        listenGlobal(document, 'click', function (e) {
            // Picker selections survive clicks on descriptions, controls, and breadcrumbs.
            if (config.selectionMode && e.target !== gridEl) return;
            if (e.target.closest('[data-path], .fb-folder-item, .fb-parent-item')) return;
            if (selectedPaths.length === 0 && selectedFolders.length === 0) return;
            self.clearSelection();
            renderGrid();
        });

        // Right-click a file, folder, or empty space to open a context menu
        // with the same actions as the toolbar (rename, move, delete, new…).
        gridEl.addEventListener('contextmenu', onGridContextMenu);

        // Dismiss the menu on an outside mousedown, Escape, list scroll, or resize
        listenGlobal(document, 'mousedown', function (e) {
            if (contextMenuEl && !contextMenuEl.hidden && !contextMenuEl.contains(e.target)) {
                hideContextMenu();
            }
        });
        listenGlobal(document, 'keydown', function (e) {
            if (e.key === 'Escape') hideContextMenu();
        });
        gridEl.addEventListener('scroll', hideContextMenu);
        listenGlobal(window, 'resize', hideContextMenu);

        // Enable edge auto-scroll so drags can reach off-screen drop targets
        cleanup.push(setupDragAutoScroll());
    }

    // ----------------------------------------------------------------------------
    // Get subfolders and files for the current folder.
    // ----------------------------------------------------------------------------
    function getCurrentContents() {
        const prefix = currentFolder === "" ? "" : currentFolder + "/";
        const subfolderSet = {};
        const currentFiles = [];

        folders.forEach(function (fp) {
            if (prefix === "") {
                if (fp.indexOf("/") === -1) subfolderSet[fp] = true;
            } else {
                if (fp.indexOf(prefix) !== 0) return;
                const rem = fp.substring(prefix.length);
                if (rem.indexOf("/") === -1) subfolderSet[rem] = true;
            }
        });

        files.forEach(function (f) {
            if (prefix !== "" && f.path.indexOf(prefix) !== 0) return;
            const rem = prefix === "" ? f.path : f.path.substring(prefix.length);
            if (rem.indexOf("/") === -1) currentFiles.push(f);
        });

        const folderList = Object.keys(subfolderSet).sort(function (a, b) {
            return a.localeCompare(b, undefined, { sensitivity: "base" });
        });

        // Sort files per the active sort mode, always falling back to name as
        // the tiebreaker:
        //   "modified" — newest edit first
        //   "menu"     — order pages appear across menus; pages in no menu
        //                (no numeric rank) sort to the bottom, then by name
        currentFiles.sort(function (a, b) {
            if (sortMode === "modified") {
                const diff = (b.modified || 0) - (a.modified || 0);
                if (diff !== 0) return diff;
            } else if (sortMode === "menu") {
                const aHas = typeof a.menuRank === "number";
                const bHas = typeof b.menuRank === "number";
                if (aHas && bHas) {
                    if (a.menuRank !== b.menuRank) return a.menuRank - b.menuRank;
                } else if (aHas !== bHas) {
                    return aHas ? -1 : 1;
                }
            }
            return a.name.localeCompare(b.name, undefined, { sensitivity: "base" });
        });

        return { folders: folderList, files: currentFiles };
    }

    function renderBreadcrumb() {
        let html = '<span class="breadcrumb-item" data-folder="">' + escapeHtml(rootLabel) + '</span>';
        if (currentFolder !== "") {
            const parts = currentFolder.split("/");
            let acc = "";
            parts.forEach(function (part) {
                acc = acc ? acc + "/" + part : part;
                html += ' <span class="breadcrumb-sep">/</span> ';
                html += '<span class="breadcrumb-item" data-folder="' + escapeHtml(acc) + '">' + escapeHtml(part) + '</span>';
            });
        }
        breadcrumbEl.innerHTML = html;
        breadcrumbEl.querySelectorAll(".breadcrumb-item").forEach(function (item) {
            item.addEventListener("click", function () {
                navigateToFolder(item.getAttribute("data-folder") || "");
            });
        });
    }

    // Navigate to a folder, re-render, and notify via callback
    function navigateToFolder(folder) {
        currentFolder = folder;
        // Leaving for a folder means we're browsing again — clear any search
        searchQuery = "";
        if (searchInput) searchInput.value = "";
        if (config.selectionMode !== "multiple") self.clearSelection();
        self.render();
        if (typeof config.onFolderChange === "function") {
            config.onFolderChange(currentFolder, getCurrentContents());
        }
    }

    function goUp() {
        const parts = currentFolder.split("/");
        parts.pop();
        navigateToFolder(parts.join("/"));
    }

    function goInto(folderName) {
        navigateToFolder(currentFolder ? currentFolder + "/" + folderName : folderName);
    }

    // ----------------------------------------------------------------------------
    // Every file whose path matches the query (case-insensitive), across the
    // whole tree, sorted by path. Matching the full path means both a bare name
    // ("intro") and a folder-qualified query ("course/intro") work. Used when
    // the search box is non-empty so a file can be found without knowing which
    // folder holds it.
    // ----------------------------------------------------------------------------
    function getSearchResults(q) {
        return files
            .filter(function (f) { return f.path.toLowerCase().indexOf(q) !== -1; })
            .sort(function (a, b) {
                return a.path.localeCompare(b.path, undefined, { sensitivity: "base" });
            });
    }

    // ----------------------------------------------------------------------------
    // Render a search result row: filename on top, its folder beneath in a muted
    // line, so a long full path stays readable in the narrow sidebar (each line
    // ellipsises on its own). The full path is the hover title and stays in
    // data-path for click/select. Files at the root show no folder line.
    // ----------------------------------------------------------------------------
    function renderSearchResult(file, isSelected, isActive) {
        const slash = file.path.lastIndexOf("/");
        const dir = slash === -1 ? "" : file.path.slice(0, slash);
        const name = file.path.slice(slash + 1);
        let cls = "fb-file-item fb-search-item";
        if (isSelected) cls += " selected";
        if (isActive) cls += " active";
        return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '" title="' + escapeHtml(file.path) + '">'
            + fileSvgSmall
            + '<span class="fb-search-text">'
            +     '<span class="fb-search-name">' + escapeHtml(name) + '</span>'
            +     (dir ? '<span class="fb-search-dir">' + escapeHtml(dir) + '</span>' : '')
            + '</span>'
            + window.EditorUtils.unpublishedDot(file)
            + '</div>';
    }

    function renderGrid() {
        const q = searchQuery.trim().toLowerCase();
        const searching = q !== "";

        // Browse mode = the current folder's own contents. Search mode = a flat
        // list of matches from the whole tree (no folders / no ".." row).
        const contents = getCurrentContents();
        // The current folder's real (pre-search) emptiness drives the
        // delete-this-folder button, independent of any active search.
        const realEmpty = contents.folders.length === 0 && contents.files.length === 0;

        if (searching) {
            contents.folders = [];
            contents.files = getSearchResults(q);
        }
        const isEmpty = contents.folders.length === 0 && contents.files.length === 0;

        // Show delete-folder button only inside a truly empty subfolder, and
        // never while searching (the list isn't this folder's contents then).
        // Also hide when the server flagged the folder as containing entries we
        // don't list (e.g. plugin data files) — rmdir would fail anyway.
        if (deleteFolderBtn) {
            const hasHiddenContent = nonEmptyFolders.indexOf(currentFolder) !== -1;
            deleteFolderBtn.hidden = searching || currentFolder === "" || !realEmpty || hasHiddenContent;
        }

        // Count how many selected files are actually visible in this folder
        var visiblePaths = contents.files.map(function (f) { return f.path; });
        var visibleSelected = selectedPaths.filter(function (p) { return visiblePaths.indexOf(p) !== -1; });

        // Hide delete/rename when the folder is completely empty; otherwise
        // enable only when there's a visible selection (files or folders)
        if (deleteBtnEl) {
            deleteBtnEl.hidden = !config.onDelete || (contents.files.length === 0 && contents.folders.length === 0);
            deleteBtnEl.disabled = visibleSelected.length === 0 && selectedFolders.length === 0;
        }

        if (renameBtnEl) {
            // Visible whenever the folder has any entries; enabled for a single
            // selected file (rename file) or a single selected folder (rename folder)
            renameBtnEl.hidden = contents.files.length === 0 && contents.folders.length === 0;
            var canRenameFile = onRename && visibleSelected.length === 1 && selectedFolders.length === 0;
            var canRenameFolder = renameFolderAction && selectedFolders.length === 1 && visibleSelected.length === 0;
            renameBtnEl.disabled = !(canRenameFile || canRenameFolder);
        }

        // Move-selected mirrors delete: shown unless the folder is empty,
        // enabled only when something is selected
        if (moveBtnEl) {
            moveBtnEl.hidden = contents.files.length === 0 && contents.folders.length === 0;
            moveBtnEl.disabled = visibleSelected.length === 0 && selectedFolders.length === 0;
        }

        // Set grid class for view mode
        if (showViewToggle) {
            gridEl.className = viewMode === "thumbs" ? "fb-grid images-grid images-grid-thumbs" : "fb-grid editor-file-list";
        }

        let html = "";

        // Parent (..) — only while browsing; search results span all folders
        if (!searching && currentFolder !== "") {
            html += '<div class="fb-folder-item fb-parent-item">';
            html += folderSvgSmall;
            html += '<span class="fb-folder-name">..</span>';
            html += '</div>';
        }

        if (isEmpty) {
            if (searching) {
                html += '<p class="fb-empty">No matches.</p>';
            } else if (currentFolder !== "") {
                html += '<p class="fb-empty">This folder is empty.</p>';
            }
        }

        // Subfolders (highlighted when part of the selection)
        contents.folders.forEach(function (name) {
            const full = currentFolder ? currentFolder + "/" + name : name;
            const cls = "fb-folder-item" + (selectedFolders.indexOf(full) !== -1 ? " selected" : "");
            html += '<div class="' + cls + '" data-folder="' + escapeHtml(name) + '">';
            html += folderSvgSmall;
            html += '<span class="fb-folder-name">' + escapeHtml(name) + '</span>';
            html += '</div>';
        });

        // Files. While searching, render a two-line result (filename + folder)
        // so long full paths stay readable; otherwise use the browser's own
        // item renderer. Either way data-path is the real path, so click,
        // select, rename, move and delete all keep working.
        contents.files.forEach(function (file) {
            const isSelected = selectedPaths.indexOf(file.path) !== -1;
            const isActive = file.path === activePath;
            html += searching
                ? renderSearchResult(file, isSelected, isActive)
                : renderFileItem(file, isSelected, viewMode, isActive);
        });

        gridEl.innerHTML = html;

        // Bind parent click
        gridEl.querySelectorAll(".fb-parent-item").forEach(function (el) {
            el.addEventListener("click", goUp);
        });

        // Bind folder clicks: a plain click enters the folder; Ctrl/Cmd (or
        // Shift) toggles it into the selection instead, so folders can be
        // moved and deleted together with files
        gridEl.querySelectorAll(".fb-folder-item[data-folder]").forEach(function (el) {
            el.addEventListener("click", function (e) {
                const name = el.getAttribute("data-folder");
                if (!config.selectionMode && (e.ctrlKey || e.metaKey || e.shiftKey)) {
                    const full = currentFolder ? currentFolder + "/" + name : name;
                    const idx = selectedFolders.indexOf(full);
                    if (idx !== -1) { selectedFolders.splice(idx, 1); } else { selectedFolders.push(full); }
                    onSelectionChange(selectedPaths.slice(), selectedFolders.slice());
                    renderGrid();
                    return;
                }
                goInto(name);
            });
        });

        // Cache file elements once for click and drag binding
        const fileElements = gridEl.querySelectorAll("[data-path]");

        // Bind file clicks with multi-select
        fileElements.forEach(function (el) {
            el.addEventListener("click", function (e) {
                const path = el.getAttribute("data-path");
                const file = files.find(function (f) { return f.path === path; });
                if (!file) return;

                if (config.selectionMode === "multiple" || (config.selectionMode !== "single" && (e.ctrlKey || e.metaKey))) {
                    const idx = selectedPaths.indexOf(path);
                    if (idx !== -1) { selectedPaths.splice(idx, 1); } else { selectedPaths.push(path); }
                    lastClickedPath = path;
                    onSelectionChange(selectedPaths.slice(), selectedFolders.slice());
                    renderGrid();
                } else if (config.selectionMode !== "single" && e.shiftKey && lastClickedPath) {
                    const filePaths = contents.files.map(function (f) { return f.path; });
                    const si = filePaths.indexOf(lastClickedPath);
                    const ei = filePaths.indexOf(path);
                    if (si !== -1 && ei !== -1) {
                        selectedPaths = filePaths.slice(Math.min(si, ei), Math.max(si, ei) + 1);
                    }
                    onSelectionChange(selectedPaths.slice(), selectedFolders.slice());
                    renderGrid();
                } else {
                    // A plain click starts a fresh single-file selection
                    selectedPaths = [path];
                    selectedFolders = [];
                    lastClickedPath = path;
                    onSelectionChange(selectedPaths.slice(), selectedFolders.slice());
                    onFileClick(file);
                    renderGrid();
                }
            });
        });

        // Drag & drop. A drag carries {files, folders}: dragging a selected
        // item takes the whole selection along; dragging an unselected item
        // takes just that item. Folders are draggable directly — no selection
        // needed — when a folder-move action is configured.
        if (moveAction) {
            fileElements.forEach(function (el) {
                bindDragStart(el, el.getAttribute("data-path"), false);
            });
            if (moveFolderAction) {
                gridEl.querySelectorAll(".fb-folder-item[data-folder]").forEach(function (el) {
                    const name = el.getAttribute("data-folder");
                    bindDragStart(el, currentFolder ? currentFolder + "/" + name : name, true);
                });
            }

            gridEl.querySelectorAll(".fb-folder-item, .fb-parent-item").forEach(function (el) {
                el.addEventListener("dragover", function (e) { e.preventDefault(); el.classList.add("drop-target"); });
                el.addEventListener("dragleave", function () { el.classList.remove("drop-target"); });
                el.addEventListener("drop", function (e) {
                    e.preventDefault();
                    el.classList.remove("drop-target");
                    const raw = e.dataTransfer.getData("text/plain");
                    if (!raw) return;
                    let payload;
                    try { payload = JSON.parse(raw); } catch (_) { payload = null; }
                    // Plain arrays (or anything else dropped from outside) are
                    // treated as file lists; objects carry files and folders
                    const dropFiles = Array.isArray(payload) ? payload
                        : (payload && Array.isArray(payload.files) ? payload.files : []);
                    const dropFolders = (payload && !Array.isArray(payload) && Array.isArray(payload.folders)) ? payload.folders : [];
                    if (dropFiles.length === 0 && dropFolders.length === 0) return;

                    let dest;
                    if (el.classList.contains("fb-parent-item")) {
                        const parts = currentFolder.split("/");
                        parts.pop();
                        dest = parts.join("/");
                    } else {
                        const fn = el.getAttribute("data-folder");
                        dest = currentFolder ? currentFolder + "/" + fn : fn;
                    }

                    // A folder can never move into itself or its own subtree
                    const validFolders = dropFolders.filter(function (f) {
                        return dest !== f && dest.indexOf(f + "/") !== 0;
                    });
                    if (validFolders.length < dropFolders.length) {
                        window.alert("A folder cannot be moved into itself.");
                    }
                    if (dropFiles.length === 0 && validFolders.length === 0) return;
                    moveItems(dropFiles, validFolders, dest);
                });
            });
        }
    }

    // ----------------------------------------------------------------------------
    // Build the drag payload for one file or folder: dragging a selected item
    // takes the whole selection (files and folders) along, dragging an
    // unselected one takes just that item.
    // ----------------------------------------------------------------------------
    function dragPayload(itemPath, isFolder) {
        const inSelection = isFolder
            ? selectedFolders.indexOf(itemPath) !== -1
            : selectedPaths.indexOf(itemPath) !== -1;
        if (inSelection && selectedPaths.length + selectedFolders.length > 1) {
            return { files: selectedPaths.slice(), folders: selectedFolders.slice() };
        }
        return isFolder ? { files: [], folders: [itemPath] } : { files: [itemPath], folders: [] };
    }

    // ----------------------------------------------------------------------------
    // Wire dragstart/dragend on a row: set the payload, show the multi-item
    // ghost when more than one item is dragged, and fade every dragged row —
    // not just the one under the cursor.
    // ----------------------------------------------------------------------------
    function bindDragStart(el, itemPath, isFolder) {
        el.setAttribute("draggable", "true");
        el.addEventListener("dragstart", function (e) {
            const payload = dragPayload(itemPath, isFolder);
            e.dataTransfer.setData("text/plain", JSON.stringify(payload));

            const names = payload.files.map(function (p) { return p.split("/").pop(); })
                .concat(payload.folders.map(function (p) { return p.split("/").pop() + "/"; }));
            if (names.length > 1) {
                setMultiDragImage(e, names);
            }

            gridEl.querySelectorAll("[data-path]").forEach(function (other) {
                if (payload.files.indexOf(other.getAttribute("data-path")) !== -1) {
                    other.classList.add("dragging");
                }
            });
            gridEl.querySelectorAll(".fb-folder-item[data-folder]").forEach(function (other) {
                const name = other.getAttribute("data-folder");
                const full = currentFolder ? currentFolder + "/" + name : name;
                if (payload.folders.indexOf(full) !== -1) {
                    other.classList.add("dragging");
                }
            });
        });
        el.addEventListener("dragend", function () {
            gridEl.querySelectorAll(".dragging").forEach(function (other) {
                other.classList.remove("dragging");
            });
        });
    }

    // ----------------------------------------------------------------------------
    // Build a temporary drag image listing the dragged item names (first five,
    // then "… and N more"; folders carry a trailing slash), so a multi-item
    // drag shows everything being moved instead of just the row under the
    // cursor. setDragImage needs the element rendered in the DOM, so it is
    // parked off-screen and removed on the next tick (the browser snapshots
    // it synchronously).
    // ----------------------------------------------------------------------------
    function setMultiDragImage(e, names) {
        if (!e.dataTransfer || typeof e.dataTransfer.setDragImage !== "function") return;

        const maxNames = 5;
        let html = "";
        names.slice(0, maxNames).forEach(function (name) {
            html += '<div class="fb-drag-ghost-row">' + escapeHtml(name) + '</div>';
        });
        if (names.length > maxNames) {
            html += '<div class="fb-drag-ghost-row fb-drag-ghost-more">… and ' + (names.length - maxNames) + ' more</div>';
        }

        const ghost = document.createElement("div");
        ghost.className = "fb-drag-ghost";
        ghost.innerHTML = html;
        document.body.appendChild(ghost);
        e.dataTransfer.setDragImage(ghost, 12, 12);
        setTimeout(function () { ghost.remove(); }, 0);
    }

    // ----------------------------------------------------------------------------
    // Auto-scroll the grid while dragging near its top or bottom edge, so a
    // selection can be dropped onto a folder that is scrolled out of view (the
    // grid is the scroll container). A requestAnimationFrame loop reads the last
    // drag pointer position and nudges scrollTop while the pointer sits in an
    // edge zone, speeding up the closer it gets to the edge. The pointer is
    // tracked at the document level so moving off the grid stops the scroll
    // instead of running away on a stale position; the loop ends on drop/dragend.
    // Bound once in buildUI — gridEl is replaced by innerHTML, never reassigned.
    // ----------------------------------------------------------------------------
    function setupDragAutoScroll() {
        const EDGE = 48;   // px-from-edge zone that triggers scrolling
        const MAX = 16;    // max px/frame at the very edge
        let pointerX = null, pointerY = null, rafId = null;

        function step() {
            const rect = gridEl.getBoundingClientRect();
            let speed = 0;
            const inside = pointerX !== null
                && pointerX >= rect.left && pointerX <= rect.right
                && pointerY >= rect.top && pointerY <= rect.bottom;
            if (inside) {
                if (pointerY < rect.top + EDGE) {
                    speed = -Math.ceil(MAX * Math.min(1, (rect.top + EDGE - pointerY) / EDGE));
                } else if (pointerY > rect.bottom - EDGE) {
                    speed = Math.ceil(MAX * Math.min(1, (pointerY - (rect.bottom - EDGE)) / EDGE));
                }
            }
            if (speed !== 0) gridEl.scrollTop += speed;
            rafId = requestAnimationFrame(step);
        }

        function stop() {
            pointerX = pointerY = null;
            if (rafId !== null) { cancelAnimationFrame(rafId); rafId = null; }
        }

        listenGlobal(document, "dragover", function (e) {
            pointerX = e.clientX;
            pointerY = e.clientY;
            if (rafId === null) rafId = requestAnimationFrame(step);
        });
        listenGlobal(document, "drop", stop);
        listenGlobal(document, "dragend", stop);
        return stop;
    }

    // ----------------------------------------------------------------------------
    // Move files and folders into a destination folder, one API call per item.
    // Collects errors plus any page/menu references the server rewrote, and
    // reports them in combined alerts after the batch.
    // ----------------------------------------------------------------------------
    async function moveItems(filePaths, folderPaths, destFolder) {
        const errors = [];
        const allUpdatedPages = [];
        const allUpdatedMenus = [];
        const csrf = (window.EDITOR_CONFIG || {}).csrfToken || "";

        function collect(target, values) {
            (values || []).forEach(function (v) {
                if (target.indexOf(v) === -1) target.push(v);
            });
        }

        for (let i = 0; i < filePaths.length; i++) {
            try {
                const result = await apiPost(moveAction, { from: filePaths[i], to: destFolder, csrf: csrf });
                onFileMoved(result.from, result.to);
                collect(allUpdatedPages, result.updatedPages);
                collect(allUpdatedMenus, result.updatedMenus);
            } catch (err) {
                errors.push(err.message || "Could not move " + filePaths[i]);
            }
        }

        for (let j = 0; j < folderPaths.length; j++) {
            try {
                const result = await apiPost(moveFolderAction, { from: folderPaths[j], to: destFolder, csrf: csrf });
                if (!result.unchanged) onFolderMoved(result.from, result.to);
                collect(allUpdatedPages, result.updatedPages);
                collect(allUpdatedMenus, result.updatedMenus);
            } catch (err) {
                errors.push(err.message || "Could not move " + folderPaths[j]);
            }
        }

        if (errors.length > 0) {
            window.alert(errors.join("\n"));
        }

        // Report rewritten references after the batch
        const notes = [];
        if (allUpdatedPages.length > 0) {
            notes.push("Updated references in " + allUpdatedPages.length + " page(s):\n" + allUpdatedPages.join("\n"));
        }
        if (allUpdatedMenus.length > 0) {
            notes.push("Updated menu references in: " + allUpdatedMenus.join(", "));
        }
        if (notes.length > 0) {
            window.alert(notes.join("\n\n"));
        }

        self.clearSelection();
        onRefresh();
    }

    // ========================================================================
    // Move-selected picker — a modal folder tree for moving the current
    // selection anywhere in the hierarchy, not just to a visible folder.
    // ========================================================================
    let moveOverlay = null;
    // Snapshot of what is being moved and from where, captured when the modal
    // opens (the live selection is cleared once the move runs)
    let moveSnapshot = null;
    let movePickerDest = null;   // chosen destination folder ("" = root)

    // ----------------------------------------------------------------------------
    // Create the move-picker modal once and reuse it.
    // ----------------------------------------------------------------------------
    function ensureMoveModal() {
        if (moveOverlay) return;
        moveOverlay = window.EditorUtils.createModalOverlay({
            title: "Move to…",
            onClose: closeMovePicker,
            bodyHtml:
                '<div class="create-modal-tree fb-move-tree"></div>' +
                '<p class="create-modal-hint fb-move-hint"></p>' +
                '<div class="create-modal-actions">' +
                    '<button type="button" class="create-modal-btn fb-move-cancel">Cancel</button>' +
                    '<button type="button" class="create-modal-btn create-modal-btn-primary fb-move-confirm" disabled>Move here</button>' +
                '</div>',
        });
        moveOverlay.querySelector(".fb-move-cancel").addEventListener("click", closeMovePicker);
        moveOverlay.querySelector(".fb-move-confirm").addEventListener("click", confirmMovePicker);

        // Pick a destination row (ignored for disabled rows)
        moveOverlay.querySelector(".fb-move-tree").addEventListener("click", function (e) {
            const row = e.target.closest(".create-folder-item");
            if (!row || row.getAttribute("aria-disabled") === "true") return;
            movePickerDest = row.getAttribute("data-folder");
            moveOverlay.querySelectorAll(".create-folder-item").forEach(function (r) {
                r.classList.toggle("selected", r === row);
            });
            moveOverlay.querySelector(".fb-move-confirm").disabled = false;
        });
    }

    function closeMovePicker() {
        if (moveOverlay) moveOverlay.hidden = true;
        moveSnapshot = null;
        movePickerDest = null;
    }

    // ----------------------------------------------------------------------------
    // Open the picker for the current selection. All selected items share the
    // current folder as their parent (selection is cleared on navigation), so
    // the current folder is offered as the "current location" and disabled —
    // along with every selected folder and its subtree (can't move into self).
    // ----------------------------------------------------------------------------
    function openMovePicker() {
        const files = selectedPaths.slice();
        const folders = selectedFolders.slice();
        if (files.length === 0 && folders.length === 0) return;

        ensureMoveModal();
        moveSnapshot = { files: files, folders: folders, from: currentFolder };
        movePickerDest = null;

        const total = files.length + folders.length;
        moveOverlay.querySelector(".modal-title").textContent =
            "Move " + total + " item" + (total === 1 ? "" : "s") + " to…";
        moveOverlay.querySelector(".fb-move-confirm").disabled = true;
        moveOverlay.querySelector(".fb-move-hint").textContent = "";

        renderMoveTree();
        moveOverlay.hidden = false;
    }

    // ----------------------------------------------------------------------------
    // Render the destination folder tree: the root plus every folder, indented
    // by depth. Disables the items' current folder and any selected folder /
    // its descendants.
    // ----------------------------------------------------------------------------
    function renderMoveTree() {
        const movingFolders = moveSnapshot.folders;
        function isBlocked(folder) {
            if (folder === moveSnapshot.from) return "current location";
            for (let i = 0; i < movingFolders.length; i++) {
                if (folder === movingFolders[i] || folder.indexOf(movingFolders[i] + "/") === 0) {
                    return "can't move into itself";
                }
            }
            return null;
        }
        function row(folder, label, depth) {
            const note = isBlocked(folder);
            const cls = "create-folder-item" + (note ? " is-disabled" : "");
            return '<div class="' + cls + '" data-folder="' + escapeHtml(folder) + '"'
                + (note ? ' aria-disabled="true"' : '')
                + ' style="padding-left:' + (0.75 + depth * 1) + 'rem">'
                + '<span class="create-folder-icon">' + folderSvgSmall + '</span>'
                + '<span class="fb-move-name">' + escapeHtml(label) + '</span>'
                + (note ? '<span class="fb-move-note">' + escapeHtml(note) + '</span>' : '')
                + '</div>';
        }

        let html = row("", rootLabel, 0);
        folders.forEach(function (fp) {
            html += row(fp, fp.split("/").pop(), fp.split("/").length);
        });
        moveOverlay.querySelector(".fb-move-tree").innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Run the move for the snapshot selection into the chosen destination.
    // ----------------------------------------------------------------------------
    function confirmMovePicker() {
        if (!moveSnapshot || movePickerDest === null) return;
        const snap = moveSnapshot;
        const dest = movePickerDest;
        closeMovePicker();
        moveItems(snap.files, snap.folders, dest);
    }

    async function createFolder() {
        if (!createFolderAction) return;
        let name = window.prompt("New folder name:");
        if (!name || name.trim() === "") return;
        name = name.trim().replace(/[^a-zA-Z0-9_-]/g, "-").replace(/-+/g, "-").replace(/^-|-$/g, "");
        if (name === "") return;

        const fullPath = currentFolder ? currentFolder + "/" + name : name;
        try {
            await apiPost(createFolderAction, { path: fullPath, csrf: (window.EDITOR_CONFIG || {}).csrfToken || "" });
            currentFolder = fullPath;
            self.clearSelection();
            onRefresh();
        } catch (err) {
            window.alert(err.message || "Could not create folder.");
        }
    }

    // ----------------------------------------------------------------------------
    // Rename a selected folder in place. Prompts for a new leaf name, sanitizes
    // it the same way as folder creation, calls the rename API, then reports any
    // page/menu references the server rewrote. The selection is cleared and the
    // list reloaded so the renamed folder shows under its new name.
    // ----------------------------------------------------------------------------
    async function renameFolder(folderPath) {
        if (!renameFolderAction) return;
        var current = folderPath.split("/").pop();
        var input = window.prompt("Rename folder:", current);
        if (input === null) return;
        var newName = input.trim().replace(/[^a-zA-Z0-9_-]/g, "-").replace(/-+/g, "-").replace(/^-|-$/g, "");
        if (newName === "" || newName === current) return;

        try {
            var result = await apiPost(renameFolderAction, {
                from: folderPath,
                newName: newName,
                csrf: (window.EDITOR_CONFIG || {}).csrfToken || "",
            });
            self.clearSelection();
            onRefresh();

            // Report any page/menu references the server rewrote
            var notes = [];
            if (result.updatedPages && result.updatedPages.length > 0) {
                notes.push("Updated references in " + result.updatedPages.length + " page(s):\n" + result.updatedPages.join("\n"));
            }
            if (result.updatedMenus && result.updatedMenus.length > 0) {
                notes.push("Updated menu references in: " + result.updatedMenus.join(", "));
            }
            if (notes.length > 0) window.alert(notes.join("\n\n"));
        } catch (err) {
            window.alert(err.message || "Could not rename folder.");
        }
    }

    async function deleteCurrentFolder() {
        if (!deleteFolderAction || currentFolder === "") return;
        if (!window.confirm("Delete folder \"" + currentFolder + "\"?")) return;
        try {
            await apiPost(deleteFolderAction, { path: currentFolder, csrf: (window.EDITOR_CONFIG || {}).csrfToken || "" });
            const parts = currentFolder.split("/");
            parts.pop();
            currentFolder = parts.join("/");
            onRefresh();
        } catch (err) {
            window.alert(err.message || "Could not delete folder.");
        }
    }

    // ========================================================================
    // Right-click context menu — mirrors the toolbar actions for the item (or
    // selection) under the cursor: rename / move / delete; or new page / new
    // folder on empty space. Built lazily, reused, positioned at the cursor and
    // clamped to stay inside the viewport. The menu items call the very same
    // functions the toolbar buttons do.
    // ========================================================================
    function ensureContextMenu() {
        if (contextMenuEl) return;
        contextMenuEl = document.createElement('div');
        contextMenuEl.className = 'fb-context-menu';
        contextMenuEl.hidden = true;
        document.body.appendChild(contextMenuEl);
    }

    function hideContextMenu() {
        if (contextMenuEl) contextMenuEl.hidden = true;
    }

    // Trigger the primary "new" action (prompt for a new page, or open the
    // upload picker) — used by the empty-space context menu.
    function primaryTrigger() {
        if (primaryAction === "upload") {
            if (uploadInput) uploadInput.click();
        } else {
            onPrimaryAction(currentFolder);
        }
    }

    // ----------------------------------------------------------------------------
    // Build the menu item list for the current selection. items are
    // [{label, danger, onClick} | {separator:true}]. isEmptySpace true means the
    // right-click landed on no item, so only creation actions are offered.
    // ----------------------------------------------------------------------------
    function buildContextItems(isEmptySpace) {
        const items = [];
        const fileCount = selectedPaths.length;
        const folderCount = selectedFolders.length;
        const total = fileCount + folderCount;

        if (isEmptySpace || total === 0) {
            items.push({
                label: primaryAction === "upload" ? "Upload…" : "New " + primaryLabel,
                onClick: primaryTrigger,
            });
            if (createFolderAction) {
                items.push({ label: "New folder", onClick: createFolder });
            }
            return items;
        }

        // Rename only applies to a single file (onRename) or single folder
        if (fileCount === 1 && folderCount === 0 && onRename) {
            items.push({ label: "Rename", onClick: function () { onRename(selectedPaths[0]); } });
        } else if (folderCount === 1 && fileCount === 0 && renameFolderAction) {
            items.push({ label: "Rename", onClick: function () { renameFolder(selectedFolders[0]); } });
        }

        // Duplicate applies to a single file (delegated to the page, which
        // reloads and selects the copy in the way that suits it)
        if (fileCount === 1 && folderCount === 0 && onDuplicate) {
            items.push({ label: "Duplicate", onClick: function () { onDuplicate(selectedPaths[0]); } });
        }

        // Move the whole selection (files need moveAction, folders moveFolderAction)
        const canMove = moveAction && (folderCount === 0 || moveFolderAction);
        if (canMove) {
            items.push({ label: total > 1 ? "Move " + total + " items…" : "Move…", onClick: openMovePicker });
        }

        if (config.onDelete) {
            if (items.length > 0) items.push({ separator: true });
            items.push({
                label: total > 1 ? "Delete " + total + " items" : "Delete",
                danger: true,
                onClick: function () { onDelete(selectedPaths.slice(), selectedFolders.slice()); },
            });
        }
        return items;
    }

    // ----------------------------------------------------------------------------
    // Render items into the menu and show it at (x, y), nudged to stay on screen.
    // ----------------------------------------------------------------------------
    function showContextMenu(x, y, items) {
        ensureContextMenu();
        contextMenuEl.innerHTML = "";
        items.forEach(function (item) {
            if (item.separator) {
                const sep = document.createElement('div');
                sep.className = 'fb-context-sep';
                contextMenuEl.appendChild(sep);
                return;
            }
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'fb-context-item' + (item.danger ? ' fb-context-item--danger' : '');
            btn.textContent = item.label;
            btn.addEventListener('click', function () {
                hideContextMenu();
                item.onClick();
            });
            contextMenuEl.appendChild(btn);
        });

        // Reveal at the origin to measure, then clamp into the viewport
        contextMenuEl.style.left = '0';
        contextMenuEl.style.top = '0';
        contextMenuEl.hidden = false;
        const rect = contextMenuEl.getBoundingClientRect();
        const left = Math.max(4, Math.min(x, window.innerWidth - rect.width - 4));
        const top = Math.max(4, Math.min(y, window.innerHeight - rect.height - 4));
        contextMenuEl.style.left = left + 'px';
        contextMenuEl.style.top = top + 'px';
    }

    // ----------------------------------------------------------------------------
    // Handle a right-click in the grid: make the pointed-at item the selection
    // (unless it is already part of a multi-selection, which is kept so the menu
    // can act on the group), then build and show the menu. The ".." row and any
    // empty selection with nothing to offer fall through to the native menu.
    // ----------------------------------------------------------------------------
    function onGridContextMenu(e) {
        if (e.target.closest('.fb-parent-item')) { hideContextMenu(); return; }

        const fileEl = e.target.closest('[data-path]');
        const folderEl = e.target.closest('.fb-folder-item[data-folder]');

        if (fileEl) {
            const path = fileEl.getAttribute('data-path');
            if (selectedPaths.indexOf(path) === -1) {
                selectedPaths = [path];
                selectedFolders = [];
                lastClickedPath = path;
                onSelectionChange(selectedPaths.slice(), selectedFolders.slice());
                renderGrid();
            }
        } else if (folderEl) {
            const name = folderEl.getAttribute('data-folder');
            const full = currentFolder ? currentFolder + "/" + name : name;
            if (selectedFolders.indexOf(full) === -1) {
                selectedFolders = [full];
                selectedPaths = [];
                onSelectionChange(selectedPaths.slice(), selectedFolders.slice());
                renderGrid();
            }
        }

        const items = buildContextItems(!fileEl && !folderEl);
        if (items.length === 0) { hideContextMenu(); return; }
        e.preventDefault();
        showContextMenu(e.clientX, e.clientY, items);
    }

    // ---- Build the UI on construction ----
    buildUI();

    // ---- Public API ----

    // Temporary browsers release document handlers when their modal closes.
    self.destroy = function () {
        cleanup.splice(0).forEach(function (dispose) { dispose(); });
        if (contextMenuEl) contextMenuEl.remove();
        if (moveOverlay) { moveOverlay.hidden = true; moveOverlay.remove(); }
    };

    self.setData = function (newFiles, newFolders, newNonEmptyFolders) {
        files = newFiles || [];
        folders = newFolders || [];
        nonEmptyFolders = newNonEmptyFolders || [];
    };

    self.render = function () {
        // Drop a remembered folder that no longer exists (deleted or renamed
        // out from under us) so we don't render an empty, dead breadcrumb.
        if (currentFolder !== "" && folders.indexOf(currentFolder) === -1) {
            currentFolder = "";
        }
        // Persist the current folder so a page refresh resumes here. render()
        // runs after every navigation, create, and delete, so this one spot
        // covers all the ways currentFolder can change.
        if (folderStorageKey) {
            try { localStorage.setItem(folderStorageKey, currentFolder); } catch (e) {}
        }
        renderBreadcrumb();
        renderGrid();
    };

    self.clearSelection = function () {
        selectedPaths = [];
        selectedFolders = [];
        lastClickedPath = null;
        onSelectionChange([], []);
    };

    self.getSelectedPaths = function () { return selectedPaths.slice(); };
    self.getSelectedFolders = function () { return selectedFolders.slice(); };
    self.getCurrentFolder = function () { return currentFolder; };

    self.setActivePath = function (path) {
        activePath = path || null;
    };

    self.navigateTo = function (folder) {
        navigateToFolder(folder || "");
    };

    self.setSelectedPaths = function (paths) {
        selectedPaths = Array.isArray(paths) ? paths.slice() : [];
        selectedFolders = [];
        lastClickedPath = selectedPaths.length ? selectedPaths[selectedPaths.length - 1] : null;
    };
    self.getViewMode = function () { return viewMode; };

    self.createFolder = function () {
        createFolder().catch(function (err) { window.alert(err.message || "Could not create folder."); });
    };

    self.deleteCurrentFolder = function () {
        deleteCurrentFolder().catch(function (err) { window.alert(err.message || "Could not delete folder."); });
    };
}
