<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Register a plugin nav tab for the admin top navigation bar.
// Called by plugins during their register() phase. Each tab needs:
//   slug  — URL segment (becomes the href and $activeTab value)
//   label — display text
//   icon  — SVG inner content for a 20×20 viewBox (same format as core tabs)
//   role  — minimum role required: 'editor' (default), 'admin', or 'superadmin'
// ----------------------------------------------------------------------------
function editor_register_nav_tab(array $tab): void
{
    global $_editor_plugin_nav_tabs;
    if (!isset($_editor_plugin_nav_tabs)) {
        $_editor_plugin_nav_tabs = [];
    }
    $_editor_plugin_nav_tabs[] = $tab;
}

// ----------------------------------------------------------------------------
// Return all registered plugin nav tabs. Merges manually registered tabs with
// any admin pages plugins added via Plugin::addAdminPage().
// ----------------------------------------------------------------------------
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
