<?php

declare(strict_types=1);

// Load polyfills first so all PHP compat functions are available everywhere
require_once __DIR__ . '/src/polyfills.php';

// Load core dependencies: config, menu system, markdown parser, menu HTML renderer, auth
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Menu.php';
require_once __DIR__ . '/src/MarkdownRenderer.php';
require_once __DIR__ . '/src/MenuRenderer.php';
require_once __DIR__ . '/src/Auth.php';

use LiteMD\Config;
use LiteMD\MarkdownRenderer;
use LiteMD\MenuLoader;
use LiteMD\MenuRenderer;
use LiteMD\Auth;

// Start session and check authentication status
Auth::start();
$isLoggedIn = Auth::isLoggedIn();
$currentUser = $isLoggedIn ? Auth::currentUser() : null;

// Configure filesystem paths for content directory and menu definition files
$contentDir = __DIR__ . '/content';
$mainMenuPath = __DIR__ . '/content/_main.menu';
$courseMenuPath = __DIR__ . '/content/_course.menu';

// Detect the base path (subdirectory) where the site is installed, so that all
// URLs can be generated correctly whether the site lives at the web root or in
// a subdirectory. Normalizes slashes and strips the document root prefix.
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$scriptDir = str_replace('\\', '/', dirname($scriptName));

if ($scriptDir === '' || $scriptDir === '.' || $scriptDir === '/' || $scriptDir === '\\') {
    $basePath = '';
} else {
    $basePath = rtrim($scriptDir, '/');
    if ($basePath !== '' && $basePath[0] !== '/') {
        $basePath = '/' . $basePath;
    }

    // Strip the document root from the base path if it was included, which
    // can happen on certain server configurations
    $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if ($docRoot !== '') {
        $docRoot = str_replace('\\', '/', rtrim($docRoot, '/'));
        if (strpos($basePath, $docRoot) === 0) {
            $basePath = substr($basePath, strlen($docRoot));
            if ($basePath === false || $basePath === '') {
                $basePath = '';
            } else {
                $basePath = '/' . ltrim($basePath, '/');
            }
        }
    }
}

// Load and parse the main site menu and course menu from their definition files
$mainMenu = MenuLoader::load($mainMenuPath, $contentDir, $basePath);
$courseMenu = MenuLoader::load($courseMenuPath, $contentDir, $basePath);

// Mark menu items that link to member-only pages (front matter: member: yes)
// so the renderer can show a lock icon to non-logged-in visitors
if (!$isLoggedIn) {
    MenuLoader::markMemberOnly($mainMenu, $contentDir);
    MenuLoader::markMemberOnly($courseMenu, $contentDir);
}

// Parse the incoming request URI into a clean path, stripping the base path
// prefix and query string so we have a site-relative path to resolve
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

// Extract the slug from the request path, defaulting to 'index' for the root URL
$slug = trim($requestPath, '/');
$slug = $slug === '' ? 'index' : $slug;

// Resolve the slug to a markdown file on disk. First try "<slug>.md", then
// fall back to "<slug>/index.md" for directory-style URLs. The first match wins.
$candidatePaths = [];
$candidatePaths[] = $slug . '.md';

if ($slug !== 'index') {
    $candidatePaths[] = rtrim($slug, '/') . '/index.md';
}

$pageExists = false;
$mdRelative = null;
$mdFile = null;

foreach ($candidatePaths as $candidate) {
    $candidate = ltrim($candidate, '/');
    $candidateFile = $contentDir . '/' . $candidate;
    if (is_file($candidateFile)) {
        $mdRelative = $candidate;
        $mdFile = $candidateFile;
        $pageExists = true;
        break;
    }
}

// Render the markdown file into HTML. If the page was not found, return a 404
// response using a custom 404.md fallback page or a hardcoded default message.
$renderer = new MarkdownRenderer();
$meta = [];

if ($pageExists && $mdFile !== null) {
    $markdown = (string) file_get_contents($mdFile);
    $rendered = $renderer->render($markdown);
} else {
    http_response_code(404);
    $fallbackPath = $contentDir . '/404.md';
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

$contentHtml = $rendered['html'];
$meta = $rendered['meta'] ?? [];
$pageTitle = $rendered['title'] ?? null;

// If the page requires membership and the user is not logged in, replace the
// content with a members-only message instead of showing the actual page
if (strtolower($meta['member'] ?? '') === 'yes' && !$isLoggedIn) {
    $membersPage = $contentDir . '/_membersonly.md';
    if (is_file($membersPage)) {
        $rendered = $renderer->render((string) file_get_contents($membersPage));
        $contentHtml = $rendered['html'];
        $pageTitle = $rendered['title'] ?? 'Members Only';
    } else {
        $contentHtml = '<section class="hero"><h1>Members Only</h1>'
            . '<p>Please log in to view this page.</p></section>';
    }
}

// Rewrite absolute URLs in the rendered content HTML (href and src attributes)
// to include the base path prefix, so links work when the site is installed in
// a subdirectory. Skips URLs that already contain the prefix.
if ($basePath !== '') {
    $prefix = rtrim($basePath, '/') . '/';
    $escapedPrefix = preg_quote(ltrim($prefix, '/'), '#');
    $patterns = [
        '#href="/(?!' . $escapedPrefix . ')#i',
        '#href=\'/(?!' . $escapedPrefix . ')#i',
        '#src="/(?!' . $escapedPrefix . ')#i',
        '#src=\'/(?!' . $escapedPrefix . ')#i',
    ];
    $replacements = [
        'href="' . $prefix,
        'href=\'' . $prefix,
        'src="' . $prefix,
        'src=\'' . $prefix,
    ];
    $contentHtml = preg_replace($patterns, $replacements, $contentHtml);
}

// Determine the active slug from the resolved markdown file path and mark the
// corresponding menu items as active in both the main and course menus
$activeSlug = null;
if ($pageExists && $mdRelative !== null) {
    $activeSlug = preg_replace('/\.md$/i', '', ltrim($mdRelative, '/')) ?: null;
}

MenuLoader::markActive($mainMenu, $activeSlug);
MenuLoader::markActive($courseMenu, $activeSlug);

// Find the matching menu item for the current page. If the markdown file did
// not provide a title, fall back to the menu item's title for the page heading.
$matchedMenuItem = MenuLoader::findBySlug($mainMenu, $activeSlug) ?? MenuLoader::findBySlug($courseMenu, $activeSlug);

if ($pageTitle === null && $matchedMenuItem !== null) {
    $pageTitle = $matchedMenuItem['title'] ?? null;
}

// Build template variables: document title, asset URL prefix, and the fully
// qualified base href for the HTML <base> tag
$siteName = Config::get('site_name', 'LiteMD');
$documentTitle = $pageTitle ? $pageTitle . ' - ' . $siteName : $siteName;
$assetPrefix = $basePath === '' ? '' : $basePath;
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseHref = rtrim($scheme . '://' . $host . ($basePath === '' ? '' : $basePath), '/') . '/';

// Determine whether to show the course sidebar. The page's front-matter
// "sidebar" meta can force it on ("course") or off ("none"); the default
// ("auto") shows it only when the current page appears in the course menu.
$sidebarPreference = strtolower($meta['sidebar'] ?? 'auto');
$courseMatch = MenuLoader::findBySlug($courseMenu, $activeSlug);

if ($sidebarPreference === 'course') {
    $showCourseSidebar = true;
} elseif ($sidebarPreference === 'none') {
    $showCourseSidebar = false;
} else {
    $showCourseSidebar = $courseMatch !== null;
}

// Assemble CSS body classes: "has-sidebar" when the course sidebar is visible,
// plus any custom class specified via the page's front-matter "body_class" meta
$bodyClasses = [];
if ($showCourseSidebar) {
    $bodyClasses[] = 'has-sidebar';
}

if (!empty($meta['body_class'])) {
    $bodyClasses[] = trim($meta['body_class']);
}

$bodyClassAttr = implode(' ', array_filter($bodyClasses));

// Derive a page identifier string for use in templates (e.g. "home" for the
// index page, or a hyphenated slug like "about-us" for nested paths)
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
    <meta name="storage-prefix" content="<?= htmlspecialchars(Config::storagePrefix(), ENT_QUOTES, 'UTF-8') ?>">
    <title><?= htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <base href="<?= htmlspecialchars($baseHref, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix . '/assets/css/styles.css', ENT_QUOTES, 'UTF-8') ?>">
<?php if (!empty($meta['description'])): ?>
    <meta name="description" content="<?= htmlspecialchars($meta['description'], ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
</head>
<body<?= $bodyClassAttr !== '' ? ' class="' . htmlspecialchars($bodyClassAttr, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
<?php
    // Prepare shared state for included template partials and render the header,
    // mobile menu panel, and (conditionally) the course sidebar
    $activeSlugForIncludes = $activeSlug;
    $menuMeta = [
        'activeSlug' => $activeSlugForIncludes,
        'pageExists' => $pageExists,
    ];
    include __DIR__ . '/includes/header.php';
    include __DIR__ . '/includes/mobile-menu.php';

    if ($showCourseSidebar) {
        include __DIR__ . '/includes/course-sidebar.php';
    }
?>
    <main class="main-content">
        <?= $contentHtml ?>
    </main>
    <script src="<?= htmlspecialchars($assetPrefix . '/assets/js/navigation.js', ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
