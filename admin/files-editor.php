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
                </div>
                <div id="files-preview-area" class="images-preview-area">
                    <p class="images-preview-empty">Select a file to view details</p>
                </div>
            </section>
        </div>
<?php };

require __DIR__ . '/includes/layout.php';
