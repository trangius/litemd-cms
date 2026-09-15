<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/Theme.php';

// Export config values using square-bracket array syntax.
function var_export_short($value, int $indent = 0): string
{
    return \LiteMD\ConfigLoader::export($value, $indent);
}

// Initialize the active theme from config.php.
function ensure_active_theme(): void
{
    \LiteMD\Theme::initFromConfig();
}

// Update config.php through a callback, preserving its previous version and logging the
// change.
function save_config(callable $modify, string $logMessage): void
{
    \LiteMD\ConfigLoader::update($modify, $logMessage);
}
