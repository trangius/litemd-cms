<?php

declare(strict_types=1);

// Load polyfills first so all PHP compat functions are available everywhere
require_once __DIR__ . '/core/polyfills.php';

// Load core dependencies: config, utilities, menu system, markdown parser, menu HTML renderer, theme overlay resolver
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

// Detect the base path (subdirectory) where the site is installed, so that all
// URLs can be generated correctly whether the site lives at the web root or in
// a subdirectory. Normalizes slashes and strips the document root prefix.
// $siteBasePath always points at the install root and is used for static
// assets; $basePath additionally carries the preview prefix in staging mode
// so all content links and media stay inside the preview URL space.
$basePath = BasePath::detect();
$siteBasePath = $basePath;

// ----------------------------------------------------------------------------
// Staging preview: /admin/staging[/...] renders the site from the staging
// tree for logged-in admins, so drafts can be reviewed exactly as they will
// look before publishing. Everything below runs unchanged — only the content
// tree and the link base differ.
// ----------------------------------------------------------------------------
$previewProbe = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($basePath !== '' && strpos($previewProbe, $basePath) === 0) {
    $previewProbe = substr($previewProbe, strlen($basePath));
}
$stagingPreview = preg_match('#^/admin/staging(/|$)#', $previewProbe) === 1;

if ($stagingPreview) {
    // The admin bootstrap defines the session helpers, points
    // Content::current() at the staging tree, and loads plugins (idempotent)
    require_once __DIR__ . '/admin/bootstrap.php';
    editor_start_session();
    if (editor_current_user() === null) {
        // Not signed in — send to the admin login, returning here afterwards
        header('Location: ' . $siteBasePath . '/admin/login?next=' . rawurlencode($basePath . $previewProbe));
        exit;
    }
    // Links, media, and the <base href> all resolve under the preview prefix
    $basePath .= '/admin/staging';
}

// Load installed plugins — each plugin's register() runs here, populating
// the slot, route, asset, admin page, and service registries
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

// The public site serves the published snapshot (content/public/), never the
// staging tree the admin edits — content only arrives there via Publish.
// The staging preview serves the staging tree directly.
$contentDir = $stagingPreview ? \LiteMD\Content::stagingDir() : \LiteMD\Content::publicDir();

// Before the first publish the snapshot doesn't exist yet — show a plain
// notice instead of a bare 404 so a fresh install isn't mistaken for broken.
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

    // Let plugins decorate menu items (e.g. the users plugin tags items
    // whose linked page requires membership when the visitor is anonymous,
    // so the renderer prepends a lock icon). Core stays unaware of any
    // particular gating concept — it just renders whatever flags arrive.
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

// Let plugins handle the URL before markdown routing. If a plugin claims this
// path (e.g. /auth, /reset-password, /newsletter-toggle), it runs and we stop here.
if (Plugin::dispatchRoute($requestPath)) {
    exit;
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

// Resolve the content directory once for use as the containment prefix.
// Any candidate whose realpath does not live inside this prefix is rejected.
$contentReal = realpath($contentDir);
$contentPrefix = $contentReal !== false ? rtrim($contentReal, '/') . '/' : '';

foreach ($candidatePaths as $candidate) {
    $candidate = ltrim($candidate, '/');

    // Skip underscore-prefixed system templates (_404.md, _newpage.md,
    // _membersonly.md, etc.) at any depth — these are admin-only templates
    // and must not be reachable through the public router.
    if ($candidate === '' || $candidate[0] === '_' || strpos($candidate, '/_') !== false) {
        continue;
    }

    $candidateFile = $contentDir . '/' . $candidate;
    $realCandidate = realpath($candidateFile);

    // Reject anything that doesn't resolve to a real file inside contentDir.
    // realpath() collapses ".." and symlinks, so any traversal payload
    // (e.g. encoded ../) ends up either outside the prefix or non-existent.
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

// Render the markdown file into HTML. If the page was not found, return a 404
// response using a custom 404.md fallback page or a hardcoded default message.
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

// Let plugins observe and transform the rendered page before output. Filters
// can substitute content (e.g. the users plugin replaces member-only pages
// when the visitor is not logged in), modify the title, or extend the meta.
// Core stays ignorant of any plugin-specific concerns this enables.
$rendered = Plugin::applyFilters('page_render', $rendered, [
    'meta'        => $meta,
    'isLoggedIn'  => $isLoggedIn,
    'currentUser' => $currentUser,
    'contentDir'  => $contentDir,
]);

$contentHtml = (string) ($rendered['html'] ?? '');
$pageTitle   = $rendered['title'] ?? null;
$meta        = $rendered['meta'] ?? $meta;

// Rewrite absolute URLs in the rendered content HTML (href and src attributes)
// to include the base path prefix, so links work when the site is installed in
// a subdirectory. Skips URLs that already contain the prefix. Runs after the
// page_render filter so plugin-substituted HTML also gets URL rewriting.
$contentHtml = BasePath::applyToHtml($contentHtml, $basePath);

// Prefix fragment-only links (href="#foo") with the current page's URL path so
// in-page anchors jump on this page instead of being sent to the site root by
// the <base href> tag. Build the page path from the base path and request path.
$pageUrlPath = rtrim($basePath, '/') . ($requestPath === '/' ? '/' : $requestPath);
$contentHtml = BasePath::applyFragmentLinks($contentHtml, $pageUrlPath);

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
$siteName = ConfigLoader::get('site_name', 'LiteMD');
$documentTitle = $pageTitle ? $pageTitle . ' - ' . $siteName : $siteName;
// Static assets (CSS, JS, themes) live at the install root, never under the
// staging preview prefix — so the asset prefix uses the unshifted base path
$assetPrefix = $siteBasePath;
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseHref = rtrim($scheme . '://' . $host . ($basePath === '' ? '' : $basePath), '/') . '/';

// Determine whether to show a sidebar menu. The page's front-matter "submenu"
// meta can name a specific menu key (e.g. submenu: course). Default is no sidebar.
$sidebarPreference = strtolower($meta['submenu'] ?? 'none');
$activeSidebarKey = null;
$activeSidebarMenu = [];

if ($sidebarPreference !== 'none' && isset($sidebarMenus[$sidebarPreference])) {
    // Explicit sidebar key from front matter (e.g. submenu: course)
    $activeSidebarKey = $sidebarPreference;
    $activeSidebarMenu = $sidebarMenus[$sidebarPreference]['items'];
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
    <meta name="storage-prefix" content="<?= htmlspecialchars(ConfigLoader::storagePrefix(), ENT_QUOTES, 'UTF-8') ?>">
    <title><?= htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <base href="<?= htmlspecialchars($baseHref, ENT_QUOTES, 'UTF-8') ?>">
<?php if ($stagingPreview): ?>
    <meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<?php
    // Cache-bust the base stylesheet by its modification time so edits to
    // styles.css show up without a manual hard refresh.
    $baseCssFile = __DIR__ . '/core/assets/css/styles.css';
    $baseCssVer = is_file($baseCssFile) ? '?v=' . filemtime($baseCssFile) : '';
?>
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix . '/core/assets/css/styles.css' . $baseCssVer, ENT_QUOTES, 'UTF-8') ?>">
<?php
    // Set the active theme. All visual tokens (colors, fonts, border radius)
    // are defined in the theme's custom.css — no inline <style> emission needed.
    Theme::initFromConfig();

    // Admin-only theme preview: ?_preview_theme=xxx&_pt=token temporarily
    // overrides the active theme for this request. The token is generated by
    // the admin API (theme-preview-token) and stored in a short-lived file.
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
    // If the active theme's CSS uses Google Fonts, emit a <link> tag to load
    // them. Checks both font_heading and font_body from the theme's :root
    // tokens against the known Google Font map. Deduplicates so a font used
    // for both heading and body only loads once.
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
    // Load theme, site, and design-overrides CSS files. Cache-busted so browsers
    // never serve a stale version of the admin design overrides.
    $activeTheme = Theme::getActive();
    foreach (Theme::collectCssHrefs($assetPrefix, true) as $cssHref):
?>
    <link rel="stylesheet" href="<?= htmlspecialchars($cssHref, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
<?php
    // ------------------------------------------------------------------------
    // SEO meta tags: description, canonical URL, Open Graph, and Twitter cards.
    // Front matter fields recognized per page:
    //   description  — meta description (also used for og: and twitter:)
    //   og_image     — image URL for social previews (alias: image)
    //   og_type      — Open Graph type (default "website", e.g. "article")
    //   canonical    — explicit canonical URL override
    // Site-level fallback for og_image can be set via $og_image in config.php.
    // ------------------------------------------------------------------------
    // Load the root index.md's front matter so its description and og_image
    // can serve as site-wide fallbacks for pages that don't define their own.
    // Skipped when the current page IS index.md — no point falling back to self.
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

    // Description cascade: page's own (description/desc) → root index.md's
    // (description/desc) → auto-generated from body (the block below).
    $rawDescription = $meta['description'] ?? $meta['desc'] ?? '';
    if (!is_string($rawDescription) || trim($rawDescription) === '') {
        $rawDescription = $indexMeta['description'] ?? $indexMeta['desc'] ?? '';
    }
    $seoDescription = is_string($rawDescription) ? trim($rawDescription) : '';

    // Auto-generate a description from the rendered HTML when front matter
    // omits one. Strips <h1>-<h6> (the page title is already in <title>),
    // converts block-element boundaries into sentence breaks so paragraphs
    // don't run together, strips remaining tags, decodes entities, collapses
    // whitespace, and truncates at a word boundary near 160 chars.
    if ($seoDescription === '') {
        $autoBody = (string) $contentHtml;
        $autoBody = preg_replace('#<h[1-6][^>]*>.*?</h[1-6]>#is', ' ', $autoBody);
        $autoBody = preg_replace('#</(p|li|div|section|article|blockquote|td|tr)>#i', '. ', $autoBody);
        $autoBody = strip_tags($autoBody);
        $autoBody = html_entity_decode($autoBody, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $autoBody = preg_replace('/\s+/u', ' ', $autoBody);
        $autoBody = trim($autoBody);

        // Truncate to ~160 chars at the last word boundary so we never cut a
        // word in half. The 60-char floor protects against pathological cases
        // where the first 160 chars contain no space at all.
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

    // Build the canonical URL. An explicit front-matter "canonical" wins. Otherwise
    // we append the active slug to $baseHref (which already has a trailing slash).
    // The homepage canonicalizes to $baseHref alone; 404 responses get no canonical.
    $seoCanonical = '';
    if (!empty($meta['canonical'])) {
        $seoCanonical = trim((string) $meta['canonical']);
    } elseif ($pageExists) {
        $seoCanonical = ($activeSlug === 'index' || $activeSlug === null)
            ? $baseHref
            : $baseHref . ltrim($activeSlug, '/');
    }

    // Resolve og:image to an absolute URL. Cascade: page's own (og_image/image)
    // → root index.md's (og_image/image) → site-wide $og_image in config.php.
    // Relative paths are prefixed with $baseHref; absolute URLs pass through.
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
    // Injection slot before </head>: runs the active theme's head-extra.php
    // first (if any) and then the site's head-extra.php (if any). Both fire
    // when both exist, so a theme can preload a webfont AND a site can fire
    // its analytics on the same page. Silent no-op when neither file exists.
    Theme::includeStack('head-extra.php');
?>
<?php
    // Plugin CSS and meta tags
    foreach (Plugin::assets('css') as $cssUrl): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($cssUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
<?php Plugin::renderSlot('head-extras'); ?>
<?php if ($stagingPreview):
    // Banner styling is emitted inline only in preview mode — it must never
    // ship in the public site's CSS. Placed at the END of <head> so it loads
    // after the core/theme stylesheets and wins their equal-specificity rules
    // (e.g. .site-header { top: 0 }). The banner is fixed above the viewport
    // top, and everything that pins against the top of the viewport (fixed
    // header, course sidebar, main content offset, anchor-jump margins) is
    // shifted down by the banner height so nothing gets covered.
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
<?php Plugin::renderSlot('page-before-content'); ?>
    <main class="main-content">
        <?= $contentHtml ?>
    </main>
<?php Plugin::renderSlot('page-after-content'); ?>
    <script src="<?= htmlspecialchars($assetPrefix . '/core/assets/js/navigation.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php
    // If an active theme ships its own custom.js, load it before the site-level
    // custom.js so the site script runs after and can override theme behavior
    if ($activeTheme !== null && is_file(__DIR__ . '/themes/' . $activeTheme . '/assets/js/custom.js')):
?>
    <script src="<?= htmlspecialchars($assetPrefix . '/themes/' . $activeTheme . '/assets/js/custom.js', ENT_QUOTES, 'UTF-8') ?>"></script>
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
<?php
    // Plugin JS
    foreach (Plugin::assets('js') as $jsUrl): ?>
    <script src="<?= htmlspecialchars($jsUrl, ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endforeach; ?>
<?php Plugin::renderSlot('body-end-extras'); ?>
</body>
</html>
