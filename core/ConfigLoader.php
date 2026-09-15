<?php

declare(strict_types=1);

namespace LiteMD;

// Read and cache root config.php for the request; accessors supply defaults.
final class ConfigLoader
{
    private static ?array $config = null;

    // Default file-upload extensions. Override with allowed_file_extensions in config.php;
    // the web admin cannot change this list.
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

    // Cache config.php for the request; return [] if missing.
    public static function load(): array
    {
        if (self::$config === null) {
            self::$config = self::readFresh();
        }
        return self::$config;
    }

    // Read config.php from disk, bypassing the request cache and opcache. Return [] if
    // missing.
    public static function readFresh(): array
    {
        $file = dirname(__DIR__) . '/config.php';
        if (!is_file($file)) {
            return [];
        }
        // Evaluate freshly read config to bypass stale opcache entries.
        $contents = file_get_contents($file);
        $contents = preg_replace('/^<\?php\s*/i', '', $contents);
        return (array) eval($contents);
    }

    // Get a single config value by key, with an optional default.
    public static function get(string $key, $default = null)
    {
        $config = self::load();
        return $config[$key] ?? $default;
    }

    // Get a plugin's config (the 'plugins.<name>' section of config.php).
    public static function getPluginConfig(string $name, $default = [])
    {
        $plugins = self::get('plugins', []);
        return $plugins[$name] ?? $default;
    }

    // Return the storage prefix for localStorage keys and cookies.
    public static function storagePrefix(): string
    {
        return (string) self::get('storage_prefix', 'litemd');
    }

    // Return lowercase upload extensions from config.php, or the built-in defaults.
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

    // Lock and read fresh config, pass it by reference to modify(), then record and save
    // it. A thrown callback cancels the write.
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
