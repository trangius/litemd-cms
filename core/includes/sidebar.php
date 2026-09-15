<?php
declare(strict_types=1);

use LiteMD\MenuRenderer;

// Skip an empty sidebar; index.php supplies the selected menu.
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
<?php \LiteMD\Plugin::renderSlot('sidebar-extras'); ?>
</aside>
