<?php

declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\ConfigLoader;
use LiteMD\OperationException;
use LiteMD\Plugin as Registry;
use LiteMD\Plugins\Mailerlite\Client;
use LiteMD\Plugins\Mailerlite\Plugin;
use LiteMD\Plugins\Mailerlite\Synchronizer;
use PHPUnit\Framework\TestCase;

// Real SQL against an in-memory database; the only substitute is the HTTP transport.
final class MailerliteSyncTest extends TestCase
{
    private \PDO $db;
    private Synchronizer $sync;
    private array $responses = [];
    private array $requests = [];
    private ?array $savedServices = null;
    private ?array $savedConfig = null;
    private array $savedSession = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) $this->markTestSkipped('PDO SQLite is needed for isolated sync tests.');
        require_once PROJECT_ROOT . '/plugins/mailerlite/Plugin.php';
        $this->savedServices = (new \ReflectionProperty(Registry::class, 'services'))->getValue();
        $this->savedConfig = (new \ReflectionProperty(ConfigLoader::class, 'config'))->getValue();
        $this->savedSession = $_SESSION ?? [];
        (new \ReflectionProperty(ConfigLoader::class, 'config'))->setValue(null, ['plugins' => ['mailerlite' => ['api_key' => 'fixture-key']]]);
        $_SESSION = [];
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, newsletter INTEGER DEFAULT 0)');
        $this->db->exec("INSERT INTO users VALUES (1, 'one@example.org', 0), (2, 'two@example.org', 1), (4, 'four@example.org', 1)");
        $client = new Client('fixture-key', function ($method, $endpoint, $body) {
            $this->requests[] = [$method, $endpoint, $body];
            if ($this->responses === []) throw new \RuntimeException('Unexpected HTTP request in test');
            return array_shift($this->responses);
        });
        $this->sync = new Synchronizer($this->db, $client);
        Registry::addService('mailerlite', fn() => $this->sync);
    }

    protected function tearDown(): void
    {
        if ($this->savedServices === null) return;
        (new \ReflectionProperty(Registry::class, 'services'))->setValue(null, $this->savedServices);
        (new \ReflectionProperty(ConfigLoader::class, 'config'))->setValue(null, $this->savedConfig);
        $_SESSION = $this->savedSession;
    }

    private function remote(string $status, string $email = 'one@example.org'): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => ['id' => '42', 'email' => $email, 'status' => $status]])];
    }

    private function flags(): array
    {
        return $this->db->query('SELECT newsletter FROM users ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_failed_registration_does_not_set_local_flag_or_sync_marker(): void
    {
        $this->responses = [['status' => 503, 'body' => '{"message":"down"}']];
        Plugin::onUserRegistered(['user_id' => 1, 'email' => 'one@example.org']);
        $this->assertSame([0, 1, 1], $this->flags());
        $this->assertArrayNotHasKey('newsletter_synced', $_SESSION);
        $this->assertSame('POST', $this->requests[0][0]);
    }

    public function test_registration_stores_confirmed_status_including_unconfirmed(): void
    {
        $this->responses = [$this->remote('unconfirmed'), $this->remote('active')];
        Plugin::onUserRegistered(['user_id' => 1, 'email' => 'one@example.org']);
        $this->assertSame([0, 1, 1], $this->flags());
        $this->assertSame(1, $_SESSION['newsletter_synced']);
        Plugin::onUserRegistered(['user_id' => 1, 'email' => 'one@example.org']);
        $this->assertSame([1, 1, 1], $this->flags());
    }

    public function test_failed_login_sync_leaves_subscription_and_marker_unchanged(): void
    {
        $this->responses = [['status' => 401, 'body' => '{"message":"Unauthenticated"}']];
        $this->assertFalse(Plugin::syncOnLogin(2));
        $this->assertSame([0, 1, 1], $this->flags());
        $this->assertArrayNotHasKey('newsletter_synced', $_SESSION);
    }

    public function test_http_errors_unknown_status_and_malformed_success_never_change_local_data(): void
    {
        $failures = array_map(fn($status) => ['status' => $status, 'body' => '{"data":{"status":"active"}}'], [0, 202, 401, 403, 404, 422, 429, 500]);
        $failures[] = ['status' => 200, 'body' => '{'];
        $failures[] = ['status' => 200, 'body' => '{}'];
        $failures[] = $this->remote('unexpected');
        $failures[] = $this->remote('active', 'someone-else@example.org');
        foreach ($failures as $failure) {
            $this->responses = [$failure];
            try {
                $this->sync->setSubscription(1, true);
                $this->fail('Invalid response accepted');
            } catch (OperationException $e) {
                $this->assertSame([0, 1, 1], $this->flags());
            }
        }
    }

    public function test_unsubscribe_uses_remote_id_and_does_not_write_locally_when_put_fails(): void
    {
        $this->responses = [$this->remote('active', 'two@example.org'), ['status' => 422, 'body' => '{}']];
        try {
            $this->sync->setSubscription(2, false);
            $this->fail('Failed PUT accepted');
        } catch (OperationException $e) {
            $this->assertSame([0, 1, 1], $this->flags());
        }
        $this->assertSame(['PUT', 'subscribers/42', ['status' => 'unsubscribed']], $this->requests[1]);
    }

    public function test_manual_sync_uses_mailerlite_values_and_confirmed_absence(): void
    {
        $this->responses = [$this->remote('active'), $this->remote('unsubscribed', 'two@example.org'), ['status' => 404, 'body' => '']];
        $a = $this->sync->syncNext(0);
        $b = $this->sync->syncNext($a['after_id'], $a['max_id']);
        $c = $this->sync->syncNext($b['after_id'], $b['max_id']);
        $this->assertSame([1, 0, 0], $this->flags());
        $this->assertSame(3, $a['checked'] + $b['checked'] + $c['checked']);
        $this->assertSame(3, $a['updated'] + $b['updated'] + $c['updated']);
        $this->assertTrue($c['done']);
        $this->assertSame(['GET', 'GET', 'GET'], array_column($this->requests, 0));
    }

    public function test_interrupted_sync_can_retry_same_member_and_counts_only_corrections(): void
    {
        $this->responses = [$this->remote('active'), ['status' => 429, 'body' => '{}'], $this->remote('active', 'two@example.org')];
        $first = $this->sync->syncNext(0);
        try {
            $this->sync->syncNext($first['after_id'], $first['max_id']);
            $this->fail('Rate limit ignored');
        } catch (OperationException $e) {
            $this->assertSame([1, 1, 1], $this->flags());
        }
        $retry = $this->sync->syncNext($first['after_id'], $first['max_id']);
        $this->assertSame(2, $retry['after_id']);
        $this->assertSame(0, $retry['updated']);
    }

    public function test_refused_resubscription_keeps_the_remote_inactive_status(): void
    {
        $this->responses = [$this->remote('unsubscribed', 'two@example.org')];
        $this->assertSame(0, $this->sync->setSubscription(2, true));
        $this->assertSame([0, 0, 1], $this->flags());
    }

    public function test_webhook_sync_reads_current_remote_status_instead_of_old_event_value(): void
    {
        $this->responses = [$this->remote('active')];
        $this->sync->syncEmail('one@example.org');
        $this->assertSame([1, 1, 1], $this->flags());
        $this->assertSame('GET', $this->requests[0][0]);
    }

    public function test_database_failure_does_not_attempt_to_undo_mailerlite(): void
    {
        $this->db->exec("CREATE TRIGGER fail_update BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->responses = [$this->remote('active')];
        try {
            $this->sync->setSubscription(1, true);
            $this->fail('Database failure ignored');
        } catch (\PDOException $e) {
            $this->assertSame([0, 1, 1], $this->flags());
            $this->assertCount(1, $this->requests);
        }
    }

    public function test_sync_action_rejects_editors_before_accessing_database_or_mailerlite(): void
    {
        $code = 'require ' . var_export(PROJECT_ROOT . '/dev/tests/bootstrap.php', true) . ';'
            . 'require ' . var_export(PROJECT_ROOT . '/plugins/mailerlite/Plugin.php', true) . ';'
            . '\\LiteMD\\Plugins\\Mailerlite\\Plugin::register();'
            . '\\LiteMD\\Plugin::dispatchApiAction("mailerlite-sync","POST",[],"editor");';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
        $this->assertSame(0, $status);
        $this->assertSame(['ok' => false, 'error' => 'Access denied.'], json_decode(implode('', $out), true));
    }

    public function test_remote_reply_for_an_old_email_cannot_change_a_renamed_member(): void
    {
        $client = new Client('fixture-key', function () {
            $this->db->exec("UPDATE users SET email = 'changed@example.org' WHERE id = 1");
            return $this->remote('active');
        });
        $sync = new Synchronizer($this->db, $client);
        $this->assertSame(0, $sync->syncUser(1));
        $this->assertSame([0, 1, 1], $this->flags());
    }

}
