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
    // Member-only items should display a lock icon SVG.
    // ----------------------------------------------------------------------------
    public function test_renderHeaderMenu_adds_lock_icon_for_memberOnly(): void
    {
        $items = [
            $this->makeItem(['title' => 'Members', 'memberOnly' => true]),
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
}
