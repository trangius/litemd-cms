<?php
declare(strict_types=1);

namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\Content;
use LiteMD\Plugin;
use LiteMD\Plugins\Gallery\Plugin as Gallery;
use LiteMD\Plugins\Mailerlite\Plugin as Mailerlite;
use PHPUnit\Framework\TestCase;

final class PluginSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        require_once PROJECT_ROOT . '/plugins/gallery/Plugin.php';
        require_once PROJECT_ROOT . '/plugins/mailerlite/Plugin.php';
    }

    public function test_api_dispatch_checks_role_before_running_handler(): void
    {
        $code = 'require ' . var_export(PROJECT_ROOT . '/core/Plugin.php', true) . ';'
            . 'require_once ' . var_export(PROJECT_ROOT . '/core/Http.php', true) . ';'
            . '\LiteMD\Plugin::addApiAction("settings", function () {echo "HANDLER RAN";}, "POST", ["admin"]);'
            . '\LiteMD\Plugin::dispatchApiAction("settings", "POST", [], "editor");';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $output, $status);
        $this->assertSame(0, $status);
        $this->assertSame(['ok' => false, 'error' => 'Access denied.'], json_decode(implode("\n", $output), true));
        $ran = false;
        Plugin::addApiAction('test-settings', function () use (&$ran) { $ran = true; }, 'POST', ['admin']);
        $this->assertTrue(Plugin::dispatchApiAction('test-settings', 'POST', [], 'admin'));
        $this->assertTrue($ran);
    }

    public function test_gallery_rejects_traversal_and_symlinks(): void
    {
        $dir = sys_get_temp_dir() . '/litemd-gallery-' . bin2hex(random_bytes(6));
        mkdir($dir . '/_plugins/gallery', 0775, true);
        $previous = Content::current();
        Content::setCurrent($dir);
        file_put_contents($dir . '/victim.json', '{"private":true}');
        symlink($dir . '/victim.json', $dir . '/_plugins/gallery/link.json');
        $read = new \ReflectionMethod(Gallery::class, 'loadGallery');
        $write = new \ReflectionMethod(Gallery::class, 'saveGallery');
        try {
            foreach (['../victim', 'link', '/victim', 'a/b', '..', "a\0b"] as $slug) {
                $this->assertNull($read->invoke(null, $slug), $slug);
                $this->assertFalse($write->invoke(null, $slug, ['images' => []]), $slug);
            }
            $this->assertSame('{"private":true}', file_get_contents($dir . '/victim.json'));
            file_put_contents($dir . '/_plugins/gallery/safe-gallery.json', '{"images":[]}');
            $this->assertSame(['images' => []], $read->invoke(null, 'safe-gallery'));
        } finally {
            Content::setCurrent($previous);
            unlink($dir . '/_plugins/gallery/link.json');
            @unlink($dir . '/_plugins/gallery/safe-gallery.json');
            unlink($dir . '/victim.json');
            rmdir($dir . '/_plugins/gallery');
            rmdir($dir . '/_plugins');
            rmdir($dir);
        }
    }

    public function test_webhook_requires_signature_over_exact_bytes(): void
    {
        $raw = '{"event":"subscriber.unsubscribed","email":"member@example.org"}';
        $signature = hash_hmac('sha256', $raw, 'test-secret');
        $this->assertTrue(Mailerlite::verifyWebhook($raw, $signature, 'test-secret'));
        $this->assertFalse(Mailerlite::verifyWebhook($raw . ' ', $signature, 'test-secret'));
        $this->assertFalse(Mailerlite::verifyWebhook($raw, '', 'test-secret'));
        $this->assertFalse(Mailerlite::verifyWebhook($raw, $signature, ''));
        $this->assertSame(0, Mailerlite::webhookSubscription(json_decode($raw, true)));
        $this->assertSame(1, Mailerlite::webhookSubscription(['event' => 'subscriber.updated', 'status' => 'active']));
        $this->assertNull(Mailerlite::webhookSubscription(['event' => 'subscriber.updated']));
        $this->assertNull(Mailerlite::webhookSubscription(['event' => 'subscriber.added_to_group', 'status' => 'active']));
    }
}
