<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

// Load the admin bootstrap to make its functions available
require_once dirname(__DIR__, 3) . '/admin/bootstrap.php';

// ----------------------------------------------------------------------------
// Tests for the standalone helper functions in admin/bootstrap.php:
// path normalization, base path detection, and HTML URL rewriting.
// ----------------------------------------------------------------------------
final class BootstrapHelpersTest extends TestCase
{
    private array $savedServer = [];

    // ----------------------------------------------------------------------------
    // Save $_SERVER state before each test so we can restore it after.
    // ----------------------------------------------------------------------------
    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
    }

    // ========================================================================
    // editor_normalize_relative_md_path() tests
    // ========================================================================

    public function test_normalize_valid_path(): void
    {
        $this->assertSame('about.md', editor_normalize_relative_md_path('about.md'));
    }

    public function test_normalize_strips_leading_slash(): void
    {
        $this->assertSame('about.md', editor_normalize_relative_md_path('/about.md'));
    }

    public function test_normalize_converts_backslashes(): void
    {
        $this->assertSame('foo/bar.md', editor_normalize_relative_md_path('foo\\bar.md'));
    }

    public function test_normalize_collapses_multiple_slashes(): void
    {
        $this->assertSame('foo/bar.md', editor_normalize_relative_md_path('foo//bar.md'));
    }

    public function test_normalize_rejects_empty_string(): void
    {
        $this->assertNull(editor_normalize_relative_md_path(''));
    }

    public function test_normalize_rejects_non_md_extension(): void
    {
        $this->assertNull(editor_normalize_relative_md_path('file.txt'));
    }

    public function test_normalize_rejects_directory_traversal(): void
    {
        $this->assertNull(editor_normalize_relative_md_path('../etc/passwd.md'));
    }

    // ----------------------------------------------------------------------------
    // Paths with spaces or special characters should be rejected.
    // ----------------------------------------------------------------------------
    public function test_normalize_rejects_unsafe_characters(): void
    {
        $this->assertNull(editor_normalize_relative_md_path('file name.md'));
    }

    public function test_normalize_accepts_nested_paths(): void
    {
        $this->assertSame('docs/guide/intro.md', editor_normalize_relative_md_path('docs/guide/intro.md'));
    }

    public function test_normalize_rejects_only_whitespace(): void
    {
        $this->assertNull(editor_normalize_relative_md_path('   '));
    }

    public function test_normalize_accepts_uppercase_md(): void
    {
        // The function checks strtolower for .md, so .MD should work
        $this->assertSame('file.MD', editor_normalize_relative_md_path('file.MD'));
    }

    public function test_normalize_accepts_dots_in_filename(): void
    {
        $this->assertSame('file.v2.md', editor_normalize_relative_md_path('file.v2.md'));
    }

    public function test_normalize_accepts_hyphens_and_underscores(): void
    {
        $this->assertSame('my-page_v2.md', editor_normalize_relative_md_path('my-page_v2.md'));
    }

    // ========================================================================
    // editor_detect_base_path() tests
    // ========================================================================

    public function test_detect_base_path_from_subdirectory(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/blog/admin/api.php';
        $this->assertSame('/blog', editor_detect_base_path());
    }

    public function test_detect_base_path_at_root(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/admin/api.php';
        $this->assertSame('', editor_detect_base_path());
    }

    public function test_detect_base_path_strips_admin_suffix(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/mysite/admin/editor.php';
        $this->assertSame('/mysite', editor_detect_base_path());
    }

    public function test_detect_base_path_handles_empty_script_name(): void
    {
        $_SERVER['SCRIPT_NAME'] = '';
        $this->assertSame('', editor_detect_base_path());
    }

    // ----------------------------------------------------------------------------
    // Nested subdirectories (e.g. /sites/blog/admin/) should work.
    // ----------------------------------------------------------------------------
    public function test_detect_base_path_nested_subdirectory(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/sites/blog/admin/api.php';
        $this->assertSame('/sites/blog', editor_detect_base_path());
    }

    // ========================================================================
    // editor_apply_base_path_to_html() tests
    // ========================================================================

    public function test_apply_base_path_rewrites_href(): void
    {
        $html = '<a href="/about">About</a>';
        $result = editor_apply_base_path_to_html($html, '/blog');

        $this->assertStringContainsString('href="/blog/about"', $result);
    }

    public function test_apply_base_path_rewrites_src(): void
    {
        $html = '<img src="/images/photo.jpg">';
        $result = editor_apply_base_path_to_html($html, '/blog');

        $this->assertStringContainsString('src="/blog/images/photo.jpg"', $result);
    }

    // ----------------------------------------------------------------------------
    // URLs already prefixed with the base path should not be double-prefixed.
    // ----------------------------------------------------------------------------
    public function test_apply_base_path_skips_already_prefixed(): void
    {
        $html = '<a href="/blog/about">About</a>';
        $result = editor_apply_base_path_to_html($html, '/blog');

        $this->assertStringNotContainsString('/blog/blog/', $result);
        $this->assertStringContainsString('href="/blog/about"', $result);
    }

    public function test_apply_base_path_noop_for_empty_basepath(): void
    {
        $html = '<a href="/about">About</a>';
        $result = editor_apply_base_path_to_html($html, '');

        $this->assertSame($html, $result);
    }

    public function test_apply_base_path_handles_single_quotes(): void
    {
        $html = "<a href='/about'>About</a>";
        $result = editor_apply_base_path_to_html($html, '/blog');

        $this->assertStringContainsString("href='/blog/about'", $result);
    }

    // ----------------------------------------------------------------------------
    // Multiple attributes in the same HTML string should all be rewritten.
    // ----------------------------------------------------------------------------
    public function test_apply_base_path_rewrites_multiple_attributes(): void
    {
        $html = '<a href="/about">About</a><img src="/logo.png"><a href="/contact">Contact</a>';
        $result = editor_apply_base_path_to_html($html, '/app');

        $this->assertStringContainsString('href="/app/about"', $result);
        $this->assertStringContainsString('src="/app/logo.png"', $result);
        $this->assertStringContainsString('href="/app/contact"', $result);
    }
}
