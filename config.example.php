<?php

// Site configuration. Copy this file to config.php and adjust the values.
// config.php is gitignored — it holds your site-specific settings.

return [
    // Site identity
    'site_name'      => 'My Site',          // shown in browser title bar and header
    'admin_title'    => 'My Site',          // prefix for admin page titles
    'auth_realm'     => 'Content Editor',   // text shown in HTTP Basic auth popup
    'storage_prefix' => 'litemd',           // prefix for localStorage/cookie keys

    // History / backups
    'max_backups'    => 50,                // per-file backup limit; oldest auto-deleted. -1 = unlimited (default)
    'max_log_lines'  => 10000,             // editor log line limit; oldest trimmed. -1 = unlimited (default)

    // Menus are auto-discovered from content/_*.menu files:
    //   _main.menu   → header navigation (always required)
    //   _*.menu      → sidebar menus (e.g. _course.menu → key "course")
    // Create and manage menus through the admin menu editor.
];
