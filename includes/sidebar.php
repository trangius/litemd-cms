<?php
declare(strict_types=1);

use LiteMD\MenuRenderer;

// Guard clause: if there are no sidebar menu items, skip rendering entirely.
// $activeSidebarMenu is set by index.php from the resolved sidebar config.
$activeSidebarMenu = $activeSidebarMenu ?? [];

if (empty($activeSidebarMenu)) {
    return;
}
?>
<!-- Desktop Sidebar: renders the active sidebar menu tree as a collapsible
     navigation panel shown alongside the main content on wider viewports -->
<aside class="course-sidebar" aria-label="Sidebar navigation">
    <nav>
        <?= MenuRenderer::renderTreeMenu($activeSidebarMenu, [
            'toggleButtonLabel' => 'Toggle submenu',
        ]) ?>
    </nav>
<!-- PLUGIN SLOT: sidebar-extras (widgets, filters below sidebar nav) -->
</aside>
