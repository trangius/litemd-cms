// Files editor IIFE — manages uploading, viewing, and deleting files
// in content/files/ using the shared FileBrowser and EditorUtils.
(function () {
    "use strict";

    const config = window.EDITOR_CONFIG || {};
    const escapeHtml = EditorUtils.escapeHtml;
    const formatSize = EditorUtils.formatSize;
    const apiGet = EditorUtils.apiGet;
    const apiPost = EditorUtils.apiPost;

    let allFiles = [];

    const elements = {
        previewArea: document.getElementById("files-preview-area"),
        infoPanel: document.getElementById("files-info"),
        infoName: document.getElementById("files-info-name"),
        infoSize: document.getElementById("files-info-size"),
        infoPath: document.getElementById("files-info-path"),
        deleteBtn: document.getElementById("files-delete-btn"),
    };

    // ----------------------------------------------------------------------------
    // Custom file item renderer — list view only, no thumbnails.
    // ----------------------------------------------------------------------------
    function renderFileItem(file, isSelected, viewMode, isActive) {
        let cls = "fb-file-item";
        if (isSelected) cls += " selected";
        if (isActive) cls += " active";
        return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
            + '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>'
            + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
            + '<span class="fb-file-size">' + formatSize(file.size) + '</span>'
            + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Create the shared file browser.
    // ----------------------------------------------------------------------------
    const browser = new FileBrowser({
        containerEl: document.getElementById("files-browser-container"),
        rootLabel: "files",
        apiUrl: config.apiUrl,
        primaryAction: "upload",
        primaryLabel: "Upload",
        fileAccept: "*/*",
        showViewToggle: false,
        moveAction: "file-move",
        createFolderAction: "file-create-folder",
        deleteFolderAction: "file-delete-folder",
        renderFileItem: renderFileItem,
        onFileClick: function (file) {
            selectFile(file);
        },
        onUpload: function (fileObj, folder) {
            uploadFile(fileObj, folder).catch(function (err) { window.alert(err.message || "Upload failed."); });
        },
        onSelectionChange: function (paths) {
            if (paths.length === 0) {
                clearPreview();
            } else {
                const last = paths[paths.length - 1];
                const f = allFiles.find(function (item) { return item.path === last; });
                if (f) {
                    browser.setActivePath(last);
                    showFileInfo(f, paths.length);
                }
            }
        },
        onRefresh: function () {
            loadFiles();
        },
    });

    // ----------------------------------------------------------------------------
    // Load files from the API and update the browser.
    // ----------------------------------------------------------------------------
    async function loadFiles() {
        const response = await apiGet({ action: "files-list" });
        allFiles = Array.isArray(response.files) ? response.files : [];
        const folders = Array.isArray(response.folders) ? response.folders : [];
        browser.setData(allFiles, folders);
        browser.render();
        if (typeof loadLogTail === "function") loadLogTail();
    }

    // ----------------------------------------------------------------------------
    // Show file info in the detail panel.
    // ----------------------------------------------------------------------------
    function showFileInfo(file, count) {
        elements.infoPanel.hidden = false;
        elements.infoName.textContent = (count && count > 1) ? count + " files selected" : file.name;
        elements.infoSize.textContent = formatSize(file.size);
        elements.infoPath.textContent = "files/" + file.path;

        // Show a download link or file type info in the preview area
        const url = config.filesBaseUrl + file.path;
        const ext = file.name.split('.').pop().toLowerCase();
        let previewHtml = '<div class="file-detail-preview">';
        previewHtml += '<p class="file-detail-name">' + escapeHtml(file.name) + '</p>';
        previewHtml += '<p class="file-detail-size">' + formatSize(file.size) + '</p>';
        previewHtml += '<a href="' + escapeHtml(url) + '" target="_blank" class="file-detail-link">Open / Download</a>';
        previewHtml += '</div>';
        elements.previewArea.innerHTML = previewHtml;
    }

    function selectFile(file) {
        browser.setActivePath(file.path);
        showFileInfo(file, 1);
    }

    function clearPreview() {
        browser.setActivePath(null);
        elements.previewArea.innerHTML = '<p class="images-preview-empty">Select a file to view details</p>';
        elements.infoPanel.hidden = true;
    }

    // ----------------------------------------------------------------------------
    // Delete selected files.
    // ----------------------------------------------------------------------------
    async function deleteSelected() {
        const paths = browser.getSelectedPaths();
        if (paths.length === 0) return;
        const msg = paths.length === 1
            ? "Delete \"" + paths[0].split("/").pop() + "\"? This cannot be undone."
            : "Delete " + paths.length + " files? This cannot be undone.";
        if (!window.confirm(msg)) return;
        for (let i = 0; i < paths.length; i++) {
            await apiPost("file-delete", { path: paths[i], csrf: config.csrfToken || "" });
        }
        browser.clearSelection();
        clearPreview();
        await loadFiles();
    }

    // ----------------------------------------------------------------------------
    // Upload a file to the current folder.
    // ----------------------------------------------------------------------------
    async function uploadFile(fileObj, folder) {
        const formData = new FormData();
        formData.append("file", fileObj);
        formData.append("folder", folder);
        formData.append("csrf", config.csrfToken || "");
        const response = await fetch(config.apiUrl + "?action=file-upload", {
            method: "POST", credentials: "same-origin", body: formData,
        });
        const payload = await response.json().catch(function () { return { ok: false, error: "Invalid response." }; });
        if (!response.ok || !payload.ok) {
            window.alert(payload.error || "Upload failed.");
            return;
        }
        await loadFiles();
    }

    // ----------------------------------------------------------------------------
    // Bind events.
    // ----------------------------------------------------------------------------
    function bindEvents() {
        elements.deleteBtn.addEventListener("click", function () {
            deleteSelected().catch(function (err) { window.alert(err.message); });
        });
    }

    async function init() {
        bindEvents();
        try { await loadFiles(); } catch (err) { EditorUtils.handleError(err); }
    }

    init();
})();
