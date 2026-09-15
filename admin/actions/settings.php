<?php

declare(strict_types=1);

// Save site settings to config.php (only editable keys). Admin/superadmin only.
function editor_action_advanced_settings_save(array $payload, string $contentDir): void
{
    $newSettings = (array) ($payload['settings'] ?? []);
    $allowedKeys = ['site_name', 'storage_prefix', 'max_backups', 'preview_dark_mode'];

    // Determine which keys actually changed so the log message is specific
    $currentConfig = \LiteMD\ConfigLoader::load();
    $changedKeys = [];
    foreach ($allowedKeys as $key) {
        if (array_key_exists($key, $newSettings) && ($currentConfig[$key] ?? null) !== $newSettings[$key]) {
            $changedKeys[] = $key;
        }
    }
    $logMsg = empty($changedKeys)
        ? 'Updated site settings (no changes)'
        : 'Updated site settings: ' . implode(', ', $changedKeys);

    save_config(function (array &$existing) use ($allowedKeys, $newSettings) {
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $newSettings)) {
                $existing[$key] = $newSettings[$key];
            }
        }
    }, $logMsg);
    editor_json_response(['ok' => true]);
}

// Save custom CSS to content/custom.css. Admin/superadmin only.
function editor_action_advanced_css_save(array $payload, string $contentDir): void
{
    $css = (string) ($payload['css'] ?? '');
    $cssFile = $contentDir . '/custom.css';
    if (!write_atomic($cssFile, $css)) {
        editor_error_response('Could not write custom.css.', 500, 'saving custom CSS');
        return;
    }
    editor_log('Updated custom CSS');
    editor_json_response(['ok' => true]);
}

// Save visual design overrides as a generated design-overrides.css file.
// Only the 11 known token keys are accepted; everything else is dropped.
// Save visual design overrides as a generated design-overrides.css file.
// Accepts light token keys and dark_ prefixed color keys in the payload.
function editor_action_advanced_design_save(array $payload, string $contentDir): void
{
    ensure_active_theme();
    $overrides = (array) ($payload['overrides'] ?? []);

    // Whitelist: light tokens + dark_ prefixed color tokens
    $allowedLight = [
        'primary_base', 'primary_dark', 'primary_light',
        'text', 'text_light',
        'background', 'background_alt',
        'border',
        'font_heading', 'font_body',
        'border_radius',
    ];
    $allowedDark = [
        'dark_primary_base', 'dark_primary_dark', 'dark_primary_light',
        'dark_text', 'dark_text_light',
        'dark_background', 'dark_background_alt',
        'dark_border',
    ];

    // Split into light and dark arrays, sanitize
    $light = [];
    foreach ($allowedLight as $key) {
        if (isset($overrides[$key]) && is_string($overrides[$key]) && $overrides[$key] !== '') {
            $light[$key] = str_replace(['<', '>'], '', $overrides[$key]);
        }
    }
    $dark = [];
    foreach ($allowedDark as $key) {
        if (isset($overrides[$key]) && is_string($overrides[$key]) && $overrides[$key] !== '') {
            // Strip dark_ prefix for the CSS builder
            $dark[substr($key, 5)] = str_replace(['<', '>'], '', $overrides[$key]);
        }
    }

    // Generate and write design-overrides.css
    $path = \LiteMD\Theme::designPath();
    $dir  = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        editor_error_response('Could not create directory for design-overrides.css.', 500, 'saving design tokens');
        return;
    }
    $css = \LiteMD\Theme::buildOverrideCss($light, $dark);
    if (!write_atomic($path, $css)) {
        editor_error_response('Could not write design-overrides.css.', 500, 'saving design tokens');
        return;
    }
    editor_log('Updated design tokens');
    editor_json_response(['ok' => true]);
}

// Reset visual design overrides by deleting design-overrides.css.
function editor_action_advanced_design_reset(array $payload, string $contentDir): void
{
    ensure_active_theme();
    $path = \LiteMD\Theme::designPath();
    if (is_file($path)) {
        if (!unlink($path)) {
            editor_error_response('Could not delete design-overrides.css.', 500, 'resetting design tokens');
            return;
        }
    }
    editor_log('Reset design tokens to theme defaults');
    editor_json_response(['ok' => true]);
}

// Activate a theme by writing the theme key to config.php. Uses the same
// load-modify-write pattern as advanced-settings-save.
function editor_action_theme_activate(array $payload, string $contentDir): void
{
    $themeName = trim((string) ($payload['theme'] ?? ''));

    // Validate name safety (the same check Theme::setActive applies)
    if (!\LiteMD\Theme::isSafeName($themeName)) {
        editor_error_response('Invalid theme name.', 400, 'activating theme');
        return;
    }

    // Verify theme directory exists
    $themeDir = editor_project_root() . '/themes/' . $themeName;
    if (!is_dir($themeDir)) {
        editor_error_response('Theme not found.', 404, 'activating theme ' . $themeName);
        return;
    }

    save_config(function (array &$existing) use ($themeName) {
        $existing['theme'] = $themeName;
    }, 'Activated theme: ' . $themeName);
    editor_json_response(['ok' => true]);
}

// Return the last 20 lines of the editor activity log
function editor_action_log_tail(array $payload, string $contentDir): void
{
    editor_json_response([
        'ok' => true,
        'lines' => editor_log_tail(20),
    ]);
}

// Return current config.php settings (only editable keys). Admin/superadmin only.
function editor_action_advanced_settings_get(array $payload, string $contentDir): void
{
    $config = \LiteMD\ConfigLoader::load();
    $editable = [
        'site_name'          => $config['site_name'] ?? '',
        'storage_prefix'     => $config['storage_prefix'] ?? 'litemd',
        'max_backups'        => $config['max_backups'] ?? -1,
        'preview_dark_mode'  => $config['preview_dark_mode'] ?? 0,
    ];
    editor_json_response(['ok' => true, 'settings' => $editable]);
}

// Return custom CSS content from content/custom.css. Admin/superadmin only.
function editor_action_advanced_css_get(array $payload, string $contentDir): void
{
    $cssFile = $contentDir . '/custom.css';
    $css = is_file($cssFile) ? file_get_contents($cssFile) : '';
    editor_json_response(['ok' => true, 'css' => $css !== false ? $css : '']);
}

// Return the active theme's default tokens, user design overrides, and the
// Google Font map so the admin Design tab can render controls with defaults,
// current values, and font preview loading.
// Return light/dark defaults and overrides, parsed from CSS files.
// Light defaults come from theme.php, dark defaults from the theme's
// custom.css. Overrides come from design-overrides.css.
function editor_action_advanced_design_get(array $payload, string $contentDir): void
{
    ensure_active_theme();
    editor_json_response([
        'ok'            => true,
        'theme'         => \LiteMD\Theme::getActive(),
        'defaults'      => \LiteMD\Theme::tokens(),
        'overrides'     => \LiteMD\Theme::designOverrides(),
        'darkDefaults'  => \LiteMD\Theme::darkDefaults(),
        'darkOverrides' => \LiteMD\Theme::darkDesignOverrides(),
        'fontOptions'   => \LiteMD\Theme::fontOptions(),
        'googleFonts'   => \LiteMD\Theme::googleFontList(),
    ]);
}

// Return all installed themes with their tokens and the active theme name.
function editor_action_themes_list(array $payload, string $contentDir): void
{
    ensure_active_theme();
    editor_json_response([
        'ok'     => true,
        'themes' => \LiteMD\Theme::listAll(),
        'active' => \LiteMD\Theme::getActive(),
    ]);
}

// Generate a short-lived preview token so the public site iframe can
// render with a different theme without sharing admin sessions.
function editor_action_theme_preview_token(array $payload, string $contentDir): void
{
    $themeName = trim((string) ($_GET['theme'] ?? ''));

    if (!\LiteMD\Theme::isSafeName($themeName)) {
        editor_error_response('Invalid theme name.', 400, 'generating theme preview token');
        return;
    }
    $themeDir = editor_project_root() . '/themes/' . $themeName;
    if (!is_dir($themeDir)) {
        editor_error_response('Theme not found.', 404, 'generating theme preview token for ' . $themeName);
        return;
    }

    $token = bin2hex(random_bytes(16));
    $data = [
        'token'   => $token,
        'theme'   => $themeName,
        'expires' => time() + 300,
    ];
    $tokenFile = dirname(__DIR__) . '/.sessions/.theme-preview.json';
    $json = json_encode($data, JSON_UNESCAPED_SLASHES);
    if (!write_atomic($tokenFile, $json)) {
        editor_error_response('Could not write preview token.', 500, 'generating theme preview token for ' . $themeName);
        return;
    }
    editor_json_response(['ok' => true, 'token' => $token]);
}

return [
    'POST advanced-settings-save' => ['handler' => 'editor_action_advanced_settings_save', 'roles' => ['admin', 'superadmin']],
    'POST advanced-css-save' => ['handler' => 'editor_action_advanced_css_save', 'roles' => ['admin', 'superadmin']],
    'POST advanced-design-save' => ['handler' => 'editor_action_advanced_design_save', 'roles' => ['admin', 'superadmin']],
    'POST advanced-design-reset' => ['handler' => 'editor_action_advanced_design_reset', 'roles' => ['admin', 'superadmin']],
    'POST theme-activate' => ['handler' => 'editor_action_theme_activate', 'roles' => ['admin', 'superadmin']],
    'GET log-tail' => ['handler' => 'editor_action_log_tail', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET advanced-settings-get' => ['handler' => 'editor_action_advanced_settings_get', 'roles' => ['admin', 'superadmin']],
    'GET advanced-css-get' => ['handler' => 'editor_action_advanced_css_get', 'roles' => ['admin', 'superadmin']],
    'GET advanced-design-get' => ['handler' => 'editor_action_advanced_design_get', 'roles' => ['admin', 'superadmin']],
    'GET themes-list' => ['handler' => 'editor_action_themes_list', 'roles' => ['admin', 'superadmin']],
    'GET theme-preview-token' => ['handler' => 'editor_action_theme_preview_token', 'roles' => ['admin', 'superadmin']],
];
