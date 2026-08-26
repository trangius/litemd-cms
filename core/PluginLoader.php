<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Loads installed plugins on every request, and scans the plugins/ folder
// for the admin UI to show what's available.
// ----------------------------------------------------------------------------
final class PluginLoader
{
    private static string $pluginsDir = '';

    /** @var bool Guards against double registration when both the site front
     *  controller and the admin bootstrap run in one request (staging preview) */
    private static bool $loaded = false;

    // ----------------------------------------------------------------------------
    // Load every installed plugin and call its register() method. Idempotent —
    // repeat calls in the same request are no-ops, so hooks, routes, and
    // assets never register twice. Skips quietly if a plugin folder was deleted.
    // ----------------------------------------------------------------------------
    public static function loadInstalled(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        self::$pluginsDir = dirname(__DIR__) . '/plugins';
        $installed = ConfigLoader::get('installed_plugins', []);

        foreach ($installed as $slug) {
            $file = self::$pluginsDir . '/' . $slug . '/Plugin.php';
            if (!is_file($file)) {
                continue;
            }
            require_once $file;

            $class = self::pluginClass($slug);
            if (class_exists($class) && method_exists($class, 'register')) {
                $class::register();
            }
        }
    }

    // ----------------------------------------------------------------------------
    // List every plugin in the plugins/ folder with its name, version, install
    // state, and whether its dependencies are met. Used by the admin UI.
    // ----------------------------------------------------------------------------
    public static function scanAvailable(): array
    {
        if (self::$pluginsDir === '') {
            self::$pluginsDir = dirname(__DIR__) . '/plugins';
        }

        if (!is_dir(self::$pluginsDir)) {
            return [];
        }

        $installed = ConfigLoader::get('installed_plugins', []);
        $plugins = [];

        // Scan each subdirectory for a Plugin.php with a meta() method
        foreach (scandir(self::$pluginsDir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = self::$pluginsDir . '/' . $entry;
            if (!is_dir($dir)) {
                continue;
            }
            $file = $dir . '/Plugin.php';
            if (!is_file($file)) {
                continue;
            }

            require_once $file;
            $class = self::pluginClass($entry);
            if (!class_exists($class) || !method_exists($class, 'meta')) {
                continue;
            }

            $meta = $class::meta();
            $meta['slug'] = $entry;
            $meta['installed'] = in_array($entry, $installed, true);

            // Check if dependencies are met
            $meta['dependencies_met'] = self::checkDependencies($meta['requires'] ?? [], $installed);

            $plugins[$entry] = $meta;
        }

        return $plugins;
    }

    // ----------------------------------------------------------------------------
    // Check if all required plugins are installed and at the right version.
    // Returns ['met' => true/false, 'missing' => ['mysql 1.0', ...]].
    // ----------------------------------------------------------------------------
    public static function checkDependencies(array $requires, array $installed): array
    {
        $missing = [];

        foreach ($requires as $req) {
            $reqSlug = $req[0] ?? '';
            $reqVersion = $req[1] ?? '0';

            if (!in_array($reqSlug, $installed, true)) {
                $missing[] = $reqSlug . ' ' . $reqVersion;
                continue;
            }

            // Dependency is installed — check version if its meta() is available
            $class = self::pluginClass($reqSlug);
            if (class_exists($class) && method_exists($class, 'meta')) {
                $depMeta = $class::meta();
                $depVersion = $depMeta['version'] ?? '0';
                if (version_compare($depVersion, $reqVersion, '<')) {
                    $missing[] = $reqSlug . ' ' . $reqVersion . ' (have ' . $depVersion . ')';
                }
            }
        }

        return [
            'met' => empty($missing),
            'missing' => $missing,
        ];
    }

    // ----------------------------------------------------------------------------
    // Turn a slug like 'mysql' into the class name
    // 'LiteMD\Plugins\Mysql\Plugin'. Public so the admin API (plugin install /
    // uninstall actions) resolves plugin classes the same way the loader does.
    // ----------------------------------------------------------------------------
    public static function pluginClass(string $slug): string
    {
        // Convert slug to PascalCase: 'mysql' -> 'Mysql', 'my-plugin' -> 'MyPlugin'
        $pascal = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
        return 'LiteMD\\Plugins\\' . $pascal . '\\Plugin';
    }
}
