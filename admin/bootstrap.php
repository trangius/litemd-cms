<?php

declare(strict_types=1);

// Load polyfills, site config, plugin system, and shared utilities
require_once dirname(__DIR__) . '/core/polyfills.php';
require_once dirname(__DIR__) . '/core/ConfigLoader.php';
require_once dirname(__DIR__) . '/core/BasePath.php';
require_once dirname(__DIR__) . '/core/Http.php';
require_once dirname(__DIR__) . '/core/Content.php';
require_once dirname(__DIR__) . '/core/Plugin.php';
require_once dirname(__DIR__) . '/core/PluginLoader.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/publish.php';

// The admin always works on the staging tree. Set before plugins load so any
// plugin using Content::current() reads/writes staged data in admin context.
\LiteMD\Content::setCurrent(\LiteMD\Content::stagingDir());

// Load installed plugins so their admin pages, API actions, and assets register
\LiteMD\PluginLoader::loadInstalled();

// ----------------------------------------------------------------------------
// Return the absolute path to the project root directory (one level up from admin/).
// ----------------------------------------------------------------------------
function editor_project_root(): string
{
    return dirname(__DIR__);
}

// ----------------------------------------------------------------------------
// Resolve and return the absolute path to the staging tree the admin edits
// (content/staging/), creating it on first use. Throws a RuntimeException if
// the directory cannot be resolved.
// ----------------------------------------------------------------------------
function editor_content_dir(): string
{
    $stagingDir = \LiteMD\Content::stagingDir();
    if (!is_dir($stagingDir)) {
        @mkdir($stagingDir, 0775, true);
    }

    $contentDir = realpath($stagingDir);
    if ($contentDir === false || !is_dir($contentDir)) {
        throw new RuntimeException('Content directory is unavailable.');
    }

    return normalize_slashes($contentDir);
}

// ----------------------------------------------------------------------------
// Write file content atomically: write to a temporary file first, then
// rename it into place so readers never see a partially-written file.
// ----------------------------------------------------------------------------
function write_atomic(string $absolutePath, string $content): bool
{
    $directory = dirname($absolutePath);
    $tmpName = '.' . basename($absolutePath) . '.tmp-' . unique_token(8);
    $tmpPath = $directory . '/' . $tmpName;

    $written = file_put_contents($tmpPath, $content, LOCK_EX);
    if ($written === false) {
        return false;
    }

    if (!rename($tmpPath, $absolutePath)) {
        @unlink($tmpPath);
        return false;
    }

    return true;
}

// ----------------------------------------------------------------------------
// Generate a cryptographically random hex token for temporary file names.
// Falls back to uniqid-based SHA1 if random_bytes is unavailable.
// ----------------------------------------------------------------------------
function unique_token(int $bytes = 8): string
{
    try {
        return bin2hex(random_bytes($bytes));
    } catch (Exception $e) {
        return sha1(uniqid('', true));
    }
}

// ----------------------------------------------------------------------------
// Auto-detect the URL base path from the current script name so the editor
// works correctly in subdirectory deployments (e.g. /cms). Delegates to
// the shared BasePath utility, stripping the /admin segment.
// ----------------------------------------------------------------------------
function editor_detect_base_path(): string
{
    return \LiteMD\BasePath::detect('/admin');
}

// ----------------------------------------------------------------------------
// Rewrite root-relative href and src attributes in rendered HTML to include
// the base path prefix, so assets and links resolve correctly in subdirectories.
// Delegates to the shared BasePath utility.
// ----------------------------------------------------------------------------
function editor_apply_base_path_to_html(string $html, string $basePath): string
{
    return \LiteMD\BasePath::applyToHtml($html, $basePath);
}

// ----------------------------------------------------------------------------
// Start the admin PHP session with an extended lifetime, an isolated save
// path, and secure cookie parameters. Must be called before any $_SESSION
// access. The long lifetime (7 days) prevents idle editor tabs from silently
// dropping the CSRF token; the isolated save path stops other sites sharing
// the same PHP session directory from garbage-collecting our session files
// with their own (possibly shorter) gc_maxlifetime setting.
// ----------------------------------------------------------------------------
function editor_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // 7 days — long enough that idle editor tabs never silently lose their CSRF token
    $lifetime = 7 * 24 * 60 * 60;

    // Isolate our session files so other XAMPP sites' GC can't sweep them
    $sessionDir = __DIR__ . '/.sessions';
    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0700, true);
    }
    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        session_save_path($sessionDir);
    }

    // These ini settings must be applied before session_start() to take effect
    @ini_set('session.gc_maxlifetime', (string) $lifetime);
    @ini_set('session.cookie_lifetime', (string) $lifetime);

    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

// ----------------------------------------------------------------------------
// Return the current session's CSRF token, generating and storing a new one
// if none exists yet. Requires an active session (call editor_start_session first).
// ----------------------------------------------------------------------------
function editor_get_or_create_csrf(): string
{
    if (!isset($_SESSION['editor_csrf']) || !is_string($_SESSION['editor_csrf']) || $_SESSION['editor_csrf'] === '') {
        try {
            $_SESSION['editor_csrf'] = bin2hex(random_bytes(32));
        } catch (Exception $e) {
            $_SESSION['editor_csrf'] = sha1(uniqid('', true));
        }
    }

    return $_SESSION['editor_csrf'];
}

// ----------------------------------------------------------------------------
// Verify that a submitted CSRF token matches the one stored in the session.
// Sends a 403 error response and exits if the token is missing or wrong.
// ----------------------------------------------------------------------------
function editor_require_csrf(string $token): void
{
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';

    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $token)) {
        editor_error_response('Invalid CSRF token.', 403);
    }
}

// ----------------------------------------------------------------------------
// Load all admin users from admins.htpasswd. If the file does not exist,
// seed it with a default superadmin account. Returns an array of
// ['username' => ..., 'hash' => ..., 'role' => ...] entries.
// ----------------------------------------------------------------------------
function editor_load_admins(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $file = __DIR__ . '/admins.htpasswd';
    if (!is_file($file)) {
        return [];
    }

    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }

    $admins = [];
    foreach ($lines as $line) {
        // Skip comment lines
        if (str_starts_with(trim($line), '#')) {
            continue;
        }
        $parts = explode(':', $line, 3);
        if (count($parts) !== 3) {
            continue;
        }
        $admins[] = [
            'username' => $parts[0],
            'hash'     => $parts[1],
            'role'     => $parts[2],
        ];
    }

    $cache = $admins;
    return $admins;
}

// ----------------------------------------------------------------------------
// Write the admin users array back to admins.htpasswd. Each entry must have
// 'username', 'hash', and 'role' keys. Clears the static cache so the next
// call to editor_load_admins() re-reads the file.
// ----------------------------------------------------------------------------
function editor_save_admins(array $admins): bool
{
    $lines = [];
    foreach ($admins as $admin) {
        $lines[] = $admin['username'] . ':' . $admin['hash'] . ':' . $admin['role'];
    }

    $file = __DIR__ . '/admins.htpasswd';
    $result = file_put_contents($file, implode("\n", $lines) . "\n", LOCK_EX);

    return $result !== false;
}

// ----------------------------------------------------------------------------
// Replace the named admin's password hash in admins.htpasswd. Returns 'ok'
// on success, 'not-found' when no admin has that username, or 'save-failed'
// when the file could not be written. Shared by the superadmin password
// update and the change-own-password action; the callers map the statuses
// to their own error messages.
// ----------------------------------------------------------------------------
function editor_set_admin_password(string $username, string $password): string
{
    $admins = editor_load_admins();
    $found = false;

    foreach ($admins as &$admin) {
        if ($admin['username'] === $username) {
            $admin['hash'] = password_hash($password, PASSWORD_DEFAULT);
            $found = true;
            break;
        }
    }
    unset($admin);

    if (!$found) {
        return 'not-found';
    }

    return editor_save_admins($admins) ? 'ok' : 'save-failed';
}

// ----------------------------------------------------------------------------
// Return the current authenticated user's info from the session, or null
// if no user is logged in. Returns ['username' => ..., 'role' => ...].
// ----------------------------------------------------------------------------
function editor_current_user(): ?array
{
    return $_SESSION['editor_user'] ?? null;
}

// ----------------------------------------------------------------------------
// Check whether admin authentication has been configured (i.e. at least one
// admin user exists in the htpasswd file).
// ----------------------------------------------------------------------------
function editor_auth_is_configured(): bool
{
    $admins = editor_load_admins();
    return count($admins) > 0;
}

// ----------------------------------------------------------------------------
// Require an authenticated admin user for this request. Reads the current
// user from the session (populated by admin/login.php on successful sign-in).
//
// If no admin users are configured at all, sends a 503 first-run hint and
// halts. If no session user exists, sends a JSON 401 for API requests, or
// redirects HTML page requests to the login form with a ?next= return URL.
// On success, the session user's role is refreshed from admins.htpasswd in
// case a superadmin changed it after this session was created.
// ----------------------------------------------------------------------------
function editor_require_auth(): void
{
    $admins = editor_load_admins();
    if (empty($admins)) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "No admin users configured.\n"
           . "Copy admin/admins.example.htpasswd to admin/admins.htpasswd to get started.\n";
        exit;
    }

    // Session must be active before we can read the authenticated user
    editor_start_session();

    // Happy path: session has a user — re-sync their role from the htpasswd file
    // so role changes take effect without forcing a re-login.
    if (isset($_SESSION['editor_user']['username'])
        && is_string($_SESSION['editor_user']['username'])) {
        $username = $_SESSION['editor_user']['username'];
        foreach ($admins as $admin) {
            if ($admin['username'] === $username) {
                $_SESSION['editor_user']['role'] = $admin['role'];
                return;
            }
        }
        // User was removed from admins.htpasswd — clear stale session data
        unset($_SESSION['editor_user']);
    }

    // Not authenticated. API endpoints get a JSON 401; HTML pages get redirected
    // to the login form. Detection is based on the running script — api.php is
    // the only entry point for JSON callers, and it sets SCRIPT_NAME accordingly.
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_ends_with($script, '/api.php')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'error' => 'Not authenticated.']);
        exit;
    }

    // Build the login URL respecting the deployment's base path, and pass the
    // current REQUEST_URI as ?next= so we can bounce back after a successful
    // sign-in. The login page validates ?next= to prevent open-redirect abuse.
    $basePath = editor_detect_base_path();
    $loginUrl = ($basePath === '' ? '' : $basePath) . '/admin/login';
    $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($requestUri !== '' && strpos($requestUri, '/admin/login') === false) {
        $loginUrl .= '?next=' . urlencode($requestUri);
    }
    header('Location: ' . $loginUrl);
    exit;
}

// ----------------------------------------------------------------------------
// Require that the current user has one of the given roles. Sends a 403
// JSON error and halts if the user's role is not in the allowed list.
// Must be called after editor_require_auth() and editor_start_session().
// ----------------------------------------------------------------------------
function editor_require_role(string ...$roles): void
{
    $user = editor_current_user();
    if ($user === null || !in_array($user['role'], $roles, true)) {
        editor_error_response('Access denied.', 403);
    }
}

// ----------------------------------------------------------------------------
// Send a JSON response with the given payload and HTTP status code, then exit.
// Disables caching to ensure the editor always gets fresh data. Delegates to
// the shared Http utility.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function editor_json_response(array $payload, int $status = 200): void
{
    \LiteMD\Http::jsonResponse($payload, $status);
}

// ----------------------------------------------------------------------------
// Convenience wrapper to send a JSON error response with ok=false and exit.
// Optional $context describes what operation was attempted (e.g. "saving index.md").
// ----------------------------------------------------------------------------
function editor_error_response(string $message, int $status = 400, string $context = ''): void
{
    $logMsg = ($context !== '' ? $context . ': ' : '') . $message;
    // 500+ = real system error, anything else = user mistake / validation
    if ($status >= 500) {
        editor_log('ERROR: ' . $logMsg);
    } else {
        editor_log('Warning: ' . $logMsg);
    }
    editor_json_response([
        'ok' => false,
        'error' => $message,
    ], $status);
}

// ----------------------------------------------------------------------------
// Return the path to the logs directory, creating it if needed.
// ----------------------------------------------------------------------------
function editor_log_dir(): string
{
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return $dir;
}

// ----------------------------------------------------------------------------
// Find the current (newest) log file in admin/logs/. Returns null if none exist.
// Files are named editor-YYYY-MM-DD_HHMMSS.log so alphabetical = chronological.
// ----------------------------------------------------------------------------
function editor_log_current(): ?string
{
    $files = glob(editor_log_dir() . '/editor-*.log');
    if ($files === false || $files === []) {
        return null;
    }
    sort($files);
    return end($files);
}

// ----------------------------------------------------------------------------
// Append a timestamped message to the editor activity log. Log files rotate
// automatically: each file holds up to 1000 lines, then a new file starts.
// Files are append-only and never rewritten.
// ----------------------------------------------------------------------------
function editor_log(string $message): void
{
    $dir = editor_log_dir();
    $current = editor_log_current();

    // Rotate when the current file hits 1000 lines (or no file exists yet)
    $needsNew = ($current === null);
    if (!$needsNew) {
        $lines = @file($current, FILE_IGNORE_NEW_LINES);
        $lineCount = is_array($lines) ? count($lines) : 0;
        $maxLines = (int) \LiteMD\ConfigLoader::get('log_lines_per_file', 1000);
        $needsNew = ($lineCount >= $maxLines);
    }

    if ($needsNew) {
        $current = $dir . '/editor-' . date('Y-m-d_His') . '.log';
    }

    $timestamp = date('Y-m-d H:i:s');
    // Auto-include the current admin user if available
    $user = editor_current_user();
    $who = $user ? '[' . $user['username'] . ':' . $user['role'] . '] ' : '';
    $line = '[' . $timestamp . '] ' . $who . $message . "\n";

    $isNew = !is_file($current);
    $result = @file_put_contents($current, $line, FILE_APPEND | LOCK_EX);
    if ($result === false) {
        error_log('LiteMD: could not write to editor log: ' . $current);
    } elseif ($isNew) {
        // Make new log files group-writable so both web server and CLI can write
        @chmod($current, 0660);
    }
}

// ----------------------------------------------------------------------------
// Read the last N lines from the editor activity log, returned in newest-first
// order so the status bar shows recent entries at the top. Reads across
// multiple rotated files if needed.
// ----------------------------------------------------------------------------
function editor_log_tail(int $lines = 20): array
{
    $files = glob(editor_log_dir() . '/editor-*.log');
    if ($files === false || $files === []) {
        return [];
    }
    sort($files);

    $result = [];
    // Walk files newest-first, collecting lines until we have enough
    for ($i = count($files) - 1; $i >= 0 && count($result) < $lines; $i--) {
        $all = file($files[$i], FILE_IGNORE_NEW_LINES);
        if ($all === false) {
            continue;
        }
        $need = $lines - count($result);
        $chunk = array_slice($all, -$need);
        $result = array_merge(array_reverse($chunk), $result);
    }

    return array_slice($result, 0, $lines);
}

// ----------------------------------------------------------------------------
// Sanitize and validate a user-supplied relative markdown path. Rejects
// paths with directory traversal, non-.md extensions, or unsafe characters.
// ----------------------------------------------------------------------------
function editor_normalize_relative_md_path(string $path): ?string
{
    $normalized = normalize_slashes(trim($path));
    $normalized = ltrim($normalized, '/');
    $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;

    if ($normalized === '') {
        return null;
    }

    if (substr(strtolower($normalized), -3) !== '.md') {
        return null;
    }

    if (strpos($normalized, '..') !== false) {
        return null;
    }

    if (preg_match('#^[A-Za-z0-9._/-]+$#', $normalized) !== 1) {
        return null;
    }

    return $normalized;
}

// ----------------------------------------------------------------------------
// Resolve a relative markdown path to an existing file within the content
// directory. Returns both relative and absolute paths, or null if the file
// does not exist or escapes the content directory boundary.
// ----------------------------------------------------------------------------
/**
 * @return array{relative:string,absolute:string}|null
 */
function editor_resolve_existing_md_path(string $path, string $contentDir): ?array
{
    $relative = editor_normalize_relative_md_path($path);
    if ($relative === null) {
        return null;
    }

    // Resolve symlinks and verify the file exists
    $candidate = $contentDir . '/' . $relative;
    $realPath = realpath($candidate);

    if ($realPath === false || !is_file($realPath)) {
        return null;
    }

    // Ensure the resolved path is actually inside the content directory (prevent symlink escape)
    $absolute = normalize_slashes($realPath);
    $contentPrefix = rtrim($contentDir, '/') . '/';

    if (strpos($absolute, $contentPrefix) !== 0) {
        return null;
    }

    return [
        'relative' => $relative,
        'absolute' => $absolute,
    ];
}

// ----------------------------------------------------------------------------
// Recursively list all .md files under the content directory, excluding
// dotted folders (e.g. the .history/ version store). Returns sorted relative paths.
// ----------------------------------------------------------------------------
/**
 * @return array<int, string>
 */
function editor_list_md_files(string $contentDir): array
{
    $files = [];

    // Walk the content directory tree, collecting relative paths of .md files
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS)
    );

    $contentPrefixLength = strlen(rtrim($contentDir, '/')) + 1;

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        if (strtolower($file->getExtension()) !== 'md') {
            continue;
        }

        $absolute = normalize_slashes($file->getPathname());

        $relative = substr($absolute, $contentPrefixLength);
        if (!is_string($relative) || $relative === '') {
            continue;
        }

        // Skip dotted folders/files (e.g. .history/) — checked on the relative
        // path so a dotted folder in the install path doesn't hide everything
        if (strpos('/' . $relative, '/.') !== false) {
            continue;
        }

        $files[] = $relative;
    }

    sort($files, SORT_NATURAL | SORT_FLAG_CASE);

    return $files;
}

// ----------------------------------------------------------------------------
// List all files and folders under a media subdirectory (e.g. images, files).
// Optionally filters by allowed extensions. Each file carries a 'published'
// flag so the browsers can mark unpublished changes.
// Returns ['files' => [...], 'folders' => [...]].
// ----------------------------------------------------------------------------
function editor_list_media_dir(string $contentDir, string $subdir, ?array $allowedExts = null): array
{
    $baseDir = $contentDir . '/' . $subdir;
    $files = [];
    $folders = [];
    if (!is_dir($baseDir)) {
        return ['files' => $files, 'folders' => $folders];
    }

    // Last publish state, loaded once for the whole listing
    $publishedFiles = publish_last_manifest()['files'] ?? [];

    $prefixLen = strlen(rtrim($baseDir, '/')) + 1;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $absolute = normalize_slashes($item->getPathname());
        $relative = substr($absolute, $prefixLen);
        if ($item->isDir()) {
            $folders[] = $relative;
            continue;
        }
        if ($allowedExts !== null) {
            $ext = strtolower($item->getExtension());
            if (!in_array($ext, $allowedExts, true)) continue;
        }
        $files[] = [
            'path' => $relative,
            'name' => $item->getBasename(),
            'size' => $item->getSize(),
            'modified' => date(DATE_ATOM, $item->getMTime()),
            'published' => file_is_published($absolute, $subdir . '/' . $relative, $publishedFiles),
        ];
    }

    usort($files, function ($a, $b) { return strcasecmp($a['path'], $b['path']); });
    sort($folders, SORT_NATURAL | SORT_FLAG_CASE);
    return ['files' => $files, 'folders' => $folders];
}

// ----------------------------------------------------------------------------
// Delete a file within a media subdirectory. Validates path safety.
// ----------------------------------------------------------------------------
function editor_delete_media_file(string $contentDir, string $subdir, string $path): void
{
    $ctx = 'deleting ' . $subdir . '/' . $path;
    if ($path === '' || strpos($path, '..') !== false) {
        editor_error_response('Invalid file path.', 400, $ctx);
    }
    $baseDir = $contentDir . '/' . $subdir;
    $fullPath = realpath($baseDir . '/' . ltrim($path, '/'));
    if ($fullPath === false || !is_file($fullPath) || strpos($fullPath, realpath($baseDir)) !== 0) {
        editor_error_response('File not found.', 404, $ctx);
    }
    // Record the file in the version store before deleting, so it shows up
    // in the trash (Deleted files) and stays recoverable
    if (history_record($fullPath, $subdir . '/' . ltrim($path, '/'), 'delete') === null) {
        editor_error_response('Could not record version before deleting.', 500, $ctx);
    }
    if (!unlink($fullPath)) {
        editor_error_response('Could not delete file.', 500, $ctx);
    }
    editor_log('Deleted ' . $subdir . '/' . $path . ' (kept in history)');
    editor_json_response(['ok' => true, 'path' => $path]);
}

// ----------------------------------------------------------------------------
// Move a file within a media subdirectory to a different folder.
// ----------------------------------------------------------------------------
function editor_move_media_file(string $contentDir, string $subdir, string $from, string $to): void
{
    $ctx = 'moving ' . $subdir . '/' . $from;
    if ($from === '' || strpos($from, '..') !== false) {
        editor_error_response('Invalid source path.', 400, $ctx);
    }
    $to = normalize_slashes(trim($to, '/'));
    if ($to !== '' && (strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $to))) {
        editor_error_response('Invalid destination folder.', 400, $ctx);
    }
    $baseDir = $contentDir . '/' . $subdir;
    $srcFull = realpath($baseDir . '/' . ltrim($from, '/'));
    if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($baseDir)) !== 0) {
        editor_error_response('File not found.', 404, $ctx);
    }
    $destDir = $to !== '' ? $baseDir . '/' . $to : $baseDir;
    if (!is_dir($destDir)) {
        editor_error_response('Destination folder not found.', 404, $ctx);
    }
    $fileName = basename($srcFull);
    $destFull = $destDir . '/' . $fileName;
    $baseName = pathinfo($fileName, PATHINFO_FILENAME);
    $ext = pathinfo($fileName, PATHINFO_EXTENSION);
    $counter = 1;
    while (is_file($destFull)) {
        $destFull = $destDir . '/' . $baseName . '-' . $counter . '.' . $ext;
        $counter++;
    }
    if (!rename($srcFull, $destFull)) {
        editor_error_response('Could not move file.', 500, $ctx);
    }
    $newRelative = $to !== '' ? $to . '/' . basename($destFull) : basename($destFull);

    // Update references in all .md files that link to the old path
    $updatedPages = editor_update_media_references($contentDir, $subdir, $from, $newRelative);

    editor_log('Moved ' . $subdir . '/' . $from . ' to ' . $subdir . '/' . $newRelative);
    if (!empty($updatedPages)) {
        editor_log('Updated references in: ' . implode(', ', $updatedPages));
    }
    editor_json_response(['ok' => true, 'from' => $from, 'to' => $newRelative, 'updatedPages' => $updatedPages]);
}

// ----------------------------------------------------------------------------
// Rename a media file (image or generic file) within its current folder.
// After renaming the file on disk, updates all .md file references using
// editor_update_media_references(). Returns a JSON response with the new
// path and the list of updated pages.
// ----------------------------------------------------------------------------
function editor_rename_media_file(string $contentDir, string $subdir, string $from, string $newName): void
{
    $ctx = 'renaming ' . $subdir . '/' . $from;
    if ($from === '' || strpos($from, '..') !== false) {
        editor_error_response('Invalid source path.', 400, $ctx);
    }
    $newName = trim($newName);
    if ($newName === '' || strpos($newName, '/') !== false || strpos($newName, '..') !== false) {
        editor_error_response('Invalid file name.', 400, $ctx);
    }
    if (preg_match('#[^a-zA-Z0-9._-]#', $newName)) {
        editor_error_response('File name contains invalid characters.', 400, $ctx);
    }

    $baseDir = $contentDir . '/' . $subdir;
    $srcFull = realpath($baseDir . '/' . ltrim($from, '/'));
    if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($baseDir)) !== 0) {
        editor_error_response('File not found.', 404, $ctx);
    }

    $dir = dirname($srcFull);
    $destFull = $dir . '/' . $newName;

    // No change — return early
    if ($srcFull === $destFull) {
        editor_json_response(['ok' => true, 'from' => $from, 'to' => $from, 'updatedPages' => []]);
        return;
    }

    if (is_file($destFull)) {
        editor_error_response('A file with that name already exists.', 400, $ctx);
    }

    if (!rename($srcFull, $destFull)) {
        editor_error_response('Could not rename file.', 500, $ctx);
    }

    // Build the new relative path (same folder, new name)
    $fromDir = dirname($from);
    $newRelative = ($fromDir === '.' ? '' : $fromDir . '/') . $newName;

    // Update references in all .md files
    $updatedPages = editor_update_media_references($contentDir, $subdir, $from, $newRelative);

    editor_log('Renamed ' . $subdir . '/' . $from . ' to ' . $subdir . '/' . $newRelative);
    if (!empty($updatedPages)) {
        editor_log('Updated references in: ' . implode(', ', $updatedPages));
    }
    editor_json_response(['ok' => true, 'from' => $from, 'to' => $newRelative, 'updatedPages' => $updatedPages]);
}

// ----------------------------------------------------------------------------
// Scan all .md files in the content directory and apply the given
// str_replace search/replace pairs, writing back only pages that actually
// changed. The shared engine behind the media reference updaters below.
// Returns an array of relative paths of pages that were updated.
// ----------------------------------------------------------------------------
function editor_rewrite_page_references(string $contentDir, array $search, array $replace): array
{
    $mdFiles = editor_list_md_files($contentDir);
    $updatedPages = [];

    foreach ($mdFiles as $mdRelative) {
        $mdAbsolute = $contentDir . '/' . $mdRelative;
        $content = file_get_contents($mdAbsolute);
        if ($content === false) {
            continue;
        }

        // Replace all path variants in one pass
        $updated = str_replace($search, $replace, $content);

        // Only write if something actually changed
        if ($updated !== $content) {
            file_put_contents($mdAbsolute, $updated, LOCK_EX);
            $updatedPages[] = $mdRelative;
        }
    }

    return $updatedPages;
}

// ----------------------------------------------------------------------------
// Scan all .md files in the content directory for references to a moved media
// file and update them to the new path. Handles both relative paths
// (e.g. "images/old.webp") and absolute paths (e.g. "/content/images/old.webp").
// Returns an array of relative paths of pages that were updated.
// ----------------------------------------------------------------------------
function editor_update_media_references(string $contentDir, string $subdir, string $oldRelative, string $newRelative): array
{
    // Build the path variants to search for:
    // 1. "images/old/path/file.webp" (relative from content root)
    // 2. "/content/images/old/path/file.webp" (absolute with /content/ prefix)
    // Absolute variant first so the relative pass doesn't double-rewrite it.
    $oldPathRelative = $subdir . '/' . $oldRelative;
    $newPathRelative = $subdir . '/' . $newRelative;

    return editor_rewrite_page_references(
        $contentDir,
        ['/content/' . $oldPathRelative, $oldPathRelative],
        ['/content/' . $newPathRelative, $newPathRelative]
    );
}

// ----------------------------------------------------------------------------
// Check if a media file is referenced in any .md page. Returns an array of
// page paths that contain references to the file (empty = safe to delete).
// Uses the same path variants as editor_update_media_references().
// ----------------------------------------------------------------------------
function editor_check_media_references(string $contentDir, string $subdir, string $path): array
{
    $mdFiles = editor_list_md_files($contentDir);
    $referencingPages = [];

    // Build the same path variants used in editor_update_media_references()
    $pathRelative = $subdir . '/' . $path;
    $pathAbsolute = '/content/' . $subdir . '/' . $path;

    foreach ($mdFiles as $mdRelative) {
        $mdAbsolute = $contentDir . '/' . $mdRelative;
        $content = file_get_contents($mdAbsolute);
        if ($content === false) {
            continue;
        }
        if (strpos($content, $pathRelative) !== false || strpos($content, $pathAbsolute) !== false) {
            $referencingPages[] = $mdRelative;
        }
    }

    return $referencingPages;
}

// ----------------------------------------------------------------------------
// Create a subfolder within a media subdirectory (or directly under content/
// when $subdir is empty, e.g. for page folders).
// ----------------------------------------------------------------------------
function editor_create_media_folder(string $contentDir, string $subdir, string $path): void
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'creating folder ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    if ($path === '' || strpos($path, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $path)) {
        editor_error_response('Invalid folder name.', 400, $ctx);
    }
    $targetDir = $subdir !== '' ? $contentDir . '/' . $subdir . '/' . $path : $contentDir . '/' . $path;
    if (is_dir($targetDir)) {
        editor_error_response('Folder already exists.', 400, $ctx);
    }
    if (!mkdir($targetDir, 0775, true)) {
        editor_error_response('Could not create folder.', 500, $ctx);
    }
    $logLabel = $subdir !== '' ? $subdir . ' folder' : 'page folder';
    editor_log('Created ' . $logLabel . ' ' . $path);
    editor_json_response(['ok' => true, 'path' => $path]);
}

// ----------------------------------------------------------------------------
// Resolve a user-supplied folder path inside a media subdirectory (or directly
// under content/ when $subdir is empty). Returns the absolute path, or null
// when the path is invalid, escapes the base directory, or is the base itself.
// ----------------------------------------------------------------------------
function editor_resolve_folder(string $contentDir, string $subdir, string $path): ?string
{
    $path = normalize_slashes(trim($path, '/'));
    if ($path === '' || strpos($path, '..') !== false) {
        return null;
    }
    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $baseReal = realpath($baseDir);
    $target = realpath($baseDir . '/' . $path);
    if ($baseReal === false || $target === false || !is_dir($target)
        || strpos(normalize_slashes($target), normalize_slashes($baseReal) . '/') !== 0) {
        return null;
    }
    return normalize_slashes($target);
}

// ----------------------------------------------------------------------------
// Collect the reasons a folder cannot be deleted. Walks the folder tree and
// reports hidden entries (dotfiles), files the current browser does not show
// ($visibleExts whitelist, null = every file is visible), and whatever the
// per-context $fileBlocker objects to (menu references for pages, page
// references for media). An empty result means the folder and everything
// inside it is safe to delete. $fileBlocker receives the path relative to
// the content root and returns an error string or null.
// ----------------------------------------------------------------------------
function editor_folder_delete_blockers(string $contentDir, string $subdir, string $absFolder, ?array $visibleExts, callable $fileBlocker): array
{
    $blockers = [];
    $prefixLen = strlen(rtrim($contentDir, '/')) + 1;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absFolder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $name = $item->getBasename();
        if ($name[0] === '.') {
            $blockers[] = $name . ' is a hidden file';
            continue;
        }
        if (!$item->isFile()) {
            continue;
        }
        if ($visibleExts !== null && !in_array(strtolower($item->getExtension()), $visibleExts, true)) {
            $blockers[] = $name . ' is not shown in this editor (a plugin may manage it)';
            continue;
        }
        $relative = substr(normalize_slashes($item->getPathname()), $prefixLen);
        $reason = $fileBlocker($relative);
        if ($reason !== null) {
            $blockers[] = $reason;
        }
    }
    return $blockers;
}

// ----------------------------------------------------------------------------
// Delete a folder and everything inside it, after the safety checks: hidden
// or non-visible files block the delete (editor_folder_delete_blockers), and
// every visible file must pass the per-context $fileBlocker. Each deleted
// file is recorded in the version store first, so the contents stay
// recoverable from the trash. An empty folder passes trivially, which keeps
// the toolbar's delete-this-folder button working.
// ----------------------------------------------------------------------------
function editor_delete_folder(string $contentDir, string $subdir, string $path, ?array $visibleExts, callable $fileBlocker): void
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'deleting folder ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    $absFolder = editor_resolve_folder($contentDir, $subdir, $path);
    if ($absFolder === null) {
        editor_error_response('Folder not found.', 404, $ctx);
    }

    $blockers = editor_folder_delete_blockers($contentDir, $subdir, $absFolder, $visibleExts, $fileBlocker);
    if (!empty($blockers)) {
        editor_error_response(editor_folder_blocker_message($blockers), 400, $ctx);
    }

    // Record and delete every file, then remove the emptied directories
    // bottom-up (CHILD_FIRST so subdirectories are empty before their parents)
    $prefixLen = strlen(rtrim($contentDir, '/')) + 1;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absFolder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $absolute = normalize_slashes($item->getPathname());
        if ($item->isDir()) {
            if (!rmdir($absolute)) {
                editor_error_response('Could not delete folder ' . substr($absolute, $prefixLen) . '.', 500, $ctx);
            }
            continue;
        }
        $relative = substr($absolute, $prefixLen);
        if (history_record($absolute, $relative, 'delete') === null) {
            editor_error_response('Could not record version of ' . $relative . ' before deleting.', 500, $ctx);
        }
        if (!unlink($absolute)) {
            editor_error_response('Could not delete ' . $relative . '.', 500, $ctx);
        }
    }
    if (!rmdir($absFolder)) {
        editor_error_response('Could not delete folder.', 500, $ctx);
    }

    $logLabel = $subdir !== '' ? $subdir . ' folder' : 'page folder';
    editor_log('Deleted ' . $logLabel . ' ' . $path . ' (files kept in history)');
    editor_json_response(['ok' => true, 'path' => $path]);
}

// ----------------------------------------------------------------------------
// Format a folder-delete blocker list into one user-facing error message
// (first three reasons, then a count). Shared by the check and delete paths.
// ----------------------------------------------------------------------------
function editor_folder_blocker_message(array $blockers): string
{
    return 'Cannot delete folder: ' . implode('; ', array_slice($blockers, 0, 3))
        . (count($blockers) > 3 ? '; and ' . (count($blockers) - 3) . ' more' : '') . '.';
}

// ----------------------------------------------------------------------------
// Run the folder-delete safety checks without deleting anything — the folder
// counterpart of the per-file delete-check actions. Responds ok when the
// folder could be deleted, or with the blocker message when it could not.
// ----------------------------------------------------------------------------
function editor_folder_delete_check(string $contentDir, string $subdir, string $path, ?array $visibleExts, callable $fileBlocker): void
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'checking folder delete for ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    $absFolder = editor_resolve_folder($contentDir, $subdir, $path);
    if ($absFolder === null) {
        editor_error_response('Folder not found.', 404, $ctx);
    }
    $blockers = editor_folder_delete_blockers($contentDir, $subdir, $absFolder, $visibleExts, $fileBlocker);
    if (!empty($blockers)) {
        editor_error_response(editor_folder_blocker_message($blockers), 400, $ctx);
    }
    editor_json_response(['ok' => true]);
}

// ----------------------------------------------------------------------------
// Move a folder (with everything inside it) into another folder via a single
// directory rename. Validates both ends, refuses to move a folder into itself
// or its own subtree, and auto-numbers on a name collision like file moves.
// Returns the base-relative old and new folder paths; the caller updates
// menu / page references and sends the response. A drop onto the folder's
// current parent responds as an unchanged no-op directly.
// ----------------------------------------------------------------------------
function editor_move_folder(string $contentDir, string $subdir, string $from, string $to): array
{
    $from = normalize_slashes(trim($from, '/'));
    $to = normalize_slashes(trim($to, '/'));
    $ctx = 'moving folder ' . ($subdir !== '' ? $subdir . '/' : '') . $from;

    if ($to !== '' && (strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $to))) {
        editor_error_response('Invalid destination folder.', 400, $ctx);
    }
    $srcAbs = editor_resolve_folder($contentDir, $subdir, $from);
    if ($srcAbs === null) {
        editor_error_response('Folder not found.', 404, $ctx);
    }
    if ($to === $from || strpos($to . '/', $from . '/') === 0) {
        editor_error_response('Cannot move a folder into itself.', 400, $ctx);
    }
    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $destDir = $to !== '' ? $baseDir . '/' . $to : $baseDir;
    if (!is_dir($destDir)) {
        editor_error_response('Destination folder not found.', 404, $ctx);
    }

    // Dropping a folder onto the folder it already lives in is a no-op
    $parent = strpos($from, '/') !== false ? substr($from, 0, strrpos($from, '/')) : '';
    if ($parent === $to) {
        editor_json_response(['ok' => true, 'from' => $from, 'to' => $from, 'unchanged' => true]);
    }

    $name = basename($from);
    $target = $destDir . '/' . $name;
    $counter = 1;
    while (file_exists($target)) {
        $target = $destDir . '/' . $name . '-' . $counter;
        $counter++;
    }
    if (!rename($srcAbs, $target)) {
        editor_error_response('Could not move folder.', 500, $ctx);
    }

    return [
        'from' => $from,
        'to'   => ($to !== '' ? $to . '/' : '') . basename($target),
    ];
}

// ----------------------------------------------------------------------------
// Rename a folder in place: change its leaf name while keeping it under the
// same parent — the folder-level companion of editor_rename_media_file.
// Returns the base-relative old and new folder paths; the caller rewrites menu
// / page references and sends the response. A rename to the same name responds
// as an unchanged no-op directly. A case-only rename is allowed: a destination
// that resolves back to the source folder is not treated as a clash (so "foo"
// can become "Foo" on a case-insensitive filesystem).
// ----------------------------------------------------------------------------
function editor_rename_folder(string $contentDir, string $subdir, string $from, string $newName): array
{
    $from = normalize_slashes(trim($from, '/'));
    $ctx = 'renaming folder ' . ($subdir !== '' ? $subdir . '/' : '') . $from;

    // A new folder name is a single path segment — no slashes or traversal,
    // same safe charset as folder creation.
    $newName = trim($newName);
    if ($newName === '' || strpos($newName, '/') !== false || strpos($newName, '..') !== false
        || preg_match('#[^a-zA-Z0-9_-]#', $newName)) {
        editor_error_response('Invalid folder name.', 400, $ctx);
    }

    $srcAbs = editor_resolve_folder($contentDir, $subdir, $from);
    if ($srcAbs === null) {
        editor_error_response('Folder not found.', 404, $ctx);
    }

    // Keep the same parent; swap only the leaf name
    $parent = strpos($from, '/') !== false ? substr($from, 0, strrpos($from, '/')) : '';
    $newRelative = ($parent !== '' ? $parent . '/' : '') . $newName;

    // Renaming to the same name is a no-op
    if ($newRelative === $from) {
        editor_json_response(['ok' => true, 'from' => $from, 'to' => $from, 'unchanged' => true]);
    }

    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $destAbs = $baseDir . '/' . $newRelative;
    // Block name clashes, but allow a case-only rename where the destination
    // resolves back to the same folder (case-insensitive filesystems).
    if (file_exists($destAbs) && normalize_slashes((string) realpath($destAbs)) !== $srcAbs) {
        editor_error_response('A folder with that name already exists.', 400, $ctx);
    }
    if (!rename($srcAbs, $destAbs)) {
        editor_error_response('Could not rename folder.', 500, $ctx);
    }

    return ['from' => $from, 'to' => $newRelative];
}

// ----------------------------------------------------------------------------
// Duplicate a file within its own folder: copy it to a "<name>-copy.<ext>"
// sibling, auto-numbering ("-copy-2", "-copy-3", …) on a collision. The copy is
// a brand-new file, so nothing references it and no history is recorded (its
// future edits get versioned like any page); its own internal links are copied
// verbatim and still resolve. Returns the base-relative source and new paths.
// $subdir is "" for pages, or "images" / "files" for media.
// ----------------------------------------------------------------------------
function editor_duplicate_file(string $contentDir, string $subdir, string $path): array
{
    $ctx = 'duplicating ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    if ($path === '' || strpos($path, '..') !== false) {
        editor_error_response('Invalid file path.', 400, $ctx);
    }
    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $srcFull = realpath($baseDir . '/' . ltrim($path, '/'));
    if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($baseDir)) !== 0) {
        editor_error_response('File not found.', 404, $ctx);
    }

    $dir = dirname($srcFull);
    $fileName = basename($srcFull);
    $base = pathinfo($fileName, PATHINFO_FILENAME);
    $ext = pathinfo($fileName, PATHINFO_EXTENSION);
    $extPart = $ext !== '' ? '.' . $ext : '';

    // First choice "<name>-copy", then "<name>-copy-2", "-copy-3", …
    $candidate = $base . '-copy';
    $counter = 2;
    $destFull = $dir . '/' . $candidate . $extPart;
    while (is_file($destFull)) {
        $candidate = $base . '-copy-' . $counter;
        $destFull = $dir . '/' . $candidate . $extPart;
        $counter++;
    }

    if (!copy($srcFull, $destFull)) {
        editor_error_response('Could not duplicate file.', 500, $ctx);
    }

    // Build the new path relative to the subdir base (same folder as the source)
    $relDir = normalize_slashes(dirname($path));
    $newRelative = ($relDir === '.' || $relDir === '')
        ? basename($destFull)
        : ltrim($relDir, '/') . '/' . basename($destFull);

    return ['from' => $path, 'to' => $newRelative];
}

// ----------------------------------------------------------------------------
// Scan all .md files and rewrite references under a moved media folder to its
// new location — the folder-level companion of editor_update_media_references.
// Replaces both relative ("images/old/...") and absolute
// ("/content/images/old/...") path variants. Returns the updated pages.
// ----------------------------------------------------------------------------
function editor_update_media_reference_prefix(string $contentDir, string $subdir, string $oldFolder, string $newFolder): array
{
    // Trailing slash so only paths inside the folder match, not the folder
    // name as a prefix of another. Absolute variant first so the relative
    // pass doesn't double-rewrite it.
    $oldPathRelative = $subdir . '/' . $oldFolder . '/';
    $newPathRelative = $subdir . '/' . $newFolder . '/';

    return editor_rewrite_page_references(
        $contentDir,
        ['/content/' . $oldPathRelative, $oldPathRelative],
        ['/content/' . $newPathRelative, $newPathRelative]
    );
}

// ----------------------------------------------------------------------------
// Return true if the given absolute folder path holds any entry the page
// browser doesn't show (anything that isn't a .md file, a subdirectory, or a
// hidden dotfile). Used by the list endpoint to flag folders the user can't
// empty through the page browser UI — typically plugin-managed data files.
// Returns false if the directory can't be read.
// ----------------------------------------------------------------------------
function editor_folder_has_hidden_contents(string $absoluteFolder): bool
{
    $entries = @scandir($absoluteFolder);
    if (!is_array($entries)) {
        return false;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        // Hidden files/dirs (e.g. .DS_Store) block rmdir even though the
        // user can't see them — count them as hidden contents.
        if ($entry[0] === '.') {
            return true;
        }
        $fullPath = $absoluteFolder . '/' . $entry;
        if (is_dir($fullPath)) {
            // Subdirectories are visible to the user, skip
            continue;
        }
        // Any non-.md file is something the page browser hides
        if (strtolower((string) pathinfo($entry, PATHINFO_EXTENSION)) !== 'md') {
            return true;
        }
    }
    return false;
}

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
