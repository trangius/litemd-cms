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
                '<div class="media-picker-width-form" hidden>' +
                    '<label class="media-picker-width-toggle">' +
                        '<input type="checkbox" class="media-picker-width-check"> Set width' +
                    '</label>' +
                    '<div class="media-picker-width-inputs" hidden>' +
                        '<input type="number" class="media-picker-width-num create-modal-input" placeholder="e.g. 250" min="1" max="9999">' +
                        '<select class="media-picker-width-unit create-modal-select">' +
                            '<option value="px">px</option>' +
                            '<option value="%">%</option>' +
                        '</select>' +
                    '</div>' +
                '</div>' +
                '<div class="media-picker-actions"></div>' +
            '</div>';

        document.body.appendChild(overlay);

        // Close on overlay click, Escape key, or X button
        EditorUtils.bindModalClose(overlay, closeMediaPicker);
        overlay.querySelector(".media-picker-close").addEventListener("click", closeMediaPicker);

        // Convert width value when switching between px and % units.
        // Reference width: 800px (typical content column width for conversions).
        const REF_WIDTH_PX = 800;
        const widthNumInput   = overlay.querySelector(".media-picker-width-num");
        const widthUnitSelect = overlay.querySelector(".media-picker-width-unit");
        widthUnitSelect.addEventListener("change", function () {
            const val = parseInt(widthNumInput.value, 10);
            if (!val || val <= 0) return;
            if (widthUnitSelect.value === "%") {
                widthNumInput.value = Math.min(100, Math.max(1, Math.round(val / REF_WIDTH_PX * 100)));
                widthNumInput.max = "100";
            } else {
                widthNumInput.value = Math.max(1, Math.round(val / 100 * REF_WIDTH_PX));
                widthNumInput.max = "9999";
            }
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

        // Reset preview — hide the row and clear stale image/name from last session
        const previewRow = overlay.querySelector(".media-picker-preview-row");
        const previewThumb = previewRow.querySelector(".media-picker-thumb");
        const previewName  = previewRow.querySelector(".media-picker-selected-name");
        previewRow.hidden   = true;
        previewThumb.src    = "";
        previewThumb.hidden = true;
        previewName.textContent = "";

        // Reset description
        const descInput = overlay.querySelector(".media-picker-desc");
        descInput.value = "";

        // Show or hide the width row, wire up the checkbox toggle.
        const widthForm   = overlay.querySelector(".media-picker-width-form");
        const widthCheck  = overlay.querySelector(".media-picker-width-check");
        const widthInputs = overlay.querySelector(".media-picker-width-inputs");
        const widthNum    = overlay.querySelector(".media-picker-width-num");
        const widthUnit   = overlay.querySelector(".media-picker-width-unit");
        if (config.showWidth) {
            widthForm.hidden = false;
            widthCheck.checked = false;
            widthInputs.hidden = true;
            // Pre-fill the inputs from defaultWidth so they're ready when checked
            const match = (config.defaultWidth || "").match(/^(\d+(?:\.\d+)?)\s*(px|%)$/i);
            if (match) {
                widthNum.value = parseFloat(match[1]);
                widthUnit.value = match[2].toLowerCase();
                widthNum.max = match[2].toLowerCase() === "%" ? "100" : "9999";
            } else {
                widthNum.value = "";
                widthUnit.value = "px";
                widthNum.max = "9999";
            }
            widthCheck.onchange = function () {
                widthInputs.hidden = !widthCheck.checked;
            };
        } else {
            widthForm.hidden = true;
        }

        // Returns width string like "250px" or "50%", or "" when not enabled.
        function getWidthString() {
            if (!config.showWidth || !widthCheck.checked) return "";
            const val = widthNum.value.trim();
            return val ? val + widthUnit.value : "";
        }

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
                    btn.callback(currentState.selectedPath, descInput.value.trim(), getWidthString());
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
                    return EditorUtils.renderThumbItem(file, isSelected, isActive, baseUrl);
                }
                return EditorUtils.renderDocListItem(file, isSelected, isActive);
            },
            onFileClick: function (file) { selectPickerFile(file); },
            onUpload: function (fileObj, folder) {
                var fieldName = showThumbnails ? "image" : "file";
                var uploadAction = showThumbnails ? "image-upload" : "file-upload";
                return EditorUtils.uploadMedia(uploadAction, fieldName, fileObj, folder)
                    .then(function (data) { loadPickerData(data.path); });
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
