<?php

declare(strict_types=1);
namespace LiteMD;

final class PluginLoader
{
    private static bool $loaded = false;
    private static array $errors = [];

    public static function loadClass(string $slug): ?string
    {
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9-]*\z/', $slug)) return null;
        $file = dirname(__DIR__) . '/plugins/' . $slug . '/Plugin.php';
        if (!is_file($file)) return null;
        require_once $file;
        $class = self::pluginClass($slug);
        return class_exists($class) && method_exists($class, 'meta') && method_exists($class, 'register') ? $class : null;
    }

    private static function metadata(string $slug): ?array
    {
        try {
            $class = self::loadClass($slug);
            return $class === null ? null : $class::meta();
        } catch (\Throwable $e) {
            self::$errors[$slug] = 'Could not load plugin: ' . $e->getMessage();
            return null;
        }
    }

    // Registration only: database/network work belongs to explicit operations.
    public static function loadInstalled(): void
    {
        if (self::$loaded) return;
        self::$loaded = true;
        $installed = ConfigLoader::get('installed_plugins', []);
        $plugins = [];
        foreach ($installed as $slug) {
            $meta = self::metadata($slug);
            if ($meta !== null) $plugins[$slug] = $meta;
        }
        $plan = self::plan($plugins, $installed);
        self::$errors = array_merge(self::$errors, $plan['errors']);
        foreach ($plan['order'] as $slug) {
            foreach ($plugins[$slug]['requires'] ?? [] as $requirement) {
                if (isset(self::$errors[$requirement[0]])) {
                    self::$errors[$slug] = 'Dependency failed: ' . $requirement[0];
                    continue 2;
                }
            }
            try {
                $class = self::pluginClass($slug);
                $class::register();
            } catch (\Throwable $e) {
                self::$errors[$slug] = 'Registration failed: ' . $e->getMessage();
            }
        }
    }

    public static function errors(): array
    {
        return self::$errors;
    }

    // Resolve the graph before running any callbacks, including cycles and versions.
    public static function plan(array $plugins, array $installed): array
    {
        $order = $errors = $state = [];
        $visit = function (string $slug) use (&$visit, &$state, &$order, &$errors, $plugins, $installed): bool {
            if (($state[$slug] ?? 0) === 2) return !isset($errors[$slug]);
            if (($state[$slug] ?? 0) === 1) {
                $errors[$slug] = 'Circular dependency involving ' . $slug;
                return false;
            }
            $state[$slug] = 1;
            if (!in_array($slug, $installed, true) || !isset($plugins[$slug])) {
                $errors[$slug] = 'Plugin is missing or not installed: ' . $slug;
            } else {
                foreach ($plugins[$slug]['requires'] ?? [] as $requirement) {
                    [$dependency, $version] = [$requirement[0], $requirement[1] ?? '0'];
                    if (!$visit($dependency)) {
                        $errors[$slug] = 'Unavailable dependency: ' . $dependency;
                    } elseif (version_compare($plugins[$dependency]['version'] ?? '0', $version, '<')) {
                        $errors[$slug] = 'Requires ' . $dependency . ' ' . $version;
                    }
                }
            }
            $state[$slug] = 2;
            if (isset($errors[$slug])) return false;
            $order[] = $slug;
            return true;
        };
        foreach ($installed as $slug) $visit($slug);
        return ['order' => $order, 'errors' => $errors];
    }

    public static function scanAvailable(): array
    {
        $dir = dirname(__DIR__) . '/plugins';
        $installed = ConfigLoader::get('installed_plugins', []);
        $entries = array_unique(array_merge(is_dir($dir) ? scandir($dir) : [], $installed));
        $plugins = [];
        foreach ($entries as $slug) {
            $meta = self::metadata($slug);
            if ($meta === null) {
                if (!in_array($slug, $installed, true)) continue;
                $meta = ['name' => $slug, 'description' => 'Plugin files are missing or invalid.', 'requires' => []];
            }
            $meta['slug'] = $slug;
            $meta['installed'] = in_array($slug, $installed, true);
            $meta['dependencies_met'] = self::checkDependencies($meta['requires'] ?? [], $installed);
            $meta['error'] = self::$errors[$slug] ?? null;
            $meta['can_upgrade'] = method_exists(self::pluginClass($slug), 'upgrade');
            $plugins[$slug] = $meta;
        }
        return $plugins;
    }

    public static function checkDependencies(array $requires, array $installed): array
    {
        $plugins = [];
        foreach ($installed as $slug) {
            $meta = self::metadata($slug);
            if ($meta !== null) $plugins[$slug] = $meta;
        }
        $plan = self::plan($plugins, $installed);
        $missing = [];
        foreach ($requires as $requirement) {
            [$slug, $version] = [$requirement[0], $requirement[1] ?? '0'];
            if (!isset($plugins[$slug]) || isset($plan['errors'][$slug])
                || version_compare($plugins[$slug]['version'] ?? '0', $version, '<')) {
                $missing[] = $slug . ' ' . $version;
            }
        }
        return ['met' => $missing === [], 'missing' => $missing];
    }

    public static function dependents(string $slug): array
    {
        $dependents = [];
        foreach (ConfigLoader::get('installed_plugins', []) as $installedSlug) {
            $meta = self::metadata($installedSlug);
            foreach ($meta['requires'] ?? [] as $requirement) {
                if ($requirement[0] === $slug) $dependents[] = $installedSlug;
            }
        }
        return array_values(array_unique($dependents));
    }

    public static function pluginClass(string $slug): string
    {
        $pascal = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
        return 'LiteMD\\Plugins\\' . $pascal . '\\Plugin';
    }
}
