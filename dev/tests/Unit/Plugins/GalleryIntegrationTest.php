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
        foreach (['core', 'admin', 'admin/lib', 'plugins/gallery', 'content/staging/galleries', 'content/staging/images/dest', 'content/public/galleries'] as $dir) {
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
        file_put_contents($this->root . '/content/staging/galleries/album.json', $gallery);
        file_put_contents($this->root . '/content/public/galleries/album.json', $gallery);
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
        $this->assertSame(0, $status);
        $decoded = json_decode(implode('', $out), true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    public function test_delete_endpoint_blocks_images_used_only_in_galleries(): void
    {
        $result = $this->runOperation('echo json_encode(editor_delete_media_file($staging,"images","photo.jpg"));');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('galleries/album.json', $result['error']);
        $this->assertFileExists($this->root . '/content/staging/images/photo.jpg');
    }

    public function test_image_move_updates_gallery_data_and_preserves_published_snapshot(): void
    {
        $result = $this->runOperation('echo json_encode(editor_move_media_file($staging,"images","photo.jpg","dest"));');
        $this->assertTrue($result['ok']);
        $this->assertContains('galleries/album.json', $result['updatedPages']);
        $this->assertFileExists($this->root . '/content/staging/images/dest/photo.jpg');
        $staged = json_decode(file_get_contents($this->root . '/content/staging/galleries/album.json'), true);
        $published = json_decode(file_get_contents($this->root . '/content/public/galleries/album.json'), true);
        $this->assertSame('images/dest/photo.jpg', $staged['images'][0]['src']);
        $this->assertSame('/content/images/dest/photo.jpg', $staged['images'][1]['src']);
        $this->assertSame('images/photo.jpg', $published['images'][0]['src']);
    }

    public function test_folder_rewrites_use_explicit_content_context_and_exact_prefix(): void
    {
        $result = $this->runOperation('\LiteMD\Content::setCurrent(\LiteMD\Content::publicDir());'
            . '$updated=editor_update_media_reference_prefix($staging,"images","folder","moved");'
            . 'echo json_encode([$updated,editor_check_media_references($staging,"images","moved/child.jpg")]);');
        $this->assertSame([['galleries/album.json'], ['galleries/album.json']], $result);
        $staged = json_decode(file_get_contents($this->root . '/content/staging/galleries/album.json'), true);
        $this->assertSame('/images/moved/child.jpg', $staged['images'][2]['src']);
        $this->assertSame('images/folders/other.jpg', $staged['images'][3]['src']);
    }
}
