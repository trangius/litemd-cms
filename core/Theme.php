<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/Content.php';

// Resolve public partials through custom, active theme, then core. Load theme CSS tokens
// and design overrides. Admin layouts are separate.
final class Theme
{
    // Active folder under themes/, or null.
    private static ?string $activeTheme = null;

    // Reject empty names, path separators, and '..'.
    public static function isSafeName(string $name): bool
    {
        return $name !== ''
            && strpos($name, '..') === false
            && strpos($name, '/') === false
            && strpos($name, '\\') === false;
    }

    // Set the active theme; clear it for null or unsafe names.
    public static function setActive(?string $name): void
    {
        if ($name === null || !self::isSafeName($name)) {
            self::$activeTheme = null;
            return;
        }
        self::$activeTheme = $name;
    }

    // Return the active theme name, or null if none is set.
    public static function getActive(): ?string
    {
        return self::$activeTheme;
    }

    // Read the theme from config; use papyrus if missing or not a string.
    public static function initFromConfig(): void
    {
        $theme = ConfigLoader::get('theme');
        self::setActive(is_string($theme) ? (string) $theme : 'papyrus');
    }

    // Collect theme, site, content, and design CSS URLs in order. cacheBust adds a fresh
    // query suffix to every URL.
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

        // Link staged CSS through the admin passthrough; link published CSS directly.
        if (is_file(Content::current() . '/custom.css')) {
            $hrefs[] = Content::isStaging()
                ? $urlPrefix . '/admin/staging/custom.css' . $suffix
                : $urlPrefix . '/content/public/custom.css' . $suffix;
        }

        // Load design overrides last for equal-specificity rules.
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

    // List theme folders with descriptions from theme.php and light/dark tokens from
    // custom.css.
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
            // Skip '.' and unsafe names.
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

    // Read the active theme's :root tokens from custom.css; return [] if unavailable.
    public static function tokens(): array
    {
        if (self::$activeTheme === null) {
            return [];
        }
        $file = dirname(__DIR__) . '/themes/' . self::$activeTheme . '/assets/css/custom.css';
        return self::extractCssVarBlock(self::readFile($file), ':root');
    }

    // Design font options: label, CSS value, and optional Google Fonts query. Shared with
    // admin JS through the API.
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

    // CSS variable names mapped to token keys.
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

    // Use the active theme's design-overrides.css, or custom/design-overrides.css without a
    // theme.
    public static function designPath(): string
    {
        $root = dirname(__DIR__);
        if (self::$activeTheme !== null) {
            return $root . '/themes/' . self::$activeTheme . '/design-overrides.css';
        }
        return $root . '/custom/design-overrides.css';
    }

    // Read :root overrides as token keys and values.
    public static function designOverrides(): array
    {
        return self::extractCssVarBlock(self::readFile(self::designPath()), ':root');
    }

    // Read body.theme-dark overrides as token keys and values.
    public static function darkDesignOverrides(): array
    {
        return self::extractCssVarBlock(self::readFile(self::designPath()), 'body.theme-dark');
    }

    // Read body.theme-dark tokens from the theme's custom.css; return [] if absent.
    public static function darkDefaults(): array
    {
        if (self::$activeTheme === null) {
            return [];
        }
        $file = dirname(__DIR__) . '/themes/' . self::$activeTheme . '/assets/css/custom.css';
        return self::extractCssVarBlock(self::readFile($file), 'body.theme-dark');
    }

    // Use dark previews only when configured and dark tokens or overrides exist.
    public static function isPreviewDarkMode(): bool
    {
        $siteConfig = \LiteMD\ConfigLoader::load();
        $wantsDark = !empty($siteConfig['preview_dark_mode']);
        $themeHasDark = !empty(self::darkDefaults()) || !empty(self::darkDesignOverrides());
        return $wantsDark && $themeHasDark;
    }

    // Build override CSS from nonempty known light and dark tokens.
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

    // Extract known CSS variables from a selector block, keyed by token name.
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

        // Strip comments from CSS values.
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

    // Read a file and return its contents, or empty string if missing/unreadable.
    private static function readFile(string $path): string
    {
        if (!is_file($path)) {
            return '';
        }
        $raw = file_get_contents($path);
        return $raw !== false ? $raw : '';
    }

    // Return the matching Google Fonts family query, or null for an unknown/system font.
    public static function googleFontUrl(string $fontValue): ?string
    {
        foreach (self::$FONT_OPTIONS as $opt) {
            if (isset($opt['google']) && stripos($fontValue, $opt['label']) !== false) {
                return $opt['google'];
            }
        }
        return null;
    }

    // Map Google Font names to queries for admin previews.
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

    // Return font options for the admin Design controls.
    public static function fontOptions(): array
    {
        return self::$FONT_OPTIONS;
    }

    // Include the first matching custom, theme, or core partial. Throw if missing.
    public static function include(string $name): void
    {
        $resolved = self::resolve($name);
        if ($resolved === null) {
            throw new \RuntimeException("Theme partial not found: {$name}");
        }
        self::requireWithGlobals($resolved);
    }

    // Include the first matching partial, if present. Use includeStack() to run both theme
    // and site injection files.
    public static function includeOptional(string $name): void
    {
        $resolved = self::resolve($name);
        if ($resolved !== null) {
            self::requireWithGlobals($resolved);
        }
    }

    // Run the theme injection file, then the site file, when present.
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

    // Expose front-controller globals to the included partial.
    private static function requireWithGlobals(string $path): void
    {
        // Keep local variables, especially $path, when importing globals.
        extract($GLOBALS, EXTR_SKIP);
        require $path;
    }

    // Resolve the first match: custom/includes/, themes/<active>/includes/, core/includes/.
    private static function resolve(string $name): ?string
    {
        self::validateName($name);
        return self::sitePath($name)
            ?? self::themePath($name)
            ?? self::corePath($name);
    }

    // Reject empty names, path separators, and '..'.
    private static function validateName(string $name): void
    {
        if (!self::isSafeName($name)) {
            throw new \InvalidArgumentException("Invalid theme partial name: {$name}");
        }
    }

    // Return an existing custom/includes/ partial path, or null.
    private static function sitePath(string $name): ?string
    {
        $path = dirname(__DIR__) . '/custom/includes/' . $name;
        return is_file($path) ? $path : null;
    }

    // Return an existing active-theme partial path, or null.
    private static function themePath(string $name): ?string
    {
        if (self::$activeTheme === null) {
            return null;
        }
        $path = dirname(__DIR__) . '/themes/' . self::$activeTheme . '/includes/' . $name;
        return is_file($path) ? $path : null;
    }

    // Return an existing core/includes/ partial path, or null.
    private static function corePath(string $name): ?string
    {
        $path = __DIR__ . '/includes/' . $name;
        return is_file($path) ? $path : null;
    }
}
