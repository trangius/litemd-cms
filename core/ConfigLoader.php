<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Static configuration loader. Reads config.php from the project root and
// caches the result for the duration of the request. Provides typed accessors
// for common settings with sensible defaults so the CMS works out of the box
// even without a config file.
// ----------------------------------------------------------------------------
final class ConfigLoader
{
    private static ?array $config = null;

    // Default whitelist for generic file uploads (admin/api.php file-upload).
    // Intentionally excludes anything executable on the server (php, phtml,
    // phar, cgi, pl, py, sh, html, etc.). Override via the
    // 'allowed_file_extensions' key in config.php — only a user with SFTP /
    // shell access to the project root can change this. The web admin cannot.
    private const DEFAULT_ALLOWED_FILE_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'odt', 'rtf', 'txt',
        'xls', 'xlsx', 'ods', 'csv',
        'ppt', 'pptx', 'odp',
        'zip', 'tar', 'gz', '7z', 'rar',
        'mp3', 'wav', 'ogg', 'm4a', 'flac',
        'mp4', 'mov', 'webm', 'm4v',
        'epub', 'mobi',
        'json', 'xml',
    ];

    // ----------------------------------------------------------------------------
    // Load and cache the config array from the project root config.php.
    // Returns an empty array (triggering defaults) if the file is missing.
    // ----------------------------------------------------------------------------
    public static function load(): array
    {
        if (self::$config === null) {
            self::$config = self::readFresh();
        }
        return self::$config;
    }

    // ----------------------------------------------------------------------------
    // Read config.php straight from disk, bypassing both this class's request
    // cache and opcache. Used by load() to fill the cache, and by writers
    // (admin save_config, plugin setup) that must see changes written earlier
    // in the same request. Returns an empty array if the file is missing.
    // ----------------------------------------------------------------------------
    public static function readFresh(): array
    {
        $file = dirname(__DIR__) . '/config.php';
        if (!is_file($file)) {
            return [];
        }
        // Use file_get_contents + eval instead of require to bypass
        // opcache, which can serve stale config after plugin install
        $contents = file_get_contents($file);
        $contents = preg_replace('/^<\?php\s*/i', '', $contents);
        return (array) eval($contents);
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

    // ----------------------------------------------------------------------------
    // Whitelist of allowed extensions for generic file uploads. Reads
    // 'allowed_file_extensions' from config.php if set (must be an array of
    // strings); otherwise returns the secure built-in default. Returned values
    // are lowercased so callers can match against pathinfo() output directly.
    // ----------------------------------------------------------------------------
    public static function allowedFileExtensions(): array
    {
        $configured = self::get('allowed_file_extensions');
        if (is_array($configured) && $configured !== []) {
            $out = [];
            foreach ($configured as $ext) {
                if (is_string($ext) && $ext !== '') {
                    $out[] = strtolower(ltrim($ext, '.'));
                }
            }
            if ($out !== []) {
                return $out;
            }
        }
        return self::DEFAULT_ALLOWED_FILE_EXTENSIONS;
    }

    // Update the site configuration under a lock, preserving unrelated keys and history.
    // The callback mutates a fresh array by reference. No write happens if it throws.
    public static function update(callable $modify, string $logMessage): void
    {
        require_once __DIR__ . '/Storage.php';
        require_once __DIR__ . '/History.php';
        require_once __DIR__ . '/ActivityLog.php';
        require_once __DIR__ . '/OperationException.php';

        $file = dirname(__DIR__) . '/config.php';
        $lock = fopen(dirname(__DIR__) . '/.config.lock', 'c');
        if ($lock === false) {
            throw new OperationException('Could not lock config.php.', 500, 'saving config');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new OperationException('Could not lock config.php.', 500, 'saving config');
            }
            $config = self::readFresh();
            $modify($config);
            if (is_file($file) && History::record($file, 'config.php') === null) {
                throw new OperationException('Could not record config.php before saving.', 500, 'saving config');
            }
            $export = "<?php\n\nreturn " . self::export($config) . ";\n";
            if (!Storage::writeAtomic($file, $export)) {
                throw new OperationException('Could not write config.php.', 500, 'saving config');
            }
            self::$config = $config;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        ActivityLog::write($logMessage);
    }

    // Update just one plugin's settings; the callback receives that plugin's array.
    public static function updatePlugin(string $name, callable $modify, string $logMessage): void
    {
        self::update(function (array &$config) use ($name, $modify): void {
            $settings = $config['plugins'][$name] ?? [];
            $modify($settings);
            $config['plugins'][$name] = $settings;
        }, $logMessage);
    }

    // Format configuration as readable PHP arrays (also used by legacy admin callers).
    public static function export($value, int $indent = 0): string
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
            $lines[] = $inner . $key . self::export($v, $indent + 1) . ',';
        }
        return "[\n" . implode("\n", $lines) . "\n" . $pad . ']';
    }
}
