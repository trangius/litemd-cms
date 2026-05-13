<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Mysql;

use LiteMD\Plugin as PluginRegistry;
use LiteMD\ConfigLoader;

// MySQL plugin.
// Exposes the shared database service and stores its settings in config.php.
class Plugin
{
    private static ?\PDO $pdo = null;

    // Plugin metadata.
    public static function meta(): array
    {
        return [
            'name'        => 'MySQL',
            'version'     => '1.0',
            'description' => 'MySQL database connection service for plugins that need a database.',
            'author'      => 'LiteMD',
            'requires'    => [],
            'setup_fields' => [
                ['name' => 'db_name', 'label' => 'Database name',  'type' => 'text', 'default' => 'litemd', 'required' => true],
                ['name' => 'db_host', 'label' => 'Host',           'type' => 'text', 'default' => 'localhost'],
                ['name' => 'db_user', 'label' => 'MySQL user',     'type' => 'text', 'default' => 'root'],
                ['name' => 'db_pass', 'label' => 'MySQL password', 'type' => 'password', 'default' => ''],
            ],
        ];
    }

    // Save the database settings and create the database if needed.
    public static function setup(array $data = []): string
    {
        // Read the submitted values and fill in defaults.
        $host = trim((string) ($data['db_host'] ?? 'localhost')) ?: 'localhost';
        $name = trim((string) ($data['db_name'] ?? 'litemd')) ?: 'litemd';
        $user = trim((string) ($data['db_user'] ?? 'root')) ?: 'root';
        $pass = (string) ($data['db_pass'] ?? '');

        // Save the settings into config.php.
        $configFile = dirname(__DIR__, 2) . '/config.php';
        $config = is_file($configFile) ? (array) require $configFile : [];
        if (!isset($config['plugins'])) {
            $config['plugins'] = [];
        }
        $config['plugins']['mysql'] = [
            'host' => $host,
            'name' => $name,
            'user' => $user,
            'pass' => $pass,
        ];
        self::writeMainConfig($configFile, $config);

        // Connect without a database name so we can check first.
        $pdo = new \PDO(
            'mysql:host=' . $host . ';charset=utf8mb4',
            $user,
            $pass,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        // Check whether the database already exists.
        $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
        $stmt->execute([$name]);
        $exists = (bool) $stmt->fetch();

        $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $name . '`');

        if ($exists) {
            return 'Connected to existing database "' . $name . '".';
        }
        return 'Created new database "' . $name . '".';
    }

    // Return the uninstall actions.
    public static function uninstall(): array
    {
        return [
            [
                'description' => 'Remove DB credentials from config. The database itself is NOT deleted — drop it manually in MySQL if needed.',
                'destructive' => false,
                'execute'     => function () {
                    // Remove the stored MySQL settings.
                    $configFile = dirname(__DIR__, 2) . '/config.php';
                    if (is_file($configFile)) {
                        $config = (array) require $configFile;
                        if (isset($config['plugins']['mysql'])) {
                            unset($config['plugins']['mysql']);
                        }
                        self::writeMainConfig($configFile, $config);
                    }

                    // Drop the cached connection.
                    self::$pdo = null;
                },
            ],
        ];
    }

    // Register the database service and the admin settings tab.
    public static function register(): void
    {
        PluginRegistry::addService('database', [self::class, 'connect']);

        // Add the Advanced tab.
        PluginRegistry::addAdvancedTab([
            'slug'  => 'mysql',
            'label' => 'MySQL',
            'file'  => __DIR__ . '/admin/settings.php',
        ]);

        // Add the settings save action.
        PluginRegistry::addApiAction('mysql-settings-save', [self::class, 'apiSaveSettings'], 'POST');
    }

    // Save settings from the admin panel.
    public static function apiSaveSettings(array $payload = []): void
    {
        $host = trim((string) ($payload['host'] ?? '')) ?: 'localhost';
        $name = trim((string) ($payload['name'] ?? ''));
        $user = trim((string) ($payload['user'] ?? '')) ?: 'root';
        $pass = (string) ($payload['pass'] ?? '');

        if ($name === '') {
            editor_error_response('Database name is required.', 400, 'saving MySQL settings');
            return;
        }

        // Update the stored settings.
        $configFile = dirname(__DIR__, 2) . '/config.php';
        $config = is_file($configFile) ? (array) require $configFile : [];
        if (!isset($config['plugins'])) {
            $config['plugins'] = [];
        }
        $config['plugins']['mysql'] = [
            'host' => $host,
            'name' => $name,
            'user' => $user,
            'pass' => $pass,
        ];
        self::writeMainConfig($configFile, $config);

        // Force the next request to reconnect.
        self::$pdo = null;

        editor_log('MySQL settings updated');
        editor_json_response(['ok' => true]);
    }

    // Return the shared PDO connection.
    public static function connect(): \PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $config = self::loadConfig();

        $dsn = 'mysql:host=' . $config['host']
             . ';dbname=' . $config['name']
             . ';charset=utf8mb4';

        self::$pdo = new \PDO($dsn, $config['user'], $config['pass'], [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        return self::$pdo;
    }

    // Read the stored MySQL settings.
    private static function loadConfig(): array
    {
        $pluginConfig = ConfigLoader::getPluginConfig('mysql', []);

        return [
            'host' => (string) ($pluginConfig['host'] ?? 'localhost'),
            'name' => (string) ($pluginConfig['name'] ?? ''),
            'user' => (string) ($pluginConfig['user'] ?? 'root'),
            'pass' => (string) ($pluginConfig['pass'] ?? ''),
        ];
    }

    // Write the full config array back to config.php.
    private static function writeMainConfig(string $configFile, array $config): void
    {
        // Use the short array exporter when it is available.
        if (function_exists('var_export_short')) {
            $export = "<?php\n\nreturn " . var_export_short($config) . ";\n";
        } else {
            $export = "<?php\n\nreturn " . var_export($config, true) . ";\n";
        }

        $result = file_put_contents($configFile, $export);
        if ($result === false) {
            throw new \RuntimeException('Could not write config.php');
        }
    }
}
