<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/Theme.php';

// ----------------------------------------------------------------------------
// Export a PHP array as a short-syntax string (square brackets instead of
// array()). Used for writing config.php in a human-readable format.
// ----------------------------------------------------------------------------
function var_export_short($value, int $indent = 0): string
{
    return \LiteMD\ConfigLoader::export($value, $indent);
}

// ----------------------------------------------------------------------------
// Set the active theme from config.php. Called by any endpoint that needs
// theme-aware data (design tokens, theme list, etc.). Delegates to
// Theme::initFromConfig() to avoid repeating the ConfigLoader::get + type-check pattern.
// ----------------------------------------------------------------------------
function ensure_active_theme(): void
{
    \LiteMD\Theme::initFromConfig();
}

// ----------------------------------------------------------------------------
// Load config.php, apply a callback to modify it, record the old version in
// the version store, and write the updated array back. Used by settings-save,
// theme-activate, and plugin setup/settings handlers to avoid duplicating the
// load-record-write cycle.
// ----------------------------------------------------------------------------
function save_config(callable $modify, string $logMessage): void
{
    \LiteMD\ConfigLoader::update($modify, $logMessage);
}
