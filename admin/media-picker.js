// Shared media picker modal — opens a file browser in a popup for selecting
// images or files in the page editor and plugin admin pages.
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
//       multiple: true,             // optional; callbacks receive an ordered path array
//       buttons: [                      // insert buttons shown at bottom
//           { label: "Insert", icon: "...", callback: function(path, desc) { ... } }
//       ],
//   });

(function () {
    "use strict";

    let overlay = null;
    let currentBrowser = null;

    const escapeHtml = EditorUtils.escapeHtml;
    const apiGet = EditorUtils.apiGet;

    // ----------------------------------------------------------------------------
    // Create the modal DOM (once, reused across calls).
    // ----------------------------------------------------------------------------
    function ensureModal() {
        if (overlay) return;

        // Shared modal scaffold wires the header and all close paths
        // (× button, backdrop click, Escape)
        overlay = EditorUtils.createModalOverlay({
            overlayClass: "media-picker-overlay",
            modalClass: "media-picker-modal",
            title: "",
            onClose: closeMediaPicker,
            bodyHtml:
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
                '<div class="media-picker-actions"></div>',
        });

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
        if (currentBrowser) currentBrowser.destroy();
        currentBrowser = null;
    }

    // ----------------------------------------------------------------------------
    // Open the media picker with the given config.
    // ----------------------------------------------------------------------------
    window.openMediaPicker = function (config) {
        closeMediaPicker();
        ensureModal();

        const title = config.title || "Select file";
        const rootLabel = config.rootLabel || "files";
        const listAction = config.listAction || "files-list";
        const listKey = config.listKey || "files";
        const baseUrl = config.baseUrl || "";
        const showThumbnails = config.showThumbnails || false;
        const buttons = config.buttons || [];
        const multiple = config.multiple === true;
        let selectedPaths = [];
        let files = [];
        const apiUrl = (window.EDITOR_CONFIG || {}).apiUrl || "api";

        // Set title
        overlay.querySelector(".modal-title").textContent = title;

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
        overlay.querySelector(".media-picker-form").hidden = multiple;

        // Show or hide the width row, wire up the checkbox toggle.
        const widthForm   = overlay.querySelector(".media-picker-width-form");
        const widthCheck  = overlay.querySelector(".media-picker-width-check");
        const widthInputs = overlay.querySelector(".media-picker-width-inputs");
        const widthNum    = overlay.querySelector(".media-picker-width-num");
        const widthUnit   = overlay.querySelector(".media-picker-width-unit");
        if (config.showWidth && !multiple) {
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
            if (multiple || !config.showWidth || !widthCheck.checked) return "";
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
                if (selectedPaths.length) {
                    btn.callback(multiple ? selectedPaths.slice() : selectedPaths[0], descInput.value.trim(), getWidthString());
                    closeMediaPicker();
                }
            });
            actionsEl.appendChild(buttonEl);
        });

        actionsEl.querySelector(".media-picker-cancel-btn").addEventListener("click", closeMediaPicker);

        // Create file browser inside the modal
        const browserContainer = overlay.querySelector(".media-picker-browser");
        browserContainer.innerHTML = "";

        const browser = new FileBrowser({
            containerEl: browserContainer,
            rootLabel: rootLabel,
            selectionMode: multiple ? "multiple" : "single",
            apiUrl: apiUrl,
            primaryAction: "upload",
            primaryLabel: "Upload",
            fileAccept: showThumbnails ? "image/*" : "*/*",
            showViewToggle: showThumbnails,
            moveAction: config.moveAction || null,
            moveFolderAction: config.moveFolderAction || null,
            createFolderAction: config.createFolderAction || null,
            deleteFolderAction: config.deleteFolderAction || null,
            renderFileItem: function (file, isSelected, viewMode, isActive) {
                if (showThumbnails && viewMode === "thumbs") {
                    return EditorUtils.renderThumbItem(file, isSelected, isActive, baseUrl);
                }
                return EditorUtils.renderDocListItem(file, isSelected, isActive);
            },
            onUpload: function (fileObj, folder) {
                var fieldName = showThumbnails ? "image" : "file";
                var uploadAction = showThumbnails ? "image-upload" : "file-upload";
                return EditorUtils.uploadMedia(uploadAction, fieldName, fileObj, folder)
                    .then(function (data) { return loadPickerData(data.path); });
            },
            onSelectionChange: updateSelection,
            onRefresh: function () { loadPickerData(); },
        });

        currentBrowser = browser;

        // Reflect the browser's selection in the preview and action buttons.
        function updateSelection(paths) {
            if (currentBrowser !== browser) return;
            selectedPaths = paths;
            previewRow.hidden = paths.length === 0;
            previewThumb.hidden = multiple || !showThumbnails;
            if (multiple) {
                previewName.textContent = paths.length + " selected";
            } else {
                const file = files.find(function (f) { return f.path === paths[0]; });
                previewName.textContent = file ? file.name : "";
                previewThumb.src = file && showThumbnails ? baseUrl + file.path : "";
                if (file && descInput.value.trim() === "") {
                    descInput.value = file.name.replace(/\.[^.]+$/, "").replace(/[-_]/g, " ");
                }
                browser.setActivePath(file ? file.path : null);
            }
            actionsEl.querySelectorAll(".create-modal-btn-primary").forEach(function (button) {
                button.disabled = paths.length === 0;
            });
        }

        // Load data, optionally auto-selecting an uploaded file by path
        function loadPickerData(autoSelectPath) {
            if (currentBrowser !== browser) return Promise.resolve();
            return apiGet({ action: listAction }).then(function (response) {
                // A closed or replaced picker must not receive an old response.
                if (currentBrowser !== browser) return;
                files = Array.isArray(response[listKey]) ? response[listKey] : [];
                const folders = Array.isArray(response.folders) ? response.folders : [];
                const available = new Set(files.map(function (file) { return file.path; }));
                let paths = selectedPaths.filter(function (path) { return available.has(path); });
                if (autoSelectPath && available.has(autoSelectPath)) {
                    paths = multiple ? Array.from(new Set(paths.concat(autoSelectPath))) : [autoSelectPath];
                }
                browser.setData(files, folders);
                browser.setSelectedPaths(paths);
                updateSelection(paths);
                browser.render();
            }).catch(function () {
                if (currentBrowser === browser) EditorUtils.handleError(new Error("Failed to load files."));
            });
        }

        loadPickerData();
        overlay.hidden = false;
        if (multiple) browserContainer.querySelector(".fb-search").focus();
        else descInput.focus();
    };
})();
