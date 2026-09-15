<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/Theme.php';

// ----------------------------------------------------------------------------
// Export a PHP array as a short-syntax string (square brackets instead of
// array()). Used for writing config.php in a human-readable format.
// ----------------------------------------------------------------------------
function var_export_short($value, int $indent = 0): string
{
    if (!is_array($value)) {
        return var_export($value, true);
    }
    $pad = str_repeat('    ', $indent);
    $inner = str_repeat('    ', $indent + 1);
    $lines = [];
    // Check if sequential (list) or associative
    $isSequential = array_keys($value) === range(0, count($value) - 1);
    foreach ($value as $k => $v) {
        $key = $isSequential ? '' : var_export($k, true) . ' => ';
        $lines[] = $inner . $key . var_export_short($v, $indent + 1) . ',';
    }
    return "[\n" . implode("\n", $lines) . "\n" . $pad . ']';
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
    // Read config fresh from disk (not PHP's require cache) so we don't
    // overwrite changes made earlier in the same request (e.g. by plugin setup)
    $configFile = editor_project_root() . '/config.php';
    $existing = \LiteMD\ConfigLoader::readFresh();
    $modify($existing);

    // Record the old config.php in the version store before overwriting.
    // The file lives outside content/, but the store keys by relative path
    // string, so "config.php" is simply its key in the journal.
    if (is_file($configFile)) {
        history_record($configFile, 'config.php');
    }

    $export = "<?php\n\nreturn " . var_export_short($existing) . ";\n";
    if (!write_atomic($configFile, $export)) {
        throw new EditorOperationException('Could not write config.php.', 500, 'saving config');
    }
    editor_log($logMessage);
}
