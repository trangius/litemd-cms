<?php

declare(strict_types=1);

// Load compatibility helpers first.
require_once __DIR__ . '/core/polyfills.php';

// Load core dependencies.
require_once __DIR__ . '/core/ConfigLoader.php';
require_once __DIR__ . '/core/BasePath.php';
require_once __DIR__ . '/core/Http.php';
require_once __DIR__ . '/core/Content.php';
require_once __DIR__ . '/core/Menu.php';
require_once __DIR__ . '/core/MarkdownRenderer.php';
require_once __DIR__ . '/core/MenuRenderer.php';
require_once __DIR__ . '/core/Theme.php';
require_once __DIR__ . '/core/Plugin.php';
require_once __DIR__ . '/core/PluginLoader.php';

use LiteMD\ConfigLoader;
use LiteMD\MarkdownRenderer;
use LiteMD\MenuLoader;
use LiteMD\MenuRenderer;
use LiteMD\Theme;
use LiteMD\BasePath;
use LiteMD\Plugin;
use LiteMD\PluginLoader;

// Move plain-HTTP visitors to HTTPS when the site requires it.
\LiteMD\Http::enforceHttps();

// Keep the install path for static assets; basePath gains /admin/staging for preview links.
$basePath = BasePath::detect();
$siteBasePath = $basePath;

// Detect the admin staging preview route.
$previewProbe = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($basePath !== '' && strpos($previewProbe, $basePath) === 0) {
    $previewProbe = substr($previewProbe, strlen($basePath));
}
$stagingPreview = preg_match('#^/admin/staging(/|$)#', $previewProbe) === 1;

if ($stagingPreview) {
    // Initialize staging paths, admin session helpers, and plugins.
    require_once __DIR__ . '/admin/bootstrap.php';
    editor_start_session();
    if (editor_current_user() === null) {
        // Redirect anonymous preview requests to login with a return URL.
        header('Location: ' . $siteBasePath . '/admin/login?next=' . rawurlencode($basePath . $previewProbe));
        exit;
    }
    // Resolve preview content links under /admin/staging.
    $basePath .= '/admin/staging';
}

// Register installed plugins once per request.
PluginLoader::loadInstalled();
if (PluginLoader::errors() !== []) {
    http_response_code(503);
    echo 'The site is temporarily unavailable. An administrator needs to check the plugin configuration.';
    exit;
}

// Check authentication status via the auth plugin service (if installed)
try {
    $auth = Plugin::getService('auth');
    $isLoggedIn = $auth ? $auth->isLoggedIn() : false;
    $currentUser = ($auth && $isLoggedIn) ? $auth->currentUser() : null;
} catch (\Throwable $e) {
    http_response_code(503);
    echo 'Authentication is temporarily unavailable.';
    exit;
}

// Read staging for previews and public for live requests.
$contentDir = $stagingPreview ? \LiteMD\Content::stagingDir() : \LiteMD\Content::publicDir();

// Show a setup notice when no public snapshot exists.
if (!$stagingPreview && !is_dir($contentDir)) {
    http_response_code(503);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Not published yet</title></head>'
       . '<body style="font-family:sans-serif;max-width:34rem;margin:4rem auto;padding:0 1rem">'
       . '<h1>Nothing published yet</h1>'
       . '<p>This site has content in staging but nothing has been published. '
       . 'Sign in to the admin and use Publish to make the site public.</p>'
       . '</body></html>';
    exit;
}

// Discover and load header and sidebar menus.
$menuDefs = MenuLoader::discoverMenus($contentDir);
$loadedMenus = [];
$mainMenu = [];
$sidebarMenus = [];

foreach ($menuDefs as $key => $def) {
    $menuFile = $contentDir . '/' . ($def['file'] ?? '');
    if (!is_file($menuFile)) {
        continue;
    }
    $items = MenuLoader::load($menuFile, $contentDir, $basePath);

    // Let plugins modify menu items before rendering.
    $items = Plugin::applyFilters('menu_items', $items, [
        'menuKey'     => $key,
        'menuDef'     => $def,
        'contentDir'  => $contentDir,
        'isLoggedIn'  => $isLoggedIn,
        'currentUser' => $currentUser,
    ]);

    $loadedMenus[$key] = $items;

    if (($def['type'] ?? '') === 'header') {
        $mainMenu = $items;
    } elseif (($def['type'] ?? '') === 'sidebar') {
        $sidebarMenus[$key] = [
            'items' => $items,
            'label' => $def['label'] ?? $key,
        ];
    }
}

// Decode the request into a site-relative path without its query string.
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$requestPath = parse_url($requestUri, PHP_URL_PATH) ?: '/';
$requestPath = rawurldecode($requestPath);
$requestPath = rtrim($requestPath, '/');

if ($basePath !== '' && strpos($requestPath, $basePath) === 0) {
    $requestPath = substr($requestPath, strlen($basePath));
}

if ($requestPath === '') {
    $requestPath = '/';
} elseif ($requestPath[0] !== '/') {
    $requestPath = '/' . $requestPath;
}

// Give plugin routes priority over Markdown pages.
if (Plugin::dispatchRoute($requestPath)) {
    exit;
}

// Extract the slug from the request path, defaulting to 'index' for the root URL
$slug = trim($requestPath, '/');
$slug = $slug === '' ? 'index' : $slug;

// Try <slug>.md, then <slug>/index.md.
$candidatePaths = [];
$candidatePaths[] = $slug . '.md';

if ($slug !== 'index') {
    $candidatePaths[] = rtrim($slug, '/') . '/index.md';
}

$pageExists = false;
$mdRelative = null;
$mdFile = null;

// Resolve the content boundary for the file checks below.
$contentReal = realpath($contentDir);
$contentPrefix = $contentReal !== false ? rtrim($contentReal, '/') . '/' : '';

foreach ($candidatePaths as $candidate) {
    $candidate = ltrim($candidate, '/');

    // Keep underscore-prefixed files and folders out of public page routing.
    if ($candidate === '' || $candidate[0] === '_' || strpos($candidate, '/_') !== false) {
        continue;
    }

    $candidateFile = $contentDir . '/' . $candidate;
    $realCandidate = realpath($candidateFile);

    // Require a real file inside the content tree, resolving traversal and symlinks first.
    if ($realCandidate === false || !is_file($realCandidate)) {
        continue;
    }
    if ($contentPrefix === '' || strncmp($realCandidate, $contentPrefix, strlen($contentPrefix)) !== 0) {
        continue;
    }

    if (\LiteMD\Content::isPluginDataPath(substr($realCandidate, strlen($contentPrefix)))) {
        continue;
    }

    $mdRelative = $candidate;
    $mdFile = $realCandidate;
    $pageExists = true;
    break;
}

// Render the page, or return 404 using _404.md or a built-in message.
$renderer = new MarkdownRenderer();
$meta = [];

if ($pageExists && $mdFile !== null) {
    $markdown = (string) file_get_contents($mdFile);
    $rendered = $renderer->render($markdown);
} else {
    http_response_code(404);
    $fallbackPath = $contentDir . '/_404.md';
    if (is_file($fallbackPath)) {
        $markdown = (string) file_get_contents($fallbackPath);
        $rendered = $renderer->render($markdown);
    } else {
        $rendered = [
            'html' => "<h1>Page Not Found</h1>\n<p>The requested page could not be located.</p>",
            'title' => 'Page Not Found',
            'meta' => [],
        ];
    }
}

$meta = $rendered['meta'] ?? [];

// Let plugins replace or modify the rendered page, title, and metadata.
$rendered = Plugin::applyFilters('page_render', $rendered, [
    'meta'        => $meta,
    'isLoggedIn'  => $isLoggedIn,
    'currentUser' => $currentUser,
    'contentDir'  => $contentDir,
]);

$contentHtml = (string) ($rendered['html'] ?? '');
$pageTitle   = $rendered['title'] ?? null;
$meta        = $rendered['meta'] ?? $meta;

// Prefix root-relative links after filters so plugin HTML is included.
$contentHtml = BasePath::applyToHtml($contentHtml, $basePath);

// Keep #fragment links on this page despite <base href>.
$pageUrlPath = rtrim($basePath, '/') . ($requestPath === '/' ? '/' : $requestPath);
$contentHtml = BasePath::applyFragmentLinks($contentHtml, $pageUrlPath);

// Derive the active slug from the resolved Markdown path.
$activeSlug = null;
if ($pageExists && $mdRelative !== null) {
    $activeSlug = preg_replace('/\.md$/i', '', ltrim($mdRelative, '/')) ?: null;
}

// Mark active items in all loaded menus and update the shared arrays
foreach ($loadedMenus as $key => &$items) {
    MenuLoader::markActive($items, $activeSlug);
}
unset($items);

// Copy active flags back to header and sidebar menus.
foreach ($menuDefs as $key => $def) {
    if (!isset($loadedMenus[$key])) {
        continue;
    }
    if (($def['type'] ?? '') === 'header') {
        $mainMenu = $loadedMenus[$key];
    } elseif (($def['type'] ?? '') === 'sidebar' && isset($sidebarMenus[$key])) {
        $sidebarMenus[$key]['items'] = $loadedMenus[$key];
    }
}

// Use the matching menu title if the Markdown supplies none.
$matchedMenuItem = null;
foreach ($loadedMenus as $items) {
    $matchedMenuItem = MenuLoader::findBySlug($items, $activeSlug);
    if ($matchedMenuItem !== null) {
        break;
    }
}

if ($pageTitle === null && $matchedMenuItem !== null) {
    $pageTitle = $matchedMenuItem['title'] ?? null;
}

// Build the document title and base URL.
$siteName = ConfigLoader::get('site_name', 'LiteMD');
$documentTitle = $pageTitle ? $pageTitle . ' - ' . $siteName : $siteName;
// Static assets use the install path, including in staging previews.
$assetPrefix = $siteBasePath;
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseHref = rtrim($scheme . '://' . $host . ($basePath === '' ? '' : $basePath), '/') . '/';

// Select the front matter's submenu key; default to no sidebar.
$sidebarPreference = strtolower($meta['submenu'] ?? 'none');
$activeSidebarKey = null;
$activeSidebarMenu = [];

if ($sidebarPreference !== 'none' && isset($sidebarMenus[$sidebarPreference])) {
    // Explicit sidebar key from front matter (e.g. submenu: course)
    $activeSidebarKey = $sidebarPreference;
    $activeSidebarMenu = $sidebarMenus[$sidebarPreference]['items'];
}

$showSidebar = !empty($activeSidebarMenu);

// Combine sidebar state with the page's body_class.
$bodyClasses = [];
if ($showSidebar) {
    $bodyClasses[] = 'has-sidebar';
}

if (!empty($meta['body_class'])) {
    $bodyClasses[] = trim($meta['body_class']);
}

$bodyClassAttr = implode(' ', array_filter($bodyClasses));

// Use home for index and replace slashes with hyphens for other page IDs.
$currentPage = '';
if ($pageExists && $activeSlug !== null) {
    if ($activeSlug === 'index') {
        $currentPage = 'home';
    } else {
        $currentPage = str_replace('/', '-', $activeSlug);
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="storage-prefix" content="<?= htmlspecialchars(ConfigLoader::storagePrefix(), ENT_QUOTES, 'UTF-8') ?>">
    <title><?= htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <base href="<?= htmlspecialchars($baseHref, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($stagingPreview): ?>
    <meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<?php
    // Version the base stylesheet by its modification time.
    $baseCssFile = __DIR__ . '/core/assets/css/styles.css';
    $baseCssVer = is_file($baseCssFile) ? '?v=' . filemtime($baseCssFile) : '';
?>
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix . '/core/assets/css/styles.css' . $baseCssVer, ENT_QUOTES, 'UTF-8') ?>">
<?php
    // Initialize the theme; its CSS supplies visual tokens.
    Theme::initFromConfig();

    // Apply a temporary theme override when the admin-issued preview token is valid.
    if (isset($_GET['_preview_theme'], $_GET['_pt']) && $_GET['_preview_theme'] !== '') {
        $ptFile = __DIR__ . '/admin/.sessions/.theme-preview.json';
        if (is_file($ptFile)) {
            $ptRaw = file_get_contents($ptFile);
            $ptData = $ptRaw !== false ? json_decode($ptRaw, true) : null;
            if (is_array($ptData)
                && ($ptData['expires'] ?? 0) > time()
                && hash_equals($ptData['token'] ?? '', (string) $_GET['_pt'])
                && $ptData['theme'] === $_GET['_preview_theme']
            ) {
                $pt = (string) $_GET['_preview_theme'];
                if (Theme::isSafeName($pt) && is_dir(__DIR__ . '/themes/' . $pt)) {
                    Theme::setActive($pt);
                }
            }
        }
    }

?>
<?php
    // Load known Google Fonts from heading/body defaults, once per font.
    $themeTokens = Theme::tokens();
    $googleFontFamilies = [];
    foreach (['font_heading', 'font_body'] as $fontKey) {
        if (isset($themeTokens[$fontKey])) {
            $gfQuery = Theme::googleFontUrl((string) $themeTokens[$fontKey]);
            if ($gfQuery !== null) {
                $googleFontFamilies[$gfQuery] = true;
            }
        }
    }
    if (!empty($googleFontFamilies)) {
        $googleFontHref = 'https://fonts.googleapis.com/css2?' . implode('&', array_keys($googleFontFamilies)) . '&display=swap';
        echo '    <link rel="stylesheet" href="' . htmlspecialchars($googleFontHref, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }
?>
<?php
    // Load theme, site, content, and design CSS with fresh cache suffixes.
    $activeTheme = Theme::getActive();
    foreach (Theme::collectCssHrefs($assetPrefix, true) as $cssHref):
?>
    <link rel="stylesheet" href="<?= htmlspecialchars($cssHref, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
<?php
    // Read homepage front matter for description and social-image fallbacks.
    $indexMeta = [];
    if ($activeSlug !== 'index') {
        $indexFile = $contentDir . '/index.md';
        if (is_file($indexFile)) {
            $indexRaw = file_get_contents($indexFile);
            if ($indexRaw !== false) {
                $indexMeta = MarkdownRenderer::extractMeta($indexRaw);
            }
        }
    }

    // Use page description/desc, then homepage description/desc, then generated body text.
    $rawDescription = $meta['description'] ?? $meta['desc'] ?? '';
    if (!is_string($rawDescription) || trim($rawDescription) === '') {
        $rawDescription = $indexMeta['description'] ?? $indexMeta['desc'] ?? '';
    }
    $seoDescription = is_string($rawDescription) ? trim($rawDescription) : '';

    // Generate a description from body text, excluding headings and separating blocks.
    if ($seoDescription === '') {
        $autoBody = (string) $contentHtml;
        $autoBody = preg_replace('#<h[1-6][^>]*>.*?</h[1-6]>#is', ' ', $autoBody);
        $autoBody = preg_replace('#</(p|li|div|section|article|blockquote|td|tr)>#i', '. ', $autoBody);
        $autoBody = strip_tags($autoBody);
        $autoBody = html_entity_decode($autoBody, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $autoBody = preg_replace('/\s+/u', ' ', $autoBody);
        $autoBody = trim($autoBody);

        // Truncate at 160 characters, backing up to a space only if it falls after
        // character 60.
        $maxLen = 160;
        if (mb_strlen($autoBody, 'UTF-8') > $maxLen) {
            $autoBody = mb_substr($autoBody, 0, $maxLen, 'UTF-8');
            $lastSpace = mb_strrpos($autoBody, ' ', 0, 'UTF-8');
            if ($lastSpace !== false && $lastSpace > 60) {
                $autoBody = mb_substr($autoBody, 0, $lastSpace, 'UTF-8');
            }
            $autoBody = rtrim($autoBody, " .,;:-—\t") . '…';
        }

        $seoDescription = $autoBody;
    }

    $seoTitle = ($pageTitle !== null && $pageTitle !== '') ? (string) $pageTitle : $siteName;
    $seoOgType = !empty($meta['og_type']) ? trim((string) $meta['og_type']) : 'website';

    // Use an explicit canonical URL, or build one for an existing page. The homepage uses
    // baseHref.
    $seoCanonical = '';
    if (!empty($meta['canonical'])) {
        $seoCanonical = trim((string) $meta['canonical']);
    } elseif ($pageExists) {
        $seoCanonical = ($activeSlug === 'index' || $activeSlug === null)
            ? $baseHref
            : $baseHref . ltrim($activeSlug, '/');
    }

    // Choose og_image/image from page, homepage, then config's og_image. Prefix non-HTTP(S)
    // paths with baseHref.
    $rawOgImage = $meta['og_image'] ?? $meta['image'] ?? '';
    if (!is_string($rawOgImage) || trim($rawOgImage) === '') {
        $rawOgImage = $indexMeta['og_image'] ?? $indexMeta['image'] ?? '';
    }
    if (!is_string($rawOgImage) || trim($rawOgImage) === '') {
        $rawOgImage = ConfigLoader::get('og_image', '');
    }
    $seoOgImage = '';
    if (is_string($rawOgImage) && trim($rawOgImage) !== '') {
        $rawOgImage = trim($rawOgImage);
        $seoOgImage = preg_match('#^https?://#i', $rawOgImage)
            ? $rawOgImage
            : rtrim($baseHref, '/') . '/' . ltrim($rawOgImage, '/');
    }
?>
<?php if ($seoDescription !== ''): ?>
    <meta name="description" content="<?= htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if ($seoCanonical !== ''): ?>
    <link rel="canonical" href="<?= htmlspecialchars($seoCanonical, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
    <meta property="og:site_name" content="<?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:title" content="<?= htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($seoDescription !== ''): ?>
    <meta property="og:description" content="<?= htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
    <meta property="og:type" content="<?= htmlspecialchars($seoOgType, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($seoCanonical !== ''): ?>
    <meta property="og:url" content="<?= htmlspecialchars($seoCanonical, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if ($seoOgImage !== ''): ?>
    <meta property="og:image" content="<?= htmlspecialchars($seoOgImage, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
    <meta name="twitter:card" content="<?= $seoOgImage !== '' ? 'summary_large_image' : 'summary' ?>">
    <meta name="twitter:title" content="<?= htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($seoDescription !== ''): ?>
    <meta name="twitter:description" content="<?= htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if ($seoOgImage !== ''): ?>
    <meta name="twitter:image" content="<?= htmlspecialchars($seoOgImage, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php
    // Run theme and site head-extra.php injections in that order.
    Theme::includeStack('head-extra.php');
?>
<?php
    // Plugin CSS and meta tags
    foreach (Plugin::assets('css') as $cssUrl): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($cssUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
<?php Plugin::renderSlot('head-extras'); ?>
<?php if ($stagingPreview):
    // Load preview-only CSS last, offsetting fixed elements and anchor targets below the
    // staging banner.
?>
    <style>
        :root { --staging-banner-h: 2.2rem; }
        .staging-preview-banner {
            position: fixed; top: 0; left: 0; right: 0;
            height: var(--staging-banner-h); box-sizing: border-box;
            display: flex; align-items: center; justify-content: center; gap: 0.4em;
            background: #b45309; color: #fff;
            padding: 0 1rem; font: 600 0.8rem/1.2 sans-serif;
            letter-spacing: 0.02em; white-space: nowrap; overflow: hidden;
            z-index: 1040; /* above the site header, below the mobile menu drawer */
        }
        .staging-preview-banner a { color: #fff; text-decoration: underline; }
        .site-header { top: var(--staging-banner-h); }
        .course-sidebar { top: calc(var(--header-height) + var(--staging-banner-h)); }
        .main-content { margin-top: calc(var(--header-height) + var(--staging-banner-h)); }
        .main-content :where(h1, h2, h3, h4, h5, h6)[id] {
            scroll-margin-top: calc(var(--header-height) + var(--staging-banner-h) + var(--spacing-sm));
        }
    </style>
<?php endif; ?>
</head>
<body<?= $bodyClassAttr !== '' ? ' class="' . htmlspecialchars($bodyClassAttr, ENT_QUOTES, 'UTF-8') . '"' : '' ?><?= $activeSidebarKey !== null ? ' data-active-sidebar="' . htmlspecialchars($activeSidebarKey, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
<?php if ($stagingPreview): ?>
    <div class="staging-preview-banner">Staging preview — changes here are not public until published.
        <a href="<?= htmlspecialchars($siteBasePath . '/', ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">View public site</a></div>
<?php endif; ?>
<?php
    // Prepare shared template state.
    $activeSlugForIncludes = $activeSlug;
    $menuMeta = [
        'activeSlug' => $activeSlugForIncludes,
        'pageExists' => $pageExists,
    ];
    // Resolve layout partials through site, theme, and core.
    Theme::include('header.php');
    Theme::include('mobile-menu.php');

    if ($showSidebar) {
        Theme::include('sidebar.php');
    }
?>
<?php Plugin::renderSlot('page-before-content'); ?>
    <main class="main-content">
        <?= $contentHtml ?>
    </main>
<?php Plugin::renderSlot('page-after-content'); ?>
    <script src="<?= htmlspecialchars($assetPrefix . '/core/assets/js/navigation.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php
    // Load theme JS before site JS.
    if ($activeTheme !== null && is_file(__DIR__ . '/themes/' . $activeTheme . '/assets/js/custom.js')):
?>
    <script src="<?= htmlspecialchars($assetPrefix . '/themes/' . $activeTheme . '/assets/js/custom.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endif; ?>
<?php if (is_file(__DIR__ . '/custom/assets/js/custom.js')): ?>
    <script src="<?= htmlspecialchars($assetPrefix . '/custom/assets/js/custom.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endif; ?>
<?php
    // Run theme and site body-end.php injections in that order.
    Theme::includeStack('body-end.php');
?>
<?php
    // Plugin JS
    foreach (Plugin::assets('js') as $jsUrl): ?>
    <script src="<?= htmlspecialchars($jsUrl, ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endforeach; ?>
<?php Plugin::renderSlot('body-end-extras'); ?>
</body>
</html>
