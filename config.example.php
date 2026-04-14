<?php

// Site configuration. Copy this file to config.php and adjust the values.
// config.php is gitignored — it holds your site-specific settings.

return [
    // Site identity
    'site_name'      => 'My Site',          // shown in browser title bar and header
    'storage_prefix' => 'litemd',           // prefix for localStorage/cookie keys

    // History / backups
    'max_backups'    => 50,                // per-file backup limit; oldest auto-deleted. -1 = unlimited (default)

    // Logging — rotating log files in admin/logs/
    'log_lines_per_file' => 1000,          // lines per log file before rotating to a new one

    // Menus are auto-discovered from content/_*.menu files:
    //   _main.menu   → header navigation (always required)
    //   _*.menu      → sidebar menus (e.g. _course.menu → key "course")
    // Create and manage menus through the admin menu editor.

    // Active theme. Names a folder under custom/themes/<name>/. The theme can
    // ship its own colors/fonts (theme.php), CSS (assets/css/custom.css), JS,
    // and even layout overrides (includes/header.php, etc.). Defaults to
    // 'classic' if not set. Bundled themes: classic, ocean, papyrus, console.
    'theme' => 'classic',
];
