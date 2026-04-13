// Images editor — thin wrapper around the shared media editor factory.
// Configures it for image management with thumbnail view support.
(function () {
    "use strict";

    var config = window.EDITOR_CONFIG || {};
    var escapeHtml = EditorUtils.escapeHtml;
    var formatSize = EditorUtils.formatSize;

    initMediaEditor({
        mediaType: "images",
        singular: "image",
        baseUrlKey: "imagesBaseUrl",
        fileAccept: "image/*",
        showViewToggle: true,
        emptyMessage: "Select an image to preview",

        // ----------------------------------------------------------------------------
        // Renderer with thumbnail view (thumbs mode) and list view fallback.
        // ----------------------------------------------------------------------------
        renderFileItem: function (file, isSelected, viewMode, isActive) {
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
        },

        // ----------------------------------------------------------------------------
        // Preview: full image display.
        // ----------------------------------------------------------------------------
        renderPreview: function (file, url, elements) {
            elements.previewArea.innerHTML = '<img src="' + escapeHtml(url) + '" alt="' + escapeHtml(file.name) + '" class="images-preview-img">';
        },
    });
})();
