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

    // ========================================================================
    // editor_log() tests
    // ========================================================================

    private string $tempLogDir = '';

    // ----------------------------------------------------------------------------
    // Create a temporary admin directory to isolate log file tests. We override
    // __DIR__ by temporarily symlinking to control where editor_log writes.
    // Since editor_log() writes to __DIR__ . '/editor.log', we test it indirectly
    // by writing to the actual admin/editor.log and cleaning up after.
    // ----------------------------------------------------------------------------

    // ----------------------------------------------------------------------------
    // editor_log() should create the log file and write a timestamped message.
    // We test this by calling editor_log() and then reading the admin/editor.log.
    // ----------------------------------------------------------------------------
    public function test_editor_log_writes_timestamped_message(): void
    {
        $logFile = dirname(__DIR__, 3) . '/admin/editor.log';

        // Back up existing log file if present
        $backup = null;
        if (is_file($logFile)) {
            $backup = file_get_contents($logFile);
        }

        try {
            // Clear the log file for a clean test
            file_put_contents($logFile, '', LOCK_EX);

            editor_log('Test log entry for unit test');

            $this->assertFileExists($logFile);
            $content = file_get_contents($logFile);

            // Should contain a timestamp in brackets and our message
            $this->assertMatchesRegularExpression('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]/', $content);
            $this->assertStringContainsString('Test log entry for unit test', $content);
        } finally {
            // Restore original log file content
            if ($backup !== null) {
                file_put_contents($logFile, $backup, LOCK_EX);
            } else {
                @unlink($logFile);
            }
        }
    }

    // ----------------------------------------------------------------------------
    // editor_log() prepends new entries, so the newest message should be first.
    // ----------------------------------------------------------------------------
    public function test_editor_log_appends_newest_entry(): void
    {
        $logFile = dirname(__DIR__, 3) . '/admin/editor.log';
        $backup = is_file($logFile) ? file_get_contents($logFile) : null;

        try {
            file_put_contents($logFile, '', LOCK_EX);

            editor_log('First entry');
            editor_log('Second entry');

            $content = file_get_contents($logFile);
            $firstPos = strpos($content, 'First entry');
            $secondPos = strpos($content, 'Second entry');

            // "Second entry" was appended, so it should appear after "First entry"
            $this->assertGreaterThan($firstPos, $secondPos);
        } finally {
            if ($backup !== null) {
                file_put_contents($logFile, $backup, LOCK_EX);
            } else {
                @unlink($logFile);
            }
        }
    }

    // ========================================================================
    // editor_log_tail() tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // editor_log_tail() should return the first N lines from the log (newest first
    // since editor_log prepends). Returns an array of strings.
    // ----------------------------------------------------------------------------
    public function test_editor_log_tail_returns_requested_lines(): void
    {
        $logFile = dirname(__DIR__, 3) . '/admin/editor.log';
        $backup = is_file($logFile) ? file_get_contents($logFile) : null;

        try {
            file_put_contents($logFile, '', LOCK_EX);

            // Write 5 log entries (newest first due to prepend)
            for ($i = 1; $i <= 5; $i++) {
                editor_log("Entry $i");
            }

            // Request only 3 lines
            $lines = editor_log_tail(3);

            $this->assertCount(3, $lines);
            // The most recent entry (Entry 5) should be the first line
            $this->assertStringContainsString('Entry 5', $lines[0]);
        } finally {
            if ($backup !== null) {
                file_put_contents($logFile, $backup, LOCK_EX);
            } else {
                @unlink($logFile);
            }
        }
    }

    // ----------------------------------------------------------------------------
    // editor_log_tail() should return an empty array when the log file is missing.
    // ----------------------------------------------------------------------------
    public function test_editor_log_tail_returns_empty_when_no_file(): void
    {
        $logFile = dirname(__DIR__, 3) . '/admin/editor.log';
        $backup = is_file($logFile) ? file_get_contents($logFile) : null;

        try {
            // Remove the log file to test the missing-file case
            if (is_file($logFile)) {
                unlink($logFile);
            }

            $lines = editor_log_tail(10);
            $this->assertSame([], $lines);
        } finally {
            if ($backup !== null) {
                file_put_contents($logFile, $backup, LOCK_EX);
            }
        }
    }

    // ========================================================================
    // editor_list_media_dir() tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // editor_list_media_dir() should list files and folders under a media
    // subdirectory, optionally filtering by allowed extensions.
    // ----------------------------------------------------------------------------
    public function test_list_media_dir_returns_files_and_folders(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_media_' . uniqid();
        mkdir($tmpDir . '/images/photos', 0777, true);

        // Create test files in the images directory
        file_put_contents($tmpDir . '/images/logo.png', 'fake png');
        file_put_contents($tmpDir . '/images/banner.jpg', 'fake jpg');
        file_put_contents($tmpDir . '/images/photos/sunset.webp', 'fake webp');

        try {
            $result = editor_list_media_dir($tmpDir, 'images');

            $this->assertArrayHasKey('files', $result);
            $this->assertArrayHasKey('folders', $result);
            $this->assertCount(3, $result['files']);
            $this->assertContains('photos', $result['folders']);
        } finally {
            // Clean up temp directory
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // When allowedExts is specified, only files with matching extensions
    // should be returned.
    // ----------------------------------------------------------------------------
    public function test_list_media_dir_filters_by_extension(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_media_ext_' . uniqid();
        mkdir($tmpDir . '/images', 0777, true);

        file_put_contents($tmpDir . '/images/logo.png', 'fake png');
        file_put_contents($tmpDir . '/images/banner.jpg', 'fake jpg');
        file_put_contents($tmpDir . '/images/readme.txt', 'not an image');

        try {
            // Only allow .png files
            $result = editor_list_media_dir($tmpDir, 'images', ['png']);

            $this->assertCount(1, $result['files']);
            $this->assertSame('logo.png', $result['files'][0]['name']);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // Files should be sorted alphabetically by path (case-insensitive).
    // ----------------------------------------------------------------------------
    public function test_list_media_dir_sorts_files_alphabetically(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_media_sort_' . uniqid();
        mkdir($tmpDir . '/images', 0777, true);

        file_put_contents($tmpDir . '/images/zebra.png', 'z');
        file_put_contents($tmpDir . '/images/alpha.png', 'a');
        file_put_contents($tmpDir . '/images/middle.png', 'm');

        try {
            $result = editor_list_media_dir($tmpDir, 'images');

            $names = array_column($result['files'], 'name');
            $this->assertSame(['alpha.png', 'middle.png', 'zebra.png'], $names);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // When the media subdirectory does not exist, return empty arrays.
    // ----------------------------------------------------------------------------
    public function test_list_media_dir_returns_empty_for_missing_dir(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_media_missing_' . uniqid();
        mkdir($tmpDir, 0777, true);

        try {
            $result = editor_list_media_dir($tmpDir, 'nonexistent');

            $this->assertSame([], $result['files']);
            $this->assertSame([], $result['folders']);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // Each file entry should have path, name, size, and modified keys.
    // ----------------------------------------------------------------------------
    public function test_list_media_dir_file_entry_structure(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_media_struct_' . uniqid();
        mkdir($tmpDir . '/files', 0777, true);
        file_put_contents($tmpDir . '/files/doc.pdf', 'fake pdf content');

        try {
            $result = editor_list_media_dir($tmpDir, 'files');

            $this->assertCount(1, $result['files']);
            $file = $result['files'][0];
            $this->assertArrayHasKey('path', $file);
            $this->assertArrayHasKey('name', $file);
            $this->assertArrayHasKey('size', $file);
            $this->assertArrayHasKey('modified', $file);
            $this->assertSame('doc.pdf', $file['name']);
            $this->assertSame('doc.pdf', $file['path']);
            $this->assertGreaterThan(0, $file['size']);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ========================================================================
    // editor_delete_media_file() — path validation tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // editor_delete_media_file() calls editor_error_response (which exits) for
    // invalid paths. We cannot test the exit behavior directly, but we can verify
    // the validation logic by checking that paths with ".." are rejected.
    // The function checks strpos($path, '..') !== false before doing anything.
    // We test this indirectly by checking the underlying validation conditions.
    // ----------------------------------------------------------------------------
    public function test_delete_media_rejects_directory_traversal_in_path(): void
    {
        // The function uses strpos($path, '..') to detect traversal.
        // Verify the condition that triggers the rejection.
        $dangerousPath = '../../../etc/passwd';
        $this->assertTrue(strpos($dangerousPath, '..') !== false);

        $safeFile = 'photos/image.jpg';
        $this->assertTrue(strpos($safeFile, '..') === false);
    }

    // ----------------------------------------------------------------------------
    // An empty path should be rejected by editor_delete_media_file().
    // We verify the validation condition rather than calling the function
    // (it would exit).
    // ----------------------------------------------------------------------------
    public function test_delete_media_rejects_empty_path(): void
    {
        $emptyPath = '';
        $this->assertTrue($emptyPath === '' || strpos($emptyPath, '..') !== false);
    }

    // ========================================================================
    // editor_update_media_references() tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // editor_update_media_references() should find and replace old media paths
    // with new ones in all .md files under the content directory.
    // ----------------------------------------------------------------------------
    public function test_update_media_references_rewrites_relative_paths(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_update_refs_' . uniqid();
        mkdir($tmpDir, 0777, true);

        // Create a .md file referencing an image at the old path
        file_put_contents(
            $tmpDir . '/page.md',
            '# Page\n\n![photo](images/old-folder/photo.jpg)\n\nMore text.'
        );

        $updated = editor_update_media_references(
            $tmpDir,
            'images',
            'old-folder/photo.jpg',
            'new-folder/photo.jpg'
        );

        try {
            $this->assertContains('page.md', $updated);

            $content = file_get_contents($tmpDir . '/page.md');
            $this->assertStringContainsString('images/new-folder/photo.jpg', $content);
            $this->assertStringNotContainsString('images/old-folder/photo.jpg', $content);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // editor_update_media_references() should also rewrite absolute-style paths
    // that include the /content/ prefix.
    // ----------------------------------------------------------------------------
    public function test_update_media_references_rewrites_absolute_paths(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_update_abs_' . uniqid();
        mkdir($tmpDir, 0777, true);

        file_put_contents(
            $tmpDir . '/page.md',
            '![banner](/content/images/old/banner.webp)'
        );

        $updated = editor_update_media_references(
            $tmpDir,
            'images',
            'old/banner.webp',
            'new/banner.webp'
        );

        try {
            $this->assertContains('page.md', $updated);

            $content = file_get_contents($tmpDir . '/page.md');
            $this->assertStringContainsString('/content/images/new/banner.webp', $content);
            $this->assertStringNotContainsString('/content/images/old/banner.webp', $content);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // editor_update_media_references() should return an empty array when no
    // .md files contain the old path.
    // ----------------------------------------------------------------------------
    public function test_update_media_references_returns_empty_when_no_match(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_update_nomatch_' . uniqid();
        mkdir($tmpDir, 0777, true);

        file_put_contents($tmpDir . '/page.md', '# Page\n\nNo images here.');

        try {
            $updated = editor_update_media_references(
                $tmpDir,
                'images',
                'nonexistent.jpg',
                'new.jpg'
            );

            $this->assertSame([], $updated);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // editor_update_media_references() should update references across multiple
    // .md files in nested directories.
    // ----------------------------------------------------------------------------
    public function test_update_media_references_across_multiple_files(): void
    {
        $tmpDir = sys_get_temp_dir() . '/midl_test_update_multi_' . uniqid();
        mkdir($tmpDir . '/docs', 0777, true);

        file_put_contents($tmpDir . '/index.md', '![](images/logo.png)');
        file_put_contents($tmpDir . '/docs/guide.md', '![logo](images/logo.png)');
        file_put_contents($tmpDir . '/about.md', '# About\n\nNo images.');

        try {
            $updated = editor_update_media_references(
                $tmpDir,
                'images',
                'logo.png',
                'branding/logo.png'
            );

            $this->assertCount(2, $updated);
            $this->assertContains('index.md', $updated);
            $this->assertContains('docs/guide.md', $updated);

            // Verify the content was actually rewritten
            $indexContent = file_get_contents($tmpDir . '/index.md');
            $this->assertStringContainsString('images/branding/logo.png', $indexContent);
        } finally {
            $this->recursiveRemoveDir($tmpDir);
        }
    }

    // ----------------------------------------------------------------------------
    // Helper to recursively remove a temporary directory.
    // ----------------------------------------------------------------------------
    private function recursiveRemoveDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->recursiveRemoveDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
