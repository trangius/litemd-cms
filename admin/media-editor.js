// Shared media editor factory — creates a file/image browser with upload,
// delete, rename, and preview. Both files-editor.js and images-editor.js
// delegate to this factory with different configuration.
//
// Required options:
//   mediaType     — "files" or "images" (plural, for IDs and list action)
//   singular      — "file" or "image" (for API actions and messages)
//   baseUrlKey    — EDITOR_CONFIG key for the base URL (e.g. "filesBaseUrl")
//   fileAccept    — file input accept attribute (e.g. "*/*", "image/*")
//   showViewToggle — whether to show list/thumb toggle
//   emptyMessage  — placeholder text when nothing is selected
//   renderPreview — function(file, url, elements) to render the detail/preview area
//   renderFileItem — function(file, isSelected, viewMode, isActive) for browser items

window.initMediaEditor = function (opts) {
    "use strict";

    var config = window.EDITOR_CONFIG || {};
    var escapeHtml = EditorUtils.escapeHtml;
    var formatSize = EditorUtils.formatSize;
    var apiGet = EditorUtils.apiGet;

    var mediaType = opts.mediaType;
    var singular = opts.singular;
    var baseUrl = config[opts.baseUrlKey] || "";

    var allItems = [];

    var elements = {
        previewArea: document.getElementById(mediaType + "-preview-area"),
        infoPanel: document.getElementById(mediaType + "-info"),
        infoName: document.getElementById(mediaType + "-info-name"),
        infoSize: document.getElementById(mediaType + "-info-size"),
        infoPath: document.getElementById(mediaType + "-info-path"),
    };

    // ----------------------------------------------------------------------------
    // Create the shared file browser with media-type-specific config.
    // ----------------------------------------------------------------------------
    var browser = new FileBrowser({
        containerEl: document.getElementById(mediaType + "-browser-container"),
        rootLabel: mediaType,
        apiUrl: config.apiUrl,
        primaryAction: "upload",
        primaryLabel: "Upload",
        fileAccept: opts.fileAccept,
        showViewToggle: opts.showViewToggle,
        moveAction: singular + "-move",
        moveFolderAction: singular + "-move-folder",
        moveButton: true,
        createFolderAction: singular + "-create-folder",
        deleteFolderAction: singular + "-delete-folder",
        renameFolderAction: singular + "-rename-folder",
        renderFileItem: opts.renderFileItem,
        onFileClick: function (file) {
            selectItem(file);
        },
        onUpload: function (fileObj, folder) {
            return EditorUtils.uploadMedia(singular + "-upload", singular, fileObj, folder)
                .then(function () { loadItems(); });
        },
        onSelectionChange: function (paths) {
            if (paths.length === 0) {
                clearPreview();
            } else {
                var last = paths[paths.length - 1];
                var item = allItems.find(function (f) { return f.path === last; });
                if (item) {
                    browser.setActivePath(last);
                    showInfo(item, paths.length);
                }
            }
        },
        onDelete: function (paths, folders) {
            deleteSelected(paths, folders).catch(function (err) { window.alert(err.message || "Delete failed."); });
        },
        onRename: function (path) {
            renameItem(path).catch(function (err) { window.alert(err.message || "Rename failed."); });
        },
        onDuplicate: function (path) {
            EditorUtils.duplicateFile(singular + "-duplicate", path, browser, loadItems);
        },
        onRefresh: function () {
            loadItems();
        },
    });

    // ----------------------------------------------------------------------------
    // Load items from the API and update the browser.
    // ----------------------------------------------------------------------------
    async function loadItems() {
        var response = await apiGet({ action: mediaType + "-list" });
        allItems = Array.isArray(response[mediaType]) ? response[mediaType] : [];
        var folders = Array.isArray(response.folders) ? response.folders : [];
        browser.setData(allItems, folders);
        browser.render();
        if (typeof loadLogTail === "function") loadLogTail();
    }

    // ----------------------------------------------------------------------------
    // Show item info in the detail panel and render the preview.
    // ----------------------------------------------------------------------------
    function showInfo(item, count) {
        elements.infoPanel.hidden = false;
        elements.infoName.textContent = (count && count > 1) ? count + " " + mediaType + " selected" : item.name;
        elements.infoSize.textContent = formatSize(item.size);
        elements.infoPath.textContent = mediaType + "/" + item.path;

        // Delegate preview rendering to the media-type-specific callback
        var url = baseUrl + item.path;
        opts.renderPreview(item, url, elements);
    }

    function selectItem(item) {
        browser.setActivePath(item.path);
        showInfo(item, 1);
    }

    function clearPreview() {
        browser.setActivePath(null);
        elements.previewArea.innerHTML = '<p class="images-preview-empty">' + escapeHtml(opts.emptyMessage) + '</p>';
        elements.infoPanel.hidden = true;
    }

    // ----------------------------------------------------------------------------
    // Delete the selected files and folders using the shared
    // media-delete-with-check flow.
    // ----------------------------------------------------------------------------
    async function deleteSelected(paths, folders) {
        var deleted = await EditorUtils.deleteMediaWithCheck(mediaType, singular, paths, folders);
        if (deleted.files.length > 0 || deleted.folders.length > 0) {
            browser.clearSelection();
            clearPreview();
            await loadItems();
        }
    }

    async function renameItem(path) {
        await EditorUtils.renameMediaFile(mediaType, singular + "-rename", path, singular, browser, loadItems);
    }

    // Kick off initial load
    (async function init() {
        try { await loadItems(); } catch (err) { EditorUtils.handleError(err); }
    })();
};
