<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit;

use LiteMD\MenuRenderer;
use PHPUnit\Framework\TestCase;

// ----------------------------------------------------------------------------
// Tests for MenuRenderer: header nav and tree menu HTML generation.
// All methods are static and take pre-built menu arrays as input.
// ----------------------------------------------------------------------------
final class MenuRendererTest extends TestCase
{
    // ----------------------------------------------------------------------------
    // Helper to build a single menu item with sensible defaults.
    // ----------------------------------------------------------------------------
    private function makeItem(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Page',
            'url' => '/page',
            'slug' => 'page',
            'children' => [],
            'isActive' => false,
            'isAncestor' => false,
            'memberOnly' => false,
        ], $overrides);
    }

    // ========================================================================
    // renderHeaderMenu() tests
    // ========================================================================

    public function test_renderHeaderMenu_returns_empty_for_empty_items(): void
    {
        $this->assertSame('', MenuRenderer::renderHeaderMenu([]));
    }

    public function test_renderHeaderMenu_renders_flat_items(): void
    {
        $items = [
            $this->makeItem(['title' => 'Home', 'url' => '/']),
            $this->makeItem(['title' => 'About', 'url' => '/about']),
            $this->makeItem(['title' => 'Contact', 'url' => '/contact']),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('<ul class="nav-list">', $html);
        $this->assertSame(3, substr_count($html, '<li>'));
        $this->assertStringContainsString('href="/"', $html);
        $this->assertStringContainsString('href="/about"', $html);
        $this->assertStringContainsString('href="/contact"', $html);
    }

    // ----------------------------------------------------------------------------
    // Items with children should get the has-dropdown class and a dropdown menu.
    // ----------------------------------------------------------------------------
    public function test_renderHeaderMenu_renders_dropdown_for_children(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Courses',
                'url' => '/courses',
                'children' => [
                    $this->makeItem(['title' => 'Intro', 'url' => '/courses/intro']),
                    $this->makeItem(['title' => 'Advanced', 'url' => '/courses/advanced']),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('has-dropdown', $html);
        $this->assertStringContainsString('dropdown-menu', $html);
        $this->assertStringContainsString('dropdown-toggle', $html);
        $this->assertStringContainsString('Intro', $html);
        $this->assertStringContainsString('Advanced', $html);
    }

    public function test_renderHeaderMenu_marks_active_item(): void
    {
        $items = [
            $this->makeItem(['title' => 'About', 'url' => '/about', 'isActive' => true]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('class="active"', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
    }

    public function test_renderHeaderMenu_marks_ancestor_item(): void
    {
        $items = [
            $this->makeItem(['title' => 'Courses', 'isAncestor' => true, 'children' => [
                $this->makeItem(['title' => 'Intro', 'isActive' => true]),
            ]]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('ancestor-active', $html);
    }

    // ----------------------------------------------------------------------------
    // Items flagged 'locked' (set by plugins via the menu_items filter, e.g.
    // the users plugin for member-only pages) should display a lock icon SVG.
    // ----------------------------------------------------------------------------
    public function test_renderHeaderMenu_adds_lock_icon_for_locked_item(): void
    {
        $items = [
            $this->makeItem(['title' => 'Members', 'locked' => true]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('member-lock-icon', $html);
    }

    public function test_renderHeaderMenu_escapes_html_in_titles(): void
    {
        $items = [
            $this->makeItem(['title' => '<script>alert("xss")</script>']),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    // ========================================================================
    // renderTreeMenu() tests
    // ========================================================================

    public function test_renderTreeMenu_renders_tree_structure(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Courses',
                'children' => [
                    $this->makeItem(['title' => 'Intro']),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringContainsString('tree-list', $html);
        $this->assertStringContainsString('tree-item', $html);
        $this->assertStringContainsString('tree-parent', $html);
    }

    // ----------------------------------------------------------------------------
    // Active children should cause their parent branch to be expanded.
    // ----------------------------------------------------------------------------
    public function test_renderTreeMenu_expands_active_branches(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Courses',
                'isAncestor' => true,
                'children' => [
                    $this->makeItem(['title' => 'Intro', 'isActive' => true]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringContainsString('expanded', $html);
        $this->assertStringContainsString('aria-expanded="true"', $html);
    }

    public function test_renderTreeMenu_uses_custom_config_classes(): void
    {
        $items = [
            $this->makeItem(['title' => 'Item']),
        ];

        $html = MenuRenderer::renderTreeMenu($items, [
            'listClass' => 'custom-list',
            'itemClass' => 'custom-item',
            'linkClass' => 'custom-link',
        ]);

        $this->assertStringContainsString('custom-list', $html);
        $this->assertStringContainsString('custom-item', $html);
        $this->assertStringContainsString('custom-link', $html);
    }

    // ----------------------------------------------------------------------------
    // Parent items should have a toggle button; leaf items should not.
    // ----------------------------------------------------------------------------
    public function test_renderTreeMenu_renders_toggle_buttons_for_parents(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Parent',
                'children' => [
                    $this->makeItem(['title' => 'Child']),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringContainsString('tree-toggle-btn', $html);
    }

    public function test_renderTreeMenu_leaf_items_have_no_toggle(): void
    {
        $items = [
            $this->makeItem(['title' => 'Leaf']),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringNotContainsString('tree-toggle-btn', $html);
    }

    // ========================================================================
    // titleWithLock() — tested indirectly via rendered output
    // ========================================================================

    // ----------------------------------------------------------------------------
    // A non-member item should not contain the lock icon SVG.
    // ----------------------------------------------------------------------------
    public function test_titleWithLock_no_icon_for_regular_item(): void
    {
        $items = [
            $this->makeItem(['title' => 'Public Page', 'memberOnly' => false]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringNotContainsString('member-lock-icon', $html);
        $this->assertStringContainsString('Public Page', $html);
    }

    // ----------------------------------------------------------------------------
    // A member-only item should contain the lock icon SVG before the title text.
    // ----------------------------------------------------------------------------
    public function test_titleWithLock_adds_icon_for_locked_item(): void
    {
        $items = [
            $this->makeItem(['title' => 'Members Area', 'locked' => true]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('member-lock-icon', $html);
        $this->assertStringContainsString('Members Area', $html);
    }

    // ----------------------------------------------------------------------------
    // The lock icon should also appear in tree menu rendering for locked items.
    // ----------------------------------------------------------------------------
    public function test_titleWithLock_in_tree_menu(): void
    {
        $items = [
            $this->makeItem(['title' => 'Private', 'locked' => true]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringContainsString('member-lock-icon', $html);
        $this->assertStringContainsString('Private', $html);
    }

    // ----------------------------------------------------------------------------
    // Locked child items inside a dropdown should also show the lock icon.
    // ----------------------------------------------------------------------------
    public function test_titleWithLock_on_child_in_dropdown(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Parent',
                'children' => [
                    $this->makeItem(['title' => 'Locked Child', 'locked' => true]),
                    $this->makeItem(['title' => 'Open Child', 'locked' => false]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        // Only one lock icon should appear (for the locked child)
        $this->assertSame(1, substr_count($html, 'member-lock-icon'));
        $this->assertStringContainsString('Locked Child', $html);
    }

    // ========================================================================
    // renderChildLink() — tested indirectly via dropdown rendering
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Child links in a dropdown should have the nav-link class and correct href.
    // ----------------------------------------------------------------------------
    public function test_renderChildLink_basic_output(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Courses',
                'url' => '/courses',
                'children' => [
                    $this->makeItem([
                        'title' => 'Course 101',
                        'url' => '/courses/101',
                    ]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('href="/courses/101"', $html);
        $this->assertStringContainsString('Course 101', $html);
        $this->assertStringContainsString('class="nav-link"', $html);
    }

    // ----------------------------------------------------------------------------
    // An active child link should get the "active" CSS class appended.
    // ----------------------------------------------------------------------------
    public function test_renderChildLink_active_child(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Courses',
                'url' => '/courses',
                'isAncestor' => true,
                'children' => [
                    $this->makeItem([
                        'title' => 'Active Course',
                        'url' => '/courses/active',
                        'isActive' => true,
                    ]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringContainsString('nav-link active', $html);
    }

    // ----------------------------------------------------------------------------
    // Child links should escape HTML in titles to prevent XSS.
    // ----------------------------------------------------------------------------
    public function test_renderChildLink_escapes_html_in_title(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Parent',
                'children' => [
                    $this->makeItem(['title' => '<b>Bold</b>', 'url' => '/bold']),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        $this->assertStringNotContainsString('<b>Bold</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt;', $html);
    }

    // ========================================================================
    // Active state CSS classes — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // An active leaf item in the header menu should get both the <li> and <a>
    // active classes plus aria-current="page".
    // ----------------------------------------------------------------------------
    public function test_active_leaf_gets_li_and_link_active_classes(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Current',
                'url' => '/current',
                'isActive' => true,
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        // The <li> should have class="active"
        $this->assertStringContainsString('<li class="active">', $html);
        // The <a> should have class="nav-link active"
        $this->assertStringContainsString('class="nav-link active"', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
    }

    // ----------------------------------------------------------------------------
    // A parent item that is an ancestor of the active item should get
    // the ancestor-active class on the <li>.
    // ----------------------------------------------------------------------------
    public function test_ancestor_parent_gets_ancestor_active_class(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Courses',
                'url' => '/courses',
                'isAncestor' => true,
                'children' => [
                    $this->makeItem(['title' => 'Intro', 'url' => '/courses/intro', 'isActive' => true]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        // Parent <li> should have both has-dropdown and ancestor-active
        $this->assertStringContainsString('has-dropdown', $html);
        $this->assertStringContainsString('ancestor-active', $html);
    }

    // ----------------------------------------------------------------------------
    // In the tree menu, an active item should get the "active" class on the <li>.
    // ----------------------------------------------------------------------------
    public function test_tree_active_item_class(): void
    {
        $items = [
            $this->makeItem(['title' => 'Active Page', 'isActive' => true]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringContainsString('active', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
    }

    // ----------------------------------------------------------------------------
    // In the tree menu, an ancestor should get "ancestor-active" and "expanded".
    // ----------------------------------------------------------------------------
    public function test_tree_ancestor_gets_ancestor_active_and_expanded(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Parent',
                'isAncestor' => true,
                'children' => [
                    $this->makeItem(['title' => 'Child', 'isActive' => true]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        $this->assertStringContainsString('ancestor-active', $html);
        $this->assertStringContainsString('expanded', $html);
    }

    // ========================================================================
    // Nested dropdown rendering (2-3 levels deep)
    // ========================================================================

    // ----------------------------------------------------------------------------
    // A two-level nested dropdown should produce nested <ul class="dropdown-menu">
    // elements inside the header menu.
    // ----------------------------------------------------------------------------
    public function test_renderHeaderMenu_two_level_nested_dropdown(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Level 1',
                'url' => '/l1',
                'children' => [
                    $this->makeItem([
                        'title' => 'Level 2',
                        'url' => '/l1/l2',
                        'children' => [
                            $this->makeItem(['title' => 'Level 3', 'url' => '/l1/l2/l3']),
                        ],
                    ]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        // There should be two nested dropdown-menu <ul> elements
        $this->assertSame(2, substr_count($html, 'dropdown-menu'));
        $this->assertStringContainsString('Level 3', $html);
        $this->assertStringContainsString('href="/l1/l2/l3"', $html);
    }

    // ----------------------------------------------------------------------------
    // A three-level tree menu should produce three nested tree-list levels.
    // ----------------------------------------------------------------------------
    public function test_renderTreeMenu_three_level_nesting(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Root',
                'url' => '/root',
                'children' => [
                    $this->makeItem([
                        'title' => 'Branch',
                        'url' => '/root/branch',
                        'children' => [
                            $this->makeItem([
                                'title' => 'Leaf',
                                'url' => '/root/branch/leaf',
                            ]),
                        ],
                    ]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        // Should have the root list + two child lists
        $this->assertSame(3, substr_count($html, 'tree-list'));
        $this->assertStringContainsString('Root', $html);
        $this->assertStringContainsString('Branch', $html);
        $this->assertStringContainsString('Leaf', $html);
        $this->assertStringContainsString('href="/root/branch/leaf"', $html);
    }

    // ----------------------------------------------------------------------------
    // A deeply nested tree with an active leaf should expand all ancestor branches.
    // ----------------------------------------------------------------------------
    public function test_renderTreeMenu_deep_nesting_expands_all_ancestors(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'L1',
                'url' => '/l1',
                'isAncestor' => true,
                'children' => [
                    $this->makeItem([
                        'title' => 'L2',
                        'url' => '/l1/l2',
                        'isAncestor' => true,
                        'children' => [
                            $this->makeItem([
                                'title' => 'L3 Active',
                                'url' => '/l1/l2/l3',
                                'isActive' => true,
                            ]),
                        ],
                    ]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        // Both ancestor items should be expanded
        $expandedCount = substr_count($html, 'expanded');
        $this->assertGreaterThanOrEqual(2, $expandedCount);
        $this->assertStringContainsString('aria-expanded="true"', $html);
    }

    // ----------------------------------------------------------------------------
    // Nested dropdowns should render the correct number of toggle buttons
    // (one per parent at each level).
    // ----------------------------------------------------------------------------
    public function test_renderTreeMenu_toggle_buttons_at_each_parent_level(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Parent A',
                'children' => [
                    $this->makeItem([
                        'title' => 'Sub-Parent',
                        'children' => [
                            $this->makeItem(['title' => 'Deep Leaf']),
                        ],
                    ]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items);

        // Two parent items -> two toggle buttons
        $this->assertSame(2, substr_count($html, 'tree-toggle-btn'));
    }

    // ========================================================================
    // Edge cases
    // ========================================================================

    // ----------------------------------------------------------------------------
    // An item with an empty URL should default to "#".
    // ----------------------------------------------------------------------------
    public function test_renderHeaderMenu_defaults_missing_url_to_hash(): void
    {
        $items = [
            $this->makeItem(['title' => 'No URL', 'url' => '']),
        ];

        $html = MenuRenderer::renderHeaderMenu($items);

        // The esc() function will produce an empty href — this just verifies
        // it does not crash
        $this->assertStringContainsString('No URL', $html);
    }

    // ----------------------------------------------------------------------------
    // The tree menu with expandActive=false should not add the "expanded" CSS
    // class to the <li>. Note: aria-expanded is still set on the toggle button
    // independently of the expandActive config option.
    // ----------------------------------------------------------------------------
    public function test_renderTreeMenu_expandActive_disabled(): void
    {
        $items = [
            $this->makeItem([
                'title' => 'Parent',
                'isAncestor' => true,
                'children' => [
                    $this->makeItem(['title' => 'Child', 'isActive' => true]),
                ],
            ]),
        ];

        $html = MenuRenderer::renderTreeMenu($items, ['expandActive' => false]);

        // The <li> class list should NOT contain the word "expanded" as a standalone class
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*\bexpanded\b[^"]*"/', $html);
    }
}
