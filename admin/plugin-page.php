<?php
// Find the registered plugin page by slug and render it in the admin layout.

require_once __DIR__ . '/bootstrap.php';

editor_require_auth();

$slug = $_GET['slug'] ?? '';
$pluginPage = null;

// Find the matching plugin admin page
foreach (\LiteMD\Plugin::adminPages() as $page) {
    if (($page['slug'] ?? '') === $slug) {
        $pluginPage = $page;
        break;
    }
}

if (!$pluginPage || empty($pluginPage['file']) || !is_file($pluginPage['file'])) {
    http_response_code(404);
    echo 'Plugin page not found.';
    exit;
}

$pageTitle = $pluginPage['label'] ?? $slug;
$pageDesc = $pluginPage['description'] ?? '';
$activeTab = 'plugin-page?slug=' . urlencode($slug);
$pageScripts = $pluginPage['scripts'] ?? [];

$pageContent = function () use ($pluginPage) {
    include $pluginPage['file'];
};

require_once __DIR__ . '/includes/layout.php';
