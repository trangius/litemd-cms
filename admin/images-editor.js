// Images editor IIFE — manages viewing, uploading, and deleting images
// using the shared FileBrowser for the sidebar UI.
(function () {
    "use strict";

    var config = window.EDITOR_CONFIG || {};
    var allImages = [];

    var elements = {
        previewArea: document.getElementById("images-preview-area"),
        infoPanel: document.getElementById("images-info"),
        infoName: document.getElementById("images-info-name"),
        infoSize: document.getElementById("images-info-size"),
        infoPath: document.getElementById("images-info-path"),
        deleteBtn: document.getElementById("images-delete-btn"),
    };

    // Shared utilities from editor-utils.js
    var formatSize = EditorUtils.formatSize;
    var escapeHtml = EditorUtils.escapeHtml;
    var apiGet = EditorUtils.apiGet;
    var apiPost = EditorUtils.apiPost;

    // ----------------------------------------------------------------------------
    // Custom file item renderer — uses viewMode from the browser.
    // ----------------------------------------------------------------------------
    function renderFileItem(file, isSelected, viewMode, isActive) {
        var url = escapeHtml(config.imagesBaseUrl + file.path);
        if (viewMode === "thumbs") {
            var thumbCls = "image-thumb-item";
            if (isSelected) thumbCls += " selected";
            if (isActive) thumbCls += " active";
            return '<div class="' + thumbCls + '" data-path="' + escapeHtml(file.path) + '">'
                + '<img src="' + url + '" alt="' + escapeHtml(file.name) + '" loading="lazy">'
                + '<span class="image-thumb-name">' + escapeHtml(file.name) + '</span>'
                + '</div>';
        }
        var listCls = "fb-file-item";
        if (isSelected) listCls += " selected";
        if (isActive) listCls += " active";
        return '<div class="' + listCls + '" data-path="' + escapeHtml(file.path) + '">'
            + '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>'
            + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
            + '<span class="fb-file-size">' + formatSize(file.size) + '</span>'
            + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Create the shared file browser.
    // ----------------------------------------------------------------------------
    var browser = new FileBrowser({
        containerEl: document.getElementById("images-browser-container"),
        rootLabel: "images",
        apiUrl: config.apiUrl,
        primaryAction: "upload",
        primaryLabel: "Upload",
        fileAccept: "image/*",
        showViewToggle: true,
        moveAction: "image-move",
        createFolderAction: "image-create-folder",
        deleteFolderAction: "image-delete-folder",
        renderFileItem: renderFileItem,
        onFileClick: function (file) {
            selectImage(file);
        },
        onUpload: function (fileObj, folder) {
            uploadImage(fileObj, folder).catch(function (err) { window.alert(err.message || "Upload failed."); });
        },
        onSelectionChange: function (paths) {
            if (paths.length === 0) {
                clearPreview();
            } else {
                var last = paths[paths.length - 1];
                var img = allImages.find(function (f) { return f.path === last; });
                if (img) {
                    browser.setActivePath(last);
                    showImagePreview(img, paths.length);
                }
            }
        },
        onRefresh: function () {
            loadImages();
        },
    });

    // ----------------------------------------------------------------------------
    // Load images from the API and update the browser.
    // ----------------------------------------------------------------------------
    async function loadImages() {
        var response = await apiGet({ action: "images-list" });
        allImages = Array.isArray(response.images) ? response.images : [];
        var folders = Array.isArray(response.folders) ? response.folders : [];
        browser.setData(allImages, folders);
        browser.render();
        if (typeof loadLogTail === "function") loadLogTail();
    }

    function showImagePreview(img, count) {
        var url = config.imagesBaseUrl + img.path;
        elements.previewArea.innerHTML = '<img src="' + escapeHtml(url) + '" alt="' + escapeHtml(img.name) + '" class="images-preview-img">';
        elements.infoPanel.hidden = false;
        elements.infoName.textContent = (count && count > 1) ? count + " images selected" : img.name;
        elements.infoSize.textContent = formatSize(img.size);
        elements.infoPath.textContent = "images/" + img.path;
    }

    function selectImage(img) {
        browser.setActivePath(img.path);
        showImagePreview(img, 1);
    }

    function clearPreview() {
        browser.setActivePath(null);
        elements.previewArea.innerHTML = '<p class="images-preview-empty">Select an image to preview</p>';
        elements.infoPanel.hidden = true;
    }

    async function deleteSelected() {
        var paths = browser.getSelectedPaths();
        if (paths.length === 0) return;
        var msg = paths.length === 1
            ? "Delete \"" + paths[0].split("/").pop() + "\"? This cannot be undone."
            : "Delete " + paths.length + " images? This cannot be undone.";
        if (!window.confirm(msg)) return;
        for (var i = 0; i < paths.length; i++) {
            await apiPost("image-delete", { path: paths[i], csrf: config.csrfToken || "" });
        }
        browser.clearSelection();
        clearPreview();
        await loadImages();
    }

    async function uploadImage(fileObj, folder) {
        var formData = new FormData();
        formData.append("image", fileObj);
        formData.append("folder", folder);
        formData.append("csrf", config.csrfToken || "");
        var response = await fetch(config.apiUrl + "?action=image-upload", {
            method: "POST", credentials: "same-origin", body: formData,
        });
        var payload = await response.json().catch(function () { return { ok: false, error: "Invalid response." }; });
        if (!response.ok || !payload.ok) {
            window.alert(payload.error || "Upload failed.");
            return;
        }
        await loadImages();
    }

    function bindEvents() {
        elements.deleteBtn.addEventListener("click", function () {
            deleteSelected().catch(function (err) { window.alert(err.message); });
        });
    }

    async function init() {
        bindEvents();
        try { await loadImages(); } catch (err) { EditorUtils.handleError(err); }
    }

    init();
})();
