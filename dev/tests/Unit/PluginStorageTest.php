<?php
declare(strict_types=1);
namespace LiteMD\Tests\Unit;

use LiteMD\Content;
use PHPUnit\Framework\TestCase;

final class PluginStorageTest extends TestCase
{
    public function test_storage_uses_explicit_or_active_tree_without_creating_it(): void
    {
        $previous = Content::current();
        $tree = sys_get_temp_dir() . '/litemd-plugin-data-' . bin2hex(random_bytes(6));
        try {
            Content::setCurrent($tree);
            $this->assertSame($tree . '/_plugins/gallery', Content::pluginDataDir('gallery'));
            $this->assertSame($tree . '/other/_plugins/gallery', Content::pluginDataDir('gallery', $tree . '/other'));
            $this->assertDirectoryDoesNotExist($tree);
            foreach (['../escape', '', '/absolute', 'a/b', '.hidden'] as $slug) {
                try {
                    Content::pluginDataDir($slug);
                    $this->fail('Invalid storage name accepted');
                } catch (\InvalidArgumentException $e) {
                    $this->assertSame('Invalid plugin storage name.', $e->getMessage());
                }
            }
        } finally {
            Content::setCurrent($previous);
        }
    }

    public function test_storage_rejects_symlinked_container_and_plugin_directory(): void
    {
        $tree = sys_get_temp_dir() . '/litemd-plugin-data-' . bin2hex(random_bytes(6));
        mkdir($tree);
        mkdir($tree . '/outside');
        try {
            symlink($tree . '/outside', $tree . '/_plugins');
            try {
                Content::pluginDataDir('gallery', $tree);
                $this->fail('Symlink container accepted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('symbolic link', $e->getMessage());
            }
            unlink($tree . '/_plugins');
            mkdir($tree . '/_plugins');
            symlink($tree . '/outside', $tree . '/_plugins/gallery');
            try {
                Content::pluginDataDir('gallery', $tree);
                $this->fail('Symlink plugin directory accepted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('symbolic link', $e->getMessage());
            }
        } finally {
            if (is_link($tree . '/_plugins/gallery')) unlink($tree . '/_plugins/gallery');
            if (is_link($tree . '/_plugins')) unlink($tree . '/_plugins');
            elseif (is_dir($tree . '/_plugins')) rmdir($tree . '/_plugins');
            rmdir($tree . '/outside');
            rmdir($tree);
        }
    }
}
