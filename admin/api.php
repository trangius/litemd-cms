<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/MarkdownRenderer.php';
require_once dirname(__DIR__) . '/src/Menu.php';
require_once dirname(__DIR__) . '/src/Database.php';

use LiteMD\MarkdownRenderer;
use LiteMD\MenuLoader;
use LiteMD\Database;

// Authenticate the request before processing any API action
editor_require_auth();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Resolve the content directory; abort early if unavailable
try {
    $contentDir = editor_content_dir();
} catch (RuntimeException $e) {
    editor_error_response('Content directory is unavailable.', 500);
}

// Route the request to the appropriate handler based on HTTP method
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    $action = (string) ($_GET['action'] ?? '');
    handle_get_action($action, $contentDir);
}

if ($method === 'POST') {
    $action = (string) ($_GET['action'] ?? '');

    // Handle file uploads separately (multipart form, not JSON)
    if ($action === 'image-upload') {
        handle_media_upload($contentDir, 'images', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg']);
    }
    if ($action === 'file-upload') {
        handle_media_upload($contentDir, 'files', null);
    }

    $payload = read_json_payload();
    handle_post_action($action, $payload, $contentDir);
}

editor_error_response('Method not allowed.', 405);

// ----------------------------------------------------------------------------
// Dispatch POST requests to the correct handler based on the action parameter:
// "save" for file saves, "menu-save" for menu updates, "preview" for rendering.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function handle_post_action(string $action, array $payload, string $contentDir): void
{
    if ($action === 'save') {
        save_file($payload, $contentDir);
        return;
    }

    if ($action === 'menu-save') {
        save_menu_file($payload, $contentDir);
        return;
    }

    // Create a new empty sidebar menu file
    if ($action === 'menu-create') {
        $name = (string) ($payload['name'] ?? '');
        $name = preg_replace('/[^a-zA-Z0-9-]/', '', $name);
        if ($name === '' || $name === 'main') {
            editor_error_response('Invalid menu name.', 400);
            return;
        }
        $menuFile = $contentDir . '/_' . $name . '.menu';
        if (is_file($menuFile)) {
            editor_error_response('Menu already exists.', 400);
            return;
        }
        file_put_contents($menuFile, '');
        editor_log('Created menu: ' . $name);
        editor_json_response(['ok' => true, 'key' => $name]);
        return;
    }

    // Delete a sidebar menu file (never allow deleting _main.menu)
    if ($action === 'menu-delete') {
        $key = (string) ($payload['key'] ?? '');
        if ($key === '' || $key === 'main') {
            editor_error_response('Cannot delete the main menu.', 400);
            return;
        }
        $menuFile = menu_file_path($key);
        if ($menuFile === null || !is_file($menuFile)) {
            editor_error_response('Menu not found.', 404);
            return;
        }
        unlink($menuFile);
        editor_log('Deleted menu: ' . $key);
        editor_json_response(['ok' => true]);
        return;
    }

    // Move a .md file to a different folder within content/
    if ($action === 'page-move') {
        $from = (string) ($payload['from'] ?? '');
        $to = (string) ($payload['to'] ?? '');
        $to = str_replace('\\', '/', trim($to, '/'));
        if ($from === '' || strpos($from, '..') !== false) {
            editor_error_response('Invalid source path.', 400);
            return;
        }
        if ($to !== '' && (strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9._/-]#', $to))) {
            editor_error_response('Invalid destination folder.', 400);
            return;
        }
        $srcFull = realpath($contentDir . '/' . ltrim($from, '/'));
        if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($contentDir)) !== 0) {
            editor_error_response('File not found.', 404);
            return;
        }
        // Block moving files that are referenced in a menu
        $menuRef = file_referenced_in_menu($from);
        if ($menuRef !== null) {
            editor_error_response(basename($from) . ' is in the ' . $menuRef . ' menu, so it cannot be moved. Remove it from the menu first.', 400);
            return;
        }
        $destDir = $to !== '' ? $contentDir . '/' . $to : $contentDir;
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true)) {
            editor_error_response('Could not create destination folder.', 500);
            return;
        }
        $fileName = basename($srcFull);
        $destFull = $destDir . '/' . $fileName;
        if (is_file($destFull)) {
            editor_error_response('A file with that name already exists in the destination.', 400);
            return;
        }
        if (!rename($srcFull, $destFull)) {
            editor_error_response('Could not move file.', 500);
            return;
        }
        $newRelative = $to !== '' ? $to . '/' . $fileName : $fileName;
        editor_log('Moved page ' . $from . ' to ' . $newRelative);
        editor_json_response(['ok' => true, 'from' => $from, 'to' => $newRelative]);
        return;
    }

    // Create a subfolder under content/
    if ($action === 'page-create-folder') {
        $path = (string) ($payload['path'] ?? '');
        $path = str_replace('\\', '/', trim($path, '/'));
        if ($path === '' || strpos($path, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $path)) {
            editor_error_response('Invalid folder name.', 400);
            return;
        }
        $targetDir = $contentDir . '/' . $path;
        if (is_dir($targetDir)) {
            editor_error_response('Folder already exists.', 400);
            return;
        }
        if (!mkdir($targetDir, 0775, true)) {
            editor_error_response('Could not create folder.', 500);
            return;
        }
        editor_log('Created page folder ' . $path);
        editor_json_response(['ok' => true, 'path' => $path]);
        return;
    }

    // Delete an empty subfolder under content/
    if ($action === 'page-delete-folder') {
        $path = (string) ($payload['path'] ?? '');
        $path = str_replace('\\', '/', trim($path, '/'));
        if ($path === '' || strpos($path, '..') !== false) {
            editor_error_response('Invalid folder path.', 400);
            return;
        }
        $targetDir = realpath($contentDir . '/' . $path);
        if ($targetDir === false || !is_dir($targetDir) || strpos($targetDir, realpath($contentDir)) !== 0 || $targetDir === realpath($contentDir)) {
            editor_error_response('Folder not found.', 404);
            return;
        }
        $entries = array_diff(scandir($targetDir) ?: [], ['.', '..']);
        if (!empty($entries)) {
            editor_error_response('Folder is not empty.', 400);
            return;
        }
        if (!rmdir($targetDir)) {
            editor_error_response('Could not delete folder.', 500);
            return;
        }
        editor_log('Deleted page folder ' . $path);
        editor_json_response(['ok' => true, 'path' => $path]);
        return;
    }

    if ($action === 'preview') {
        render_preview($payload);
        return;
    }

    // Create a new .md file with optional initial content
    if ($action === 'create') {
        create_file($payload, $contentDir);
        return;
    }

    // Check if a file can be deleted (not referenced in any menu)
    if ($action === 'delete-check') {
        $path = (string) ($payload['path'] ?? '');
        $resolved = editor_resolve_existing_md_path($path, $contentDir);
        if ($resolved === null) {
            editor_error_response('Invalid markdown path.', 400);
            return;
        }
        $menuRef = file_referenced_in_menu($resolved['relative']);
        if ($menuRef !== null) {
            editor_error_response(basename($resolved['relative']) . ' is in the ' . $menuRef . ' menu, so it cannot be deleted. If you really want to delete it, remove it from the menu first.', 400);
            return;
        }
        if (basename($resolved['relative']) === 'index.md') {
            $folder = dirname($resolved['absolute']);
            $siblings = array_filter(scandir($folder) ?: [], function ($f) {
                return $f !== '.' && $f !== '..' && $f !== 'index.md';
            });
            if (!empty($siblings)) {
                editor_error_response('Cannot delete index.md because the folder still contains other files. Delete or move them first.', 400);
                return;
            }
        }
        editor_json_response(['ok' => true]);
        return;
    }

    // Delete a .md file after checking it is not referenced in any menu
    if ($action === 'delete') {
        delete_file($payload, $contentDir);
        return;
    }

    // Toggle a member's newsletter subscription by user ID
    if ($action === 'member-newsletter') {
        $id = (int) ($payload['id'] ?? 0);
        $value = !empty($payload['newsletter']) ? 1 : 0;
        if ($id <= 0) {
            editor_error_response('Invalid member ID.', 400);
            return;
        }
        $pdo = Database::connect();
        $stmt = $pdo->prepare('UPDATE users SET newsletter = ? WHERE id = ?');
        $stmt->execute([$value, $id]);
        editor_log('Toggled newsletter for member #' . $id . ' to ' . ($value ? 'on' : 'off'));
        editor_json_response(['ok' => true, 'id' => $id, 'newsletter' => $value]);
        return;
    }

    // Delete a member by ID (admin only)
    if ($action === 'member-delete') {
        $id = (int) ($payload['id'] ?? 0);
        if ($id <= 0) {
            editor_error_response('Invalid member ID.', 400);
            return;
        }
        $pdo = Database::connect();
        $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            editor_error_response('Member not found.', 404);
            return;
        }
        editor_log('Deleted member #' . $id);
        editor_json_response(['ok' => true, 'id' => $id]);
        return;
    }

    // Restore a backup version: save current file as backup first, then overwrite with the old version
    if ($action === 'history-restore') {
        $csrf = (string) ($payload['csrf'] ?? '');
        $sessionCsrf = $_SESSION['editor_csrf'] ?? '';
        if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
            editor_error_response('Invalid CSRF token.', 403);
            return;
        }

        $path = (string) ($payload['path'] ?? '');
        $backup = (string) ($payload['backup'] ?? '');

        // Validate the current file
        $resolved = editor_resolve_existing_md_path($path, $contentDir);
        if ($resolved === null) {
            editor_error_response('Invalid markdown path.', 400);
            return;
        }

        // Validate the backup path
        if ($backup === '' || strpos($backup, '..') !== false || strpos($backup, '.backups/') !== 0 || !preg_match('/\.md\.bak$/', $backup)) {
            editor_error_response('Invalid backup path.', 400);
            return;
        }
        $absoluteBackup = rtrim($contentDir, '/') . '/' . $backup;
        if (!is_file($absoluteBackup)) {
            editor_error_response('Backup file not found.', 404);
            return;
        }

        // Read the old version's content
        $backupContent = file_get_contents($absoluteBackup);
        if ($backupContent === false) {
            editor_error_response('Could not read backup file.', 500);
            return;
        }

        // Save current version as a backup before overwriting
        $currentBackup = create_backup($resolved['absolute'], $resolved['relative'], $contentDir);
        if ($currentBackup === null) {
            editor_error_response('Could not create backup of current version.', 500);
            return;
        }

        // Overwrite current file with the old version
        if (!write_atomic($resolved['absolute'], $backupContent)) {
            editor_error_response('Could not restore file.', 500);
            return;
        }

        editor_log('Restored ' . $resolved['relative'] . ' from ' . $backup);
        editor_json_response([
            'ok' => true,
            'path' => $resolved['relative'],
            'content' => $backupContent,
            'backupOfCurrent' => $currentBackup,
        ]);
        return;
    }

    // Media folder/file actions — images and files share the same logic
    if ($action === 'image-create-folder') { editor_create_media_folder($contentDir, 'images', (string) ($payload['path'] ?? '')); return; }
    if ($action === 'image-delete-folder') { editor_delete_media_folder($contentDir, 'images', (string) ($payload['path'] ?? '')); return; }
    if ($action === 'image-move') { editor_move_media_file($contentDir, 'images', (string) ($payload['from'] ?? ''), (string) ($payload['to'] ?? '')); return; }
    if ($action === 'image-delete') { editor_delete_media_file($contentDir, 'images', (string) ($payload['path'] ?? '')); return; }
    if ($action === 'file-create-folder') { editor_create_media_folder($contentDir, 'files', (string) ($payload['path'] ?? '')); return; }
    if ($action === 'file-delete-folder') { editor_delete_media_folder($contentDir, 'files', (string) ($payload['path'] ?? '')); return; }
    if ($action === 'file-move') { editor_move_media_file($contentDir, 'files', (string) ($payload['from'] ?? ''), (string) ($payload['to'] ?? '')); return; }
    if ($action === 'file-delete') { editor_delete_media_file($contentDir, 'files', (string) ($payload['path'] ?? '')); return; }

    // Save site settings to config.php (only editable keys)
    if ($action === 'advanced-settings-save') {
        $newSettings = (array) ($payload['settings'] ?? []);
        $allowedKeys = ['site_name', 'admin_title', 'auth_realm', 'storage_prefix', 'max_backups', 'max_log_lines'];
        $configFile = dirname($contentDir) . '/config.php';

        // Load existing config to preserve non-editable keys
        $existing = is_file($configFile) ? (array) require $configFile : [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $newSettings)) {
                $existing[$key] = $newSettings[$key];
            }
        }

        // Write config.php with PHP array export
        $export = "<?php\n\nreturn " . var_export_short($existing) . ";\n";
        if (!write_atomic($configFile, $export)) {
            editor_error_response('Could not write config.php.', 500);
            return;
        }
        editor_log('Updated site settings');
        editor_json_response(['ok' => true]);
        return;
    }

    // Save custom CSS to content/custom.css
    if ($action === 'advanced-css-save') {
        $css = (string) ($payload['css'] ?? '');
        $cssFile = $contentDir . '/custom.css';
        if (!write_atomic($cssFile, $css)) {
            editor_error_response('Could not write custom.css.', 500);
            return;
        }
        editor_log('Updated custom CSS');
        editor_json_response(['ok' => true]);
        return;
    }

    // Save custom tags to content/custom-tags.json
    if ($action === 'advanced-tags-save') {
        $tags = (array) ($payload['tags'] ?? []);
        // Sanitize: only keep valid tag entries
        $clean = [];
        foreach ($tags as $tag) {
            if (!is_array($tag)) continue;
            $name = trim((string) ($tag['name'] ?? ''));
            if ($name === '') continue;
            $clean[] = [
                'name'  => $name,
                'open'  => (string) ($tag['open'] ?? ''),
                'close' => (string) ($tag['close'] ?? ''),
            ];
        }
        $tagsFile = $contentDir . '/custom-tags.json';
        $json = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!write_atomic($tagsFile, $json)) {
            editor_error_response('Could not write custom-tags.json.', 500);
            return;
        }
        editor_log('Updated custom tags (' . count($clean) . ' tags)');
        editor_json_response(['ok' => true]);
        return;
    }

    editor_error_response('Unknown action.', 400);
}

// ----------------------------------------------------------------------------
// Export a PHP array as a short-syntax string (square brackets instead of
// array()). Used for writing config.php in a human-readable format.
// ----------------------------------------------------------------------------
function var_export_short($value, int $indent = 0): string
{
    if (!is_array($value)) {
        return var_export($value, true);
    }
    $pad = str_repeat('    ', $indent);
    $inner = str_repeat('    ', $indent + 1);
    $lines = [];
    // Check if sequential (list) or associative
    $isSequential = array_keys($value) === range(0, count($value) - 1);
    foreach ($value as $k => $v) {
        $key = $isSequential ? '' : var_export($k, true) . ' => ';
        $lines[] = $inner . $key . var_export_short($v, $indent + 1) . ',';
    }
    return "[\n" . implode("\n", $lines) . "\n" . $pad . ']';
}

// ----------------------------------------------------------------------------
// Handle file upload via multipart form data. Validates file type (if
// $allowedExts is provided), sanitizes filename, and saves to
// content/$subdir/. Used by both image and file uploads.
// ----------------------------------------------------------------------------
function handle_media_upload(string $contentDir, string $subdir, ?array $allowedExts): void
{
    $fieldName = $subdir === 'images' ? 'image' : 'file';
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        editor_error_response('No file uploaded or upload error.', 400);
        return;
    }

    $file = $_FILES[$fieldName];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if ($allowedExts !== null && !in_array($ext, $allowedExts, true)) {
        editor_error_response('Invalid file type. Allowed: ' . implode(', ', $allowedExts), 400);
        return;
    }

    // Sanitize filename
    $baseName = pathinfo($file['name'], PATHINFO_FILENAME);
    $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '-', $baseName);
    $baseName = preg_replace('/-+/', '-', trim($baseName, '-'));
    if ($baseName === '') {
        $baseName = 'file-' . time();
    }
    $finalName = $baseName . ($ext !== '' ? '.' . $ext : '');

    // Determine target directory
    $folder = (string) ($_POST['folder'] ?? '');
    $folder = str_replace('\\', '/', trim($folder, '/'));
    if ($folder !== '' && (strpos($folder, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $folder))) {
        editor_error_response('Invalid folder name.', 400);
        return;
    }

    $baseDir = $contentDir . '/' . $subdir;
    $targetDir = $folder !== '' ? $baseDir . '/' . $folder : $baseDir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true)) {
        editor_error_response('Could not create directory.', 500);
        return;
    }

    $targetPath = $targetDir . '/' . $finalName;
    $relativePath = $folder !== '' ? $folder . '/' . $finalName : $finalName;

    // Avoid overwriting
    $counter = 1;
    while (is_file($targetPath)) {
        $finalName = $baseName . '-' . $counter . ($ext !== '' ? '.' . $ext : '');
        $targetPath = $targetDir . '/' . $finalName;
        $relativePath = $folder !== '' ? $folder . '/' . $finalName : $finalName;
        $counter++;
    }

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        editor_error_response('Could not save file.', 500);
        return;
    }

    editor_log('Uploaded ' . $subdir . '/' . $relativePath);
    editor_json_response([
        'ok' => true,
        'path' => $relativePath,
    ]);
}

// ----------------------------------------------------------------------------
// Dispatch GET requests: "list" returns all .md files, "get" returns file
// content, "menu-get" returns parsed menu items and available pages.
// ----------------------------------------------------------------------------
function handle_get_action(string $action, string $contentDir): void
{
    if ($action === 'list') {
        // List all .md files and all subdirectories under content/
        $files = editor_list_md_files($contentDir);
        $pageFolders = [];
        $prefixLen = strlen(rtrim($contentDir, '/')) + 1;
        $dirIter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($dirIter as $item) {
            if (!$item->isDir()) continue;
            $abs = str_replace('\\', '/', $item->getPathname());
            if (strpos($abs, '/.backups') !== false) continue;
            if (strpos($abs, '/.') !== false) continue;
            $rel = substr($abs, $prefixLen);
            if ($rel !== false && $rel !== '' && $rel !== 'images' && strpos($rel, 'images/') !== 0) {
                $pageFolders[] = $rel;
            }
        }
        sort($pageFolders, SORT_NATURAL | SORT_FLAG_CASE);
        editor_json_response([
            'ok' => true,
            'files' => $files,
            'folders' => $pageFolders,
        ]);
        return;
    }

    // Retrieve a single markdown file's content by its relative path
    if ($action === 'get') {
        $requestedPath = (string) ($_GET['path'] ?? '');
        $resolved = editor_resolve_existing_md_path($requestedPath, $contentDir);

        if ($resolved === null) {
            editor_error_response('Invalid or missing markdown path.', 400);
            return;
        }

        $fileContents = file_get_contents($resolved['absolute']);
        if ($fileContents === false) {
            editor_error_response('Could not read file.', 500);
            return;
        }

        editor_json_response([
            'ok' => true,
            'path' => $resolved['relative'],
            'content' => $fileContents,
            'updatedAt' => date(DATE_ATOM, filemtime($resolved['absolute']) ?: time()),
        ]);
        return;
    }

    // Return the list of discovered menus for the menu editor dropdown
    if ($action === 'menu-list') {
        $menus = MenuLoader::discoverMenus($contentDir);
        $menuList = [];
        foreach ($menus as $key => $def) {
            $menuList[] = [
                'key'   => $key,
                'label' => $def['label'] ?? $key,
                'type'  => $def['type'] ?? '',
                'file'  => $def['file'] ?? '',
            ];
        }
        editor_json_response(['ok' => true, 'menus' => $menuList]);
        return;
    }

    // Retrieve parsed menu structure and available pages for the menu editor
    if ($action === 'menu-get') {
        $menuKey = (string) ($_GET['menu'] ?? 'main');
        $menuFile = menu_file_path($menuKey);

        if ($menuFile === null) {
            editor_error_response('Unknown menu file.', 400);
            return;
        }

        $menuItems = parse_menu_file($menuFile);

        // Collect pages referenced in all OTHER menus so the editor can
        // exclude them from the "add item" list by default
        $otherMenuPages = [];
        $allMenus = MenuLoader::discoverMenus($contentDir);
        foreach ($allMenus as $otherKey => $otherDef) {
            if ($otherKey === $menuKey) {
                continue;
            }
            $otherFile = $contentDir . '/' . ($otherDef['file'] ?? '');
            if (!is_file($otherFile)) {
                continue;
            }
            $otherItems = parse_menu_file($otherFile);
            collect_menu_paths_recursive($otherItems, $otherMenuPages, $otherDef['label'] ?? $otherKey);
        }

        editor_json_response([
            'ok' => true,
            'menu' => $menuKey,
            'items' => $menuItems,
            'pages' => editor_list_md_files($contentDir),
            'otherMenuPages' => $otherMenuPages,
        ]);
        return;
    }

    // Return the last 20 lines of the editor activity log
    if ($action === 'log-tail') {
        editor_json_response([
            'ok' => true,
            'lines' => editor_log_tail(20),
        ]);
        return;
    }

    // Return all members with sortable fields for the members admin panel
    if ($action === 'members-list') {
        $pdo = Database::connect();
        $stmt = $pdo->query('SELECT id, email, newsletter, created_at FROM users ORDER BY email ASC');
        $members = $stmt->fetchAll();
        editor_json_response([
            'ok' => true,
            'members' => $members,
        ]);
        return;
    }

    // List all image files in content/images/
    // List images or files using shared helper
    if ($action === 'images-list') {
        $result = editor_list_media_dir($contentDir, 'images', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg']);
        editor_json_response(['ok' => true, 'images' => $result['files'], 'folders' => $result['folders']]);
        return;
    }

    if ($action === 'files-list') {
        $result = editor_list_media_dir($contentDir, 'files');
        editor_json_response(['ok' => true, 'files' => $result['files'], 'folders' => $result['folders']]);
        return;
    }

    // List all backup versions for a specific .md file, newest first
    if ($action === 'history-list') {
        $requestedPath = (string) ($_GET['path'] ?? '');
        $resolved = editor_resolve_existing_md_path($requestedPath, $contentDir);
        if ($resolved === null) {
            editor_error_response('Invalid markdown path.', 400);
            return;
        }

        $relativePath = $resolved['relative'];
        $relativeDir = dirname($relativePath);
        $relativeDir = $relativeDir === '.' ? '' : $relativeDir;
        $baseName = basename($relativePath, '.md');

        $backupDir = rtrim($contentDir, '/') . '/.backups/' . ($relativeDir === '' ? '' : $relativeDir . '/');
        $pattern = $baseName . '--*.md.bak';

        $versions = [];
        if (is_dir($backupDir)) {
            $matches = glob($backupDir . $pattern);
            if ($matches) {
                // Sort by modification time, newest first
                usort($matches, function ($a, $b) {
                    return filemtime($b) - filemtime($a);
                });
                foreach ($matches as $file) {
                    $fileName = basename($file);
                    $timestampStr = '';
                    if (preg_match('/--(\d{8}-\d{6})\.md\.bak$/', $fileName, $m)) {
                        $timestampStr = $m[1];
                    }
                    $backupRelDir = '.backups/' . ($relativeDir === '' ? '' : $relativeDir . '/');
                    $versions[] = [
                        'backup' => $backupRelDir . $fileName,
                        'timestamp' => $timestampStr,
                        'date' => date('Y-m-d H:i:s', filemtime($file)),
                        'size' => filesize($file),
                    ];
                }
            }
        }

        editor_json_response([
            'ok' => true,
            'path' => $relativePath,
            'versions' => $versions,
        ]);
        return;
    }

    // Get the content of a specific backup file (read-only)
    if ($action === 'history-get') {
        $backup = (string) ($_GET['backup'] ?? '');
        if ($backup === '' || strpos($backup, '..') !== false || strpos($backup, '.backups/') !== 0 || !preg_match('/\.md\.bak$/', $backup)) {
            editor_error_response('Invalid backup path.', 400);
            return;
        }
        $absoluteBackup = rtrim($contentDir, '/') . '/' . $backup;
        if (!is_file($absoluteBackup)) {
            editor_error_response('Backup file not found.', 404);
            return;
        }
        $content = file_get_contents($absoluteBackup);
        if ($content === false) {
            editor_error_response('Could not read backup file.', 500);
            return;
        }
        editor_json_response([
            'ok' => true,
            'backup' => $backup,
            'content' => $content,
        ]);
        return;
    }

    // Return current config.php settings (only editable keys)
    if ($action === 'advanced-settings-get') {
        $config = \LiteMD\Config::load();
        $editable = [
            'site_name'      => $config['site_name'] ?? '',
            'admin_title'    => $config['admin_title'] ?? '',
            'auth_realm'     => $config['auth_realm'] ?? 'Content Editor',
            'storage_prefix' => $config['storage_prefix'] ?? 'litemd',
            'max_backups'    => $config['max_backups'] ?? -1,
            'max_log_lines'  => $config['max_log_lines'] ?? -1,
        ];
        editor_json_response(['ok' => true, 'settings' => $editable]);
        return;
    }

    // Return custom CSS content from content/custom.css
    if ($action === 'advanced-css-get') {
        $cssFile = $contentDir . '/custom.css';
        $css = is_file($cssFile) ? file_get_contents($cssFile) : '';
        editor_json_response(['ok' => true, 'css' => $css !== false ? $css : '']);
        return;
    }

    // Return custom tags from content/custom-tags.json
    if ($action === 'advanced-tags-get') {
        $tagsFile = $contentDir . '/custom-tags.json';
        $tags = [];
        if (is_file($tagsFile)) {
            $raw = file_get_contents($tagsFile);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) $tags = $decoded;
            }
        }
        editor_json_response(['ok' => true, 'tags' => $tags]);
        return;
    }

    editor_error_response('Unknown action.', 400);
}

// ----------------------------------------------------------------------------
// Save a markdown file: validate CSRF token, resolve the path, create a
// timestamped backup of the existing file, then atomically write the new
// content.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function save_file(array $payload, string $contentDir): void
{
    // Verify the CSRF token matches the one stored in the session
    $csrf = (string) ($payload['csrf'] ?? '');
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';

    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
        editor_error_response('Invalid CSRF token.', 403);
    }

    // Resolve and validate the target file path
    $path = (string) ($payload['path'] ?? '');
    $content = isset($payload['content']) ? (string) $payload['content'] : '';

    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400);
    }

    $absolutePath = $resolved['absolute'];
    $relativePath = $resolved['relative'];

    // Read existing content and skip save if unchanged
    $existing = file_get_contents($absolutePath);
    if ($existing === false) {
        editor_error_response('Could not read existing file before save.', 500);
    }

    if ($existing === $content) {
        editor_json_response([
            'ok' => true,
            'path' => $relativePath,
            'updatedAt' => date(DATE_ATOM, filemtime($absolutePath) ?: time()),
            'unchanged' => true,
        ]);
    }

    // Create a backup copy, then atomically write the new content
    $backupRelative = create_backup($absolutePath, $relativePath, $contentDir);
    if ($backupRelative === null) {
        editor_error_response('Could not create backup before saving.', 500);
    }

    if (!write_atomic($absolutePath, $content)) {
        editor_error_response('Could not write file.', 500);
    }

    editor_log('Saved ' . $relativePath);
    editor_json_response([
        'ok' => true,
        'path' => $relativePath,
        'updatedAt' => date(DATE_ATOM, filemtime($absolutePath) ?: time()),
        'backupPath' => $backupRelative,
    ]);
}

// ----------------------------------------------------------------------------
// Create a new .md file. Validates the path, ensures it does not already exist,
// and writes initial content (or an empty file) atomically.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function create_file(array $payload, string $contentDir): void
{
    $csrf = (string) ($payload['csrf'] ?? '');
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
        editor_error_response('Invalid CSRF token.', 403);
    }

    $path = (string) ($payload['path'] ?? '');
    $relative = editor_normalize_relative_md_path($path);
    if ($relative === null) {
        editor_error_response('Invalid file path. Use only letters, numbers, hyphens, and slashes, ending in .md', 400);
        return;
    }

    $absolutePath = rtrim($contentDir, '/') . '/' . $relative;

    // Prevent overwriting an existing file
    if (is_file($absolutePath)) {
        editor_error_response('A file with that name already exists.', 400);
        return;
    }

    // Create parent directories if needed
    $dir = dirname($absolutePath);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        editor_error_response('Could not create directory.', 500);
        return;
    }

    // Write initial content with a title derived from the filename
    $baseName = basename($relative, '.md');
    $title = ucfirst(str_replace(['-', '_'], ' ', $baseName));
    $content = "---\ntitle: " . $title . "\n---\n\n# " . $title . "\n";

    if (!write_atomic($absolutePath, $content)) {
        editor_error_response('Could not create file.', 500);
        return;
    }

    editor_log('Created ' . $relative);
    editor_json_response([
        'ok' => true,
        'path' => $relative,
    ]);
}

// ----------------------------------------------------------------------------
// Delete a .md file. Checks that the file is not referenced in any menu
// before removing it. Creates a backup before deletion.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function delete_file(array $payload, string $contentDir): void
{
    $csrf = (string) ($payload['csrf'] ?? '');
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
        editor_error_response('Invalid CSRF token.', 403);
    }

    $path = (string) ($payload['path'] ?? '');
    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400);
        return;
    }

    // Check if the file is referenced in any menu
    $menuRef = file_referenced_in_menu($resolved['relative']);
    if ($menuRef !== null) {
        editor_error_response(basename($resolved['relative']) . ' is in the ' . $menuRef . ' menu, so it cannot be deleted. If you really want to delete it, remove it from the menu first.', 400);
        return;
    }

    // If this is an index.md, only allow deletion when the folder has no other files
    if (basename($resolved['relative']) === 'index.md') {
        $folder = dirname($resolved['absolute']);
        $siblings = array_filter(scandir($folder) ?: [], function ($f) {
            return $f !== '.' && $f !== '..' && $f !== 'index.md';
        });
        if (!empty($siblings)) {
            editor_error_response('Cannot delete index.md because the folder still contains other files. Delete or move them first.', 400);
            return;
        }
    }

    // Create a backup before deleting
    $backupRelative = create_backup($resolved['absolute'], $resolved['relative'], $contentDir);
    if ($backupRelative === null) {
        editor_error_response('Could not create backup before deleting.', 500);
        return;
    }

    if (!unlink($resolved['absolute'])) {
        editor_error_response('Could not delete file.', 500);
        return;
    }

    editor_log('Deleted ' . $resolved['relative'] . ' (backup: ' . $backupRelative . ')');
    editor_json_response([
        'ok' => true,
        'path' => $resolved['relative'],
        'backupPath' => $backupRelative,
    ]);
}

// ----------------------------------------------------------------------------
// Check if a relative .md path is referenced in any discovered menu file.
// Returns the menu label if found, or null if not referenced.
// ----------------------------------------------------------------------------
function file_referenced_in_menu(string $relativePath): ?string
{
    $menuDefs = \LiteMD\MenuLoader::discoverMenus(editor_project_root() . '/content');
    $menuFiles = [];
    foreach ($menuDefs as $key => $def) {
        $menuFiles[$def['label'] ?? $key] = editor_project_root() . '/content/' . ($def['file'] ?? '');
    }

    foreach ($menuFiles as $menuName => $menuFile) {
        if (!is_file($menuFile)) {
            continue;
        }

        $lines = file($menuFile, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            continue;
        }

        // Check each line for a path that matches the file being deleted
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }

            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }

            // Extract the path portion after the first colon
            $linePath = trim(substr($line, $colonPos + 1));
            $linePath = ltrim($linePath, '/');

            // Normalize: ensure .md extension for comparison
            if (substr(strtolower($linePath), -3) !== '.md') {
                $linePath .= '.md';
            }

            if (strcasecmp($linePath, $relativePath) === 0) {
                return $menuName;
            }
        }
    }

    return null;
}

// ----------------------------------------------------------------------------
// Render a markdown string to HTML for the live preview pane. Applies the
// same base-path rewriting used by the front-end site.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function render_preview(array $payload): void
{
    $content = isset($payload['content']) ? (string) $payload['content'] : '';
    $renderer = new MarkdownRenderer();
    $rendered = $renderer->render($content);
    $basePath = editor_detect_base_path();
    $html = editor_apply_base_path_to_html((string) ($rendered['html'] ?? ''), $basePath);

    editor_json_response([
        'ok' => true,
        'html' => $html,
        'title' => $rendered['title'] ?? null,
        'meta' => $rendered['meta'] ?? [],
    ]);
}

// ----------------------------------------------------------------------------
// Save a menu definition file: validate CSRF, normalize the menu item tree,
// serialize it back to the hyphen-based text format, and write atomically.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function save_menu_file(array $payload, string $contentDir): void
{
    // Verify CSRF token
    $csrf = (string) ($payload['csrf'] ?? '');
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';
    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
        editor_error_response('Invalid CSRF token.', 403);
    }

    // Resolve the menu file path from the key (e.g. "main" or "course")
    $menuKey = (string) ($payload['menu'] ?? 'main');
    $menuFile = menu_file_path($menuKey);
    if ($menuFile === null) {
        editor_error_response('Unknown menu file.', 400);
    }

    // Validate and normalize the incoming menu item tree
    $itemsRaw = $payload['items'] ?? null;
    if (!is_array($itemsRaw)) {
        editor_error_response('Menu items must be an array.', 400);
    }

    $normalized = normalize_menu_items($itemsRaw, 0, 6);
    if ($normalized === null) {
        editor_error_response('Invalid menu structure.', 400);
    }

    // Serialize the normalized tree back to the text-based menu format
    $menuContent = serialize_menu_items($normalized);
    if (!write_atomic($menuFile, $menuContent)) {
        editor_error_response('Could not save menu file.', 500);
    }

    editor_log('Saved ' . $menuKey . ' menu');
    editor_json_response([
        'ok' => true,
        'menu' => $menuKey,
        'items' => $normalized,
        'pages' => editor_list_md_files($contentDir),
    ]);
}

// ----------------------------------------------------------------------------
// Read and decode the raw JSON body from php://input. Returns an empty
// array if no body is present; sends an error response for malformed JSON.
// ----------------------------------------------------------------------------
/**
 * @return array<string, mixed>
 */
function read_json_payload(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        editor_error_response('Invalid JSON payload.', 400);
    }

    return $decoded;
}

// ----------------------------------------------------------------------------
// Create a timestamped backup copy of a file inside content/.backups/,
// mirroring the original directory structure. Returns the backup's relative
// path on success, or null on failure.
// ----------------------------------------------------------------------------
function create_backup(string $absolutePath, string $relativePath, string $contentDir): ?string
{
    // Build the backup file path with a timestamp suffix
    $timestamp = date('Ymd-His');
    $relativeDir = dirname($relativePath);
    $relativeDir = $relativeDir === '.' ? '' : $relativeDir;
    $baseName = basename($relativePath, '.md');

    $backupRelativeDir = '.backups/' . ($relativeDir === '' ? '' : $relativeDir . '/');
    $backupFileName = $baseName . '--' . $timestamp . '.md.bak';
    $backupRelativePath = $backupRelativeDir . $backupFileName;
    $backupAbsolutePath = rtrim($contentDir, '/') . '/' . $backupRelativePath;

    // Ensure the backup directory exists, creating it recursively if needed
    $backupDirectory = dirname($backupAbsolutePath);
    if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0775, true) && !is_dir($backupDirectory)) {
        return null;
    }

    if (!copy($absolutePath, $backupAbsolutePath)) {
        return null;
    }

    // Delete oldest backups beyond the per-file limit (-1 = unlimited)
    $maxBackups = (int) \LiteMD\Config::get('max_backups', -1);
    if ($maxBackups >= 0) {
        $pattern = $backupDirectory . '/' . $baseName . '--*.md.bak';
        $existing = glob($pattern);
        if ($existing && count($existing) > $maxBackups) {
            // Sort oldest first by modification time
            usort($existing, function ($a, $b) {
                return filemtime($a) - filemtime($b);
            });
            $toDelete = count($existing) - $maxBackups;
            for ($i = 0; $i < $toDelete; $i++) {
                @unlink($existing[$i]);
            }
        }
    }

    return $backupRelativePath;
}

// ----------------------------------------------------------------------------
// Recursively collect all page paths from a parsed menu item tree into an
// associative array mapping path → menu label.
// ----------------------------------------------------------------------------
function collect_menu_paths_recursive(array $items, array &$result, string $menuLabel): void
{
    foreach ($items as $item) {
        $path = $item['path'] ?? '';
        if ($path !== '') {
            $result[$path] = $menuLabel;
        }
        if (!empty($item['children'])) {
            collect_menu_paths_recursive($item['children'], $result, $menuLabel);
        }
    }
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
// Map a menu key to its absolute file path by discovering menu files.
// Returns null for unrecognized keys.
// ----------------------------------------------------------------------------
function menu_file_path(string $menuKey): ?string
{
    $menus = \LiteMD\MenuLoader::discoverMenus(editor_project_root() . '/content');

    if (!isset($menus[$menuKey])) {
        return null;
    }

    return editor_project_root() . '/content/' . ($menus[$menuKey]['file'] ?? '');
}

// ----------------------------------------------------------------------------
// Parse a menu text file into a nested array of {title, path, children}
// items. Uses leading hyphen count to determine hierarchy depth.
// ----------------------------------------------------------------------------
/**
 * @return array<int, array<string, mixed>>
 */
function parse_menu_file(string $menuFile): array
{
    if (!is_file($menuFile)) {
        return [];
    }

    $lines = file($menuFile, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return [];
    }

    $root = [];
    $stack = [];

    // Iterate each line, skip blanks/comments, parse depth and title:path pairs
    foreach ($lines as $rawLine) {
        $line = trim($rawLine);
        if ($line === '' || strpos($line, '#') === 0) {
            continue;
        }

        // Count leading hyphens to determine nesting depth
        $hyphenCount = strspn($line, '-');
        if ($hyphenCount <= 0) {
            continue;
        }

        $depth = max(0, $hyphenCount - 1);
        $remainder = trim(substr($line, $hyphenCount));
        $separatorPos = strpos($remainder, ':');
        if ($separatorPos === false) {
            continue;
        }

        $title = trim(substr($remainder, 0, $separatorPos));
        $path = trim(substr($remainder, $separatorPos + 1));
        if ($title === '' || $path === '') {
            continue;
        }

        $item = [
            'title' => $title,
            'path' => $path,
            'children' => [],
        ];

        // Top-level items go directly into the root array
        if ($depth === 0) {
            $root[] = $item;
            $stack = [];
            $rootIndex = count($root) - 1;
            $stack[0] = &$root[$rootIndex];
            continue;
        }

        // Nest child items under their parent using the depth stack
        $parentDepth = $depth - 1;
        if (!isset($stack[$parentDepth])) {
            continue;
        }

        $parent = &$stack[$parentDepth];
        $parent['children'][] = $item;
        $childIndex = count($parent['children']) - 1;

        // Trim the stack to the current depth level
        while (count($stack) > $depth) {
            array_pop($stack);
        }

        $stack = array_slice($stack, 0, $depth + 1, true);
        $stack[$depth] = &$parent['children'][$childIndex];
    }

    // Clean up references to avoid unexpected behaviour
    $stack = [];
    return $root;
}

// ----------------------------------------------------------------------------
// Recursively validate and normalize a menu item array received from the
// client. Sanitizes titles/paths, enforces a maximum nesting depth, and
// returns null if the structure is invalid.
// ----------------------------------------------------------------------------
/**
 * @param array<int, mixed> $items
 * @return array<int, array<string, mixed>>|null
 */
function normalize_menu_items(array $items, int $depth = 0, int $maxDepth = 6): ?array
{
    if ($depth > $maxDepth) {
        return null;
    }

    $normalized = [];

    foreach ($items as $rawItem) {
        if (!is_array($rawItem)) {
            return null;
        }

        $title = isset($rawItem['title']) ? trim((string) $rawItem['title']) : '';
        $path = isset($rawItem['path']) ? trim((string) $rawItem['path']) : '';
        if ($title === '' || $path === '') {
            continue;
        }

        // Prevent malformed line output.
        $title = str_replace(["\n", "\r", ":"], [' ', ' ', ' - '], $title);
        $path = str_replace(["\n", "\r"], '', $path);

        $childrenRaw = $rawItem['children'] ?? [];
        if (!is_array($childrenRaw)) {
            return null;
        }

        $children = normalize_menu_items($childrenRaw, $depth + 1, $maxDepth);
        if ($children === null) {
            return null;
        }

        $normalized[] = [
            'title' => $title,
            'path' => $path,
            'children' => $children,
        ];
    }

    return $normalized;
}

// ----------------------------------------------------------------------------
// Serialize a normalized menu item tree back into the hyphen-prefixed text
// format used by menu definition files (e.g. "-Title:path", "--Child:path").
// ----------------------------------------------------------------------------
/**
 * @param array<int, array<string, mixed>> $items
 */
function serialize_menu_items(array $items, int $depth = 0): string
{
    $lines = [];

    foreach ($items as $item) {
        $title = trim((string) ($item['title'] ?? ''));
        $path = trim((string) ($item['path'] ?? ''));
        if ($title === '' || $path === '') {
            continue;
        }

        $prefix = str_repeat('-', $depth + 1);
        $lines[] = $prefix . $title . ':' . $path;

        $children = $item['children'] ?? [];
        if (is_array($children) && !empty($children)) {
            $childContent = serialize_menu_items($children, $depth + 1);
            if ($childContent !== '') {
                $lines[] = rtrim($childContent, "\n");
            }
        }
    }

    return implode("\n", $lines) . "\n";
}
