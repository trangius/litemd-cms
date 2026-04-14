<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Static configuration loader. Reads config.php from the project root and
// caches the result for the duration of the request. Provides typed accessors
// for common settings with sensible defaults so the CMS works out of the box
// even without a config file.
// ----------------------------------------------------------------------------
final class Config
{
    private static ?array $config = null;

    // ----------------------------------------------------------------------------
    // Load and cache the config array from the project root config.php.
    // Returns an empty array (triggering defaults) if the file is missing.
    // ----------------------------------------------------------------------------
    public static function load(): array
    {
        if (self::$config === null) {
            $file = dirname(__DIR__) . '/config.php';
            self::$config = is_file($file) ? (array) require $file : [];
        }
        return self::$config;
    }

    // ----------------------------------------------------------------------------
    // Get a single config value by key, with an optional default.
    // ----------------------------------------------------------------------------
    public static function get(string $key, $default = null)
    {
        $config = self::load();
        return $config[$key] ?? $default;
    }

    // ----------------------------------------------------------------------------
    // Get a plugin's config (the 'plugins.<name>' section of config.php).
    // ----------------------------------------------------------------------------
    public static function getPluginConfig(string $name, $default = [])
    {
        $plugins = self::get('plugins', []);
        return $plugins[$name] ?? $default;
    }

    // ----------------------------------------------------------------------------
    // Return the storage prefix for localStorage keys and cookies.
    // ----------------------------------------------------------------------------
    public static function storagePrefix(): string
    {
        return (string) self::get('storage_prefix', 'litemd');
    }
}
