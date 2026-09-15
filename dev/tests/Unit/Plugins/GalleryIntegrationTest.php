<?php
declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use PHPUnit\Framework\TestCase;

// Run real admin operations in a disposable site, including its history store.
final class GalleryIntegrationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/litemd-gallery-site-' . bin2hex(random_bytes(6));
        foreach (['core', 'admin', 'admin/lib', 'plugins/gallery', 'content/staging/_plugins/gallery', 'content/staging/images/dest', 'content/public/_plugins/gallery'] as $dir) {
            mkdir($this->root . '/' . $dir, 0775, true);
        }
        $sources = array_merge(glob(PROJECT_ROOT . '/core/*.php'), glob(PROJECT_ROOT . '/admin/lib/*.php'), [
            PROJECT_ROOT . '/admin/bootstrap.php', PROJECT_ROOT . '/admin/history.php',
            PROJECT_ROOT . '/admin/publish.php', PROJECT_ROOT . '/plugins/gallery/Plugin.php',
        ]);
        foreach ($sources as $file) copy($file, $this->root . substr($file, strlen(PROJECT_ROOT)));
        file_put_contents($this->root . '/content/staging/index.md', '<gallery>album</gallery>');
        file_put_contents($this->root . '/content/staging/images/photo.jpg', 'image fixture');
        $gallery = json_encode(['images' => [
            ['src' => 'images/photo.jpg'], ['src' => '/content/images/photo.jpg'],
            ['src' => '/images/folder/child.jpg'], ['src' => 'images/folders/other.jpg'],
        ]]);
        file_put_contents($this->root . '/content/staging/_plugins/gallery/album.json', $gallery);
        file_put_contents($this->root . '/content/public/_plugins/gallery/album.json', $gallery);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->root);
    }

    private function runOperation(string $operation): array
    {
        $code = 'require ' . var_export($this->root . '/admin/bootstrap.php', true) . ';'
            . 'require ' . var_export($this->root . '/plugins/gallery/Plugin.php', true) . ';'
            . '\LiteMD\Plugins\Gallery\Plugin::register(); $staging=\LiteMD\Content::stagingDir();'
            . 'try {' . $operation . '} catch (\\EditorOperationException $e) { echo json_encode(["ok"=>false,"error"=>$e->getMessage()]); }';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
        clearstatcache(); // The child process may have moved or removed directories.
        $this->assertSame(0, $status);
        $decoded = json_decode(implode('', $out), true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    public function test_delete_endpoint_blocks_images_used_only_in_galleries(): void
    {
        $result = $this->runOperation('echo json_encode(editor_delete_media_file($staging,"images","photo.jpg"));');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('_plugins/gallery/album.json', $result['error']);
        $this->assertFileExists($this->root . '/content/staging/images/photo.jpg');
    }

    public function test_image_move_updates_gallery_data_and_preserves_published_snapshot(): void
    {
        $result = $this->runOperation('echo json_encode(editor_move_media_file($staging,"images","photo.jpg","dest"));');
        $this->assertTrue($result['ok']);
        $this->assertContains('_plugins/gallery/album.json', $result['updatedPages']);
        $this->assertFileExists($this->root . '/content/staging/images/dest/photo.jpg');
        $staged = json_decode(file_get_contents($this->root . '/content/staging/_plugins/gallery/album.json'), true);
        $published = json_decode(file_get_contents($this->root . '/content/public/_plugins/gallery/album.json'), true);
        $this->assertSame('images/dest/photo.jpg', $staged['images'][0]['src']);
        $this->assertSame('/content/images/dest/photo.jpg', $staged['images'][1]['src']);
        $this->assertSame('images/photo.jpg', $published['images'][0]['src']);
    }

    public function test_folder_rewrites_use_explicit_content_context_and_exact_prefix(): void
    {
        $result = $this->runOperation('\LiteMD\Content::setCurrent(\LiteMD\Content::publicDir());'
            . '$updated=editor_update_media_reference_prefix($staging,"images","folder","moved");'
            . 'echo json_encode([$updated,editor_check_media_references($staging,"images","moved/child.jpg")]);');
        $this->assertSame([['_plugins/gallery/album.json'], ['_plugins/gallery/album.json']], $result);
        $staged = json_decode(file_get_contents($this->root . '/content/staging/_plugins/gallery/album.json'), true);
        $this->assertSame('/images/moved/child.jpg', $staged['images'][2]['src']);
        $this->assertSame('images/folders/other.jpg', $staged['images'][3]['src']);
    }

    private function useLegacyStorage(): void
    {
        foreach (['staging', 'public'] as $tree) {
            rename($this->root . '/content/' . $tree . '/_plugins/gallery', $this->root . '/content/' . $tree . '/galleries');
        }
    }

    public function test_upgrade_preserves_each_snapshot_and_is_repeatable(): void
    {
        $this->useLegacyStorage();
        $public = '{"images":[{"src":"images/published.jpg"}]}';
        file_put_contents($this->root . '/content/public/galleries/album.json', $public);
        $staged = file_get_contents($this->root . '/content/staging/galleries/album.json');
        // Registration and reads continue to work without performing migration.
        $result = $this->runOperation('echo json_encode(editor_check_media_references($staging,"images","photo.jpg"));');
        $this->assertSame(['galleries/album.json'], $result);
        $this->assertDirectoryExists($this->root . '/content/staging/galleries');
        $this->runOperation('\LiteMD\Plugins\Gallery\Plugin::upgrade(); \LiteMD\Plugins\Gallery\Plugin::upgrade(); echo json_encode([]);');
        $this->assertSame($staged, file_get_contents($this->root . '/content/staging/_plugins/gallery/album.json'));
        $this->assertSame($public, file_get_contents($this->root . '/content/public/_plugins/gallery/album.json'));
        $this->assertDirectoryDoesNotExist($this->root . '/content/staging/galleries');
        $this->assertDirectoryDoesNotExist($this->root . '/content/public/galleries');
    }

    public function test_upgrade_never_overwrites_conflicting_private_data(): void
    {
        mkdir($this->root . '/content/staging/galleries');
        file_put_contents($this->root . '/content/staging/galleries/album.json', 'legacy');
        $private = file_get_contents($this->root . '/content/staging/_plugins/gallery/album.json');
        $result = $this->runOperation('\LiteMD\Plugins\Gallery\Plugin::upgrade(); echo json_encode(["ok"=>true]);');
        $this->assertFalse($result['ok']);
        $this->assertSame('legacy', file_get_contents($this->root . '/content/staging/galleries/album.json'));
        $this->assertSame($private, file_get_contents($this->root . '/content/staging/_plugins/gallery/album.json'));
    }

    public function test_publish_and_rollback_support_private_data_and_legacy_manifests(): void
    {
        $this->useLegacyStorage();
        $result = $this->runOperation(<<<'PHP'
$old = publish_run('Legacy layout', 'test');
\LiteMD\Plugins\Gallery\Plugin::upgrade();
$migrated = publish_run('Private layout', 'test');
$manifest = publish_get_manifest($migrated['id']);
$private = '_plugins/gallery/album.json';
$included = isset($manifest['files'][$private]);
unlink($staging . '/' . $private);
$deleted = publish_run('Delete gallery', 'test');
$absent = !file_exists(\LiteMD\Content::publicDir() . '/' . $private);
$restored = publish_rollback($manifest);
$privateReadable = \LiteMD\Plugins\Gallery\Plugin::mediaReferences([], ['contentDir'=>$staging,'subdir'=>'images','path'=>'photo.jpg']);
$legacy = publish_rollback(publish_get_manifest($old['id']));
$legacyReadable = \LiteMD\Plugins\Gallery\Plugin::mediaReferences([], ['contentDir'=>$staging,'subdir'=>'images','path'=>'photo.jpg']);
echo json_encode([$old['ok'], $migrated['ok'], $included, $deleted['ok'], $absent, $restored['ok'], $privateReadable, $legacy['ok'], $legacyReadable]);
PHP);
        $this->assertSame([true, true, true, true, true, true, ['_plugins/gallery/album.json'], true, ['galleries/album.json']], $result);
    }

    public function test_private_plugin_markdown_is_excluded_from_page_operations(): void
    {
        file_put_contents($this->root . '/content/staging/_plugins/gallery/internal.md', 'PRIVATE');
        $result = $this->runOperation('echo json_encode([editor_list_md_files($staging),editor_normalize_relative_md_path("_plugins/gallery/internal.md"),editor_resolve_folder($staging,"","_plugins")]);');
        $this->assertSame([['index.md'], null, null], $result);
    }
}
