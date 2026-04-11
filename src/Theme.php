<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Theme overlay resolver. Lets downstream sites shadow any partial from the
// core includes/ directory by dropping a same-named file under custom/includes/.
// The resolver checks the overlay first and falls back to core, so the core
// repo never has to be edited and `git pull` upgrades stay painless.
//
// This class only handles the public-site includes/ directory. The admin area
// has its own admin/includes/ directory which is not part of this overlay.
// ----------------------------------------------------------------------------
final class Theme
{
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
    // Resolve a partial name to an absolute path. Returns the overlay path if
    // present, otherwise the core path if present, otherwise null. Rejects any
    // name containing path separators or parent-directory segments as a defense
    // against path traversal even though only core code calls this.
    // ----------------------------------------------------------------------------
    private static function resolve(string $name): ?string
    {
        if ($name === '' || strpos($name, '..') !== false || strpos($name, '/') !== false || strpos($name, '\\') !== false) {
            throw new \InvalidArgumentException("Invalid theme partial name: {$name}");
        }

        $root = dirname(__DIR__);
        $overlay = $root . '/custom/includes/' . $name;
        if (is_file($overlay)) {
            return $overlay;
        }

        $core = $root . '/includes/' . $name;
        if (is_file($core)) {
            return $core;
        }

        return null;
    }
}
