<?php
declare(strict_types=1);

// Console theme sidebar override. Renders BOTH the core .course-sidebar
// markup (for mobile fallback) AND the console-specific horizontal topbar
// (for desktop). Core sidebar.php self-returns when there is no active
// submenu, so requiring it is safe — it silently no-ops when not needed.
//
// On mobile, core CSS hides .course-sidebar and surfaces the submenu via
// the mobile-menu-panel slide-in. On desktop, console CSS hides both the
// core .course-sidebar and the mobile panel, and shows the .console-topbar
// rendered below.
require dirname(__DIR__, 3) . '/core/includes/sidebar.php';

// Only render the horizontal topbar when there actually is a submenu for
// this page — otherwise there's nothing to show.
$activeSidebarMenu = $activeSidebarMenu ?? [];
if (empty($activeSidebarMenu)) {
    return;
}

// Recursive renderer. Emits one <ul> for this level with one <li> per item;
// each item recurses into its children (if any), producing arbitrarily deep
// nested <ul>s that CSS can turn into cascading dropdown panels.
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

        // Arrow glyph: downward chevron for the top row, rightward for deeper
        // levels, hinting at the direction the dropdown will cascade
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
<!-- Console theme: horizontal sub-menu top bar, full tree with cascading dropdowns -->
<nav class="console-topbar" aria-label="Section navigation">
    <?= $renderLevel($activeSidebarMenu) ?>
    <?php \LiteMD\Plugin::renderSlot('sidebar-extras'); ?>
</nav>
