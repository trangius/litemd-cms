<?php
$pageTitle = 'Images';
$pageDesc = 'Manage images in <code>/content/staging/images</code>.';
$activeTab = 'images';
$pageScripts = ['file-browser.js', 'media-editor.js', 'images-editor.js'];

$pageConfigFn = function () use (&$basePath) {
    return [
        'imagesBaseUrl' => ($basePath === '' ? '' : $basePath) . '/admin/staging/images/',
    ];
};

$pageContent = function () {
    $mediaType = 'images';
    $emptyMessage = 'Select an image to preview';
    require __DIR__ . '/includes/media-editor-layout.php';
};

require __DIR__ . '/includes/layout.php';
