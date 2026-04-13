<?php
// Console — terminal-inspired theme. Monospace everywhere, sharp corners, with
// a restructured layout: the main menu becomes a vertical sidebar on the left,
// and the active sub-menu becomes a horizontal bar across the top (see
// includes/header.php, includes/sidebar.php, and assets/css/custom.css).
//
// These tokens are the LIGHT mode (warm paper background, dark green accent).
// The DARK mode variant is declared as a body.theme-dark {} block inside
// assets/css/custom.css and kicks in when the site's day/night toggle adds
// the theme-dark class to <body>. The papyrus theme uses the same pattern.
return [
    'description'    => 'Terminal-inspired — monospace everywhere, sharp corners, green accents.',
    'primary_base'   => '#047857',                                              // dark green accent — readable on light bg
    'primary_dark'   => '#065f46',                                              // hover variant
    'primary_light'  => '#10b981',                                              // brighter green
    'text'           => '#1f2937',                                              // dark slate body text
    'text_light'     => '#6b7280',                                              // muted gray for hints
    'background'     => '#f7f5f0',                                              // warm off-white page background
    'background_alt' => '#ebe8e0',                                              // warmer cream for panels
    'border'         => '#d4d4d4',                                              // soft light-gray borders
    'font_heading'   => 'ui-monospace, "SF Mono", Menlo, Consolas, monospace',
    'font_body'      => 'ui-monospace, "SF Mono", Menlo, Consolas, monospace',
    'border_radius'  => '0',                                                    // sharp corners
];
