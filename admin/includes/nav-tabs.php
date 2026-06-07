<?php
// ----------------------------------------------------------------------------
// Shared definitions of admin top-nav tabs. Used by includes/topnav.php to
// render the tab strip — keeping these in one place avoids hardcoding the
// SVG icon markup at the call site.
//
// Each entry is keyed by its slug (also used as the relative href by default).
// Fields:
//   label  — text shown in the tab
//   icon   — inner SVG markup for a 20x20 viewBox (no <svg> wrapper)
//   role   — minimum role required to see this tab (default 'editor')
//   href   — override the link target (defaults to the array key / slug)
//
// The Pages tab is the admin home (URL /admin/), so its href is '.' rather
// than a slug like 'editor'.
// ----------------------------------------------------------------------------
return [
    'editor' => [
        'label' => 'Pages',
        'href'  => '.',
        'icon'  => '<path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="10" x2="14" y2="10" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="13" x2="12" y2="13" stroke="currentColor" stroke-width="1.5"/>',
    ],
    'menus' => [
        'label' => 'Menus',
        'icon'  => '<line x1="3" y1="5" x2="17" y2="5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="10" x2="17" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="15" x2="17" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>',
    ],
    'images' => [
        'label' => 'Images',
        'icon'  => '<rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>',
    ],
    'files' => [
        'label' => 'Files',
        'icon'  => '<path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/>',
    ],
    'publishes' => [
        'label' => 'Publishes',
        'icon'  => '<circle cx="10" cy="10" r="7" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10 6v4l3 2" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>',
    ],
    'advanced' => [
        'label' => 'Advanced',
        'role'  => 'admin',
        'icon'  => '<path d="M8.3 2h3.4l.5 2.3a6 6 0 0 1 1.7 1l2.1-.9 1.7 3-1.6 1.4a6 6 0 0 1 0 2l1.6 1.4-1.7 3-2.1-.9a6 6 0 0 1-1.7 1L11.7 18H8.3l-.5-2.3a6 6 0 0 1-1.7-1l-2.1.9-1.7-3 1.6-1.4a6 6 0 0 1 0-2L2.3 7.8 4 4.8l2.1.9a6 6 0 0 1 1.7-1z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><circle cx="10" cy="10" r="2.5" fill="none" stroke="currentColor" stroke-width="1.5"/>',
    ],
];
