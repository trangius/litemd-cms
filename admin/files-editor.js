// Files editor — thin wrapper around the shared media editor factory.
// Configures it for generic file management (PDFs, documents, etc.).
(function () {
    "use strict";

    var escapeHtml = EditorUtils.escapeHtml;
    var formatSize = EditorUtils.formatSize;

    initMediaEditor({
        mediaType: "files",
        singular: "file",
        baseUrlKey: "filesBaseUrl",
        fileAccept: "*/*",
        showViewToggle: false,
        emptyMessage: "Select a file to view details",

        // ----------------------------------------------------------------------------
        // List-only renderer with a document icon.
        // ----------------------------------------------------------------------------
        renderFileItem: function (file, isSelected, viewMode, isActive) {
            var cls = "fb-file-item";
            if (isSelected) cls += " selected";
            if (isActive) cls += " active";
            return '<div class="' + cls + '" data-path="' + escapeHtml(file.path) + '">'
                + '<svg class="fb-file-icon" width="14" height="14" viewBox="0 0 20 20"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>'
                + '<span class="fb-file-name">' + escapeHtml(file.name) + '</span>'
                + '<span class="fb-file-size">' + formatSize(file.size) + '</span>'
                + '</div>';
        },

        // ----------------------------------------------------------------------------
        // Preview: download link for generic files.
        // ----------------------------------------------------------------------------
        renderPreview: function (file, url, elements) {
            var html = '<div class="file-detail-preview">';
            html += '<p class="file-detail-name">' + escapeHtml(file.name) + '</p>';
            html += '<p class="file-detail-size">' + formatSize(file.size) + '</p>';
            html += '<a href="' + escapeHtml(url) + '" target="_blank" class="file-detail-link">Open / Download</a>';
            html += '</div>';
            elements.previewArea.innerHTML = html;
        },
    });
})();
