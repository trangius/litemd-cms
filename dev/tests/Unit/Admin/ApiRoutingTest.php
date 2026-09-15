<?php

declare(strict_types=1);
namespace LiteMD\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

final class ApiRoutingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/litemd-api-' . bin2hex(random_bytes(6));
        foreach (['core', 'admin'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(PROJECT_ROOT . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') continue;
                $target = $this->root . substr($file->getPathname(), strlen(PROJECT_ROOT));
                if (!is_dir(dirname($target))) mkdir(dirname($target), 0775, true);
                copy($file->getPathname(), $target);
            }
        }
        mkdir($this->root . '/content/staging/images/album', 0775, true);
        mkdir($this->root . '/content/staging/files', 0775, true);
        file_put_contents($this->root . '/content/staging/index.md', '# Home');
        file_put_contents($this->root . '/content/staging/about.md', '# About');
        file_put_contents($this->root . '/content/staging/_main.menu', '-Home:index');
        file_put_contents($this->root . '/admin/admins.htpasswd', "editor:unused:editor\nadmin:unused:admin\nsuperadmin:unused:superadmin\n");
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->root);
    }

    private function request(string $method, string $action, ?string $role = 'editor', array $payload = [], array $extra = []): array
    {
        $command = [PHP_BINARY, PROJECT_ROOT . '/dev/tests/fixtures/admin-request.php', $this->root];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode(['method' => $method, 'action' => $action, 'role' => $role, 'payload' => $payload] + $extra));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output . $errors);
        $this->assertSame('', $errors);
        return $result;
    }

    public function test_authentication_csrf_and_route_roles_precede_handlers(): void
    {
        $this->assertSame(401, $this->request('GET', 'list', null)['status']);
        $this->assertSame(403, $this->request('POST', 'save')['status']);
        foreach (['plugin-list', 'admins-list', 'advanced-settings-get'] as $action) {
            $this->assertSame(403, $this->request('GET', $action)['status']);
        }
        foreach (['plugin-install', 'plugin-upgrade', 'plugin-uninstall-manifest', 'plugin-uninstall-execute', 'admins-add', 'advanced-settings-save'] as $action) {
            $this->assertSame(403, $this->request('POST', $action, 'editor', ['csrf' => 'fixture-csrf'])['status']);
        }
        $this->assertSame(200, $this->request('GET', 'advanced-settings-get', 'admin')['status']);
        $this->assertSame(200, $this->request('GET', 'plugin-list', 'superadmin')['status']);
        $this->assertSame(405, $this->request('GET', 'logout')['status']);
        $this->assertSame(403, $this->request('POST', 'logout', null)['status']);
        $logout = $this->request('POST', 'logout', null, ['csrf' => 'fixture-csrf']);
        $this->assertSame(200, $logout['status']);
        $this->assertFalse($logout['loggedIn']);
    }

    public function test_pages_save_conflicts_and_operation_errors_keep_their_responses(): void
    {
        $listed = $this->request('GET', 'list');
        $this->assertContains('about.md', $listed['body']['files']);
        $payload = ['csrf' => 'fixture-csrf', 'path' => 'about.md', 'content' => '# Changed', 'baseHash' => sha1('# About')];
        $saved = $this->request('POST', 'save', 'editor', $payload);
        $this->assertSame(200, $saved['status']);
        $this->assertSame(sha1('# Changed'), $saved['body']['contentHash']);
        $payload['content'] = '# Stale edit';
        $conflict = $this->request('POST', 'save', 'editor', $payload);
        $this->assertSame(409, $conflict['status']);
        $this->assertSame('# Changed', $conflict['body']['serverContent']);
        $bad = $this->request('POST', 'delete', 'editor', ['csrf' => 'fixture-csrf', 'path' => 'index.md']);
        $this->assertSame(400, $bad['status']);
        $this->assertFileExists($this->root . '/content/staging/index.md');
    }

    public function test_shared_media_handlers_preserve_folder_noops_and_multipart_csrf(): void
    {
        $noop = $this->request('POST', 'image-move-folder', 'editor', ['csrf' => 'fixture-csrf', 'from' => 'album', 'to' => '']);
        $this->assertSame(['ok' => true, 'from' => 'album', 'to' => 'album', 'unchanged' => true], $noop['body']);
        foreach (['image', 'file'] as $prefix) {
            $created = $this->request('POST', $prefix . '-create-folder', 'editor', ['csrf' => 'fixture-csrf', 'path' => 'new']);
            $this->assertTrue($created['body']['ok']);
            $this->assertSame(403, $this->request('POST', $prefix . '-upload')['status']);
            // Invalid JSON is ignored for multipart requests; they use $_POST.
            $upload = $this->request('POST', $prefix . '-upload', 'editor', ['csrf' => 'fixture-csrf'], ['raw' => '{']);
            $this->assertSame(400, $upload['status']);
            $this->assertStringContainsString('uploaded', $upload['body']['error']);
        }
    }

    public function test_plugin_fallback_preserves_payload_roles_and_csrf(): void
    {
        $extra = ['plugin' => true];
        $payload = ['csrf' => 'fixture-csrf', 'value' => 'injected'];
        $this->assertSame(403, $this->request('POST', 'fixture-action', 'editor', $payload, $extra)['status']);
        $this->assertSame(403, $this->request('POST', 'fixture-action', 'superadmin', [], $extra)['status']);
        $result = $this->request('POST', 'fixture-action', 'superadmin', $payload, $extra);
        $this->assertSame(['ok' => true, 'value' => 'injected'], $result['body']);
        $this->assertSame(400, $this->request('GET', 'unknown')['status']);
    }
}
