<?php
$pageTitle = 'Files';
$pageHeading = 'Files';
$pageDesc = 'Manage files in <code>/content/files</code> (PDFs, documents, etc.).';
$activeTab = 'files';
$pageScripts = ['file-browser.js', 'files-editor.js'];

$pageConfigFn = function () use (&$basePath) {
    return [
        'filesBaseUrl' => ($basePath === '' ? '' : $basePath) . '/content/files/',
    ];
};

$pageContent = function () {
?>
        <div class="images-layout">
            <aside class="images-sidebar" id="files-browser-container">
            </aside>

            <section class="images-preview">
                <div id="files-info" class="images-info" hidden>
                    <strong id="files-info-name"></strong>
                    <span id="files-info-size"></span>
                    <code id="files-info-path" class="images-info-path"></code>
                    <button type="button" id="files-delete-btn" class="btn-danger"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M5 6h10l-1 11H6L5 6z" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="3" y1="6" x2="17" y2="6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M8 6V4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>Delete File</button>
                </div>
                <div id="files-preview-area" class="images-preview-area">
                    <p class="images-preview-empty">Select a file to view details</p>
                </div>
            </section>
        </div>
<?php };

require __DIR__ . '/includes/layout.php';
