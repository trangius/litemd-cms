<?php

// Site configuration. Copy this file to config.php and adjust the values.
// config.php is gitignored — it holds your site-specific settings.

return [
    // Site identity
    'site_name'      => 'My Site',          // shown in browser title bar and header
    'storage_prefix' => 'litemd',           // prefix for localStorage/cookie keys

    // History / backups
    'max_backups'    => 50,                // per-file backup limit; oldest auto-deleted. -1 = unlimited (default)
    'max_log_lines'  => 10000,             // editor log line limit; oldest trimmed. -1 = unlimited (default)

    // Menus are auto-discovered from content/_*.menu files:
    //   _main.menu   → header navigation (always required)
    //   _*.menu      → sidebar menus (e.g. _course.menu → key "course")
    // Create and manage menus through the admin menu editor.

    // Active theme. Names a folder under custom/themes/<name>/. The theme can
    // ship its own colors/fonts (theme.php), CSS (assets/css/custom.css), JS,
    // and even layout overrides (includes/header.php, etc.). Defaults to
    // 'classic' if not set. Bundled themes: classic, ocean, papyrus, console.
    'theme' => 'classic',

    // Per-site token overrides. Merged on top of whatever the active theme
    // (if any) provides, so you can use a theme and still tweak individual
    // colors or fonts without forking the theme folder. All keys are optional;
    // values are emitted verbatim into a <style> tag in <head>, so they must
    // be valid CSS values (colors, font stacks, lengths).
    // 'theme_overrides' => [
    //     'primary_base'   => '#637cad',                  // accent color (links, buttons, active states)
    //     'primary_dark'   => '#4d629a',                  // hover/active variant of primary
    //     'primary_light'  => '#8396bd',                  // softer variant of primary
    //     'text'           => '#2c3e50',                  // main body text color
    //     'text_light'     => '#6c7a89',                  // muted text color (captions, hints)
    //     'background'     => '#fefefe',                  // page background
    //     'background_alt' => '#f8f9fa',                  // panels, cards, alternating rows
    //     'border'         => '#dee2e6',                  // hairlines, dividers, input borders
    //     'font_heading'   => '"Georgia", serif',         // headings (h1–h6)
    //     'font_body'      => '-apple-system, sans-serif', // body text
    //     'border_radius'  => '4px',                      // rounded corners on buttons, cards, inputs
    // ],
];
