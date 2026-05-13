// Gallery admin page — create, edit, delete galleries and pick images.

(function () {
    "use strict";

    var Utils = window.EditorUtils;
    var config = window.EDITOR_CONFIG || {};
    var currentSlug = null;
    var basePath = "";

    // Detect base path from the page URL (everything before /admin/)
    var match = window.location.pathname.match(/^(.*?)\/admin\//);
    if (match) basePath = match[1];

    // -----------------------------------------------------------------------
    // Load the gallery list into the sidebar.
    // -----------------------------------------------------------------------
    function loadGalleryList() {
        var listEl = document.getElementById("gallery-list");
        if (!listEl) return;

        Utils.apiGet({ action: "gallery-list" })
            .then(function (data) {
                var galleries = data.galleries || [];
                listEl.innerHTML = "";

                if (galleries.length === 0) {
                    listEl.innerHTML = '<div class="gallery-list-empty">No galleries yet.</div>';
                    return;
                }

                galleries.forEach(function (g) {
                    var btn = document.createElement("button");
                    btn.className = "gallery-list-item" + (g.slug === currentSlug ? " is-active" : "");
                    btn.innerHTML = g.slug + ' <span class="gallery-list-count">(' + g.imageCount + ')</span>';
                    btn.addEventListener("click", function () { selectGallery(g.slug); });
                    listEl.appendChild(btn);
                });
            });
    }

    // -----------------------------------------------------------------------
    // Select a gallery and load it into the editor panel.
    // -----------------------------------------------------------------------
    function selectGallery(slug) {
        currentSlug = slug;

        Utils.apiGet({ action: "gallery-get", slug: slug })
            .then(function (data) {
                var gallery = data.gallery;
                document.getElementById("gallery-editor-empty").hidden = true;
                document.getElementById("gallery-editor").hidden = false;
                document.getElementById("gallery-editor-title").textContent = slug;
                document.getElementById("gallery-editor-slug").textContent = "Use: <gallery>" + slug + "</gallery>";

                renderImageCards(gallery.images || []);
                loadGalleryList();
            });
    }

    // -----------------------------------------------------------------------
    // Render image cards in the editor. Each card has a thumbnail, path,
    // description input, drag handle, and remove button.
    // -----------------------------------------------------------------------
    function renderImageCards(images) {
        var container = document.getElementById("gallery-images");
        container.innerHTML = "";

        images.forEach(function (img, i) {
            var card = document.createElement("div");
            card.className = "gallery-image-card";
            card.draggable = true;
            card.dataset.index = i;

            // Drag handle
            var handle = document.createElement("span");
            handle.className = "gallery-card-drag";
            handle.textContent = "\u2261";
            handle.title = "Drag to reorder";
            card.appendChild(handle);

            // Thumbnail
            var thumb = document.createElement("img");
            thumb.src = basePath + "/" + img.src;
            thumb.alt = "";
            card.appendChild(thumb);

            // Info: path + description input
            var info = document.createElement("div");
            info.className = "gallery-card-info";

            var path = document.createElement("div");
            path.className = "gallery-card-path";
            path.textContent = img.src;
            info.appendChild(path);

            var descInput = document.createElement("input");
            descInput.type = "text";
            descInput.placeholder = "Description (optional)";
            descInput.value = img.description || "";
            descInput.dataset.field = "description";
            info.appendChild(descInput);

            card.appendChild(info);

            // Remove button
            var removeBtn = document.createElement("button");
            removeBtn.className = "gallery-card-remove";
            removeBtn.innerHTML = "&times;";
            removeBtn.title = "Remove image";
            removeBtn.addEventListener("click", function () {
                card.remove();
            });
            card.appendChild(removeBtn);

            container.appendChild(card);
        });

        initDragReorder(container);
    }

    // -----------------------------------------------------------------------
    // Drag-and-drop reorder using native HTML5 drag events.
    // -----------------------------------------------------------------------
    function initDragReorder(container) {
        var dragItem = null;

        container.addEventListener("dragstart", function (e) {
            dragItem = e.target.closest(".gallery-image-card");
            if (dragItem) {
                dragItem.style.opacity = "0.4";
                e.dataTransfer.effectAllowed = "move";
            }
        });

        container.addEventListener("dragend", function () {
            if (dragItem) {
                dragItem.style.opacity = "";
                dragItem = null;
            }
        });

        container.addEventListener("dragover", function (e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = "move";

            var target = e.target.closest(".gallery-image-card");
            if (!target || target === dragItem) return;

            // Insert before or after depending on mouse position
            var rect = target.getBoundingClientRect();
            var midY = rect.top + rect.height / 2;
            if (e.clientY < midY) {
                container.insertBefore(dragItem, target);
            } else {
                container.insertBefore(dragItem, target.nextSibling);
            }
        });
    }

    // -----------------------------------------------------------------------
    // Gather current editor state into an images array.
    // -----------------------------------------------------------------------
    function gatherImages() {
        var cards = document.querySelectorAll("#gallery-images .gallery-image-card");
        var images = [];
        cards.forEach(function (card) {
            var pathEl = card.querySelector(".gallery-card-path");
            var descInput = card.querySelector("input[data-field='description']");
            if (pathEl) {
                images.push({
                    src: pathEl.textContent,
                    description: descInput ? descInput.value : "",
                });
            }
        });
        return images;
    }

    // -----------------------------------------------------------------------
    // Save the current gallery.
    // -----------------------------------------------------------------------
    function saveGallery() {
        if (!currentSlug) return;

        Utils.apiPost("gallery-save", {
            slug: currentSlug,
            images: gatherImages(),
            csrf: config.csrfToken,
        }).then(function () {
            loadGalleryList();
        });
    }

    // -----------------------------------------------------------------------
    // Create a new gallery. Prompts for an identifier (becomes the filename).
    // -----------------------------------------------------------------------
    function createGallery() {
        var slug = prompt("Gallery identifier (used in <gallery>identifier</gallery>):");
        if (!slug || !slug.trim()) return;
        slug = slug.trim().toLowerCase().replace(/[^a-z0-9\-]/g, "-").replace(/-+/g, "-").replace(/^-|-$/g, "");
        if (!slug) return;

        Utils.apiPost("gallery-save", {
            slug: slug,
            images: [],
            csrf: config.csrfToken,
        }).then(function (data) {
            currentSlug = data.slug;
            loadGalleryList();
            selectGallery(data.slug);
        });
    }

    // -----------------------------------------------------------------------
    // Delete the current gallery after confirmation.
    // -----------------------------------------------------------------------
    function deleteGallery() {
        if (!currentSlug) return;
        if (!confirm("Delete this gallery? This cannot be undone.")) return;

        Utils.apiPost("gallery-delete", {
            slug: currentSlug,
            csrf: config.csrfToken,
        }).then(function () {
            currentSlug = null;
            document.getElementById("gallery-editor").hidden = true;
            document.getElementById("gallery-editor-empty").hidden = false;
            loadGalleryList();
        });
    }

    // ========================================================================
    // Image picker — browse content/images/ and select images to add
    // ========================================================================

    var pickerSelected = [];
    var pickerPath = "";

    // -----------------------------------------------------------------------
    // Open the image picker modal and load the root images folder.
    // -----------------------------------------------------------------------
    function openImagePicker() {
        pickerSelected = [];
        pickerPath = "";
        document.getElementById("gallery-picker-overlay").classList.add("is-open");
        loadPickerFolder("");
    }

    // -----------------------------------------------------------------------
    // Close the image picker modal.
    // -----------------------------------------------------------------------
    function closeImagePicker() {
        document.getElementById("gallery-picker-overlay").classList.remove("is-open");
    }

    // -----------------------------------------------------------------------
    // Load a folder in the image picker. Uses the existing images-list API
    // to get all images and folders, then filters to the current path.
    // -----------------------------------------------------------------------
    function loadPickerFolder(folder) {
        pickerPath = folder;
        var pathEl = document.getElementById("gallery-picker-path");
        pathEl.textContent = "images/" + (folder ? folder + "/" : "");

        var grid = document.getElementById("gallery-picker-grid");
        grid.innerHTML = "Loading...";

        Utils.apiGet({ action: "images-list" })
            .then(function (data) {
                var allImages = data.images || [];
                var allFolders = data.folders || [];
                grid.innerHTML = "";

                // Back button if we're in a subfolder
                if (folder !== "") {
                    var backBtn = document.createElement("div");
                    backBtn.className = "gallery-picker-folder";
                    backBtn.textContent = "\u2190 Back";
                    backBtn.addEventListener("click", function () {
                        var parent = folder.split("/").slice(0, -1).join("/");
                        loadPickerFolder(parent);
                    });
                    grid.appendChild(backBtn);
                }

                // Show subfolders of the current path
                allFolders.forEach(function (f) {
                    var isChild = false;
                    if (folder === "") {
                        isChild = f.indexOf("/") === -1;
                    } else {
                        isChild = f.indexOf(folder + "/") === 0 && f.substring(folder.length + 1).indexOf("/") === -1;
                    }
                    if (!isChild) return;

                    var folderBtn = document.createElement("div");
                    folderBtn.className = "gallery-picker-folder";
                    folderBtn.textContent = "\uD83D\uDCC1 " + f.split("/").pop();
                    folderBtn.addEventListener("click", function () {
                        loadPickerFolder(f);
                    });
                    grid.appendChild(folderBtn);
                });

                // Show images in the current folder
                allImages.forEach(function (img) {
                    var imgFolder = img.path.lastIndexOf("/") !== -1
                        ? img.path.substring(0, img.path.lastIndexOf("/"))
                        : "";

                    if (imgFolder !== folder) return;

                    var item = document.createElement("div");
                    item.className = "gallery-picker-item";
                    item.dataset.path = "images/" + img.path;

                    // Mark as selected if already picked
                    if (pickerSelected.indexOf("images/" + img.path) !== -1) {
                        item.classList.add("is-selected");
                    }

                    var thumb = document.createElement("img");
                    thumb.src = basePath + "/images/" + img.path;
                    thumb.alt = img.name;
                    item.appendChild(thumb);

                    item.addEventListener("click", function () {
                        var src = item.dataset.path;
                        var idx = pickerSelected.indexOf(src);
                        if (idx !== -1) {
                            pickerSelected.splice(idx, 1);
                            item.classList.remove("is-selected");
                        } else {
                            pickerSelected.push(src);
                            item.classList.add("is-selected");
                        }
                    });

                    grid.appendChild(item);
                });

                if (grid.children.length === 0) {
                    grid.innerHTML = '<div class="gallery-list-empty">No images in this folder.</div>';
                }
            });
    }

    // -----------------------------------------------------------------------
    // Add the selected images from the picker to the gallery editor.
    // -----------------------------------------------------------------------
    function addSelectedImages() {
        if (pickerSelected.length === 0) {
            closeImagePicker();
            return;
        }

        // Get current images, add new ones, re-render
        var current = gatherImages();
        pickerSelected.forEach(function (src) {
            // Skip if already in the gallery
            var exists = current.some(function (img) { return img.src === src; });
            if (!exists) {
                current.push({ src: src, description: "" });
            }
        });

        renderImageCards(current);
        closeImagePicker();
    }

    // -----------------------------------------------------------------------
    // Wire up event listeners on DOM ready.
    // -----------------------------------------------------------------------
    function init() {
        loadGalleryList();

        document.getElementById("gallery-create-btn").addEventListener("click", createGallery);
        document.getElementById("gallery-delete-btn").addEventListener("click", deleteGallery);
        document.getElementById("gallery-save-btn").addEventListener("click", saveGallery);
        document.getElementById("gallery-add-btn").addEventListener("click", openImagePicker);

        // Image picker buttons
        document.getElementById("gallery-picker-close").addEventListener("click", closeImagePicker);
        document.getElementById("gallery-picker-cancel").addEventListener("click", closeImagePicker);
        document.getElementById("gallery-picker-add").addEventListener("click", addSelectedImages);

        // Close picker on overlay click
        var overlay = document.getElementById("gallery-picker-overlay");
        overlay.addEventListener("click", function (e) {
            if (e.target === overlay) closeImagePicker();
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
