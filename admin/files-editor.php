<?php
$pageTitle = 'Files';
$pageHeading = 'Files';
$pageDesc = 'Manage files in <code>/content/files</code> (PDFs, documents, etc.).';
$activeTab = 'files';
$pageScripts = ['file-browser.js', 'media-editor.js', 'files-editor.js'];

$pageConfigFn = function () use (&$basePath) {
    return [
        'filesBaseUrl' => ($basePath === '' ? '' : $basePath) . '/content/files/',
    ];
};

$pageContent = function () {
    $mediaType = 'files';
    $emptyMessage = 'Select a file to view details';
    require __DIR__ . '/includes/media-editor-layout.php';
};

require __DIR__ . '/includes/layout.php';
