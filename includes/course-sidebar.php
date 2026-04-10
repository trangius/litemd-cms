<?php
declare(strict_types=1);

use LiteMD\MenuRenderer;

// Guard clause: if there are no course menu items, skip rendering the sidebar
// entirely. The variable default protects against inclusion without context.
$courseMenu = $courseMenu ?? [];

if (empty($courseMenu)) {
    return;
}
?>
<!-- Desktop Course Sidebar: renders the full course menu tree as a collapsible
     navigation panel shown alongside the main content on wider viewports -->
<aside class="course-sidebar" aria-label="Course navigation">
    <nav>
        <?= MenuRenderer::renderTreeMenu($courseMenu, [
            'toggleButtonLabel' => 'Toggle course submenu',
        ]) ?>
    </nav>
</aside>
