<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit;

use LiteMD\MenuLoader;
use PHPUnit\Framework\TestCase;

// ----------------------------------------------------------------------------
// Tests for MenuLoader: parsing .menu files, marking active items, finding
// items by slug, marking member-only pages, and discovering menu files.
// ----------------------------------------------------------------------------
final class MenuLoaderTest extends TestCase
{
    private string $fixturesDir;
    private string $tmpDir;

    // ----------------------------------------------------------------------------
    // Set up paths to the fixtures directory and create a temp directory for
    // tests that need real files on disk.
    // ----------------------------------------------------------------------------
    protected function setUp(): void
    {
        $this->fixturesDir = dirname(__DIR__) . '/fixtures/menus';
        $this->tmpDir = sys_get_temp_dir() . '/litemd_test_' . uniqid();
        mkdir($this->tmpDir, 0777, true);
    }

    // ----------------------------------------------------------------------------
    // Clean up the temp directory after each test.
    // ----------------------------------------------------------------------------
    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    // ----------------------------------------------------------------------------
    // Recursively remove a directory and all its contents.
    // ----------------------------------------------------------------------------
    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    // ========================================================================
    // parseRaw() tests
    // ========================================================================

    public function test_parseRaw_returns_empty_for_nonexistent_file(): void
    {
        $result = MenuLoader::parseRaw('/nonexistent/path.menu');
        $this->assertSame([], $result);
    }

    public function test_parseRaw_returns_empty_for_empty_file(): void
    {
        $result = MenuLoader::parseRaw($this->fixturesDir . '/empty.menu');
        $this->assertSame([], $result);
    }

    public function test_parseRaw_parses_flat_menu(): void
    {
        $items = MenuLoader::parseRaw($this->fixturesDir . '/simple.menu');

        $this->assertCount(3, $items);
        $this->assertSame('Home', $items[0]['title']);
        $this->assertSame('index.md', $items[0]['path']);
        $this->assertSame([], $items[0]['children']);
        $this->assertSame('About', $items[1]['title']);
        $this->assertSame('about.md', $items[1]['path']);
    }

    // ----------------------------------------------------------------------------
    // parseRaw returns only title, path, children — no URL, slug, or depth.
    // ----------------------------------------------------------------------------
    public function test_parseRaw_item_has_only_title_path_children(): void
    {
        $items = MenuLoader::parseRaw($this->fixturesDir . '/simple.menu');
        $keys = array_keys($items[0]);
        sort($keys);
        $this->assertSame(['children', 'path', 'title'], $keys);
    }

    public function test_parseRaw_parses_nested_menu(): void
    {
        $items = MenuLoader::parseRaw($this->fixturesDir . '/nested.menu');

        $this->assertCount(3, $items);
        $this->assertSame('Courses', $items[1]['title']);
        $this->assertCount(2, $items[1]['children']);
        $this->assertSame('Intro', $items[1]['children'][0]['title']);
        $this->assertSame('courses/intro.md', $items[1]['children'][0]['path']);
    }

    public function test_parseRaw_parses_three_level_nesting(): void
    {
        $items = MenuLoader::parseRaw($this->fixturesDir . '/nested.menu');

        $advanced = $items[1]['children'][1];
        $this->assertCount(1, $advanced['children']);
        $this->assertSame('Deep Dive', $advanced['children'][0]['title']);
        $this->assertSame('courses/advanced/deep.md', $advanced['children'][0]['path']);
    }

    public function test_parseRaw_skips_comments_and_blanks(): void
    {
        $items = MenuLoader::parseRaw($this->fixturesDir . '/with-comments.menu');
        $this->assertCount(2, $items);
    }

    public function test_parseRaw_skips_malformed_lines(): void
    {
        $items = MenuLoader::parseRaw($this->fixturesDir . '/malformed.menu');
        $this->assertCount(1, $items);
        $this->assertSame('Valid', $items[0]['title']);
    }

    // ========================================================================
    // load() tests
    // ========================================================================

    public function test_load_returns_empty_array_for_nonexistent_file(): void
    {
        $result = MenuLoader::load('/nonexistent/path.menu', $this->tmpDir);
        $this->assertSame([], $result);
    }

    public function test_load_returns_empty_array_for_empty_file(): void
    {
        $result = MenuLoader::load($this->fixturesDir . '/empty.menu', $this->tmpDir);
        $this->assertSame([], $result);
    }

    public function test_load_parses_flat_menu(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/simple.menu', $this->tmpDir);

        $this->assertCount(3, $items);
        $this->assertSame('Home', $items[0]['title']);
        $this->assertSame('About', $items[1]['title']);
        $this->assertSame('Contact', $items[2]['title']);
    }

    // ----------------------------------------------------------------------------
    // Verify that each item from a flat menu has all expected keys with the
    // correct types and default values.
    // ----------------------------------------------------------------------------
    public function test_load_item_has_expected_structure(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/simple.menu', $this->tmpDir);
        $item = $items[1]; // About

        $this->assertSame('About', $item['title']);
        $this->assertSame('/about', $item['url']);
        $this->assertSame('about', $item['slug']);
        $this->assertSame('about.md', $item['mdPath']);
        $this->assertSame([], $item['children']);
        $this->assertSame(0, $item['depth']);
        $this->assertFalse($item['isActive']);
        $this->assertFalse($item['isAncestor']);
        $this->assertFalse($item['mdExists']);
    }

    public function test_load_parses_nested_menu(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/nested.menu', $this->tmpDir);

        $this->assertCount(3, $items); // Home, Courses, Contact
        $this->assertSame('Courses', $items[1]['title']);
        $this->assertCount(2, $items[1]['children']); // Intro, Advanced
        $this->assertSame('Intro', $items[1]['children'][0]['title']);
        $this->assertSame('Advanced', $items[1]['children'][1]['title']);
    }

    public function test_load_parses_three_level_nesting(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/nested.menu', $this->tmpDir);

        $advanced = $items[1]['children'][1];
        $this->assertCount(1, $advanced['children']);
        $this->assertSame('Deep Dive', $advanced['children'][0]['title']);
        $this->assertSame(2, $advanced['children'][0]['depth']);
    }

    public function test_load_skips_comment_lines(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/with-comments.menu', $this->tmpDir);
        $this->assertCount(2, $items);
        $this->assertSame('Home', $items[0]['title']);
        $this->assertSame('About', $items[1]['title']);
    }

    public function test_load_skips_blank_lines(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/with-comments.menu', $this->tmpDir);
        // File has blank lines between entries — they should be ignored
        $this->assertCount(2, $items);
    }

    // ----------------------------------------------------------------------------
    // Malformed lines (no hyphen, empty title, empty path, orphaned grandchild)
    // should be silently skipped, leaving only valid entries.
    // ----------------------------------------------------------------------------
    public function test_load_skips_malformed_lines(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/malformed.menu', $this->tmpDir);
        // Only "Valid:valid.md" should survive
        $this->assertCount(1, $items);
        $this->assertSame('Valid', $items[0]['title']);
    }

    public function test_load_handles_external_urls(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/external-links.menu', $this->tmpDir);

        $google = $items[1];
        $this->assertSame('Google', $google['title']);
        $this->assertSame('https://google.com', $google['url']);
        $this->assertNull($google['slug']);
        $this->assertNull($google['mdPath']);
    }

    public function test_load_handles_placeholder_hash(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/external-links.menu', $this->tmpDir);

        $placeholder = $items[3];
        $this->assertSame('Placeholder', $placeholder['title']);
        $this->assertSame('#', $placeholder['url']);
    }

    public function test_load_with_base_path(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/simple.menu', $this->tmpDir, '/blog');

        $this->assertSame('/blog/', $items[0]['url']); // index.md -> /blog/
        $this->assertSame('/blog/about', $items[1]['url']);
        $this->assertSame('/blog/contact', $items[2]['url']);
    }

    public function test_load_index_slug_maps_to_root(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/simple.menu', $this->tmpDir);

        $home = $items[0];
        $this->assertSame('/', $home['url']);
        $this->assertSame('index', $home['slug']);
    }

    // ----------------------------------------------------------------------------
    // mdExists should be true when the referenced .md file exists on disk.
    // ----------------------------------------------------------------------------
    public function test_load_sets_mdExists_true_when_file_exists(): void
    {
        file_put_contents($this->tmpDir . '/about.md', '# About');
        $menuFile = $this->tmpDir . '/test.menu';
        file_put_contents($menuFile, "-About:about.md\n");

        $items = MenuLoader::load($menuFile, $this->tmpDir);
        $this->assertTrue($items[0]['mdExists']);
    }

    public function test_load_sets_mdExists_false_when_file_missing(): void
    {
        $items = MenuLoader::load($this->fixturesDir . '/simple.menu', $this->tmpDir);
        // tmpDir has no .md files, so all should be false
        $this->assertFalse($items[0]['mdExists']);
        $this->assertFalse($items[1]['mdExists']);
    }

    // ----------------------------------------------------------------------------
    // An orphaned grandchild (depth 2 with no parent at depth 1) should be
    // silently ignored.
    // ----------------------------------------------------------------------------
    public function test_load_ignores_orphaned_children(): void
    {
        $menuFile = $this->tmpDir . '/orphan.menu';
        file_put_contents($menuFile, "-Parent:parent.md\n---Orphan:orphan.md\n");

        $items = MenuLoader::load($menuFile, $this->tmpDir);
        $this->assertCount(1, $items);
        $this->assertSame([], $items[0]['children']);
    }

    // ----------------------------------------------------------------------------
    // Paths without .md extension should get it appended automatically.
    // ----------------------------------------------------------------------------
    public function test_load_normalizes_md_extension(): void
    {
        $menuFile = $this->tmpDir . '/ext.menu';
        file_put_contents($menuFile, "-Page:about\n");

        $items = MenuLoader::load($menuFile, $this->tmpDir);
        $this->assertSame('about.md', $items[0]['mdPath']);
    }

    // ----------------------------------------------------------------------------
    // Paths starting with content/ should have that prefix stripped.
    // ----------------------------------------------------------------------------
    public function test_load_strips_content_prefix(): void
    {
        $menuFile = $this->tmpDir . '/prefix.menu';
        file_put_contents($menuFile, "-Page:content/about.md\n");

        $items = MenuLoader::load($menuFile, $this->tmpDir);
        $this->assertSame('about.md', $items[0]['mdPath']);
    }

    // ========================================================================
    // markActive() tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Helper to build a simple flat menu array for markActive testing.
    // ----------------------------------------------------------------------------
    private function buildFlatMenu(): array
    {
        return [
            ['title' => 'Home', 'slug' => 'index', 'url' => '/', 'children' => [], 'isActive' => false, 'isAncestor' => false],
            ['title' => 'About', 'slug' => 'about', 'url' => '/about', 'children' => [], 'isActive' => false, 'isAncestor' => false],
        ];
    }

    // ----------------------------------------------------------------------------
    // Helper to build a nested menu array for markActive testing.
    // ----------------------------------------------------------------------------
    private function buildNestedMenu(): array
    {
        return [
            [
                'title' => 'Courses', 'slug' => 'courses/index', 'url' => '/courses',
                'isActive' => false, 'isAncestor' => false,
                'children' => [
                    ['title' => 'Intro', 'slug' => 'courses/intro', 'url' => '/courses/intro', 'children' => [], 'isActive' => false, 'isAncestor' => false],
                    ['title' => 'Advanced', 'slug' => 'courses/advanced', 'url' => '/courses/advanced', 'children' => [], 'isActive' => false, 'isAncestor' => false],
                ],
            ],
        ];
    }

    public function test_markActive_flags_matching_item(): void
    {
        $menu = $this->buildFlatMenu();
        MenuLoader::markActive($menu, 'about');

        $this->assertTrue($menu[1]['isActive']);
        $this->assertFalse($menu[0]['isActive']);
    }

    public function test_markActive_flags_ancestor_of_active_child(): void
    {
        $menu = $this->buildNestedMenu();
        MenuLoader::markActive($menu, 'courses/intro');

        $this->assertTrue($menu[0]['children'][0]['isActive']);
        $this->assertTrue($menu[0]['isAncestor']);
        $this->assertFalse($menu[0]['isActive']);
    }

    public function test_markActive_resets_all_when_slug_is_null(): void
    {
        $menu = $this->buildFlatMenu();
        $menu[0]['isActive'] = true; // pre-set
        MenuLoader::markActive($menu, null);

        $this->assertFalse($menu[0]['isActive']);
        $this->assertFalse($menu[0]['isAncestor']);
    }

    public function test_markActive_resets_all_when_slug_is_empty(): void
    {
        $menu = $this->buildFlatMenu();
        $menu[0]['isActive'] = true; // pre-set
        MenuLoader::markActive($menu, '');

        $this->assertFalse($menu[0]['isActive']);
    }

    // ----------------------------------------------------------------------------
    // Slug "foo/index" should match an item whose slug is "foo/index" due to
    // normalizeSlug collapsing trailing /index.
    // ----------------------------------------------------------------------------
    public function test_markActive_normalizes_index_slug(): void
    {
        $menu = $this->buildNestedMenu();
        MenuLoader::markActive($menu, 'courses');

        // courses/index slug should match 'courses' via normalizeSlug
        $this->assertTrue($menu[0]['isActive']);
    }

    // ========================================================================
    // markMemberOnly() tests
    // ========================================================================

    public function test_markMemberOnly_flags_member_pages(): void
    {
        // Create a .md file with member: yes front matter
        file_put_contents($this->tmpDir . '/members.md', "---\ntitle: Members Only\nmember: yes\n---\nContent");

        $items = [
            ['title' => 'Members', 'slug' => 'members', 'mdPath' => 'members.md', 'children' => []],
        ];

        MenuLoader::markMemberOnly($items, $this->tmpDir);
        $this->assertTrue($items[0]['memberOnly']);
    }

    public function test_markMemberOnly_does_not_flag_non_member_pages(): void
    {
        file_put_contents($this->tmpDir . '/public.md', "---\ntitle: Public\n---\nContent");

        $items = [
            ['title' => 'Public', 'slug' => 'public', 'mdPath' => 'public.md', 'children' => []],
        ];

        MenuLoader::markMemberOnly($items, $this->tmpDir);
        $this->assertFalse($items[0]['memberOnly']);
    }

    public function test_markMemberOnly_handles_missing_md_files(): void
    {
        $items = [
            ['title' => 'Ghost', 'slug' => 'ghost', 'mdPath' => 'ghost.md', 'children' => []],
        ];

        MenuLoader::markMemberOnly($items, $this->tmpDir);
        $this->assertFalse($items[0]['memberOnly']);
    }

    public function test_markMemberOnly_handles_null_mdPath(): void
    {
        $items = [
            ['title' => 'External', 'slug' => null, 'mdPath' => null, 'children' => []],
        ];

        MenuLoader::markMemberOnly($items, $this->tmpDir);
        $this->assertFalse($items[0]['memberOnly']);
    }

    // ========================================================================
    // findBySlug() tests
    // ========================================================================

    public function test_findBySlug_returns_matching_item(): void
    {
        $menu = $this->buildFlatMenu();
        $result = MenuLoader::findBySlug($menu, 'about');

        $this->assertNotNull($result);
        $this->assertSame('About', $result['title']);
    }

    public function test_findBySlug_searches_nested_children(): void
    {
        $menu = $this->buildNestedMenu();
        $result = MenuLoader::findBySlug($menu, 'courses/intro');

        $this->assertNotNull($result);
        $this->assertSame('Intro', $result['title']);
    }

    public function test_findBySlug_returns_null_for_no_match(): void
    {
        $menu = $this->buildFlatMenu();
        $result = MenuLoader::findBySlug($menu, 'nonexistent');

        $this->assertNull($result);
    }

    public function test_findBySlug_returns_null_for_null_slug(): void
    {
        $menu = $this->buildFlatMenu();
        $this->assertNull(MenuLoader::findBySlug($menu, null));
    }

    public function test_findBySlug_returns_null_for_empty_slug(): void
    {
        $menu = $this->buildFlatMenu();
        $this->assertNull(MenuLoader::findBySlug($menu, ''));
    }

    // ========================================================================
    // discoverMenus() tests
    // ========================================================================

    public function test_discoverMenus_finds_menu_files(): void
    {
        file_put_contents($this->tmpDir . '/_main.menu', "-Home:index.md\n");
        file_put_contents($this->tmpDir . '/_course.menu', "-Lesson:lesson.md\n");

        $menus = MenuLoader::discoverMenus($this->tmpDir);

        $this->assertCount(2, $menus);
        $this->assertArrayHasKey('main', $menus);
        $this->assertArrayHasKey('course', $menus);
    }

    public function test_discoverMenus_identifies_main_as_header(): void
    {
        file_put_contents($this->tmpDir . '/_main.menu', "-Home:index.md\n");

        $menus = MenuLoader::discoverMenus($this->tmpDir);

        $this->assertSame('header', $menus['main']['type']);
        $this->assertSame('Main Menu', $menus['main']['label']);
    }

    public function test_discoverMenus_identifies_others_as_sidebar(): void
    {
        file_put_contents($this->tmpDir . '/_course.menu', "-Lesson:lesson.md\n");

        $menus = MenuLoader::discoverMenus($this->tmpDir);

        $this->assertSame('sidebar', $menus['course']['type']);
        $this->assertSame('Course', $menus['course']['label']);
    }

    public function test_discoverMenus_returns_empty_for_no_menu_files(): void
    {
        $menus = MenuLoader::discoverMenus($this->tmpDir);
        $this->assertSame([], $menus);
    }

    // ----------------------------------------------------------------------------
    // Labels for multi-word menu keys should be titlecased with hyphens
    // converted to spaces.
    // ----------------------------------------------------------------------------
    public function test_discoverMenus_formats_multi_word_labels(): void
    {
        file_put_contents($this->tmpDir . '/_getting-started.menu', "-Home:index.md\n");

        $menus = MenuLoader::discoverMenus($this->tmpDir);

        $this->assertSame('Getting Started', $menus['getting-started']['label']);
    }
}
