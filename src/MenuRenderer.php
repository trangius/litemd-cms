<?php

declare(strict_types=1);

namespace LiteMD;

final class MenuRenderer
{
    private static string $lockIcon = '<svg class="member-lock-icon" width="12" height="12" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4" fill="none" stroke="currentColor" stroke-width="2"/></svg>';

    // ----------------------------------------------------------------------------
    // Append a lock icon to the title if the menu item is flagged as member-only.
    // ----------------------------------------------------------------------------
    private static function titleWithLock(string $title, array $item): string
    {
        if (!empty($item['memberOnly'])) {
            return self::$lockIcon . ' ' . $title;
        }
        return $title;
    }

    // ----------------------------------------------------------------------------
    // Render a flat, single-level header navigation bar as an unordered list.
    // Each top-level item may contain a dropdown if it has children.
    // ----------------------------------------------------------------------------
    /**
     * Render the main navigation menu as an unordered list.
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

    // ----------------------------------------------------------------------------
    // Render a collapsible tree menu (sidebar / mobile nav) with configurable
    // CSS classes and expand-on-active behaviour.
    // ----------------------------------------------------------------------------
    /**
     * Render a hierarchical tree menu suitable for mobile and sidebar navigation.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, string>            $config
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
            'enableCourseTriggerAttributes' => false,
        ], $config);

        return self::renderTreeLevel($items, $config['listClass'], $config);
    }

    // ----------------------------------------------------------------------------
    // Render a single header nav item. Items with children become dropdown
    // buttons; leaf items become plain anchor links.
    // ----------------------------------------------------------------------------
    /**
     * Recursively build header navigation items.
     *
     * @param array<string, mixed> $item
     */
    private static function renderHeaderItem(array $item, int $depth = 0): string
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

        $linkClass = 'nav-link';
        if (!empty($item['isActive'])) {
            $linkClass .= ' active';
        }

        // Items with children render as a dropdown button + nested <ul>
        if ($hasChildren) {
            // Always start with dropdown closed, let JavaScript handle any opening
            $html .= '<button class="' . $linkClass . ' dropdown-toggle" aria-expanded="false">';
            $html .= self::titleWithLock(htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8'), $item);
            $html .= '<svg class="dropdown-icon" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">';
            $html .= '<path d="M2 4l4 4 4-4" stroke="currentColor" stroke-width="2" fill="none"/>';
            $html .= '</svg>';
            $html .= '</button>';

            $html .= '<ul class="dropdown-menu">';
            foreach ($item['children'] as $child) {
                $html .= '<li>';
                $childClass = 'nav-link';
                if (!empty($child['isActive'])) {
                    $childClass .= ' active';
                }
                $title = self::titleWithLock(htmlspecialchars($child['title'], ENT_QUOTES, 'UTF-8'), $child);
                $url = htmlspecialchars($child['url'] ?? '#', ENT_QUOTES, 'UTF-8');
                $html .= '<a href="' . $url . '" class="' . $childClass . '">' . $title . '</a>';

                if (!empty($child['children'])) {
                    $html .= self::renderHeaderSubmenu($child);
                }

                $html .= '</li>';
            }
            $html .= '</ul>';
        } else {
            // Leaf items render as a simple anchor link
            $title = self::titleWithLock(htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8'), $item);
            $url = htmlspecialchars($item['url'] ?? '#', ENT_QUOTES, 'UTF-8');
            $ariaCurrent = !empty($item['isActive']) ? ' aria-current="page"' : '';
            $html .= '<a href="' . $url . '" class="' . $linkClass . '"' . $ariaCurrent . '>' . $title . '</a>';
        }

        $html .= '</li>';

        return $html;
    }

    // ----------------------------------------------------------------------------
    // Recursively render nested dropdown sub-menus inside the header nav.
    // Produces a <ul class="dropdown-menu"> for each level of children.
    // ----------------------------------------------------------------------------
    /**
     * Render nested dropdown levels for the header.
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
            $childClass = 'nav-link';
            if (!empty($child['isActive'])) {
                $childClass .= ' active';
            }
            $title = self::titleWithLock(htmlspecialchars($child['title'], ENT_QUOTES, 'UTF-8'), $child);
            $url = htmlspecialchars($child['url'] ?? '#', ENT_QUOTES, 'UTF-8');
            $html .= '<a href="' . $url . '" class="' . $childClass . '">' . $title . '</a>';
            if (!empty($child['children'])) {
                $html .= self::renderHeaderSubmenu($child);
            }
            $html .= '</li>';
        }
        $html .= '</ul>';

        return $html;
    }

    // ----------------------------------------------------------------------------
    // Render one level of the tree menu as a <ul>, delegating each child
    // to renderTreeItem for individual item markup.
    // ----------------------------------------------------------------------------
    /**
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

    // ----------------------------------------------------------------------------
    // Render a single tree menu item. Parent items get a link + toggle button
    // wrapper; leaf items get a plain link. Handles active/ancestor CSS classes,
    // expand state, and optional course-trigger data attributes.
    // ----------------------------------------------------------------------------
    /**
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
        $title = self::titleWithLock(htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8'), $item);
        $url = htmlspecialchars($item['url'] ?? '#', ENT_QUOTES, 'UTF-8');

        $isCourseTrigger = !empty($config['enableCourseTriggerAttributes']) && !empty($item['courseTrigger']);
        $courseTriggerUrl = $isCourseTrigger
            ? htmlspecialchars($item['courseTrigger']['url'] ?? $url, ENT_QUOTES, 'UTF-8')
            : '';

        // Parent items: render a link + expand/collapse toggle button + child list
        if ($hasChildren) {
            $expanded = (!empty($item['isActive']) || !empty($item['isAncestor'])) ? 'true' : 'false';
            $html .= '<div class="' . $config['linkWrapperClass'] . '">';
            $linkClass = $config['linkClass'];
            if (!empty($item['isActive'])) {
                $linkClass .= ' active';
            }
            if ($isCourseTrigger && !str_contains($linkClass, 'course-trigger')) {
                $linkClass .= ' course-trigger';
            }
            $ariaCurrent = !empty($item['isActive']) ? ' aria-current="page"' : '';
            $linkAttributes = '';
            if ($isCourseTrigger) {
                $linkAttributes .= ' data-action="show-course-menu" data-course-url="' . $courseTriggerUrl . '"';
            }
            $html .= '<a href="' . $url . '" class="' . $linkClass . '"' . $ariaCurrent . $linkAttributes . '>' . $title . '</a>';
            $html .= '<button class="' . $config['toggleButtonClass'] . '" aria-expanded="' . $expanded . '" aria-label="' . htmlspecialchars($config['toggleButtonLabel'], ENT_QUOTES, 'UTF-8') . '">';
            $html .= '<svg class="tree-arrow" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">';
            $html .= '<path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="2" fill="none"/>';
            $html .= '</svg>';
            $html .= '</button>';
            $html .= '</div>';
            $html .= self::renderTreeLevel($item['children'], $config['childListClass'], $config);
        } else {
            // Leaf items: render a simple anchor link
            $linkClass = $config['linkClass'];
            if (!empty($item['isActive'])) {
                $linkClass .= ' active';
            }
            if ($isCourseTrigger && !str_contains($linkClass, 'course-trigger')) {
                $linkClass .= ' course-trigger';
            }
            $ariaCurrent = !empty($item['isActive']) ? ' aria-current="page"' : '';
            $linkAttributes = '';
            if ($isCourseTrigger) {
                $linkAttributes .= ' data-action="show-course-menu" data-course-url="' . $courseTriggerUrl . '"';
            }
            $html .= '<a href="' . $url . '" class="' . $linkClass . '"' . $ariaCurrent . $linkAttributes . '>' . $title . '</a>';
        }

        $html .= '</li>';

        return $html;
    }
}
