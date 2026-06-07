<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Staged media passthrough. Serves files from content/staging/ to logged-in
// admins only — the staging tree is blocked from direct web access so drafts
// never leak, and static rules can't check a PHP session, so media goes
// through this checkpoint instead. Reached via the .htaccess rewrite
//   /admin/staging/(images|files)/...  and  /admin/staging/custom.css
// which set ?p=<relative path>. Used by the admin media browsers and the
// editor preview; traffic is one logged-in admin, so readfile() is plenty.
// ----------------------------------------------------------------------------

require_once __DIR__ . '/bootstrap.php';

// Auth checkpoint: plain 403 (not a login redirect) since this serves images
editor_start_session();
if (editor_current_user() === null) {
    http_response_code(403);
    exit;
}

// Only media subdirectories and the site CSS are reachable through here
$requested = (string) ($_GET['p'] ?? '');
$allowed = $requested === 'custom.css'
    || strpos($requested, 'images/') === 0
    || strpos($requested, 'files/') === 0;
if (!$allowed || strpos($requested, '..') !== false) {
    http_response_code(400);
    exit;
}

// Resolve and contain the path inside the staging tree (realpath collapses
// any traversal or symlink escape that survived the string checks)
$stagingDir = realpath(\LiteMD\Content::stagingDir());
$file = $stagingDir !== false ? realpath($stagingDir . '/' . $requested) : false;
if ($stagingDir === false || $file === false || !is_file($file)
    || strncmp($file, rtrim($stagingDir, '/') . '/', strlen(rtrim($stagingDir, '/')) + 1) !== 0) {
    http_response_code(404);
    exit;
}

// Content type from the extension — unknown types download as octet-stream
$mimeTypes = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
    'css' => 'text/css; charset=UTF-8', 'pdf' => 'application/pdf',
    'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4',
    'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
    'txt' => 'text/plain; charset=UTF-8', 'json' => 'application/json',
];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$mime = $mimeTypes[$ext] ?? 'application/octet-stream';

// Cheap caching for media browser thumbnails: ETag from size + mtime,
// private because the content is staged (admin-only)
$etag = '"' . filesize($file) . '-' . filemtime($file) . '"';
header('Cache-Control: private, max-age=0, must-revalidate');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
readfile($file);
