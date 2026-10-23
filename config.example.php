<?php

// Copy to config.php for site settings. The copy is gitignored.

return [
    // Site identity
    'site_name'      => 'My Site',          // shown in browser title bar and header
    'storage_prefix' => 'litemd',           // prefix for localStorage/cookie keys

    // Version history (content/.history/ store)
    'max_backups'    => 50,                // versions kept per file; oldest auto-pruned. -1 = unlimited (default)

    // Logging — rotating log files in admin/logs/
    'log_lines_per_file' => 1000,          // lines per log file before rotating to a new one

    // Menus are discovered in the active content tree: _main.menu is the header; other
    // _*.menu files are sidebars. Manage them in the admin.

    // Theme folder under themes/. Colors/fonts come from assets/css/custom.css; theme.php
    // holds metadata. Themes can add JS and override partials. Defaults to papyrus.
    'theme' => 'papyrus',

    // Redirect every http:// request to https://. Turn on for the live site once it has an SSL
    // certificate; leave off for local http installs.
    // 'force_https' => true,

    // Scheme and host of the live site, no path (e.g. https://www.example.org). Used for
    // absolute links such as password-reset emails instead of the request's Host header, and
    // requests for any other host (e.g. without www) redirect here.
    // 'site_origin' => 'https://www.example.org',

    // File-upload extensions; omit to use ConfigLoader::allowedFileExtensions() defaults.
    // Keep executable types disabled. Only config.php exposes this setting.
    // 'allowed_file_extensions' => ['pdf', 'zip', 'txt', 'csv', 'mp3', 'mp4'],
];
