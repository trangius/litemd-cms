<?php
declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\Plugin;
use PHPUnit\Framework\TestCase;

final class PluginEventsTest extends TestCase
{
    public function test_events_preserve_context_and_order_without_rendering_returns(): void
    {
        $listeners = new \ReflectionProperty(Plugin::class, 'listeners');
        $slots = new \ReflectionProperty(Plugin::class, 'slots');
        $savedListeners = $listeners->getValue();
        $savedSlots = $slots->getValue();
        $calls = [];
        $context = ['user_id' => 42, 'email' => 'member@example.org'];
        try {
            Plugin::addToSlot('fixture-event', fn() => 'slot HTML');
            Plugin::addListener('fixture-event', function ($ctx) use (&$calls) {
                $calls[] = ['first', $ctx];
                return 'must not be rendered';
            });
            Plugin::addListener('fixture-event', function ($ctx) use (&$calls) {
                $calls[] = ['second', $ctx];
            });
            ob_start();
            try {
                Plugin::dispatchEvent('fixture-missing');
                Plugin::dispatchEvent('fixture-event', $context);
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $this->assertSame('', $output);
            $this->assertSame([['first', $context], ['second', $context]], $calls);
        } finally {
            $listeners->setValue(null, $savedListeners);
            $slots->setValue(null, $savedSlots);
        }
    }

    public function test_registration_notifies_mailerlite_and_survives_remote_failure(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('PDO SQLite is needed for isolated registration tests.');
        }
        // A separate process provides an active session without PHPUnit output.
        $code = 'require ' . var_export(PROJECT_ROOT . '/dev/tests/bootstrap.php', true) . ';' . <<<'PHP'
require PROJECT_ROOT . '/plugins/users/Auth.php';
require PROJECT_ROOT . '/plugins/mailerlite/Plugin.php';
use LiteMD\Plugin as Registry;
use LiteMD\Plugins\Users\Auth;
use LiteMD\Plugins\Mailerlite\{Plugin, Client, Synchronizer};
$dir = sys_get_temp_dir() . '/litemd-events-' . bin2hex(random_bytes(6));
mkdir($dir);
session_save_path($dir);
session_start();
try {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password TEXT, newsletter INTEGER DEFAULT 0)');
    (new ReflectionProperty(\LiteMD\ConfigLoader::class, 'config'))->setValue(null, ['plugins' => ['mailerlite' => ['api_key' => 'fixture-key']]]);
    Plugin::register();
    Registry::addService('database', fn() => $db);
    $requests = [];
    $client = new Client('fixture-key', function ($method, $endpoint, $body) use (&$requests) {
        $requests[] = [$method, $endpoint, $body['email']];
        if (count($requests) === 2) return ['status' => 503, 'body' => '{}'];
        return ['status' => 201, 'body' => json_encode(['data' => ['id' => 'remote-1', 'email' => $body['email'], 'status' => 'active']])];
    });
    Registry::addService('mailerlite', fn() => new Synchronizer($db, $client));
    $events = [];
    Registry::addListener('user-registered', function ($ctx) use (&$events) {
        $events[] = [$ctx, $_SESSION['user_id']];
        return 'must not corrupt the registration response';
    });
    ob_start();
    $success = Auth::register(' first@example.org ', 'fixture-password');
    $duplicate = Auth::register('first@example.org', 'fixture-password');
    $invalid = Auth::register('invalid', 'fixture-password');
    $remoteFailure = Auth::register('second@example.org', 'fixture-password');
    $output = ob_get_clean();
    echo json_encode([$success, $duplicate['ok'], $invalid['ok'], $remoteFailure, $events, $requests, $db->query('SELECT newsletter FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), $output]);
} finally {
    session_destroy();
    rmdir($dir);
}
PHP;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
        $this->assertSame(0, $status);
        $this->assertSame([
            ['ok' => true], false, false, ['ok' => true],
            [[['user_id' => 1, 'email' => 'first@example.org'], 1], [['user_id' => 2, 'email' => 'second@example.org'], 2]],
            [['POST', 'subscribers', 'first@example.org'], ['POST', 'subscribers', 'second@example.org']],
            [1, 0], '',
        ], json_decode(implode('', $out), true));
    }
}
