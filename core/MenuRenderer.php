<?php

declare(strict_types=1);

namespace LiteMD;

final class MenuRenderer
{
    // Escape a string for safe HTML output using UTF-8 and ENT_QUOTES.
    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    // Plugins receive an escaped label and can prepend/append trusted markup.
    public static function renderLabel(array $item): string
    {
        return Plugin::applyFilters('menu_label', self::esc($item['title'] ?? ''), ['item' => $item]);
    }

    // Render an escaped link with filtered label, active state, and optional
    // classes/attributes.
    private static function renderAnchor(array $item, string $linkClass, string $extraClass = '', string $extraAttributes = ''): string
    {
        if (!empty($item['isActive'])) {
            $linkClass .= ' active';
        }
        if ($extraClass !== '' && !str_contains($linkClass, $extraClass)) {
            $linkClass .= ' ' . $extraClass;
        }
        $title = self::renderLabel($item);
        $url = self::esc($item['url'] ?? '#');
        $ariaCurrent = !empty($item['isActive']) ? ' aria-current="page"' : '';
        return '<a href="' . $url . '" class="' . $linkClass . '"' . $ariaCurrent . $extraAttributes . '>' . $title . '</a>';
    }

    // Render a child anchor with the nav-link class.
    private static function renderChildLink(array $child): string
    {
        return self::renderAnchor($child, 'nav-link');
    }

    /**
     * Render header links with nested dropdowns.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public static function renderHeaderMenu(array $items): string
    {
        if (empty($items)) {
            return '';
        }

        $html = '<ul class="nav-list">';

        foreach ($items as $item) {
            $html .= self::renderHeaderItem($item);
        }

        $html .= '</ul>';

        return $html;
    }

    /**
     * Render a sidebar/mobile tree with configurable classes and active expansion.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed>            $config
     */
    public static function renderTreeMenu(array $items, array $config = []): string
    {
        $config = array_merge([
            'listClass' => 'tree-list',
            'childListClass' => 'tree-list tree-children',
            'itemClass' => 'tree-item',
            'parentClass' => 'tree-parent',
            'linkClass' => 'tree-link',
            'linkWrapperClass' => 'tree-link-wrapper',
            'toggleButtonClass' => 'tree-toggle-btn',
            'toggleButtonLabel' => 'Toggle submenu',
            'expandActive' => true,
            'enableSidebarTriggerAttributes' => false,
        ], $config);

        return self::renderTreeLevel($items, $config['listClass'], $config);
    }

    /**
     * Render a header link, adding an arrow and dropdown for children.
     *
     * @param array<string, mixed> $item
     */
    private static function renderHeaderItem(array $item): string
    {
        $hasChildren = !empty($item['children']);
        $liClasses = [];
        if ($hasChildren) {
            $liClasses[] = 'has-dropdown';
        }
        if (!empty($item['isActive'])) {
            $liClasses[] = 'active';
        } elseif (!empty($item['isAncestor'])) {
            $liClasses[] = 'ancestor-active';
        }

        $liClassAttr = empty($liClasses) ? '' : ' class="' . implode(' ', $liClasses) . '"';
        $html = '<li' . $liClassAttr . '>';

        // The navigable link itself is identical for parents and leaves
        $html .= self::renderAnchor($item, 'nav-link');

        // Items with children additionally get a dropdown arrow button + submenu
        if ($hasChildren) {
            $html .= '<button class="dropdown-toggle" aria-expanded="false" aria-label="' . self::esc($item['title']) . ' submenu">';
            $html .= '<svg class="dropdown-icon" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">';
            $html .= '<path d="M2 4l4 4 4-4" stroke="currentColor" stroke-width="2" fill="none"/>';
            $html .= '</svg>';
            $html .= '</button>';

            $html .= self::renderHeaderSubmenu($item);
        }

        $html .= '</li>';

        return $html;
    }

    /**
     * Render nested header dropdown lists.
     *
     * @param array<string, mixed> $item
     */
    private static function renderHeaderSubmenu(array $item): string
    {
        if (empty($item['children'])) {
            return '';
        }

        $html = '<ul class="dropdown-menu">';
        foreach ($item['children'] as $child) {
            $html .= '<li>';
            $html .= self::renderChildLink($child);
            if (!empty($child['children'])) {
                $html .= self::renderHeaderSubmenu($child);
            }
            $html .= '</li>';
        }
        $html .= '</ul>';

        return $html;
    }

    /**
     * Render one tree level as a list.
     *
     * @param array<int, array<string, mixed>> $items
     */
    private static function renderTreeLevel(array $items, string $listClass, array $config): string
    {
        $html = '<ul class="' . $listClass . '">';

        foreach ($items as $item) {
            $html .= self::renderTreeItem($item, $config);
        }

        $html .= '</ul>';

        return $html;
    }

    /**
     * Render a tree link, adding a toggle for children and optional sidebar-trigger
     * attributes.
     *
     * @param array<string, mixed> $item
     */
    private static function renderTreeItem(array $item, array $config): string
    {
        $hasChildren = !empty($item['children']);

        // Build the list of CSS classes for this <li> element
        $itemClasses = [$config['itemClass']];

        if ($hasChildren) {
            $itemClasses[] = $config['parentClass'];
        }
        if (!empty($item['isActive'])) {
            $itemClasses[] = 'active';
        }
        if (!empty($item['isAncestor']) && !in_array('ancestor-active', $itemClasses, true)) {
            $itemClasses[] = 'ancestor-active';
        }
        if ($hasChildren && $config['expandActive']) {
            if (!empty($item['isActive']) || !empty($item['isAncestor'])) {
                $itemClasses[] = 'expanded';
            }
        }

        $html = '<li class="' . implode(' ', $itemClasses) . '">';
        $url = self::esc($item['url'] ?? '#');

        $isSidebarTrigger = !empty($config['enableSidebarTriggerAttributes']) && !empty($item['sidebarTrigger']);
        $sidebarTriggerUrl = $isSidebarTrigger
            ? self::esc($item['sidebarTrigger']['url'] ?? $url)
            : '';
        $sidebarTriggerKey = $isSidebarTrigger
            ? self::esc($item['sidebarTrigger']['key'] ?? '')
            : '';

        // Build the anchor once — parent and leaf items use identical link markup
        $linkAttributes = '';
        if ($isSidebarTrigger) {
            $linkAttributes = ' data-action="show-sidebar-menu" data-sidebar-key="' . $sidebarTriggerKey . '" data-sidebar-url="' . $sidebarTriggerUrl . '"';
        }
        $anchor = self::renderAnchor($item, $config['linkClass'], $isSidebarTrigger ? 'sidebar-trigger' : '', $linkAttributes);

        // Parent items: render the link + expand/collapse toggle button + child list
        if ($hasChildren) {
            $expanded = (!empty($item['isActive']) || !empty($item['isAncestor'])) ? 'true' : 'false';
            $html .= '<div class="' . $config['linkWrapperClass'] . '">';
            $html .= $anchor;
            $html .= '<button class="' . $config['toggleButtonClass'] . '" aria-expanded="' . $expanded . '" aria-label="' . self::esc($config['toggleButtonLabel']) . '">';
            $html .= '<svg class="tree-arrow" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">';
            $html .= '<path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="2" fill="none"/>';
            $html .= '</svg>';
            $html .= '</button>';
            $html .= '</div>';
            $html .= self::renderTreeLevel($item['children'], $config['childListClass'], $config);
        } else {
            // Leaf items: just the anchor link
            $html .= $anchor;
        }

        $html .= '</li>';

        return $html;
    }
}
