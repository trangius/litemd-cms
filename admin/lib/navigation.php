<?php

declare(strict_types=1);

// Register an admin tab with slug, label, icon (inner 20x20 SVG), and minimum role
// (defaults to editor).
function editor_register_nav_tab(array $tab): void
{
    global $_editor_plugin_nav_tabs;
    if (!isset($_editor_plugin_nav_tabs)) {
        $_editor_plugin_nav_tabs = [];
    }
    $_editor_plugin_nav_tabs[] = $tab;
}

// Combine manually registered tabs with Plugin::addAdminPage() entries.
function editor_get_plugin_nav_tabs(): array
{
    global $_editor_plugin_nav_tabs;
    $tabs = $_editor_plugin_nav_tabs ?? [];

    // Pull in admin pages registered by plugins through the plugin system
    foreach (\LiteMD\Plugin::adminPages() as $page) {
        $tabs[] = [
            'slug'  => 'plugin-page?slug=' . urlencode($page['slug'] ?? ''),
            'label' => $page['label'] ?? $page['slug'] ?? 'Plugin',
            'icon'  => $page['icon'] ?? '',
            'role'  => $page['role'] ?? 'admin',
        ];
    }

    return $tabs;
}
