<?php

// Site configuration. Copy this file to config.php and adjust the values.
// config.php is gitignored — it holds your site-specific settings.

return [
    // Site identity
    'site_name'      => 'My Site',          // shown in browser title bar and header
    'admin_title'    => 'My Site',          // prefix for admin page titles
    'auth_realm'     => 'Content Editor',   // text shown in HTTP Basic auth popup
    'storage_prefix' => 'litemd',           // prefix for localStorage/cookie keys

    // Menus: define one "header" menu and zero or more "sidebar" menus.
    // Each key is a menu identifier used in page front matter (e.g. sidebar: course).
    'menus' => [
        'main' => [
            'file'  => '_main.menu',    // filename inside content/
            'type'  => 'header',        // rendered as top navigation bar
            'label' => 'Main Menu',     // label shown in the admin menu editor
        ],
        // Example sidebar menu (uncomment to enable):
        // 'course' => [
        //     'file'  => '_course.menu',
        //     'type'  => 'sidebar',
        //     'label' => 'Course Menu',
        // ],
    ],
];
