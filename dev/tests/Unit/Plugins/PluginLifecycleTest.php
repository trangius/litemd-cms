<?php
declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\ConfigLoader;
use LiteMD\Plugin;
use LiteMD\PluginLoader;
use PHPUnit\Framework\TestCase;

final class PluginLifecycleTest extends TestCase
{
    public function test_prerequisites_load_first_and_invalid_graphs_are_rejected(): void
    {
        $plugins = [
            'users' => ['version' => '1.0', 'requires' => [['mysql', '1.0']]],
            'mysql' => ['version' => '1.0'],
        ];
        $this->assertSame(['order' => ['mysql', 'users'], 'errors' => []], PluginLoader::plan($plugins, ['users', 'mysql']));
        $this->assertNotEmpty(PluginLoader::plan($plugins, ['users'])['errors']['users']);
        $plugins['mysql']['version'] = '0.5';
        $this->assertNotEmpty(PluginLoader::plan($plugins, ['users', 'mysql'])['errors']['users']);
        $plugins['mysql'] = ['version' => '1.0', 'requires' => [['users', '1.0']]];
        $this->assertSame([], PluginLoader::plan($plugins, ['users', 'mysql'])['order']);
        $this->assertFalse(PluginLoader::checkDependencies([['missing-plugin', '1.0']], ['missing-plugin'])['met']);
        $this->assertNull(PluginLoader::loadClass('../users'));
    }

    public function test_uninstall_identifies_installed_dependents(): void
    {
        $config = new \ReflectionProperty(ConfigLoader::class, 'config');
        $saved = $config->getValue();
        try {
            $config->setValue(null, ['installed_plugins' => ['mysql', 'users', 'mailerlite']]);
            $this->assertSame(['users', 'mailerlite'], PluginLoader::dependents('mysql'));
            $this->assertSame(['mailerlite'], PluginLoader::dependents('users'));
            $this->assertSame([], PluginLoader::dependents('mailerlite'));
        } finally {
            $config->setValue(null, $saved);
        }
    }

    public function test_registration_does_not_touch_database_even_for_logged_in_members(): void
    {
        $code = 'require ' . var_export(PROJECT_ROOT . '/dev/tests/bootstrap.php', true) . ';'
            . '$dir=sys_get_temp_dir()."/litemd-bootstrap-".bin2hex(random_bytes(5)); mkdir($dir); session_save_path($dir); session_start();'
            . '$_SESSION["user_id"]=12;'
            . '(new ReflectionProperty(\LiteMD\ConfigLoader::class,"config"))->setValue(null,["installed_plugins"=>["mailerlite","users","mysql"],"plugins"=>["mysql"=>["host"=>"127.0.0.1;port=1"]]]);'
            . '\LiteMD\PluginLoader::loadInstalled();'
            . 'echo json_encode([\LiteMD\PluginLoader::errors(),array_column(\LiteMD\Plugin::advancedTabs(),"slug")]);'
            . 'session_destroy(); rmdir($dir);';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
        $this->assertSame(0, $status);
        [$errors, $tabs] = json_decode(implode('', $out), true);
        $this->assertSame([], $errors);
        $this->assertContains('mysql', $tabs);
        $this->assertContains('users-smtp', $tabs);
        $this->assertContains('mailerlite', $tabs);
    }

    public function test_explicit_upgrade_repairs_partial_schema_and_can_be_repeated(): void
    {
        require_once PROJECT_ROOT . '/plugins/users/Plugin.php';
        $services = new \ReflectionProperty(Plugin::class, 'services');
        $saved = $services->getValue();
        $pdo = new class {
            public array $columns = ['reset_token'];
            public array $changes = [];
            public function query($sql) {
                preg_match("/LIKE '([^']+)'/", $sql, $match);
                return new class(in_array($match[1], $this->columns, true)) {
                    private bool $exists;
                    public function __construct($exists) { $this->exists = $exists; }
                    public function fetchAll() { return $this->exists ? [['Field' => 'present']] : []; }
                };
            }
            public function exec($sql) {
                $this->changes[] = $sql;
                $this->columns[] = 'reset_token_expires_at';
            }
        };
        try {
            Plugin::addService('database', fn() => $pdo);
            \LiteMD\Plugins\Users\Plugin::upgrade();
            \LiteMD\Plugins\Users\Plugin::upgrade();
            $this->assertSame(['ALTER TABLE users ADD COLUMN reset_token_expires_at DATETIME DEFAULT NULL'], $pdo->changes);
        } finally {
            $services->setValue(null, $saved);
        }
    }
}
