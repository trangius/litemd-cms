<?php
$pageTitle = 'Images';
$pageHeading = 'Images';
$pageDesc = 'Manage images in <code>/content/images</code>.';
$activeTab = 'images';
$pageScripts = ['file-browser.js', 'images-editor.js'];

$pageConfigFn = function () use (&$basePath) {
    return [
        'imagesBaseUrl' => ($basePath === '' ? '' : $basePath) . '/content/images/',
    ];
};

$pageContent = function () {
?>
        <div class="images-layout">
            <aside class="images-sidebar" id="images-browser-container">
            </aside>

            <section class="images-preview">
                <div id="images-info" class="images-info" hidden>
                    <strong id="images-info-name"></strong>
                    <span id="images-info-size"></span>
                    <code id="images-info-path" class="images-info-path"></code>
                    <button type="button" id="images-delete-btn" class="btn-danger"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M5 6h10l-1 11H6L5 6z" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="3" y1="6" x2="17" y2="6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M8 6V4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>Delete Image</button>
                </div>
                <div id="images-preview-area" class="images-preview-area">
                    <p class="images-preview-empty">Select an image to preview</p>
                </div>
            </section>
        </div>
<?php };

require __DIR__ . '/includes/layout.php';
