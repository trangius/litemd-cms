<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Theme overlay resolver. Lets downstream sites shadow any partial from the
// core includes/ directory by dropping a same-named file under custom/includes/.
// The resolver checks the overlay first and falls back to core, so the core
// repo never has to be edited and `git pull` upgrades stay painless.
//
// Also tracks the active named theme (a folder under custom/themes/<name>/).
// When a theme is active, its theme.php contributes color/font tokens that
// the front controller merges with theme_overrides from config.php.
//
// This class only handles the public-site includes/ directory. The admin area
// has its own admin/includes/ directory which is not part of this overlay.
// ----------------------------------------------------------------------------
final class Theme
{
    // The name of the currently active theme folder under custom/themes/, or
    // null when no theme is selected. Set once at front controller startup.
    private static ?string $activeTheme = null;

    // ----------------------------------------------------------------------------
    // Set the active theme name from config. Validates the name to make sure
    // it cannot escape custom/themes/ via traversal characters. Passing null,
    // an empty string, or an unsafe name silently clears the active theme so
    // the page still renders with no theme rather than crashing.
    // ----------------------------------------------------------------------------
    public static function setActive(?string $name): void
    {
        if ($name === null || $name === '') {
            self::$activeTheme = null;
            return;
        }
        if (strpos($name, '..') !== false || strpos($name, '/') !== false || strpos($name, '\\') !== false) {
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
    // Load and return the active theme's color/font token array from its
    // theme.php file. Returns an empty array if no theme is active, or the
    // theme folder has no theme.php, or the file does not return an array.
    // The returned array is intended to be array_merge'd with config.php's
    // theme_overrides to produce the final inline <style> tokens.
    // ----------------------------------------------------------------------------
    public static function tokens(): array
    {
        if (self::$activeTheme === null) {
            return [];
        }
        $file = dirname(__DIR__) . '/custom/themes/' . self::$activeTheme . '/theme.php';
        if (!is_file($file)) {
            return [];
        }
        $tokens = require $file;
        return is_array($tokens) ? $tokens : [];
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
    // either location. Used for optional injection slots like head-extra.php
    // and body-end.php where the downstream site may or may not provide one.
    // ----------------------------------------------------------------------------
    public static function includeOptional(string $name): void
    {
        $resolved = self::resolve($name);
        if ($resolved !== null) {
            self::requireWithGlobals($resolved);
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
    //   2. custom/themes/<active>/includes/<name>       — active theme override
    //   3. includes/<name>                              — core fallback
    // Site overrides win over theme overrides so a downstream site can patch
    // a single partial without forking the whole theme it has selected.
    // Rejects any name containing path separators or parent-directory segments
    // as a defense against path traversal even though only core code calls this.
    // ----------------------------------------------------------------------------
    private static function resolve(string $name): ?string
    {
        if ($name === '' || strpos($name, '..') !== false || strpos($name, '/') !== false || strpos($name, '\\') !== false) {
            throw new \InvalidArgumentException("Invalid theme partial name: {$name}");
        }

        $root = dirname(__DIR__);

        // Site-level override has the highest precedence — site stays in
        // control even when an active theme also provides this partial
        $siteOverlay = $root . '/custom/includes/' . $name;
        if (is_file($siteOverlay)) {
            return $siteOverlay;
        }

        // Active theme override is checked next, only when a theme is actually
        // selected; this is what lets a theme ship its own header.php / etc.
        if (self::$activeTheme !== null) {
            $themeOverlay = $root . '/custom/themes/' . self::$activeTheme . '/includes/' . $name;
            if (is_file($themeOverlay)) {
                return $themeOverlay;
            }
        }

        // Core fallback last
        $core = $root . '/includes/' . $name;
        if (is_file($core)) {
            return $core;
        }

        return null;
    }
}
