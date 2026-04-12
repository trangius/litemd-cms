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
                </div>
                <div id="images-preview-area" class="images-preview-area">
                    <p class="images-preview-empty">Select an image to preview</p>
                </div>
            </section>
        </div>
<?php };

require __DIR__ . '/includes/layout.php';
