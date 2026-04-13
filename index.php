<?php

declare(strict_types=1);

// Load polyfills first so all PHP compat functions are available everywhere
require_once __DIR__ . '/src/polyfills.php';

// Load core dependencies: config, menu system, markdown parser, menu HTML renderer, auth, theme overlay resolver
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Menu.php';
require_once __DIR__ . '/src/MarkdownRenderer.php';
require_once __DIR__ . '/src/MenuRenderer.php';
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/Theme.php';

use LiteMD\Config;
use LiteMD\MarkdownRenderer;
use LiteMD\MenuLoader;
use LiteMD\MenuRenderer;
use LiteMD\Auth;
use LiteMD\Theme;

// Start session and check authentication status
Auth::start();
$isLoggedIn = Auth::isLoggedIn();
$currentUser = $isLoggedIn ? Auth::currentUser() : null;

// Configure filesystem path for the content directory
$contentDir = __DIR__ . '/content';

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

// Discover and parse all menu files from the content directory, separating
// the header menu (top nav) from sidebar menus (collapsible tree panels)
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
    if (!$isLoggedIn) {
        MenuLoader::markMemberOnly($items, $contentDir);
    }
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
// corresponding menu items as active in all loaded menus
$activeSlug = null;
if ($pageExists && $mdRelative !== null) {
    $activeSlug = preg_replace('/\.md$/i', '', ltrim($mdRelative, '/')) ?: null;
}

// Mark active items in all loaded menus and update the shared arrays
foreach ($loadedMenus as $key => &$items) {
    MenuLoader::markActive($items, $activeSlug);
}
unset($items);

// Sync the marked-active data back into $mainMenu and $sidebarMenus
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

// Find the matching menu item for the current page. If the markdown file did
// not provide a title, fall back to the menu item's title for the page heading.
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

// Build template variables: document title, asset URL prefix, and the fully
// qualified base href for the HTML <base> tag
$siteName = Config::get('site_name', 'LiteMD');
$documentTitle = $pageTitle ? $pageTitle . ' - ' . $siteName : $siteName;
$assetPrefix = $basePath;
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseHref = rtrim($scheme . '://' . $host . ($basePath === '' ? '' : $basePath), '/') . '/';

// Determine whether to show a sidebar menu. The page's front-matter "sidebar"
// meta can name a specific menu key, force off ("none"), or auto-detect ("auto")
// by checking if the current page appears in any sidebar menu.
$sidebarPreference = strtolower($meta['sidebar'] ?? 'auto');
$activeSidebarKey = null;
$activeSidebarMenu = [];

if ($sidebarPreference === 'none') {
    // Sidebar explicitly disabled
} elseif (isset($sidebarMenus[$sidebarPreference])) {
    // Explicit sidebar key from front matter (e.g. sidebar: course)
    $activeSidebarKey = $sidebarPreference;
    $activeSidebarMenu = $sidebarMenus[$sidebarPreference]['items'];
} elseif ($sidebarPreference === 'auto') {
    // Auto-detect: use the first sidebar menu that contains the current page
    foreach ($sidebarMenus as $key => $sidebar) {
        if (MenuLoader::findBySlug($sidebar['items'], $activeSlug) !== null) {
            $activeSidebarKey = $key;
            $activeSidebarMenu = $sidebar['items'];
            break;
        }
    }
}

$showSidebar = !empty($activeSidebarMenu);

// Assemble CSS body classes: "has-sidebar" when a sidebar menu is visible,
// plus any custom class specified via the page's front-matter "body_class" meta
$bodyClasses = [];
if ($showSidebar) {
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
<?php
    // Inline theme tokens. Each key maps to a CSS custom property declared at
    // :root in styles.css. The final token map is the active theme's theme.php
    // array merged with config.php's theme_overrides on top — so a site can
    // pick a theme and still tweak individual colors without forking the theme.
    // Because this <style> block is emitted after the main stylesheet link, it
    // overrides the defaults without anyone having to edit a CSS file. Missing
    // keys fall through to the defaults in assets/css/styles.css.
    Theme::setActive(is_string(Config::get('theme')) ? (string) Config::get('theme') : 'classic');

    // Admin-only theme preview: ?_preview_theme=xxx&_pt=token temporarily
    // overrides the active theme for this request. The token is generated by
    // the admin API (theme-preview-token) and stored in a short-lived file.
    if (isset($_GET['_preview_theme'], $_GET['_pt']) && $_GET['_preview_theme'] !== '') {
        $ptFile = __DIR__ . '/custom/.theme-preview.json';
        if (is_file($ptFile)) {
            $ptRaw = file_get_contents($ptFile);
            $ptData = $ptRaw !== false ? json_decode($ptRaw, true) : null;
            if (is_array($ptData)
                && ($ptData['expires'] ?? 0) > time()
                && hash_equals($ptData['token'] ?? '', (string) $_GET['_pt'])
                && $ptData['theme'] === $_GET['_preview_theme']
            ) {
                $pt = (string) $_GET['_preview_theme'];
                if (strpos($pt, '..') === false && strpos($pt, '/') === false && strpos($pt, '\\') === false) {
                    if (is_dir(__DIR__ . '/custom/themes/' . $pt)) {
                        Theme::setActive($pt);
                    }
                }
            }
        }
    }

    $themeConfig = array_merge(
        Theme::tokens(),
        (array) Config::get('theme_overrides', [])
    );
    $themeMap = [
        'primary_base'   => '--primary-base',
        'primary_dark'   => '--primary-dark',
        'primary_light'  => '--primary-light',
        'text'           => '--text',
        'text_light'     => '--text-light',
        'background'     => '--background',
        'background_alt' => '--background-alt',
        'border'         => '--border',
        'font_heading'   => '--font-heading',
        'font_body'      => '--font-body',
        'border_radius'  => '--border-radius',
    ];

    // Build the list of CSS variable declarations from whichever known keys
    // are present in the config; skip everything we don't recognize so a typo
    // can't inject arbitrary properties
    $themeDecls = [];
    foreach ($themeMap as $configKey => $cssVar) {
        if (isset($themeConfig[$configKey]) && $themeConfig[$configKey] !== '') {
            // Style tag contents are raw text in HTML5, so htmlspecialchars
            // would leave literal &quot; inside the CSS and break font values.
            // Emit values verbatim, but defensively strip "</" so a malformed
            // config can never close the <style> tag and break out into HTML.
            $value = str_replace('</', '', (string) $themeConfig[$configKey]);
            $themeDecls[] = $cssVar . ': ' . $value;
        }
    }

    // Only emit the <style> block when at least one token is overridden, so
    // default sites stay clean and have no extra markup in <head>
    if (!empty($themeDecls)) {
        echo "    <style>:root { " . implode('; ', $themeDecls) . "; }</style>\n";
    }

?>
<?php
    // If the merged token config references any Google Fonts, emit a single
    // <link> tag to load them. Checks both font_heading and font_body against
    // the known Google Font map in Theme. Deduplicates so a font used for both
    // heading and body only loads once.
    $googleFontFamilies = [];
    foreach (['font_heading', 'font_body'] as $fontKey) {
        if (isset($themeConfig[$fontKey])) {
            $gfQuery = Theme::googleFontUrl((string) $themeConfig[$fontKey]);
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
    // If an active theme ships its own custom.css, load it before the site-level
    // custom.css so site rules cascade on top of theme rules. Silently skipped
    // when no theme is active or the file does not exist.
    $activeTheme = Theme::getActive();
    if ($activeTheme !== null && is_file(__DIR__ . '/custom/themes/' . $activeTheme . '/assets/css/custom.css')):
?>
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix . '/custom/themes/' . $activeTheme . '/assets/css/custom.css', ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if (is_file(__DIR__ . '/custom/assets/css/custom.css')): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix . '/custom/assets/css/custom.css', ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if (is_file($contentDir . '/custom.css')): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($basePath . '/content/custom.css', ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php
    // Admin design overrides CSS — loads last so it wins over everything.
    // Generated by the admin Customize Theme editor, deleted on reset.
    $designOverridesFile = Theme::designPath();
    if (is_file($designOverridesFile)):
        // The path is always under custom/ — build href from the theme or fallback
        // Cache-bust with a random nonce so browsers never serve a stale version
        $cacheBust = '?v=' . time() . mt_rand(100, 999);
        if ($activeTheme !== null) {
            $designOverridesHref = $assetPrefix . '/custom/themes/' . $activeTheme . '/design-overrides.css' . $cacheBust;
        } else {
            $designOverridesHref = $assetPrefix . '/custom/design-overrides.css' . $cacheBust;
        }
?>
    <link rel="stylesheet" href="<?= htmlspecialchars($designOverridesHref, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php if (!empty($meta['description'])): ?>
    <meta name="description" content="<?= htmlspecialchars($meta['description'], ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<?php
    // Injection slot before </head>: runs the active theme's head-extra.php
    // first (if any) and then the site's head-extra.php (if any). Both fire
    // when both exist, so a theme can preload a webfont AND a site can fire
    // its analytics on the same page. Silent no-op when neither file exists.
    Theme::includeStack('head-extra.php');
?>
</head>
<body<?= $bodyClassAttr !== '' ? ' class="' . htmlspecialchars($bodyClassAttr, ENT_QUOTES, 'UTF-8') . '"' : '' ?><?= $activeSidebarKey !== null ? ' data-active-sidebar="' . htmlspecialchars($activeSidebarKey, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
<?php
    // Prepare shared state for included template partials and render the header,
    // mobile menu panel, and (conditionally) the sidebar
    $activeSlugForIncludes = $activeSlug;
    $menuMeta = [
        'activeSlug' => $activeSlugForIncludes,
        'pageExists' => $pageExists,
    ];
    // Render core layout partials through the Theme resolver, so any of them
    // can be shadowed by a same-named file in custom/includes/ without editing core
    Theme::include('header.php');
    Theme::include('mobile-menu.php');

    if ($showSidebar) {
        Theme::include('sidebar.php');
    }
?>
    <main class="main-content">
        <?= $contentHtml ?>
    </main>
    <script src="<?= htmlspecialchars($assetPrefix . '/assets/js/navigation.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php
    // If an active theme ships its own custom.js, load it before the site-level
    // custom.js so the site script runs after and can override theme behavior
    if ($activeTheme !== null && is_file(__DIR__ . '/custom/themes/' . $activeTheme . '/assets/js/custom.js')):
?>
    <script src="<?= htmlspecialchars($assetPrefix . '/custom/themes/' . $activeTheme . '/assets/js/custom.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endif; ?>
<?php if (is_file(__DIR__ . '/custom/assets/js/custom.js')): ?>
    <script src="<?= htmlspecialchars($assetPrefix . '/custom/assets/js/custom.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endif; ?>
<?php
    // Injection slot before </body>: runs the active theme's body-end.php
    // first (if any) and then the site's body-end.php (if any). Both fire
    // when both exist, so a theme can drop in late-loading scripts AND a
    // site can attach its chat widget on the same page. Silent no-op when
    // neither file exists.
    Theme::includeStack('body-end.php');
?>
</body>
</html>
