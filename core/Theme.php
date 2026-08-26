<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/Content.php';

// ----------------------------------------------------------------------------
// Theme overlay resolver. Lets downstream sites shadow any partial from the
// core includes/ directory by dropping a same-named file under custom/includes/.
// The resolver checks the overlay first and falls back to core, so the core
// repo never has to be edited and `git pull` upgrades stay painless.
//
// Also tracks the active named theme (a folder under themes/<name>/).
// When a theme is active, its custom.css provides all color/font tokens as
// CSS variables. The admin can override them via design-overrides.css.
//
// This class only handles the public-site includes/ directory. The admin area
// has its own admin/includes/ directory which is not part of this overlay.
// ----------------------------------------------------------------------------
final class Theme
{
    // The name of the currently active theme folder under themes/, or
    // null when no theme is selected. Set once at front controller startup.
    private static ?string $activeTheme = null;

    // ----------------------------------------------------------------------------
    // True when a theme name is safe to use as a folder name under themes/ —
    // non-empty and free of path traversal characters. The single source of
    // truth for theme-name safety, used by this class, the admin API, and the
    // front controller's theme preview.
    // ----------------------------------------------------------------------------
    public static function isSafeName(string $name): bool
    {
        return $name !== ''
            && strpos($name, '..') === false
            && strpos($name, '/') === false
            && strpos($name, '\\') === false;
    }

    // ----------------------------------------------------------------------------
    // Set the active theme name from config. Validates the name to make sure
    // it cannot escape themes/ via traversal characters. Passing null,
    // an empty string, or an unsafe name silently clears the active theme so
    // the page still renders with no theme rather than crashing.
    // ----------------------------------------------------------------------------
    public static function setActive(?string $name): void
    {
        if ($name === null || !self::isSafeName($name)) {
            self::$activeTheme = null;
            return;
        }
        self::$activeTheme = $name;
    }

    // ----------------------------------------------------------------------------
    // Return the active theme name, or null if none is set.
    // ----------------------------------------------------------------------------
    public static function getActive(): ?string
    {
        return self::$activeTheme;
    }

    // ----------------------------------------------------------------------------
    // Set the active theme from the site config, falling back to 'papyrus' when
    // the config value is missing or not a string. Call once at startup instead
    // of repeating the ConfigLoader::get + type-check pattern everywhere.
    // ----------------------------------------------------------------------------
    public static function initFromConfig(): void
    {
        $theme = ConfigLoader::get('theme');
        self::setActive(is_string($theme) ? (string) $theme : 'papyrus');
    }

    // ----------------------------------------------------------------------------
    // Collect the CSS hrefs that theme, site, and design overrides provide.
    // Returns an ordered array of URL strings suitable for <link> tags or the
    // editor preview iframe. Both the site's index.php and admin/index.php
    // call this instead of duplicating the same file-existence checks.
    //
    //   $urlPrefix: URL prefix (typically the base path, e.g. "/cms")
    //   $cacheBust: append a cache-busting query string to design-overrides.css
    //               (needed for end-user pages, not for admin preview iframes)
    // ----------------------------------------------------------------------------
    public static function collectCssHrefs(string $urlPrefix, bool $cacheBust = false): array
    {
        $root = dirname(__DIR__);
        $hrefs = [];
        $activeTheme = self::$activeTheme;
        $suffix = $cacheBust ? '?v=' . time() . mt_rand(100, 999) : '';

        // Theme custom.css — loads first so site rules cascade on top
        if ($activeTheme !== null && is_file($root . '/themes/' . $activeTheme . '/assets/css/custom.css')) {
            $hrefs[] = $urlPrefix . '/themes/' . $activeTheme . '/assets/css/custom.css' . $suffix;
        }

        // Site-level custom.css
        if (is_file($root . '/custom/assets/css/custom.css')) {
            $hrefs[] = $urlPrefix . '/custom/assets/css/custom.css' . $suffix;
        }

        // Content-level custom.css (legacy location). Resolved per context:
        // the live site links the published copy (served statically), the
        // admin links the staged copy through the session-checked passthrough.
        if (is_file(Content::current() . '/custom.css')) {
            $hrefs[] = Content::isStaging()
                ? $urlPrefix . '/admin/staging/custom.css' . $suffix
                : $urlPrefix . '/content/public/custom.css' . $suffix;
        }

        // Design overrides — loads last so it wins over everything
        $designPath = self::designPath();
        if (is_file($designPath)) {
            if ($activeTheme !== null) {
                $hrefs[] = $urlPrefix . '/themes/' . $activeTheme . '/design-overrides.css' . $suffix;
            } else {
                $hrefs[] = $urlPrefix . '/custom/design-overrides.css' . $suffix;
            }
        }

        return $hrefs;
    }

    // ----------------------------------------------------------------------------
    // Scan themes/ and return an array of all installed themes. Each
    // entry contains the theme's folder name and its design tokens (from
    // theme.php). Themes whose theme.php is missing or invalid get an empty
    // tokens array — they are still listed as installed.
    // ----------------------------------------------------------------------------
    public static function listAll(): array
    {
        $dir = dirname(__DIR__) . '/themes';
        if (!is_dir($dir)) {
            return [];
        }
        $entries = scandir($dir);
        if ($entries === false) {
            return [];
        }

        $themes = [];
        foreach ($entries as $entry) {
            // Skip dot-dirs and anything with traversal characters
            if ($entry === '.' || !self::isSafeName($entry)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (!is_dir($path)) {
                continue;
            }

            // Read description from theme.php (metadata only)
            $description = '';
            $metaFile = $path . '/theme.php';
            if (is_file($metaFile)) {
                $meta = require $metaFile;
                if (is_array($meta) && isset($meta['description']) && is_string($meta['description'])) {
                    $description = $meta['description'];
                }
            }

            // Parse light and dark tokens from custom.css
            $customCss = $path . '/assets/css/custom.css';
            $cssContent = self::readFile($customCss);
            $tokens = self::extractCssVarBlock($cssContent, ':root');
            $darkTokens = self::extractCssVarBlock($cssContent, 'body.theme-dark');

            $themes[] = ['name' => $entry, 'description' => $description, 'tokens' => $tokens, 'dark' => $darkTokens];
        }

        // Sort alphabetically by name
        usort($themes, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return $themes;
    }

    // ----------------------------------------------------------------------------
    // Load and return the active theme's light mode tokens by parsing the
    // :root { } block from its custom.css. Returns an empty array if no
    // theme is active or the CSS file is missing.
    // ----------------------------------------------------------------------------
    public static function tokens(): array
    {
        if (self::$activeTheme === null) {
            return [];
        }
        $file = dirname(__DIR__) . '/themes/' . self::$activeTheme . '/assets/css/custom.css';
        return self::extractCssVarBlock(self::readFile($file), ':root');
    }

    // ----------------------------------------------------------------------------
    // Single source of truth for all font options shown in the Design tab.
    // Each entry has: label (display name), value (CSS font-family), and an
    // optional google key (Google Fonts API query param). System stacks have
    // no google key. The admin API sends this list to JS so there is no
    // duplicated font list on the client side.
    // ----------------------------------------------------------------------------
    private static array $FONT_OPTIONS = [
        // System stacks
        ['label' => 'System Sans-Serif', 'value' => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif'],
        ['label' => 'System Serif',      'value' => 'Georgia, "Times New Roman", serif'],
        ['label' => 'System Monospace',   'value' => 'ui-monospace, "SF Mono", Menlo, Consolas, monospace'],
        // Google Fonts — sans-serif
        ['label' => 'Inter',             'value' => '"Inter", sans-serif',             'google' => 'family=Inter:wght@400;700'],
        ['label' => 'Roboto',            'value' => '"Roboto", sans-serif',            'google' => 'family=Roboto:wght@400;700'],
        ['label' => 'Open Sans',         'value' => '"Open Sans", sans-serif',         'google' => 'family=Open+Sans:wght@400;700'],
        ['label' => 'Lato',              'value' => '"Lato", sans-serif',              'google' => 'family=Lato:wght@400;700'],
        ['label' => 'Montserrat',        'value' => '"Montserrat", sans-serif',        'google' => 'family=Montserrat:wght@400;700'],
        ['label' => 'Source Sans 3',     'value' => '"Source Sans 3", sans-serif',     'google' => 'family=Source+Sans+3:wght@400;700'],
        ['label' => 'Raleway',           'value' => '"Raleway", sans-serif',           'google' => 'family=Raleway:wght@400;700'],
        ['label' => 'Nunito',            'value' => '"Nunito", sans-serif',            'google' => 'family=Nunito:wght@400;700'],
        ['label' => 'DM Sans',           'value' => '"DM Sans", sans-serif',           'google' => 'family=DM+Sans:wght@400;700'],
        ['label' => 'Fira Sans',         'value' => '"Fira Sans", sans-serif',         'google' => 'family=Fira+Sans:wght@400;700'],
        ['label' => 'Space Grotesk',     'value' => '"Space Grotesk", sans-serif',     'google' => 'family=Space+Grotesk:wght@400;700'],
        ['label' => 'IBM Plex Sans',     'value' => '"IBM Plex Sans", sans-serif',     'google' => 'family=IBM+Plex+Sans:wght@400;700'],
        ['label' => 'Poppins',           'value' => '"Poppins", sans-serif',           'google' => 'family=Poppins:wght@400;700'],
        ['label' => 'Work Sans',         'value' => '"Work Sans", sans-serif',         'google' => 'family=Work+Sans:wght@400;700'],
        ['label' => 'Quicksand',         'value' => '"Quicksand", sans-serif',         'google' => 'family=Quicksand:wght@400;700'],
        ['label' => 'Cabin',             'value' => '"Cabin", sans-serif',             'google' => 'family=Cabin:wght@400;700'],
        ['label' => 'Barlow',            'value' => '"Barlow", sans-serif',            'google' => 'family=Barlow:wght@400;700'],
        ['label' => 'Rubik',             'value' => '"Rubik", sans-serif',             'google' => 'family=Rubik:wght@400;700'],
        ['label' => 'Oswald',            'value' => '"Oswald", sans-serif',            'google' => 'family=Oswald:wght@400;700'],
        ['label' => 'Josefin Sans',      'value' => '"Josefin Sans", sans-serif',      'google' => 'family=Josefin+Sans:wght@400;700'],
        // Google Fonts — serif
        ['label' => 'Lora',              'value' => '"Lora", Georgia, serif',              'google' => 'family=Lora:wght@400;700'],
        ['label' => 'Merriweather',      'value' => '"Merriweather", Georgia, serif',      'google' => 'family=Merriweather:wght@400;700'],
        ['label' => 'Playfair Display',  'value' => '"Playfair Display", Georgia, serif',  'google' => 'family=Playfair+Display:wght@400;700'],
        ['label' => 'PT Serif',          'value' => '"PT Serif", Georgia, serif',          'google' => 'family=PT+Serif:wght@400;700'],
        ['label' => 'Libre Baskerville', 'value' => '"Libre Baskerville", Georgia, serif', 'google' => 'family=Libre+Baskerville:wght@400;700'],
        ['label' => 'IBM Plex Serif',    'value' => '"IBM Plex Serif", Georgia, serif',    'google' => 'family=IBM+Plex+Serif:wght@400;700'],
        ['label' => 'Crimson Pro',       'value' => '"Crimson Pro", Georgia, serif',       'google' => 'family=Crimson+Pro:wght@400;700'],
        ['label' => 'Source Serif 4',    'value' => '"Source Serif 4", Georgia, serif',    'google' => 'family=Source+Serif+4:wght@400;700'],
        ['label' => 'Cormorant Garamond','value' => '"Cormorant Garamond", Georgia, serif','google' => 'family=Cormorant+Garamond:wght@400;700'],
        ['label' => 'Bitter',            'value' => '"Bitter", Georgia, serif',            'google' => 'family=Bitter:wght@400;700'],
        // Google Fonts — monospace
        ['label' => 'JetBrains Mono',    'value' => '"JetBrains Mono", monospace',    'google' => 'family=JetBrains+Mono:wght@400;700'],
        ['label' => 'Fira Code',         'value' => '"Fira Code", monospace',         'google' => 'family=Fira+Code:wght@400;700'],
        ['label' => 'Source Code Pro',   'value' => '"Source Code Pro", monospace',   'google' => 'family=Source+Code+Pro:wght@400;700'],
    ];

    // CSS variable name → token key mapping (reverse of the themeMap in index.php)
    private static array $CSS_TO_TOKEN = [
        '--primary-base'   => 'primary_base',
        '--primary-dark'   => 'primary_dark',
        '--primary-light'  => 'primary_light',
        '--text'           => 'text',
        '--text-light'     => 'text_light',
        '--background'     => 'background',
        '--background-alt' => 'background_alt',
        '--border'         => 'border',
        '--font-heading'   => 'font_heading',
        '--font-body'      => 'font_body',
        '--border-radius'  => 'border_radius',
    ];

    // Token key → CSS variable name mapping (for writing CSS)
    private static array $TOKEN_TO_CSS = [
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

    // ----------------------------------------------------------------------------
    // Return the absolute path to design-overrides.css for the active theme.
    // Falls back to custom/design-overrides.css when no theme is active.
    // ----------------------------------------------------------------------------
    public static function designPath(): string
    {
        $root = dirname(__DIR__);
        if (self::$activeTheme !== null) {
            return $root . '/themes/' . self::$activeTheme . '/design-overrides.css';
        }
        return $root . '/custom/design-overrides.css';
    }

    // ----------------------------------------------------------------------------
    // Read light mode overrides from the :root { } block in design-overrides.css.
    // Returns a token-keyed array (e.g. ['primary_base' => '#xxx']).
    // ----------------------------------------------------------------------------
    public static function designOverrides(): array
    {
        return self::extractCssVarBlock(self::readFile(self::designPath()), ':root');
    }

    // ----------------------------------------------------------------------------
    // Read dark mode overrides from the body.theme-dark { } block in
    // design-overrides.css. Returns a token-keyed array.
    // ----------------------------------------------------------------------------
    public static function darkDesignOverrides(): array
    {
        return self::extractCssVarBlock(self::readFile(self::designPath()), 'body.theme-dark');
    }

    // ----------------------------------------------------------------------------
    // Read dark mode defaults from the active theme's custom.css. Parses the
    // body.theme-dark { } block for CSS variable declarations. Returns an
    // empty array if the theme has no custom.css or no dark block.
    // ----------------------------------------------------------------------------
    public static function darkDefaults(): array
    {
        if (self::$activeTheme === null) {
            return [];
        }
        $file = dirname(__DIR__) . '/themes/' . self::$activeTheme . '/assets/css/custom.css';
        return self::extractCssVarBlock(self::readFile($file), 'body.theme-dark');
    }

    // ----------------------------------------------------------------------------
    // Check whether the preview iframe should use dark mode. True when the site
    // config has preview_dark_mode enabled AND the active theme supports dark.
    // ----------------------------------------------------------------------------
    public static function isPreviewDarkMode(): bool
    {
        $siteConfig = \LiteMD\ConfigLoader::load();
        $wantsDark = !empty($siteConfig['preview_dark_mode']);
        $themeHasDark = !empty(self::darkDefaults()) || !empty(self::darkDesignOverrides());
        return $wantsDark && $themeHasDark;
    }

    // ----------------------------------------------------------------------------
    // Generate the CSS content for design-overrides.css from light and dark
    // override arrays. Only includes tokens that have values.
    // ----------------------------------------------------------------------------
    public static function buildOverrideCss(array $light, array $dark): string
    {
        $lines = ["/* Auto-generated by the admin editor. Do not edit this file.",
                   "   To add custom styles, use content/custom.css or the CSS editor. */"];

        // :root block for light mode overrides
        $rootDecls = [];
        foreach ($light as $key => $value) {
            if (isset(self::$TOKEN_TO_CSS[$key]) && $value !== '') {
                $rootDecls[] = '    ' . self::$TOKEN_TO_CSS[$key] . ': ' . $value . ';';
            }
        }
        if (!empty($rootDecls)) {
            $lines[] = ':root {';
            foreach ($rootDecls as $d) $lines[] = $d;
            $lines[] = '}';
        }

        // body.theme-dark block for dark mode overrides
        $darkDecls = [];
        foreach ($dark as $key => $value) {
            if (isset(self::$TOKEN_TO_CSS[$key]) && $value !== '') {
                $darkDecls[] = '    ' . self::$TOKEN_TO_CSS[$key] . ': ' . $value . ';';
            }
        }
        if (!empty($darkDecls)) {
            $lines[] = 'body.theme-dark {';
            foreach ($darkDecls as $d) $lines[] = $d;
            $lines[] = '}';
        }

        return implode("\n", $lines) . "\n";
    }

    // ----------------------------------------------------------------------------
    // Extract CSS custom property declarations from a specific selector block
    // in a CSS string. Returns a token-keyed array. Only extracts known
    // variables (from $CSS_TO_TOKEN) to avoid picking up unrelated properties.
    // ----------------------------------------------------------------------------
    private static function extractCssVarBlock(string $css, string $selector): array
    {
        if ($css === '') {
            return [];
        }

        // Escape the selector for use in a regex, then find its { ... } block
        $escaped = preg_quote($selector, '/');
        if (!preg_match('/' . $escaped . '\s*\{([^}]*)\}/s', $css, $match)) {
            return [];
        }

        // Strip CSS comments so inline comments like /* hover variant */ don't
        // get captured as part of the value
        $block = preg_replace('#/\*.*?\*/#s', '', $match[1]);
        $result = [];

        // Extract --variable: value; pairs
        if (preg_match_all('/(--[a-z-]+)\s*:\s*([^;]+);/i', $block, $pairs, PREG_SET_ORDER)) {
            foreach ($pairs as $pair) {
                $cssVar = trim($pair[1]);
                $value = trim($pair[2]);
                if (isset(self::$CSS_TO_TOKEN[$cssVar])) {
                    $result[self::$CSS_TO_TOKEN[$cssVar]] = $value;
                }
            }
        }

        return $result;
    }

    // ----------------------------------------------------------------------------
    // Read a file and return its contents, or empty string if missing/unreadable.
    // ----------------------------------------------------------------------------
    private static function readFile(string $path): string
    {
        if (!is_file($path)) {
            return '';
        }
        $raw = file_get_contents($path);
        return $raw !== false ? $raw : '';
    }

    // ----------------------------------------------------------------------------
    // Check whether a CSS font-family value contains a known Google Font name.
    // Returns the family=... query string for the Google Fonts CSS API if found,
    // or null for system font stacks that don't need loading.
    // ----------------------------------------------------------------------------
    public static function googleFontUrl(string $fontValue): ?string
    {
        foreach (self::$FONT_OPTIONS as $opt) {
            if (isset($opt['google']) && stripos($fontValue, $opt['label']) !== false) {
                return $opt['google'];
            }
        }
        return null;
    }

    // ----------------------------------------------------------------------------
    // Return the Google Fonts name→query map for the admin JS to load font
    // preview stylesheets on the fly. Derived from $FONT_OPTIONS.
    // ----------------------------------------------------------------------------
    public static function googleFontList(): array
    {
        $map = [];
        foreach (self::$FONT_OPTIONS as $opt) {
            if (isset($opt['google'])) {
                $map[$opt['label']] = $opt['google'];
            }
        }
        return $map;
    }

    // ----------------------------------------------------------------------------
    // Return the full font options list for the admin Design tab. The JS uses
    // this to build font dropdowns instead of maintaining its own copy.
    // ----------------------------------------------------------------------------
    public static function fontOptions(): array
    {
        return self::$FONT_OPTIONS;
    }

    // ----------------------------------------------------------------------------
    // Include a partial by name. Looks in custom/includes/ first, falls back to
    // the core includes/ directory. Throws if neither file exists, since this
    // is the strict variant used for required core partials (header, sidebar).
    // ----------------------------------------------------------------------------
    public static function include(string $name): void
    {
        $resolved = self::resolve($name);
        if ($resolved === null) {
            throw new \RuntimeException("Theme partial not found: {$name}");
        }
        self::requireWithGlobals($resolved);
    }

    // ----------------------------------------------------------------------------
    // Same as include(), but silently returns if the partial does not exist in
    // either location. Kept for backward compatibility; new code should prefer
    // includeStack() for injection slots so both theme- and site-level files
    // can fire.
    // ----------------------------------------------------------------------------
    public static function includeOptional(string $name): void
    {
        $resolved = self::resolve($name);
        if ($resolved !== null) {
            self::requireWithGlobals($resolved);
        }
    }

    // ----------------------------------------------------------------------------
    // Run an injection slot at every layer that defines it. Unlike include(),
    // this is additive: the active theme's version runs first (if any), then
    // the site-level version (if any). Used by head-extra.php and body-end.php
    // so a theme can preload a webfont AND a site can fire its analytics on
    // the same page without one stomping on the other. No-op when neither
    // file exists. Theme runs first so site code can override theme behavior.
    // ----------------------------------------------------------------------------
    public static function includeStack(string $name): void
    {
        self::validateName($name);

        $themePath = self::themePath($name);
        if ($themePath !== null) {
            self::requireWithGlobals($themePath);
        }

        $sitePath = self::sitePath($name);
        if ($sitePath !== null) {
            self::requireWithGlobals($sitePath);
        }
    }

    // ----------------------------------------------------------------------------
    // Require a partial in a scope that mirrors index.php's top-level scope.
    // Because index.php is the front controller and runs at the global scope,
    // all of its local variables ($basePath, $mainMenu, $isLoggedIn, etc.) are
    // available in $GLOBALS. We extract them here so the included partial sees
    // exactly the same variables it would have seen via a plain `include` from
    // index.php — preserving the original "templates inherit caller scope"
    // behavior even though the require now happens inside a static method.
    // ----------------------------------------------------------------------------
    private static function requireWithGlobals(string $path): void
    {
        // EXTR_SKIP: never overwrite a name that already exists in this scope
        // (notably $path itself, which the partial must not be able to clobber)
        extract($GLOBALS, EXTR_SKIP);
        require $path;
    }

    // ----------------------------------------------------------------------------
    // Resolve a partial name to an absolute path. Checks three locations in
    // order, returning the first one that exists:
    //   1. custom/includes/<name>                       — site override (wins)
    //   2. themes/<active>/includes/<name>              — active theme override
    //   3. includes/<name>                              — core fallback
    // Site overrides win over theme overrides so a downstream site can patch
    // a single partial without forking the whole theme it has selected.
    // ----------------------------------------------------------------------------
    private static function resolve(string $name): ?string
    {
        self::validateName($name);
        return self::sitePath($name)
            ?? self::themePath($name)
            ?? self::corePath($name);
    }

    // ----------------------------------------------------------------------------
    // Reject any name containing path separators or parent-directory segments
    // as a defense against path traversal even though only core code calls
    // through this class. Throws on any unsafe input.
    // ----------------------------------------------------------------------------
    private static function validateName(string $name): void
    {
        if (!self::isSafeName($name)) {
            throw new \InvalidArgumentException("Invalid theme partial name: {$name}");
        }
    }

    // ----------------------------------------------------------------------------
    // Return the absolute path to a partial under custom/includes/ if the file
    // exists, else null. Site-level overrides have the highest precedence.
    // ----------------------------------------------------------------------------
    private static function sitePath(string $name): ?string
    {
        $path = dirname(__DIR__) . '/custom/includes/' . $name;
        return is_file($path) ? $path : null;
    }

    // ----------------------------------------------------------------------------
    // Return the absolute path to a partial under the active theme's
    // includes/ directory if a theme is active and the file exists, else null.
    // ----------------------------------------------------------------------------
    private static function themePath(string $name): ?string
    {
        if (self::$activeTheme === null) {
            return null;
        }
        $path = dirname(__DIR__) . '/themes/' . self::$activeTheme . '/includes/' . $name;
        return is_file($path) ? $path : null;
    }

    // ----------------------------------------------------------------------------
    // Return the absolute path to the core includes/<name> if it exists, else
    // null. This is the last-resort fallback when no override is defined.
    // ----------------------------------------------------------------------------
    private static function corePath(string $name): ?string
    {
        $path = __DIR__ . '/includes/' . $name;
        return is_file($path) ? $path : null;
    }
}
