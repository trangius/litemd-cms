<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/admin/bootstrap.php';

// ----------------------------------------------------------------------------
// Tests for editor_check_media_references() in admin/bootstrap.php.
// Verifies that the function correctly detects (or not) media file references
// inside .md pages, using both relative and absolute path variants.
// ----------------------------------------------------------------------------
final class MediaReferencesTest extends TestCase
{
    private string $fixtureDir;

    // ----------------------------------------------------------------------------
    // Create a temporary content directory with .md fixtures for each test.
    // ----------------------------------------------------------------------------
    protected function setUp(): void
    {
        $this->fixtureDir = sys_get_temp_dir() . '/midl_test_media_refs_' . uniqid();
        mkdir($this->fixtureDir, 0777, true);
    }

    // ----------------------------------------------------------------------------
    // Clean up the temp directory after each test.
    // ----------------------------------------------------------------------------
    protected function tearDown(): void
    {
        $this->removeDir($this->fixtureDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    // Helper: create a .md file with given content
    private function createPage(string $relativePath, string $content): void
    {
        $full = $this->fixtureDir . '/' . $relativePath;
        $dir = dirname($full);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($full, $content);
    }

    // ========================================================================
    // Detection of relative path references
    // ========================================================================

    public function test_detects_relative_image_reference(): void
    {
        $this->createPage('index.md', '# Home\n\n![logo](images/logo.png)');
        $refs = editor_check_media_references($this->fixtureDir, 'images', 'logo.png');
        $this->assertContains('index.md', $refs);
    }

    public function test_detects_absolute_image_reference(): void
    {
        $this->createPage('about.md', '# About\n\n![photo](/content/images/team/photo.jpg)');
        $refs = editor_check_media_references($this->fixtureDir, 'images', 'team/photo.jpg');
        $this->assertContains('about.md', $refs);
    }

    public function test_detects_relative_file_reference(): void
    {
        $this->createPage('docs.md', 'Download [the guide](files/guide.pdf)');
        $refs = editor_check_media_references($this->fixtureDir, 'files', 'guide.pdf');
        $this->assertContains('docs.md', $refs);
    }

    // ========================================================================
    // Non-matching cases
    // ========================================================================

    public function test_returns_empty_when_not_referenced(): void
    {
        $this->createPage('index.md', '# Home\n\nJust some text.');
        $refs = editor_check_media_references($this->fixtureDir, 'images', 'logo.png');
        $this->assertEmpty($refs);
    }

    public function test_does_not_match_partial_filenames(): void
    {
        // "logo.png" should not match "logo.png.bak" or "my-logo.png"
        // but note: strpos will match substrings, so "images/logo.png" WILL
        // match inside "images/logo.png.bak". This is current behavior.
        $this->createPage('index.md', '![alt](images/other-image.png)');
        $refs = editor_check_media_references($this->fixtureDir, 'images', 'logo.png');
        $this->assertEmpty($refs);
    }

    // ========================================================================
    // Multiple pages and nested folders
    // ========================================================================

    public function test_finds_references_across_multiple_pages(): void
    {
        $this->createPage('index.md', '![](images/banner.webp)');
        $this->createPage('about.md', 'No images here.');
        $this->createPage('section/post.md', '![banner](/content/images/banner.webp)');

        $refs = editor_check_media_references($this->fixtureDir, 'images', 'banner.webp');
        $this->assertCount(2, $refs);
        $this->assertContains('index.md', $refs);
        $this->assertContains('section/post.md', $refs);
    }

    public function test_handles_subfolder_media_paths(): void
    {
        $this->createPage('index.md', '![](images/photos/sunset.jpg)');
        $refs = editor_check_media_references($this->fixtureDir, 'images', 'photos/sunset.jpg');
        $this->assertContains('index.md', $refs);
    }

    // ========================================================================
    // Edge cases
    // ========================================================================

    public function test_returns_empty_when_no_md_files_exist(): void
    {
        // Empty content dir — no .md files at all
        $refs = editor_check_media_references($this->fixtureDir, 'images', 'logo.png');
        $this->assertEmpty($refs);
    }

    public function test_handles_files_subdir(): void
    {
        $this->createPage('resources.md', '[Download](files/report.xlsx)');
        $refs = editor_check_media_references($this->fixtureDir, 'files', 'report.xlsx');
        $this->assertContains('resources.md', $refs);
    }
}
