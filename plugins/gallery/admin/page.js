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
            thumb.src = basePath + "/admin/staging/" + img.src.replace(/^\//, "");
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

    // Browse images using the shared admin picker.
    function openImagePicker() {
        openMediaPicker({
            title: "Add Images",
            rootLabel: "images",
            listAction: "images-list",
            listKey: "images",
            baseUrl: basePath + "/admin/staging/images/",
            createFolderAction: "image-create-folder",
            deleteFolderAction: "image-delete-folder",
            showThumbnails: true,
            multiple: true,
            buttons: [{ label: "Add Selected", callback: addSelectedImages }],
        });
    }

    // -----------------------------------------------------------------------
    // Add the selected images from the picker to the gallery editor.
    // -----------------------------------------------------------------------
    function addSelectedImages(paths) {
        // Get current images, add new ones, re-render
        var current = gatherImages();
        paths.forEach(function (path) {
            var src = "images/" + path;
            // Skip if already in the gallery
            var exists = current.some(function (img) { return img.src === src; });
            if (!exists) {
                current.push({ src: src, description: "" });
            }
        });

        renderImageCards(current);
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
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
