<?php

// Site configuration. Copy this file to config.php and adjust the values.
// config.php is gitignored — it holds your site-specific settings.

return [
    // Site identity
    'site_name'      => 'My Site',          // shown in browser title bar and header
    'storage_prefix' => 'litemd',           // prefix for localStorage/cookie keys

    // Version history (content/.history/ store)
    'max_backups'    => 50,                // versions kept per file; oldest auto-pruned. -1 = unlimited (default)

    // Logging — rotating log files in admin/logs/
    'log_lines_per_file' => 1000,          // lines per log file before rotating to a new one

    // Menus are auto-discovered from content/_*.menu files:
    //   _main.menu   → header navigation (always required)
    //   _*.menu      → sidebar menus (e.g. _course.menu → key "course")
    // Create and manage menus through the admin menu editor.

    // Active theme. Names a folder under themes/<name>/. The theme can
    // ship its own colors/fonts (theme.php), CSS (assets/css/custom.css), JS,
    // and even layout overrides (includes/header.php, etc.). Defaults to
    // 'papyrus' if not set. Bundled themes: papyrus, ocean, console, inverted.
    'theme' => 'papyrus',

    // Whitelist of extensions accepted by the generic file uploader in the
    // admin. Leave this key absent to use the built-in default, which is:
    //
    //   pdf, doc, docx, odt, rtf, txt,
    //   xls, xlsx, ods, csv,
    //   ppt, pptx, odp,
    //   zip, tar, gz, 7z, rar,
    //   mp3, wav, ogg, m4a, flac,
    //   mp4, mov, webm, m4v,
    //   epub, mobi,
    //   json, xml
    //
    // Uncomment and edit only if you want to narrow or extend it. Never add
    // executable extensions (php, phtml, phar, cgi, pl, py, sh, html, etc.) —
    // uploaded files are served from /files/<name> and any executable type
    // would be runnable on the server. This setting is intentionally not
    // exposed in the web admin so only a user with SFTP/shell access to this
    // file can change it.
    // 'allowed_file_extensions' => ['pdf', 'zip', 'txt', 'csv', 'mp3', 'mp4'],
];
