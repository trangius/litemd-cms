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

        // List-only renderer — delegates to the shared document icon renderer
        renderFileItem: function (file, isSelected, viewMode, isActive) {
            return EditorUtils.renderDocListItem(file, isSelected, isActive);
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
