<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Check that removal will not break installed dependents. Missing plugin files
// may still be removed from the installed list, so the class can be null.
// ----------------------------------------------------------------------------
function editor_plugin_uninstall_class(string $slug): ?string
{
    $dependents = \LiteMD\PluginLoader::dependents($slug);
    if ($dependents !== []) {
        editor_error_response('Uninstall dependent plugins first: ' . implode(', ', $dependents), 409);
    }
    if (!in_array($slug, \LiteMD\ConfigLoader::get('installed_plugins', []), true)) {
        editor_error_response('Plugin is not installed.', 400);
    }
    return editor_load_plugin_class($slug);
}

function editor_load_plugin_class(string $slug): ?string
{
    return \LiteMD\PluginLoader::loadClass($slug);
}

// Install a plugin: check dependencies, run setup(), add to installed list
function editor_action_plugin_install(array $payload, string $contentDir): void
{
    $slug = (string) ($payload['slug'] ?? '');
    if ($slug === '') {
        editor_error_response('Missing plugin slug.', 400, 'installing plugin');
        return;
    }

    $class = editor_load_plugin_class($slug);
    if ($class === null) {
        editor_error_response('Plugin not found: ' . $slug, 404, 'installing plugin ' . $slug);
        return;
    }

    if (!class_exists($class) || !method_exists($class, 'meta')) {
        editor_error_response('Invalid plugin: missing meta().', 400, 'installing plugin ' . $slug);
        return;
    }

    // Check dependencies
    $meta = $class::meta();
    $installed = \LiteMD\ConfigLoader::get('installed_plugins', []);
    $depCheck = \LiteMD\PluginLoader::checkDependencies($meta['requires'] ?? [], $installed);
    if (!$depCheck['met']) {
        editor_error_response('Missing dependencies: ' . implode(', ', $depCheck['missing']), 400, 'installing plugin ' . $slug);
        return;
    }

    // Already installed?
    if (in_array($slug, $installed, true)) {
        editor_error_response('Plugin already installed.', 400, 'installing plugin ' . $slug);
        return;
    }

    // Run setup(), passing any user-provided setup data (from setup_fields form).
    // setup() can return a message string to show the user on success.
    $setupMessage = '';
    if (method_exists($class, 'setup')) {
        try {
            $setupData = $payload['setup_data'] ?? [];
            $result = $class::setup(is_array($setupData) ? $setupData : []);
            if (is_string($result) && $result !== '') {
                $setupMessage = $result;
            }
        } catch (\Throwable $e) {
            editor_error_response('Setup failed: ' . $e->getMessage(), 500, 'installing plugin ' . $slug);
            return;
        }
    }

    // Add to installed_plugins in config.php
    save_config(function (&$config) use ($slug) {
        $list = $config['installed_plugins'] ?? [];
        $list[] = $slug;
        $config['installed_plugins'] = array_values(array_unique($list));
    }, 'Installed plugin: ' . $slug);

    // Include setup message in response if the plugin provided one
    $response = ['ok' => true];
    if ($setupMessage !== '') {
        $response['message'] = $setupMessage;
    }
    editor_json_response($response);
}

// Explicit, repeatable schema upgrades never run during request bootstrap.
function editor_action_plugin_upgrade(array $payload, string $contentDir): void
{
    $slug = (string) ($payload['slug'] ?? '');
    $class = editor_load_plugin_class($slug);
    if ($class === null || !in_array($slug, \LiteMD\ConfigLoader::get('installed_plugins', []), true) || !method_exists($class, 'upgrade')) {
        editor_error_response('Plugin cannot be upgraded.', 400);
    }
    $deps = \LiteMD\PluginLoader::checkDependencies($class::meta()['requires'] ?? [], \LiteMD\ConfigLoader::get('installed_plugins', []));
    if (!$deps['met']) editor_error_response('Missing dependencies: ' . implode(', ', $deps['missing']), 409);
    try {
        $class::upgrade();
    } catch (\Throwable $e) {
        editor_error_response('Upgrade failed: ' . $e->getMessage(), 500);
    }
    editor_log('Upgraded plugin: ' . $slug);
    editor_json_response(['ok' => true]);
}

// Return the list of cleanup actions a plugin would perform on uninstall
function editor_action_plugin_uninstall_manifest(array $payload, string $contentDir): void
{
    $slug = (string) ($payload['slug'] ?? '');
    if ($slug === '') {
        editor_error_response('Missing plugin slug.', 400, 'getting uninstall manifest');
    }

    $class = editor_plugin_uninstall_class($slug);

    if ($class === null || !method_exists($class, 'uninstall')) {
        editor_json_response(['ok' => true, 'actions' => []]);
    }

    // Get cleanup actions, strip the execute callables (not JSON-safe)
    $actions = $class::uninstall();
    $manifest = [];
    foreach ($actions as $a) {
        $manifest[] = [
            'description' => $a['description'] ?? '',
            'destructive' => $a['destructive'] ?? false,
        ];
    }
    editor_json_response(['ok' => true, 'actions' => $manifest]);
}

// Actually run the uninstall: execute all cleanup actions, remove from config
function editor_action_plugin_uninstall_execute(array $payload, string $contentDir): void
{
    $slug = (string) ($payload['slug'] ?? '');
    if ($slug === '') {
        editor_error_response('Missing plugin slug.', 400, 'uninstalling plugin');
        return;
    }

    $class = editor_plugin_uninstall_class($slug);

    // Run each cleanup action
    if ($class !== null && method_exists($class, 'uninstall')) {
        $actions = $class::uninstall();
        foreach ($actions as $a) {
            if (isset($a['execute']) && is_callable($a['execute'])) {
                try {
                    ($a['execute'])();
                } catch (\Throwable $e) {
                    editor_error_response('Cleanup failed: ' . $e->getMessage(), 500, 'uninstalling ' . $slug);
                }
            }
        }
    }

    // Remove from installed_plugins and plugin config
    save_config(function (&$config) use ($slug) {
        $list = $config['installed_plugins'] ?? [];
        $list = array_values(array_filter($list, function ($s) use ($slug) {
            return $s !== $slug;
        }));
        $config['installed_plugins'] = $list;
        if (isset($config['plugins'][$slug])) {
            unset($config['plugins'][$slug]);
        }
    }, 'Uninstalled plugin: ' . $slug);
    editor_json_response(['ok' => true]);
}

// List all available plugins with install state and dependency info
function editor_action_plugin_list(array $payload, string $contentDir): void
{
    \LiteMD\PluginLoader::loadInstalled();
    $plugins = \LiteMD\PluginLoader::scanAvailable();
    editor_json_response(['ok' => true, 'plugins' => $plugins]);
}

return [
    'POST plugin-install' => ['handler' => 'editor_action_plugin_install', 'roles' => ['superadmin']],
    'POST plugin-upgrade' => ['handler' => 'editor_action_plugin_upgrade', 'roles' => ['superadmin']],
    'POST plugin-uninstall-manifest' => ['handler' => 'editor_action_plugin_uninstall_manifest', 'roles' => ['superadmin']],
    'POST plugin-uninstall-execute' => ['handler' => 'editor_action_plugin_uninstall_execute', 'roles' => ['superadmin']],
    'GET plugin-list' => ['handler' => 'editor_action_plugin_list', 'roles' => ['superadmin']],
];
