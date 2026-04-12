// Shared media picker modal — opens a file browser in a popup for selecting
// images or files to insert into the page editor.
//
// Usage:
//   openMediaPicker({
//       title: "Insert Image",
//       rootLabel: "images",
//       listAction: "images-list",
//       listKey: "images",             // key in API response for the file array
//       moveAction: "image-move",
//       createFolderAction: "image-create-folder",
//       deleteFolderAction: "image-delete-folder",
//       baseUrl: "content/images/",  // for thumbnails
//       showThumbnails: true,
//       buttons: [                      // insert buttons shown at bottom
//           { label: "Insert", icon: "...", callback: function(path, desc) { ... } }
//       ],
//   });

(function () {
    "use strict";

    let overlay = null;
    let currentBrowser = null;
    const currentState = { selectedPath: null };

    const escapeHtml = EditorUtils.escapeHtml;
    const formatSize = EditorUtils.formatSize;
    const apiGet = EditorUtils.apiGet;

    // ----------------------------------------------------------------------------
    // Create the modal DOM (once, reused across calls).
    // ----------------------------------------------------------------------------
    function ensureModal() {
        if (overlay) return;

        overlay = document.createElement("div");
        overlay.className = "create-modal-overlay media-picker-overlay";
        overlay.hidden = true;
        overlay.innerHTML =
            '<div class="create-modal media-picker-modal">' +
                '<div class="media-picker-header">' +
                    '<h3 class="media-picker-title"></h3>' +
                    '<button type="button" class="media-picker-close">&times;</button>' +
                '</div>' +
                '<div class="media-picker-browser"></div>' +
                '<div class="media-picker-preview-row" hidden>' +
                    '<img class="media-picker-thumb" hidden>' +
                    '<span class="media-picker-selected-name"></span>' +
                '</div>' +
                '<div class="media-picker-form">' +
                    '<label class="create-modal-label">Description</label>' +
                    '<input type="text" class="media-picker-desc create-modal-input" placeholder="Enter description...">' +
                '</div>' +
                '<div class="media-picker-actions"></div>' +
            '</div>';

        document.body.appendChild(overlay);

        // Close on overlay click or X button
        overlay.addEventListener("click", function (e) {
            if (e.target === overlay) closeMediaPicker();
        });
        overlay.querySelector(".media-picker-close").addEventListener("click", closeMediaPicker);
        document.addEventListener("keydown", function (e) {
            if (e.key === "Escape" && overlay && !overlay.hidden) closeMediaPicker();
        });
    }

    function closeMediaPicker() {
        if (overlay) overlay.hidden = true;
        currentBrowser = null;
        currentState.selectedPath = null;
    }

    // ----------------------------------------------------------------------------
    // Open the media picker with the given config.
    // ----------------------------------------------------------------------------
    window.openMediaPicker = function (config) {
        ensureModal();

        const title = config.title || "Select file";
        const rootLabel = config.rootLabel || "files";
        const listAction = config.listAction || "files-list";
        const listKey = config.listKey || "files";
        const baseUrl = config.baseUrl || "";
        const showThumbnails = config.showThumbnails || false;
        const buttons = config.buttons || [];
        const apiUrl = (window.EDITOR_CONFIG || {}).apiUrl || "api";

        currentState.selectedPath = null;

        // Set title
        overlay.querySelector(".media-picker-title").textContent = title;

        // Reset preview
        const previewRow = overlay.querySelector(".media-picker-preview-row");
        previewRow.hidden = true;

        // Reset description
        const descInput = overlay.querySelector(".media-picker-desc");
        descInput.value = "";

        // Build action buttons
        const actionsEl = overlay.querySelector(".media-picker-actions");
        actionsEl.innerHTML = '<button type="button" class="create-modal-btn media-picker-cancel-btn">Cancel</button>';

        buttons.forEach(function (btn) {
            const buttonEl = document.createElement("button");
            buttonEl.type = "button";
            buttonEl.className = "create-modal-btn create-modal-btn-primary";
            buttonEl.disabled = true;
            buttonEl.innerHTML = (btn.icon || "") + " " + escapeHtml(btn.label);
            buttonEl.addEventListener("click", function () {
                if (currentState.selectedPath) {
                    btn.callback(currentState.selectedPath, descInput.value.trim());
                    closeMediaPicker();
                }
            });
            actionsEl.appendChild(buttonEl);
        });

        actionsEl.querySelector(".media-picker-cancel-btn").addEventListener("click", closeMediaPicker);

        // Create file browser inside the modal
        const browserContainer = overlay.querySelector(".media-picker-browser");
        browserContainer.innerHTML = "";

        currentBrowser = new FileBrowser({
            containerEl: browserContainer,
            rootLabel: rootLabel,
            apiUrl: apiUrl,
            primaryAction: "upload",
            primaryLabel: "Upload",
            fileAccept: showThumbnails ? "image/*" : "*/*",
            showViewToggle: showThumbnails,
            moveAction: config.moveAction || null,
            createFolderAction: config.createFolderAction || null,
            deleteFolderAction: config.deleteFolderAction || null,
            renderFileItem: function (file, isSelected, viewMode, isActive) {
                if (showThumbnails && viewMode === "thumbs") {
                    let thumbCls = "image-thumb-item";
                    if (isSelected) thumbCls += " selected";
                    if (isActive) thumbCls += " active";
                    return '<div class="' + thumbCls + '" data-path="' + escapeHtml(file.path) + '">'
                        + '<img src="' + escapeHtml(baseUrl + file.path) + '" alt="' + escapeHtml(file.name) + '" loading="lazy">'
                        + '<span class="image-thumb-name">' + escapeHtml(file.name) + '</span>'
                        + '</div>';
                }
                let cls = "fb-file-item";
                if (isSelected) cls += " selected";
                if (isActive) cls += " active";
                return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
                    + '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>'
                    + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
                    + '<span class="fb-file-size">' + formatSize(file.size) + '</span>'
                    + '</div>';
            },
            onFileClick: function (file) { selectPickerFile(file); },
            onUpload: function (fileObj, folder) {
                const formData = new FormData();
                const fieldName = showThumbnails ? "image" : "file";
                const uploadAction = showThumbnails ? "image-upload" : "file-upload";
                formData.append(fieldName, fileObj);
                formData.append("folder", folder);
                formData.append("csrf", (window.EDITOR_CONFIG || {}).csrfToken || "");
                fetch(apiUrl + "?action=" + uploadAction, {
                    method: "POST", credentials: "same-origin", body: formData,
                }).then(function (r) { return r.json(); }).then(function (data) {
                    if (data.ok) loadPickerData(data.path);
                    else window.alert(data.error || "Upload failed.");
                }).catch(function () { window.alert("Upload failed — network error."); });
            },
            onSelectionChange: function () {},
            onRefresh: function () { loadPickerData(); },
        });

        // Select a file in the picker — shows preview and enables buttons
        function selectPickerFile(file) {
            currentState.selectedPath = file.path;
            currentBrowser.setActivePath(file.path);
            currentBrowser.setSelectedPaths([file.path]);

            previewRow.hidden = false;
            const thumb = previewRow.querySelector(".media-picker-thumb");
            const nameEl = previewRow.querySelector(".media-picker-selected-name");
            nameEl.textContent = file.name;
            if (showThumbnails) {
                thumb.src = baseUrl + file.path;
                thumb.hidden = false;
            } else {
                thumb.hidden = true;
            }

            if (descInput.value.trim() === "") {
                descInput.value = file.name.replace(/\.[^.]+$/, "").replace(/[-_]/g, " ");
            }

            actionsEl.querySelectorAll(".create-modal-btn-primary").forEach(function (b) {
                b.disabled = false;
            });

            currentBrowser.render();
        }

        // Load data, optionally auto-selecting an uploaded file by path
        function loadPickerData(autoSelectPath) {
            apiGet({ action: listAction }).then(function (response) {
                const files = Array.isArray(response[listKey]) ? response[listKey] : [];
                const folders = Array.isArray(response.folders) ? response.folders : [];
                currentBrowser.setData(files, folders);
                currentBrowser.render();

                if (autoSelectPath) {
                    const match = files.find(function (f) { return f.path === autoSelectPath; });
                    if (match) selectPickerFile(match);
                }
            }).catch(function () { EditorUtils.handleError(new Error("Failed to load files.")); });
        }

        loadPickerData();
        overlay.hidden = false;
        descInput.focus();
    };
})();
