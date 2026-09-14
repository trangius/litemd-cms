<?php
declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\Plugin;
use LiteMD\MenuRenderer;
use LiteMD\Plugins\Users\Plugin as Users;
use PHPUnit\Framework\TestCase;

final class PluginRenderingTest extends TestCase
{
    private array $filters;
    private array $slots;

    protected function setUp(): void
    {
        require_once PROJECT_ROOT . '/plugins/users/Plugin.php';
        $this->filters = (new \ReflectionProperty(Plugin::class, 'filters'))->getValue();
        $this->slots = (new \ReflectionProperty(Plugin::class, 'slots'))->getValue();
        Plugin::addFilter('menu_label', [Users::class, 'decorateMenuLabel']);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Plugin::class, 'filters'))->setValue(null, $this->filters);
        (new \ReflectionProperty(Plugin::class, 'slots'))->setValue(null, $this->slots);
    }

    private function makeItem(array $overrides = []): array
    {
        return array_merge(['title' => 'Page', 'url' => '/page', 'children' => [], 'isActive' => false, 'isAncestor' => false], $overrides);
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


    public function test_inverted_desktop_preserves_slots_and_decorated_labels(): void
    {
        Plugin::addToSlot('header-actions', fn() => '<span data-probe="header">Header extension</span>');
        Plugin::addToSlot('sidebar-extras', fn() => '<span data-probe="sidebar">Sidebar extension</span>');
        $basePath = '';
        $siteName = 'Test';
        $mainMenu = [];
        $activeSidebarMenu = [$this->makeItem(['title' => '<Private>', 'locked' => true, 'isActive' => true])];
        ob_start();
        include PROJECT_ROOT . '/themes/inverted/includes/header.php';
        include PROJECT_ROOT . '/themes/inverted/includes/sidebar.php';
        $html = ob_get_clean();
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//aside[@class="console-sidebar"]//*[@data-probe="header"]')->length);
        $this->assertSame(1, $xpath->query('//nav[@class="console-topbar"]//*[@data-probe="sidebar"]')->length);
        $this->assertSame(1, $xpath->query('//nav[@class="console-topbar"]//*[@class="member-lock-icon"]')->length);
        $this->assertSame(1, $xpath->query('//nav[@class="console-topbar"]//a[@aria-current="page"]')->length);
        $this->assertStringContainsString('&lt;Private&gt;', $html);
    }

    public function test_core_has_no_membership_decoration_without_plugin(): void
    {
        (new \ReflectionProperty(Plugin::class, 'filters'))->setValue(null, []);
        $this->assertSame('&lt;Private&gt;', MenuRenderer::renderLabel(['title' => '<Private>', 'locked' => true]));
    }
}
