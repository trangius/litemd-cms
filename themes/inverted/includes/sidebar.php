<?php
declare(strict_types=1);

// Inverted sidebar: render the core sidebar and desktop submenu bar. CSS selects the
// layout; omit both when no submenu is active.
require dirname(__DIR__, 3) . '/core/includes/sidebar.php';

// Skip the desktop bar when there is no submenu.
$activeSidebarMenu = $activeSidebarMenu ?? [];
if (empty($activeSidebarMenu)) {
    return;
}

// Render nested lists for cascading dropdowns.
$renderLevel = function (array $items, int $depth = 0) use (&$renderLevel): string {
    $ulClass = $depth === 0 ? 'console-topbar-list' : 'console-topbar-sub';
    $html = '<ul class="' . $ulClass . '">';

    foreach ($items as $item) {
        $hasChildren = !empty($item['children']);

        $classes = ['console-topbar-item'];
        if ($hasChildren) {
            $classes[] = 'has-sub';
        }
        if (!empty($item['isActive'])) {
            $classes[] = 'is-active';
        }
        if (!empty($item['isAncestor'])) {
            $classes[] = 'is-ancestor';
        }

        $title = \LiteMD\MenuRenderer::renderLabel($item);
        $url = htmlspecialchars($item['url'] ?? '#', ENT_QUOTES, 'UTF-8');

        $html .= '<li class="' . implode(' ', $classes) . '">';
        $html .= '<a href="' . $url . '"' . (!empty($item['isActive']) ? ' aria-current="page"' : '') . '>';
        $html .= '<span class="console-topbar-label">' . $title . '</span>';

        // Point down for top-level dropdowns and right for nested ones.
        if ($hasChildren) {
            $arrow = $depth === 0 ? '&#9662;' : '&#9656;';
            $html .= '<span class="console-topbar-arrow" aria-hidden="true">' . $arrow . '</span>';
        }

        $html .= '</a>';

        if ($hasChildren) {
            $html .= $renderLevel($item['children'], $depth + 1);
        }

        $html .= '</li>';
    }

    $html .= '</ul>';
    return $html;
};
?>
<!-- Inverted theme: desktop submenu bar with cascading dropdowns. -->
<nav class="console-topbar" aria-label="Section navigation">
    <?= $renderLevel($activeSidebarMenu) ?>
    <?php \LiteMD\Plugin::renderSlot('sidebar-extras'); ?>
</nav>
