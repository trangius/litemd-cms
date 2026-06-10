<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/core/MarkdownRenderer.php';
require_once dirname(__DIR__) . '/core/Menu.php';
require_once dirname(__DIR__) . '/core/Theme.php';

use LiteMD\MarkdownRenderer;
use LiteMD\MenuLoader;

// Image extensions the Images browser shows and the image uploader accepts
const EDITOR_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

// Logout must be handled before the auth gate — POST + CSRF is required so a
// third-party page cannot force-logout an admin via a cross-origin request
// like <img src="...?action=logout">. We clear the user from the session and
// return success; the client navigates to the login page afterwards.
if (($_GET['action'] ?? '') === 'logout') {
    editor_start_session();
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        editor_error_response('Logout requires POST.', 405);
    }
    $payload = read_json_payload();
    editor_require_csrf((string) ($payload['csrf'] ?? ''));
    editor_log('Logout');
    unset($_SESSION['editor_user']);
    editor_json_response(['ok' => true]);
}

// Authenticate the request before processing any API action
editor_require_auth();

editor_start_session();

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
        editor_require_csrf((string) ($_POST['csrf'] ?? ''));
        handle_media_upload($contentDir, 'images', EDITOR_IMAGE_EXTENSIONS);
    }
    if ($action === 'file-upload') {
        editor_require_csrf((string) ($_POST['csrf'] ?? ''));
        // Whitelist comes from ConfigLoader so only a server-level admin (SFTP
        // / shell access to config.php) can broaden it. The web admin has no
        // path to change it. Default list and override docs live in
        // core/ConfigLoader.php and config.example.php.
        handle_media_upload($contentDir, 'files', \LiteMD\ConfigLoader::allowedFileExtensions());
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
    // Enforce CSRF on all write actions. Preview and delete-check are read-only.
    if ($action !== 'preview' && $action !== 'delete-check') {
        editor_require_csrf((string) ($payload['csrf'] ?? ''));
    }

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
            editor_error_response('Invalid menu name.', 400, 'creating menu');
            return;
        }
        $menuFile = $contentDir . '/_' . $name . '.menu';
        if (is_file($menuFile)) {
            editor_error_response('Menu already exists.', 400, 'creating menu ' . $name);
            return;
        }
        // Attempt to create the new menu file; report failure if the write fails
        if (file_put_contents($menuFile, '') === false) {
            editor_error_response('Could not create menu file.', 500, 'creating menu ' . $name);
            return;
        }
        editor_log('Created menu: ' . $name);
        editor_json_response(['ok' => true, 'key' => $name]);
        return;
    }

    // Delete a sidebar menu file (never allow deleting _main.menu)
    if ($action === 'menu-delete') {
        $key = (string) ($payload['key'] ?? '');
        if ($key === '' || $key === 'main') {
            editor_error_response('Cannot delete the main menu.', 400, 'deleting menu');
            return;
        }
        $menuFile = menu_file_path($key);
        if ($menuFile === null || !is_file($menuFile)) {
            editor_error_response('Menu not found.', 404, 'deleting menu ' . $key);
            return;
        }
        // Attempt to delete the menu file; report failure if removal fails
        if (!unlink($menuFile)) {
            editor_error_response('Could not delete menu file.', 500, 'deleting menu ' . $key);
            return;
        }
        editor_log('Deleted menu: ' . $key);
        editor_json_response(['ok' => true]);
        return;
    }

    // Move a .md file to a different folder within content/
    if ($action === 'page-move') {
        $from = (string) ($payload['from'] ?? '');
        $to = (string) ($payload['to'] ?? '');
        $to = normalize_slashes(trim($to, '/'));
        if ($from === '' || strpos($from, '..') !== false) {
            editor_error_response('Invalid source path.', 400, 'moving page');
            return;
        }
        if ($to !== '' && (strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9._/-]#', $to))) {
            editor_error_response('Invalid destination folder.', 400, 'moving page ' . $from);
            return;
        }
        $srcFull = realpath($contentDir . '/' . ltrim($from, '/'));
        if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($contentDir)) !== 0) {
            editor_error_response('File not found.', 404, 'moving page ' . $from);
            return;
        }
        // The root index.md is the homepage — it must stay at the content
        // root, so it can never be moved (mirrors the delete guard)
        if (ltrim(normalize_slashes($from), '/') === 'index.md') {
            editor_error_response('Cannot move the home page (index.md).', 400, 'moving page ' . $from);
            return;
        }
        $destDir = $to !== '' ? $contentDir . '/' . $to : $contentDir;
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true)) {
            editor_error_response('Could not create destination folder.', 500, 'moving page ' . $from);
            return;
        }
        $fileName = basename($srcFull);
        $destFull = $destDir . '/' . $fileName;
        if (is_file($destFull)) {
            editor_error_response('A file with that name already exists in the destination.', 400, 'moving page ' . $from);
            return;
        }
        if (!rename($srcFull, $destFull)) {
            editor_error_response('Could not move file.', 500, 'moving page ' . $from);
            return;
        }
        $newRelative = $to !== '' ? $to . '/' . $fileName : $fileName;

        // Update menu references to the moved page (same as page-rename)
        $updatedMenus = editor_update_menu_references($contentDir, $from, $newRelative);

        editor_log('Moved page ' . $from . ' to ' . $newRelative);
        if (!empty($updatedMenus)) {
            editor_log('Updated menu references in: ' . implode(', ', $updatedMenus));
        }
        editor_json_response(['ok' => true, 'from' => $from, 'to' => $newRelative, 'updatedMenus' => $updatedMenus]);
        return;
    }

    // Rename a page file in place and update any menu references
    if ($action === 'page-rename') {
        $path = (string) ($payload['path'] ?? '');
        $newName = (string) ($payload['newName'] ?? '');

        $resolved = editor_resolve_existing_md_path($path, $contentDir);
        if ($resolved === null) {
            editor_error_response('File not found.', 404, 'renaming page ' . $path);
            return;
        }

        // The root index.md is the homepage — renaming it would leave the
        // site without a front page, so it is blocked (mirrors the delete guard)
        if ($resolved['relative'] === 'index.md') {
            editor_error_response('Cannot rename the home page (index.md).', 400, 'renaming page ' . $resolved['relative']);
            return;
        }

        // Validate new filename
        $newName = trim($newName);
        if ($newName === '' || preg_match('#[^a-zA-Z0-9._-]#', $newName)) {
            editor_error_response('Invalid file name.', 400, 'renaming page ' . $resolved['relative']);
            return;
        }
        if (!str_ends_with(strtolower($newName), '.md')) {
            $newName .= '.md';
        }

        // Build new path in same directory
        $dir = dirname($resolved['absolute']);
        $newAbsolute = $dir . '/' . $newName;
        $dirRelative = dirname($resolved['relative']);
        $newRelative = ($dirRelative === '.' ? '' : $dirRelative . '/') . $newName;

        if ($newAbsolute === $resolved['absolute']) {
            editor_json_response(['ok' => true, 'from' => $resolved['relative'], 'to' => $newRelative, 'updatedMenus' => []]);
            return;
        }

        if (is_file($newAbsolute)) {
            editor_error_response('A file with that name already exists.', 400, 'renaming page ' . $resolved['relative']);
            return;
        }

        if (!rename($resolved['absolute'], $newAbsolute)) {
            editor_error_response('Could not rename file.', 500, 'renaming page ' . $resolved['relative']);
            return;
        }

        // Update menu references
        $updatedMenus = editor_update_menu_references($contentDir, $resolved['relative'], $newRelative);

        editor_log('Renamed page ' . $resolved['relative'] . ' to ' . $newRelative);
        if (!empty($updatedMenus)) {
            editor_log('Updated menu references in: ' . implode(', ', $updatedMenus));
        }
        editor_json_response(['ok' => true, 'from' => $resolved['relative'], 'to' => $newRelative, 'updatedMenus' => $updatedMenus]);
        return;
    }

    // Duplicate a page to a "<name>-copy.md" sibling in the same folder
    if ($action === 'page-duplicate') {
        $path = (string) ($payload['path'] ?? '');
        $resolved = editor_resolve_existing_md_path($path, $contentDir);
        if ($resolved === null) {
            editor_error_response('File not found.', 404, 'duplicating page ' . $path);
            return;
        }
        // System templates (_*.md) must not be duplicated — the copy would be an
        // unreachable, undeletable system file too.
        if (strpos(basename($resolved['relative']), '_') === 0) {
            editor_error_response('System files cannot be duplicated.', 400, 'duplicating page ' . $resolved['relative']);
            return;
        }
        $result = editor_duplicate_file($contentDir, '', $resolved['relative']);
        editor_log('Duplicated page ' . $result['from'] . ' to ' . $result['to']);
        editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to']]);
        return;
    }

    // Create a subfolder under content/ (delegates to shared helper with empty subdir)
    if ($action === 'page-create-folder') {
        editor_create_media_folder($contentDir, '', (string) ($payload['path'] ?? ''));
        return;
    }

    // Check whether a page folder (and everything inside it) can be deleted
    if ($action === 'page-folder-delete-check') {
        editor_folder_delete_check($contentDir, '', (string) ($payload['path'] ?? ''), ['md'], editor_page_folder_file_blocker());
        return;
    }

    // Delete a page folder and everything inside it (every page is recorded
    // in the version store first). Blocked while any page inside is a system
    // file or referenced in a menu, or the folder holds files the page
    // browser doesn't show.
    if ($action === 'page-delete-folder') {
        editor_delete_folder($contentDir, '', (string) ($payload['path'] ?? ''), ['md'], editor_page_folder_file_blocker());
        return;
    }

    // Move a whole folder of pages into another folder. Menu references to
    // every page inside are updated to the new location, like page-rename
    // does for single files.
    if ($action === 'page-move-folder') {
        $from = normalize_slashes(trim((string) ($payload['from'] ?? ''), '/'));
        $to = normalize_slashes(trim((string) ($payload['to'] ?? ''), '/'));

        // The media roots live inside content/ but belong to the Images and
        // Files editors — they can neither be moved nor receive page folders
        foreach (['images', 'files'] as $mediaRoot) {
            if ($from === $mediaRoot || strpos($from, $mediaRoot . '/') === 0
                || $to === $mediaRoot || strpos($to, $mediaRoot . '/') === 0) {
                editor_error_response('The media folders cannot be moved or receive pages.', 400, 'moving folder ' . $from);
                return;
            }
        }

        $result = editor_move_folder($contentDir, '', $from, $to);
        $updatedMenus = editor_update_menu_path_prefix($contentDir, $result['from'], $result['to']);

        editor_log('Moved page folder ' . $result['from'] . ' to ' . $result['to']);
        if (!empty($updatedMenus)) {
            editor_log('Updated menu references in: ' . implode(', ', $updatedMenus));
        }
        editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedMenus' => $updatedMenus]);
        return;
    }

    // Rename a page folder in place. Menu references to every page inside are
    // rewritten to the new folder, like page-move-folder does for moves.
    if ($action === 'page-rename-folder') {
        $from = normalize_slashes(trim((string) ($payload['from'] ?? ''), '/'));

        // The media roots belong to the Images and Files editors — they cannot
        // be renamed through the page browser (mirrors the page-move-folder guard)
        foreach (['images', 'files'] as $mediaRoot) {
            if ($from === $mediaRoot || strpos($from, $mediaRoot . '/') === 0) {
                editor_error_response('The media folders cannot be renamed here.', 400, 'renaming folder ' . $from);
                return;
            }
        }

        $result = editor_rename_folder($contentDir, '', $from, (string) ($payload['newName'] ?? ''));
        $updatedMenus = editor_update_menu_path_prefix($contentDir, $result['from'], $result['to']);

        editor_log('Renamed page folder ' . $result['from'] . ' to ' . $result['to']);
        if (!empty($updatedMenus)) {
            editor_log('Updated menu references in: ' . implode(', ', $updatedMenus));
        }
        editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedMenus' => $updatedMenus]);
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
            editor_error_response('Invalid markdown path.', 400, 'checking delete for ' . $path);
            return;
        }
        // Underscore-prefixed files are system files and cannot be deleted
        if (strpos(basename($resolved['relative']), '_') === 0) {
            editor_error_response('System files cannot be deleted.', 400, 'checking delete for ' . $resolved['relative']);
            return;
        }
        // The root index.md is the homepage and the source of site-wide SEO
        // fallbacks (description, og_image), so it must never be deleted.
        if ($resolved['relative'] === 'index.md') {
            editor_error_response('Cannot delete the home page (index.md).', 400, 'checking delete for ' . $resolved['relative']);
            return;
        }
        $menuRef = file_referenced_in_menu($resolved['relative']);
        if ($menuRef !== null) {
            editor_error_response(basename($resolved['relative']) . ' is in the ' . $menuRef . ' menu, so it cannot be deleted. If you really want to delete it, remove it from the menu first.', 400, 'checking delete for ' . $resolved['relative']);
            return;
        }
        if (basename($resolved['relative']) === 'index.md') {
            $folder = dirname($resolved['absolute']);
            $siblings = array_filter(scandir($folder) ?: [], function ($f) {
                return $f !== '.' && $f !== '..' && $f !== 'index.md';
            });
            if (!empty($siblings)) {
                editor_error_response('Cannot delete index.md because the folder still contains other files. Delete or move them first.', 400, 'checking delete for ' . $resolved['relative']);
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

    // Restore an old version: record the current file in the version store
    // first, then overwrite it with the old version's content.
    if ($action === 'history-restore') {
        $path = (string) ($payload['path'] ?? '');
        $hash = (string) ($payload['hash'] ?? '');

        // Validate the current file
        $resolved = editor_resolve_existing_md_path($path, $contentDir);
        if ($resolved === null) {
            editor_error_response('Invalid markdown path.', 400, 'restoring ' . $path);
            return;
        }

        // Read the old version's content from the blob store
        $oldContent = history_get_blob($hash);
        if ($oldContent === null) {
            editor_error_response('Version not found.', 404, 'restoring ' . $resolved['relative']);
            return;
        }

        // Record the current version before overwriting, so nothing is lost
        if (history_record($resolved['absolute'], $resolved['relative']) === null) {
            editor_error_response('Could not record current version before restoring.', 500, 'restoring ' . $resolved['relative']);
            return;
        }

        // Overwrite current file with the old version
        if (!write_atomic($resolved['absolute'], $oldContent)) {
            editor_error_response('Could not restore file.', 500, 'restoring ' . $resolved['relative']);
            return;
        }

        editor_log('Restored ' . $resolved['relative'] . ' from version ' . substr($hash, 0, 8));
        editor_json_response([
            'ok' => true,
            'path' => $resolved['relative'],
            'content' => $oldContent,
            // The staging file is now this content — hand back its hash so the
            // editor can update its conflict baseline (avoids a false conflict
            // on the next save).
            'contentHash' => sha1($oldContent),
        ]);
        return;
    }

    // Publish the staging tree to the public site as a whole-site snapshot,
    // recording a manifest with the admin-supplied message
    if ($action === 'publish') {
        $message = trim((string) ($payload['message'] ?? ''));
        $user = editor_current_user();
        $author = $user['username'] ?? 'unknown';

        $result = publish_run($message, $author);
        if (!$result['ok']) {
            editor_error_response($result['error'] ?? 'Publish failed.', 500, 'publishing');
            return;
        }

        if ($result['noChanges']) {
            editor_log('Publish: no changes (public site verified in sync)');
        } else {
            $c = $result['changes'];
            editor_log('Published ' . $result['id'] . ': '
                . count($c['added']) . ' added, '
                . count($c['modified']) . ' modified, '
                . count($c['deleted']) . ' deleted'
                . ($message !== '' ? ' — ' . $message : ''));
        }
        editor_json_response($result);
        return;
    }

    // Restore a deleted file from the trash: write its last journaled content
    // back to its original path. Non-destructive — refuses if the path exists.
    if ($action === 'deleted-restore') {
        $path = (string) ($payload['path'] ?? '');
        $hash = (string) ($payload['hash'] ?? '');

        // Conservative path validation (same character rules as uploads/moves);
        // the charset plus the .. check keeps the target inside staging
        if ($path === '' || $path[0] === '/' || strpos($path, '..') !== false || preg_match('#[^a-zA-Z0-9._/-]#', $path)) {
            editor_error_response('Invalid file path.', 400, 'restoring deleted file');
            return;
        }
        $absolute = rtrim($contentDir, '/') . '/' . $path;
        if (is_file($absolute)) {
            editor_error_response('A file already exists at that path.', 400, 'restoring deleted ' . $path);
            return;
        }
        if (!history_is_valid_hash($hash) || !is_file(history_blob_path($hash))) {
            editor_error_response('Version not found.', 404, 'restoring deleted ' . $path);
            return;
        }

        // Copy the blob back into place (binary-safe, tmp + rename), then
        // journal the restoration so the page's timeline shows it came back
        if (!publish_install_file(history_blob_path($hash), $absolute)) {
            editor_error_response('Could not restore file.', 500, 'restoring deleted ' . $path);
            return;
        }
        history_record($absolute, $path, 'restore');

        editor_log('Restored deleted file ' . $path);
        editor_json_response(['ok' => true, 'path' => $path]);
        return;
    }

    // Restore a published state into staging (public stays untouched). The
    // admin reviews the result in the staging preview and publishes when happy.
    if ($action === 'publish-rollback') {
        $manifest = publish_get_manifest((string) ($payload['id'] ?? ''));
        if ($manifest === null) {
            editor_error_response('Publish not found.', 404, 'rolling back');
            return;
        }

        $result = publish_rollback($manifest);
        if (!$result['ok']) {
            editor_error_response('Some files could not be restored: ' . implode(', ', array_slice($result['failed'], 0, 5)), 500, 'rolling back to ' . $manifest['id']);
            return;
        }

        editor_log('Restored staging to publish ' . $manifest['id']
            . ' (' . $result['restored'] . ' restored, ' . $result['deleted'] . ' deleted)');
        editor_json_response($result);
        return;
    }

    // Media folder/file actions — images and files share the same logic.
    // Folder deletes are recursive with safety checks; the images browser
    // only "sees" image files, so anything else inside blocks the delete.
    foreach (['image' => 'images', 'file' => 'files'] as $prefix => $subdir) {
        $visibleExts = $prefix === 'image' ? EDITOR_IMAGE_EXTENSIONS : null;
        if ($action === $prefix . '-create-folder') { editor_create_media_folder($contentDir, $subdir, (string) ($payload['path'] ?? '')); return; }
        if ($action === $prefix . '-folder-delete-check') { editor_folder_delete_check($contentDir, $subdir, (string) ($payload['path'] ?? ''), $visibleExts, editor_media_folder_file_blocker($contentDir, $subdir)); return; }
        if ($action === $prefix . '-delete-folder') { editor_delete_folder($contentDir, $subdir, (string) ($payload['path'] ?? ''), $visibleExts, editor_media_folder_file_blocker($contentDir, $subdir)); return; }
        if ($action === $prefix . '-move')          { editor_move_media_file($contentDir, $subdir, (string) ($payload['from'] ?? ''), (string) ($payload['to'] ?? '')); return; }
        if ($action === $prefix . '-delete')        { editor_delete_media_file($contentDir, $subdir, (string) ($payload['path'] ?? '')); return; }
        if ($action === $prefix . '-rename')        { editor_rename_media_file($contentDir, $subdir, (string) ($payload['path'] ?? ''), (string) ($payload['newName'] ?? '')); return; }
        if ($action === $prefix . '-duplicate') {
            $result = editor_duplicate_file($contentDir, $subdir, (string) ($payload['path'] ?? ''));
            editor_log('Duplicated ' . $subdir . '/' . $result['from'] . ' to ' . $subdir . '/' . $result['to']);
            editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to']]);
            return;
        }

        // Move a whole media folder; references in pages are rewritten to the
        // new location, like single-file moves do.
        if ($action === $prefix . '-move-folder') {
            $result = editor_move_folder($contentDir, $subdir, (string) ($payload['from'] ?? ''), (string) ($payload['to'] ?? ''));
            $updatedPages = editor_update_media_reference_prefix($contentDir, $subdir, $result['from'], $result['to']);

            editor_log('Moved ' . $subdir . ' folder ' . $result['from'] . ' to ' . $result['to']);
            if (!empty($updatedPages)) {
                editor_log('Updated references in: ' . implode(', ', $updatedPages));
            }
            editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedPages' => $updatedPages]);
            return;
        }

        // Rename a media folder in place; page references to files inside it are
        // rewritten to the new folder, like move-folder does.
        if ($action === $prefix . '-rename-folder') {
            $result = editor_rename_folder($contentDir, $subdir, (string) ($payload['from'] ?? ''), (string) ($payload['newName'] ?? ''));
            $updatedPages = editor_update_media_reference_prefix($contentDir, $subdir, $result['from'], $result['to']);

            editor_log('Renamed ' . $subdir . ' folder ' . $result['from'] . ' to ' . $result['to']);
            if (!empty($updatedPages)) {
                editor_log('Updated references in: ' . implode(', ', $updatedPages));
            }
            editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedPages' => $updatedPages]);
            return;
        }
    }

    // Check if a media file (image or generic file) can be safely deleted
    // by verifying it is not referenced in any .md page
    if ($action === 'media-delete-check') {
        $path = (string) ($payload['path'] ?? '');
        $subdir = (string) ($payload['subdir'] ?? '');
        if ($subdir !== 'images' && $subdir !== 'files') {
            editor_error_response('Invalid subdir.', 400, 'checking media delete');
            return;
        }
        if ($path === '' || strpos($path, '..') !== false) {
            editor_error_response('Invalid file path.', 400, 'checking media delete');
            return;
        }
        $refs = editor_check_media_references($contentDir, $subdir, $path);
        if (!empty($refs)) {
            editor_error_response(basename($path) . ' is used in: ' . implode(', ', $refs) . '. Remove references first.', 400, 'checking media delete for ' . $subdir . '/' . $path);
            return;
        }
        editor_json_response(['ok' => true]);
        return;
    }

    // Save site settings to config.php (only editable keys). Admin/superadmin only.
    if ($action === 'advanced-settings-save') {
        editor_require_role('admin', 'superadmin');
        $newSettings = (array) ($payload['settings'] ?? []);
        $allowedKeys = ['site_name', 'storage_prefix', 'max_backups', 'preview_dark_mode'];

        // Determine which keys actually changed so the log message is specific
        $currentConfig = \LiteMD\ConfigLoader::load();
        $changedKeys = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $newSettings) && ($currentConfig[$key] ?? null) !== $newSettings[$key]) {
                $changedKeys[] = $key;
            }
        }
        $logMsg = empty($changedKeys)
            ? 'Updated site settings (no changes)'
            : 'Updated site settings: ' . implode(', ', $changedKeys);

        save_config($contentDir, function (array &$existing) use ($allowedKeys, $newSettings) {
            foreach ($allowedKeys as $key) {
                if (array_key_exists($key, $newSettings)) {
                    $existing[$key] = $newSettings[$key];
                }
            }
        }, $logMsg);
        editor_json_response(['ok' => true]);
        return;
    }

    // Save custom CSS to content/custom.css. Admin/superadmin only.
    if ($action === 'advanced-css-save') {
        editor_require_role('admin', 'superadmin');
        $css = (string) ($payload['css'] ?? '');
        $cssFile = $contentDir . '/custom.css';
        if (!write_atomic($cssFile, $css)) {
            editor_error_response('Could not write custom.css.', 500, 'saving custom CSS');
            return;
        }
        editor_log('Updated custom CSS');
        editor_json_response(['ok' => true]);
        return;
    }

    // Save visual design overrides as a generated design-overrides.css file.
    // Only the 11 known token keys are accepted; everything else is dropped.
    // Save visual design overrides as a generated design-overrides.css file.
    // Accepts light token keys and dark_ prefixed color keys in the payload.
    if ($action === 'advanced-design-save') {
        editor_require_role('admin', 'superadmin');
        ensure_active_theme();
        $overrides = (array) ($payload['overrides'] ?? []);

        // Whitelist: light tokens + dark_ prefixed color tokens
        $allowedLight = [
            'primary_base', 'primary_dark', 'primary_light',
            'text', 'text_light',
            'background', 'background_alt',
            'border',
            'font_heading', 'font_body',
            'border_radius',
        ];
        $allowedDark = [
            'dark_primary_base', 'dark_primary_dark', 'dark_primary_light',
            'dark_text', 'dark_text_light',
            'dark_background', 'dark_background_alt',
            'dark_border',
        ];

        // Split into light and dark arrays, sanitize
        $light = [];
        foreach ($allowedLight as $key) {
            if (isset($overrides[$key]) && is_string($overrides[$key]) && $overrides[$key] !== '') {
                $light[$key] = str_replace(['<', '>'], '', $overrides[$key]);
            }
        }
        $dark = [];
        foreach ($allowedDark as $key) {
            if (isset($overrides[$key]) && is_string($overrides[$key]) && $overrides[$key] !== '') {
                // Strip dark_ prefix for the CSS builder
                $dark[substr($key, 5)] = str_replace(['<', '>'], '', $overrides[$key]);
            }
        }

        // Generate and write design-overrides.css
        $path = \LiteMD\Theme::designPath();
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            editor_error_response('Could not create directory for design-overrides.css.', 500, 'saving design tokens');
            return;
        }
        $css = \LiteMD\Theme::buildOverrideCss($light, $dark);
        if (!write_atomic($path, $css)) {
            editor_error_response('Could not write design-overrides.css.', 500, 'saving design tokens');
            return;
        }
        editor_log('Updated design tokens');
        editor_json_response(['ok' => true]);
        return;
    }

    // Reset visual design overrides by deleting design-overrides.css.
    if ($action === 'advanced-design-reset') {
        editor_require_role('admin', 'superadmin');
        ensure_active_theme();
        $path = \LiteMD\Theme::designPath();
        if (is_file($path)) {
            if (!unlink($path)) {
                editor_error_response('Could not delete design-overrides.css.', 500, 'resetting design tokens');
                return;
            }
        }
        editor_log('Reset design tokens to theme defaults');
        editor_json_response(['ok' => true]);
        return;
    }

    // Activate a theme by writing the theme key to config.php. Uses the same
    // load-modify-write pattern as advanced-settings-save.
    if ($action === 'theme-activate') {
        editor_require_role('admin', 'superadmin');
        $themeName = trim((string) ($payload['theme'] ?? ''));

        // Validate name safety (same checks as Theme::setActive)
        if ($themeName === '' || strpos($themeName, '..') !== false || strpos($themeName, '/') !== false || strpos($themeName, '\\') !== false) {
            editor_error_response('Invalid theme name.', 400, 'activating theme');
            return;
        }

        // Verify theme directory exists
        $themeDir = editor_project_root() . '/themes/' . $themeName;
        if (!is_dir($themeDir)) {
            editor_error_response('Theme not found.', 404, 'activating theme ' . $themeName);
            return;
        }

        save_config($contentDir, function (array &$existing) use ($themeName) {
            $existing['theme'] = $themeName;
        }, 'Activated theme: ' . $themeName);
        editor_json_response(['ok' => true]);
        return;
    }

    // Add a new admin user. Superadmin only.
    if ($action === 'admins-add') {
        editor_require_role('superadmin');

        $username = trim((string) ($payload['username'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        $role = (string) ($payload['role'] ?? '');

        if ($username === '') {
            editor_error_response('Username is required.', 400, 'adding admin');
            return;
        }
        if (preg_match('/[:\n\r]/', $username)) {
            editor_error_response('Username cannot contain colons or newlines.', 400, 'adding admin ' . $username);
            return;
        }
        if ($password === '') {
            editor_error_response('Password is required.', 400, 'adding admin ' . $username);
            return;
        }
        if (!in_array($role, ['editor', 'admin', 'superadmin'], true)) {
            editor_error_response('Invalid role. Must be editor, admin, or superadmin.', 400, 'adding admin ' . $username);
            return;
        }

        $admins = editor_load_admins();

        // Check for duplicate username
        foreach ($admins as $existing) {
            if (strcasecmp($existing['username'], $username) === 0) {
                editor_error_response('An admin with that username already exists.', 400, 'adding admin ' . $username);
                return;
            }
        }

        $admins[] = [
            'username' => $username,
            'hash'     => password_hash($password, PASSWORD_DEFAULT),
            'role'     => $role,
        ];

        if (!editor_save_admins($admins)) {
            editor_error_response('Could not save admins file.', 500, 'adding admin ' . $username);
            return;
        }

        editor_log('Added admin: ' . $username . ' (' . $role . ')');
        editor_json_response(['ok' => true]);
        return;
    }

    // Delete an admin user. Superadmin only. Cannot delete superadmins.
    if ($action === 'admins-delete') {
        editor_require_role('superadmin');

        $username = trim((string) ($payload['username'] ?? ''));
        if ($username === '') {
            editor_error_response('Username is required.', 400, 'deleting admin');
            return;
        }

        $admins = editor_load_admins();
        $found = false;
        $filtered = [];

        foreach ($admins as $admin) {
            if ($admin['username'] === $username) {
                $found = true;
                if ($admin['role'] === 'superadmin') {
                    editor_error_response('Cannot delete a superadmin.', 400, 'deleting admin ' . $username);
                    return;
                }
                continue; // skip this admin (delete them)
            }
            $filtered[] = $admin;
        }

        if (!$found) {
            editor_error_response('Admin not found.', 404, 'deleting admin ' . $username);
            return;
        }

        if (!editor_save_admins($filtered)) {
            editor_error_response('Could not save admins file.', 500, 'deleting admin ' . $username);
            return;
        }

        editor_log('Deleted admin: ' . $username);
        editor_json_response(['ok' => true]);
        return;
    }

    // Update an admin's password. Superadmin only.
    if ($action === 'admins-update-password') {
        editor_require_role('superadmin');

        $username = trim((string) ($payload['username'] ?? ''));
        $password = (string) ($payload['password'] ?? '');

        if ($username === '') {
            editor_error_response('Username is required.', 400, 'updating password');
            return;
        }
        if ($password === '') {
            editor_error_response('Password is required.', 400, 'updating password for ' . $username);
            return;
        }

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
            editor_error_response('Admin not found.', 404, 'updating password for ' . $username);
            return;
        }

        if (!editor_save_admins($admins)) {
            editor_error_response('Could not save admins file.', 500, 'updating password for ' . $username);
            return;
        }

        editor_log('Updated password for admin: ' . $username);
        editor_json_response(['ok' => true]);
        return;
    }

    // Change the current user's own password. Any role can do this.
    if ($action === 'change-own-password') {
        $password = (string) ($payload['password'] ?? '');
        if ($password === '') {
            editor_error_response('Password is required.', 400, 'changing own password');
            return;
        }

        $currentUser = editor_current_user();
        if ($currentUser === null) {
            editor_error_response('Not authenticated.', 401, 'changing own password');
            return;
        }

        $admins = editor_load_admins();
        $found = false;
        foreach ($admins as &$admin) {
            if ($admin['username'] === $currentUser['username']) {
                $admin['hash'] = password_hash($password, PASSWORD_DEFAULT);
                $found = true;
                break;
            }
        }
        unset($admin);

        if (!$found) {
            editor_error_response('Your account was not found.', 404, 'changing own password');
            return;
        }

        if (!editor_save_admins($admins)) {
            editor_error_response('Could not save admins file.', 500, 'changing own password');
            return;
        }

        // Clear cached session so the next request re-verifies with the new hash
        unset($_SESSION['editor_user']);

        editor_log('User ' . $currentUser['username'] . ' changed their own password');
        editor_json_response(['ok' => true]);
        return;
    }

    // Install a plugin: check dependencies, run setup(), add to installed list
    if ($action === 'plugin-install') {
        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            editor_error_response('Missing plugin slug.', 400, 'installing plugin');
            return;
        }

        $pluginsDir = editor_project_root() . '/plugins';
        $file = $pluginsDir . '/' . $slug . '/Plugin.php';
        if (!is_file($file)) {
            editor_error_response('Plugin not found: ' . $slug, 404, 'installing plugin ' . $slug);
            return;
        }

        require_once $file;
        $pascal = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
        $class = 'LiteMD\\Plugins\\' . $pascal . '\\Plugin';

        if (!class_exists($class) || !method_exists($class, 'meta')) {
            editor_error_response('Invalid plugin: missing meta().', 400, 'installing plugin ' . $slug);
            return;
        }

        // Check dependencies
        $meta = $class::meta();
        $installed = \LiteMD\ConfigLoader::get('installed_plugins', []);
        $depCheck = \LiteMD\PluginLoader::checkDependencies($meta['requires'] ?? [], $installed);
        if (!$depCheck['met']) {
            editor_error_response('Missing dependencies: ' . implode(', ', $depCheck['missing']), 400, 'installing plugin ' . $slug);
            return;
        }

        // Already installed?
        if (in_array($slug, $installed, true)) {
            editor_error_response('Plugin already installed.', 400, 'installing plugin ' . $slug);
            return;
        }

        // Run setup(), passing any user-provided setup data (from setup_fields form).
        // setup() can return a message string to show the user on success.
        $setupMessage = '';
        if (method_exists($class, 'setup')) {
            try {
                $setupData = $payload['setup_data'] ?? [];
                $result = $class::setup(is_array($setupData) ? $setupData : []);
                if (is_string($result) && $result !== '') {
                    $setupMessage = $result;
                }
            } catch (\Throwable $e) {
                editor_error_response('Setup failed: ' . $e->getMessage(), 500, 'installing plugin ' . $slug);
                return;
            }
        }

        // Add to installed_plugins in config.php
        save_config($contentDir, function (&$config) use ($slug) {
            $list = $config['installed_plugins'] ?? [];
            $list[] = $slug;
            $config['installed_plugins'] = array_values(array_unique($list));
        }, 'Installed plugin: ' . $slug);

        // Include setup message in response if the plugin provided one
        $response = ['ok' => true];
        if ($setupMessage !== '') {
            $response['message'] = $setupMessage;
        }
        editor_json_response($response);
        return;
    }

    // Return the list of cleanup actions a plugin would perform on uninstall
    if ($action === 'plugin-uninstall-manifest') {
        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            editor_error_response('Missing plugin slug.', 400, 'getting uninstall manifest');
            return;
        }

        $pluginsDir = editor_project_root() . '/plugins';
        $file = $pluginsDir . '/' . $slug . '/Plugin.php';
        if (!is_file($file)) {
            editor_error_response('Plugin not found: ' . $slug, 404, 'getting uninstall manifest for ' . $slug);
            return;
        }

        require_once $file;
        $pascal = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
        $class = 'LiteMD\\Plugins\\' . $pascal . '\\Plugin';

        if (!class_exists($class) || !method_exists($class, 'uninstall')) {
            editor_json_response(['ok' => true, 'actions' => []]);
            return;
        }

        // Get cleanup actions, strip the execute callables (not JSON-safe)
        $actions = $class::uninstall();
        $manifest = [];
        foreach ($actions as $a) {
            $manifest[] = [
                'description' => $a['description'] ?? '',
                'destructive' => $a['destructive'] ?? false,
            ];
        }
        editor_json_response(['ok' => true, 'actions' => $manifest]);
        return;
    }

    // Actually run the uninstall: execute all cleanup actions, remove from config
    if ($action === 'plugin-uninstall-execute') {
        $slug = (string) ($payload['slug'] ?? '');
        if ($slug === '') {
            editor_error_response('Missing plugin slug.', 400, 'uninstalling plugin');
            return;
        }

        $pluginsDir = editor_project_root() . '/plugins';
        $file = $pluginsDir . '/' . $slug . '/Plugin.php';
        if (!is_file($file)) {
            editor_error_response('Plugin not found: ' . $slug, 404, 'uninstalling plugin ' . $slug);
            return;
        }

        require_once $file;
        $pascal = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
        $class = 'LiteMD\\Plugins\\' . $pascal . '\\Plugin';

        // Run each cleanup action
        if (class_exists($class) && method_exists($class, 'uninstall')) {
            $actions = $class::uninstall();
            foreach ($actions as $a) {
                if (isset($a['execute']) && is_callable($a['execute'])) {
                    try {
                        ($a['execute'])();
                    } catch (\Throwable $e) {
                        editor_log('Plugin uninstall error (' . $slug . '): ' . $e->getMessage());
                    }
                }
            }
        }

        // Remove from installed_plugins and plugin config
        save_config($contentDir, function (&$config) use ($slug) {
            $list = $config['installed_plugins'] ?? [];
            $list = array_values(array_filter($list, function ($s) use ($slug) {
                return $s !== $slug;
            }));
            $config['installed_plugins'] = $list;
            if (isset($config['plugins'][$slug])) {
                unset($config['plugins'][$slug]);
            }
        }, 'Uninstalled plugin: ' . $slug);
        editor_json_response(['ok' => true]);
        return;
    }

    // Let plugins handle the action if core doesn't recognize it
    if (\LiteMD\Plugin::dispatchApiAction($action, 'POST', $payload)) return;

    editor_error_response('Unknown POST action: ' . $action, 400);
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
        editor_error_response('No file uploaded or upload error.', 400, 'uploading to ' . $subdir);
        return;
    }

    $file = $_FILES[$fieldName];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if ($allowedExts !== null && !in_array($ext, $allowedExts, true)) {
        editor_error_response('Invalid file type. Allowed: ' . implode(', ', $allowedExts), 400, 'uploading to ' . $subdir);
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
    $folder = normalize_slashes(trim($folder, '/'));
    if ($folder !== '' && (strpos($folder, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $folder))) {
        editor_error_response('Invalid folder name.', 400, 'uploading to ' . $subdir);
        return;
    }

    $baseDir = $contentDir . '/' . $subdir;
    $targetDir = $folder !== '' ? $baseDir . '/' . $folder : $baseDir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true)) {
        editor_error_response('Could not create directory.', 500, 'uploading to ' . $subdir);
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
        editor_error_response('Could not save file.', 500, 'uploading ' . $subdir . '/' . $relativePath);
        return;
    }

    $destPath = $targetPath;
    editor_log('Uploaded ' . $subdir . '/' . $relativePath . ' (' . round(filesize($destPath) / 1024, 1) . ' KB)');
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
    // Return a fresh CSRF token so the client can transparently recover from
    // a rare stale-token situation (e.g. session file rotated) without losing work
    if ($action === 'csrf-refresh') {
        editor_json_response([
            'ok'   => true,
            'csrf' => editor_get_or_create_csrf(),
        ]);
        return;
    }

    if ($action === 'list') {
        // List all .md files and all subdirectories under content/
        $files = editor_list_md_files($contentDir);

        // Per-file metadata (keyed by relative path): the modified time
        // powers the "Modified" sort, menuRank (position across all menus,
        // or null when the page is in no menu) powers the "Menu order" sort,
        // and published marks pages whose content is live on the public site.
        $menuOrder = editor_build_menu_order($contentDir);
        $publishedFiles = publish_last_manifest()['files'] ?? [];
        $fileTimes = [];
        foreach ($files as $relativeFile) {
            $absoluteFile = rtrim($contentDir, '/') . '/' . $relativeFile;
            $fileTimes[$relativeFile] = [
                'modified' => (int) (@filemtime($absoluteFile) ?: 0),
                'menuRank' => $menuOrder[strtolower($relativeFile)] ?? null,
                'published' => file_is_published($absoluteFile, $relativeFile, $publishedFiles),
            ];
        }

        $pageFolders = [];
        // Folders that hold files the page browser doesn't show (typically
        // plugin-managed data files). Reported so the client can hide the
        // "Delete this folder" button — otherwise the folder would look empty
        // to the user but rmdir would fail at the OS level.
        $nonEmptyFolders = [];
        $prefixLen = strlen(rtrim($contentDir, '/')) + 1;
        $dirIter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($dirIter as $item) {
            if (!$item->isDir()) continue;
            $abs = normalize_slashes($item->getPathname());
            if (strpos($abs, '/.') !== false) continue;
            $rel = substr($abs, $prefixLen);
            if ($rel === false || $rel === '') continue;
            // The media roots belong to the Images and Files tabs, not the
            // page browser
            if ($rel === 'images' || strpos($rel, 'images/') === 0
                || $rel === 'files' || strpos($rel, 'files/') === 0) {
                continue;
            }
            $pageFolders[] = $rel;
            if (editor_folder_has_hidden_contents($abs)) {
                $nonEmptyFolders[] = $rel;
            }
        }
        sort($pageFolders, SORT_NATURAL | SORT_FLAG_CASE);
        sort($nonEmptyFolders, SORT_NATURAL | SORT_FLAG_CASE);
        editor_json_response([
            'ok' => true,
            'files' => $files,
            'times' => $fileTimes,
            'folders' => $pageFolders,
            'nonEmptyFolders' => $nonEmptyFolders,
        ]);
        return;
    }

    // Retrieve a single markdown file's content by its relative path
    if ($action === 'get') {
        $requestedPath = (string) ($_GET['path'] ?? '');
        $resolved = editor_resolve_existing_md_path($requestedPath, $contentDir);

        if ($resolved === null) {
            editor_error_response('Invalid or missing markdown path.', 400, 'getting ' . $requestedPath);
            return;
        }

        $fileContents = file_get_contents($resolved['absolute']);
        if ($fileContents === false) {
            editor_error_response('Could not read file.', 500, 'getting ' . $resolved['relative']);
            return;
        }

        editor_json_response([
            'ok' => true,
            'path' => $resolved['relative'],
            'content' => $fileContents,
            // sha1 of the content the client is now based on — echoed back on
            // save as `baseHash` so the server can detect a mid-air collision.
            'contentHash' => sha1($fileContents),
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
            editor_error_response('Unknown menu file.', 400, 'getting menu ' . $menuKey);
            return;
        }

        $menuItems = MenuLoader::parseRaw($menuFile);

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
            $otherItems = MenuLoader::parseRaw($otherFile);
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

    // List all image files in content/images/
    // List images or files using shared helper
    if ($action === 'images-list') {
        $result = editor_list_media_dir($contentDir, 'images', EDITOR_IMAGE_EXTENSIONS);
        editor_json_response(['ok' => true, 'images' => $result['files'], 'folders' => $result['folders']]);
        return;
    }

    if ($action === 'files-list') {
        $result = editor_list_media_dir($contentDir, 'files');
        editor_json_response(['ok' => true, 'files' => $result['files'], 'folders' => $result['folders']]);
        return;
    }

    // List all stored versions for a specific .md file, newest first
    if ($action === 'history-list') {
        $requestedPath = (string) ($_GET['path'] ?? '');
        $resolved = editor_resolve_existing_md_path($requestedPath, $contentDir);
        if ($resolved === null) {
            editor_error_response('Invalid markdown path.', 400, 'listing history for ' . $requestedPath);
            return;
        }

        // One timeline per page: journal entries (saves/deletes/rollbacks)
        // merged with publish checkpoints — the file's content at each publish,
        // which the journal alone wouldn't hold (it records pre-change
        // versions, so the version that went live may never appear in it).
        $versions = [];
        foreach (history_journal_entries($resolved['relative']) as $entry) {
            $versions[] = [
                'hash'  => $entry['hash'],
                'ts'    => (int) ($entry['ts'] ?? 0),
                'date'  => date('Y-m-d H:i:s', (int) ($entry['ts'] ?? 0)),
                'size'  => (int) ($entry['size'] ?? 0),
                'event' => (string) ($entry['event'] ?? 'save'),
            ];
        }
        foreach (publish_list_manifests() as $manifest) {
            $hash = $manifest['files'][$resolved['relative']] ?? null;
            if ($hash === null) {
                continue;
            }
            $blobPath = history_blob_path($hash);
            $versions[] = [
                'hash'    => $hash,
                'ts'      => (int) ($manifest['ts'] ?? 0),
                'date'    => date('Y-m-d H:i:s', (int) ($manifest['ts'] ?? 0)),
                'size'    => is_file($blobPath) ? (int) filesize($blobPath) : 0,
                'event'   => 'publish',
                'message' => (string) ($manifest['message'] ?? ''),
            ];
        }

        // Newest first across both sources
        usort($versions, function ($a, $b) {
            return $b['ts'] - $a['ts'];
        });

        // Mark the file's current state. The journal only records pre-change
        // snapshots, so the newest (possibly unpublished) version would
        // otherwise never appear in the timeline. When the newest stored
        // version already holds the current content (common right after a
        // publish or a restore), it is tagged instead of duplicated.
        // 'published' tells the client whether this exact content is what
        // the last publish put live.
        $currentRaw = file_get_contents($resolved['absolute']);
        if ($currentRaw !== false) {
            $currentHash = sha1($currentRaw);
            $lastManifest = publish_last_manifest();
            $isPublished = ($lastManifest['files'][$resolved['relative']] ?? null) === $currentHash;
            if (!empty($versions) && $versions[0]['hash'] === $currentHash) {
                $versions[0]['current'] = true;
                $versions[0]['published'] = $isPublished;
            } else {
                $currentTs = (int) (filemtime($resolved['absolute']) ?: time());
                array_unshift($versions, [
                    'hash'      => $currentHash,
                    'ts'        => $currentTs,
                    'date'      => date('Y-m-d H:i:s', $currentTs),
                    'size'      => strlen($currentRaw),
                    'event'     => 'current',
                    'current'   => true,
                    'published' => $isPublished,
                ]);
            }
        }

        editor_json_response([
            'ok' => true,
            'path' => $resolved['relative'],
            'versions' => $versions,
        ]);
        return;
    }

    // List deleted files that can be restored: paths whose latest journal
    // entry is a delete and which no longer exist in staging. Powers the
    // "Deleted files" trash modal.
    if ($action === 'deleted-list') {
        // Walk the journal oldest-first so the last entry per path wins
        $latest = [];
        foreach (history_journal_entries() as $entry) {
            $latest[$entry['path']] = $entry;
        }

        $deleted = [];
        foreach ($latest as $path => $entry) {
            if (($entry['event'] ?? '') !== 'delete') {
                continue;
            }
            // Deleted but later recreated — its past lives in normal history
            if (is_file(rtrim($contentDir, '/') . '/' . $path)) {
                continue;
            }
            $deleted[] = [
                'path' => $path,
                'hash' => $entry['hash'],
                'ts'   => (int) ($entry['ts'] ?? 0),
                'date' => date('Y-m-d H:i:s', (int) ($entry['ts'] ?? 0)),
                'size' => (int) ($entry['size'] ?? 0),
            ];
        }
        usort($deleted, function ($a, $b) {
            return $b['ts'] - $a['ts'];
        });

        editor_json_response(['ok' => true, 'deleted' => $deleted]);
        return;
    }

    // Get the content of a specific stored version by blob hash (read-only)
    if ($action === 'history-get') {
        $hash = (string) ($_GET['hash'] ?? '');
        $content = history_get_blob($hash);
        if ($content === null) {
            editor_error_response('Version not found.', 404, 'getting version');
            return;
        }
        editor_json_response([
            'ok' => true,
            'hash' => $hash,
            'content' => $content,
        ]);
        return;
    }

    // List all publishes, newest first, with per-publish change counts.
    // Used by the publish history page.
    if ($action === 'publish-list') {
        $list = [];
        foreach (array_reverse(publish_list_manifests()) as $m) {
            $c = $m['changes'] ?? [];
            $list[] = [
                'id'      => $m['id'] ?? '',
                'ts'      => $m['ts'] ?? 0,
                'date'    => date('Y-m-d H:i:s', (int) ($m['ts'] ?? 0)),
                'author'  => $m['author'] ?? '',
                'message' => $m['message'] ?? '',
                'total'   => count($m['files'] ?? []),
                'counts'  => [
                    'added'    => count($c['added'] ?? []),
                    'modified' => count($c['modified'] ?? []),
                    'deleted'  => count($c['deleted'] ?? []),
                ],
            ];
        }
        editor_json_response(['ok' => true, 'publishes' => $list]);
        return;
    }

    // Return one publish's full change lists (added/modified/deleted paths).
    // Used when a history row is expanded.
    if ($action === 'publish-get') {
        $manifest = publish_get_manifest((string) ($_GET['id'] ?? ''));
        if ($manifest === null) {
            editor_error_response('Publish not found.', 404, 'getting publish');
            return;
        }
        editor_json_response([
            'ok'      => true,
            'id'      => $manifest['id'],
            'changes' => $manifest['changes'] ?? ['added' => [], 'modified' => [], 'deleted' => []],
        ]);
        return;
    }

    // Diff one file between a publish and its predecessor. Only text formats
    // are diffed; everything else is reported as binary.
    if ($action === 'publish-diff') {
        $manifest = publish_get_manifest((string) ($_GET['id'] ?? ''));
        if ($manifest === null) {
            editor_error_response('Publish not found.', 404, 'diffing publish');
            return;
        }
        $path = (string) ($_GET['path'] ?? '');
        $previous = publish_previous_manifest($manifest['id']);

        $newHash = $manifest['files'][$path] ?? null;
        $oldHash = $previous['files'][$path] ?? null;
        if ($newHash === null && $oldHash === null) {
            editor_error_response('File not part of this publish.', 404, 'diffing publish');
            return;
        }

        // Only diff known text formats — images and other media are binary
        $textExtensions = ['md', 'menu', 'txt', 'json', 'css', 'js', 'svg', 'html'];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, $textExtensions, true)) {
            editor_json_response(['ok' => true, 'path' => $path, 'binary' => true]);
            return;
        }

        $rows = publish_text_diff(
            $oldHash !== null ? history_get_blob($oldHash) : null,
            $newHash !== null ? history_get_blob($newHash) : null
        );
        editor_json_response(['ok' => true, 'path' => $path, 'binary' => false, 'rows' => $rows]);
        return;
    }

    // Report what would be published: changed files since the last publish
    // and the last publish's summary. Used by the publish confirmation UI.
    if ($action === 'publish-status') {
        $last = publish_last_manifest();
        $changes = publish_changes(publish_scan_staging(), $last);

        // For each changed markdown page, list the menu(s) it appears in (an
        // empty array means it is in no menu). The publish dialog shows this so
        // the editor can see where each page is reachable before going live.
        // Only .md files can be referenced by menus, so others are skipped.
        $membership = editor_build_menu_membership($contentDir);
        $menus = [];
        foreach (['added', 'modified', 'deleted'] as $kind) {
            foreach ($changes[$kind] as $path) {
                if (substr(strtolower($path), -3) !== '.md') {
                    continue;
                }
                $menus[$path] = $membership[strtolower(editor_normalize_menu_item_path($path))] ?? [];
            }
        }

        editor_json_response([
            'ok' => true,
            'changes' => $changes,
            'menus' => $menus,
            'lastPublish' => $last === null ? null : [
                'id'      => $last['id'] ?? '',
                'ts'      => $last['ts'] ?? 0,
                'date'    => date('Y-m-d H:i:s', (int) ($last['ts'] ?? 0)),
                'author'  => $last['author'] ?? '',
                'message' => $last['message'] ?? '',
            ],
        ]);
        return;
    }

    // List all admin users (username + role only, no hashes). Superadmin only.
    if ($action === 'admins-list') {
        editor_require_role('superadmin');
        $admins = editor_load_admins();
        $list = [];
        foreach ($admins as $admin) {
            $list[] = [
                'username' => $admin['username'],
                'role'     => $admin['role'],
            ];
        }
        editor_json_response(['ok' => true, 'admins' => $list]);
        return;
    }

    // Return current config.php settings (only editable keys). Admin/superadmin only.
    if ($action === 'advanced-settings-get') {
        editor_require_role('admin', 'superadmin');
        $config = \LiteMD\ConfigLoader::load();
        $editable = [
            'site_name'          => $config['site_name'] ?? '',
            'storage_prefix'     => $config['storage_prefix'] ?? 'litemd',
            'max_backups'        => $config['max_backups'] ?? -1,
            'preview_dark_mode'  => $config['preview_dark_mode'] ?? 0,
        ];
        editor_json_response(['ok' => true, 'settings' => $editable]);
        return;
    }

    // Return custom CSS content from content/custom.css. Admin/superadmin only.
    if ($action === 'advanced-css-get') {
        editor_require_role('admin', 'superadmin');
        $cssFile = $contentDir . '/custom.css';
        $css = is_file($cssFile) ? file_get_contents($cssFile) : '';
        editor_json_response(['ok' => true, 'css' => $css !== false ? $css : '']);
        return;
    }

    // Return the active theme's default tokens, user design overrides, and the
    // Google Font map so the admin Design tab can render controls with defaults,
    // current values, and font preview loading.
    // Return light/dark defaults and overrides, parsed from CSS files.
    // Light defaults come from theme.php, dark defaults from the theme's
    // custom.css. Overrides come from design-overrides.css.
    if ($action === 'advanced-design-get') {
        editor_require_role('admin', 'superadmin');
        ensure_active_theme();
        editor_json_response([
            'ok'            => true,
            'theme'         => \LiteMD\Theme::getActive(),
            'defaults'      => \LiteMD\Theme::tokens(),
            'overrides'     => \LiteMD\Theme::designOverrides(),
            'darkDefaults'  => \LiteMD\Theme::darkDefaults(),
            'darkOverrides' => \LiteMD\Theme::darkDesignOverrides(),
            'fontOptions'   => \LiteMD\Theme::fontOptions(),
            'googleFonts'   => \LiteMD\Theme::googleFontList(),
        ]);
        return;
    }

    // Return all installed themes with their tokens and the active theme name.
    if ($action === 'themes-list') {
        editor_require_role('admin', 'superadmin');
        ensure_active_theme();
        editor_json_response([
            'ok'     => true,
            'themes' => \LiteMD\Theme::listAll(),
            'active' => \LiteMD\Theme::getActive(),
        ]);
        return;
    }

    // Generate a short-lived preview token so the public site iframe can
    // render with a different theme without sharing admin sessions.
    if ($action === 'theme-preview-token') {
        editor_require_role('admin', 'superadmin');
        $themeName = trim((string) ($_GET['theme'] ?? ''));

        if ($themeName === '' || strpos($themeName, '..') !== false || strpos($themeName, '/') !== false || strpos($themeName, '\\') !== false) {
            editor_error_response('Invalid theme name.', 400, 'generating theme preview token');
            return;
        }
        $themeDir = editor_project_root() . '/themes/' . $themeName;
        if (!is_dir($themeDir)) {
            editor_error_response('Theme not found.', 404, 'generating theme preview token for ' . $themeName);
            return;
        }

        $token = bin2hex(random_bytes(16));
        $data = [
            'token'   => $token,
            'theme'   => $themeName,
            'expires' => time() + 300,
        ];
        $tokenFile = __DIR__ . '/.sessions/.theme-preview.json';
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (!write_atomic($tokenFile, $json)) {
            editor_error_response('Could not write preview token.', 500, 'generating theme preview token for ' . $themeName);
            return;
        }
        editor_json_response(['ok' => true, 'token' => $token]);
        return;
    }

    // List all available plugins with install state and dependency info
    if ($action === 'plugin-list') {
        \LiteMD\PluginLoader::loadInstalled();
        $plugins = \LiteMD\PluginLoader::scanAvailable();
        editor_json_response(['ok' => true, 'plugins' => $plugins]);
        return;
    }

    // Let plugins handle the action if core doesn't recognize it
    if (\LiteMD\Plugin::dispatchApiAction($action, 'GET')) return;

    editor_error_response('Unknown GET action: ' . $action, 400);
}

// ----------------------------------------------------------------------------
// Save a markdown file: validate CSRF token, resolve the path, record the
// existing file in the version store, then atomically write the new content.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function save_file(array $payload, string $contentDir): void
{
    // Resolve and validate the target file path
    $path = (string) ($payload['path'] ?? '');
    $content = isset($payload['content']) ? (string) $payload['content'] : '';

    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400, 'saving ' . $path);
    }

    $absolutePath = $resolved['absolute'];
    $relativePath = $resolved['relative'];

    // Read existing content and skip save if unchanged
    $existing = file_get_contents($absolutePath);
    if ($existing === false) {
        editor_error_response('Could not read existing file before save.', 500, 'saving ' . $relativePath);
    }

    if ($existing === $content) {
        editor_json_response([
            'ok' => true,
            'path' => $relativePath,
            'updatedAt' => date(DATE_ATOM, filemtime($absolutePath) ?: time()),
            'contentHash' => sha1($content),
            'unchanged' => true,
        ]);
    }

    // Optimistic-concurrency check: the client sends the sha1 of the version it
    // started from. If the file on disk has since changed to something else, this
    // save would silently clobber that change — instead, report a 409 conflict and
    // hand back the current content + a diff so the client can let the user resolve
    // it. An absent/empty baseHash skips the check (back-compat).
    $baseHash = isset($payload['baseHash']) ? (string) $payload['baseHash'] : '';
    if ($baseHash !== '' && sha1($existing) !== $baseHash) {
        editor_json_response([
            'ok' => false,
            'conflict' => true,
            'error' => 'The page changed on the server since you opened it.',
            'serverContent' => $existing,
            'serverHash' => sha1($existing),
            // del = lines only on the server, add = lines in the editor's version
            'diff' => publish_text_diff($existing, $content),
        ], 409);
    }

    // Record the previous version in the store, then atomically write the new content
    if (history_record($absolutePath, $relativePath) === null) {
        editor_error_response('Could not record previous version before saving.', 500, 'saving ' . $relativePath);
    }

    if (!write_atomic($absolutePath, $content)) {
        editor_error_response('Could not write file.', 500, 'saving ' . $relativePath);
    }

    editor_log('Saved ' . $relativePath);
    editor_json_response([
        'ok' => true,
        'path' => $relativePath,
        'updatedAt' => date(DATE_ATOM, filemtime($absolutePath) ?: time()),
        'contentHash' => sha1($content),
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
    $path = (string) ($payload['path'] ?? '');
    $relative = editor_normalize_relative_md_path($path);
    if ($relative === null) {
        editor_error_response('Invalid file path. Use only letters, numbers, hyphens, and slashes, ending in .md', 400, 'creating ' . $path);
        return;
    }

    $absolutePath = rtrim($contentDir, '/') . '/' . $relative;

    // Prevent overwriting an existing file
    if (is_file($absolutePath)) {
        editor_error_response('A file with that name already exists.', 400, 'creating ' . $relative);
        return;
    }

    // Create parent directories if needed
    $dir = dirname($absolutePath);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        editor_error_response('Could not create directory.', 500, 'creating ' . $relative);
        return;
    }

    // Build initial content from _newpage.md template, replacing {{title}}
    // with a title derived from the filename
    $baseName = basename($relative, '.md');
    $title = ucfirst(str_replace(['-', '_'], ' ', $baseName));
    $templatePath = rtrim($contentDir, '/') . '/_newpage.md';
    if (is_file($templatePath)) {
        $content = file_get_contents($templatePath);
        $content = str_replace('{{title}}', $title, $content);
    } else {
        $content = "---\ntitle: " . $title . "\n---\n\n# " . $title . "\n";
    }

    if (!write_atomic($absolutePath, $content)) {
        editor_error_response('Could not create file.', 500, 'creating ' . $relative);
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
// before removing it. Records the file in the version store before deletion.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function delete_file(array $payload, string $contentDir): void
{
    $path = (string) ($payload['path'] ?? '');
    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400, 'deleting ' . $path);
        return;
    }

    // Underscore-prefixed files are system files and cannot be deleted
    if (strpos(basename($resolved['relative']), '_') === 0) {
        editor_error_response('System files cannot be deleted.', 400, 'deleting ' . $resolved['relative']);
        return;
    }

    // The root index.md is the homepage and the source of site-wide SEO
    // fallbacks (description, og_image), so it must never be deleted.
    if ($resolved['relative'] === 'index.md') {
        editor_error_response('Cannot delete the home page (index.md).', 400, 'deleting ' . $resolved['relative']);
        return;
    }

    // Check if the file is referenced in any menu
    $menuRef = file_referenced_in_menu($resolved['relative']);
    if ($menuRef !== null) {
        editor_error_response(basename($resolved['relative']) . ' is in the ' . $menuRef . ' menu, so it cannot be deleted. If you really want to delete it, remove it from the menu first.', 400, 'deleting ' . $resolved['relative']);
        return;
    }

    // If this is an index.md, only allow deletion when the folder has no other files
    if (basename($resolved['relative']) === 'index.md') {
        $folder = dirname($resolved['absolute']);
        $siblings = array_filter(scandir($folder) ?: [], function ($f) {
            return $f !== '.' && $f !== '..' && $f !== 'index.md';
        });
        if (!empty($siblings)) {
            editor_error_response('Cannot delete index.md because the folder still contains other files. Delete or move them first.', 400, 'deleting ' . $resolved['relative']);
            return;
        }
    }

    // Record the file in the version store before deleting, so it stays recoverable
    if (history_record($resolved['absolute'], $resolved['relative'], 'delete') === null) {
        editor_error_response('Could not record version before deleting.', 500, 'deleting ' . $resolved['relative']);
        return;
    }

    if (!unlink($resolved['absolute'])) {
        editor_error_response('Could not delete file.', 500, 'deleting ' . $resolved['relative']);
        return;
    }

    editor_log('Deleted ' . $resolved['relative'] . ' (kept in history)');
    editor_json_response([
        'ok' => true,
        'path' => $resolved['relative'],
    ]);
}

// ----------------------------------------------------------------------------
// Check if a relative .md path is referenced in any discovered menu file.
// Returns the menu label if found, or null if not referenced.
// ----------------------------------------------------------------------------
function file_referenced_in_menu(string $relativePath): ?string
{
    $contentDir = editor_content_dir();
    $menuDefs = MenuLoader::discoverMenus($contentDir);

    foreach ($menuDefs as $key => $def) {
        $menuFile = $contentDir . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }

        $items = MenuLoader::parseRaw($menuFile);
        if (menu_items_contain_path($items, $relativePath)) {
            return $def['label'] ?? $key;
        }
    }

    return null;
}

// ----------------------------------------------------------------------------
// Per-file blocker for page folder deletes: system files and pages referenced
// in a menu prevent deleting the folder they live in. Receives content-root
// relative paths from editor_folder_delete_blockers.
// ----------------------------------------------------------------------------
function editor_page_folder_file_blocker(): callable
{
    return function (string $relative): ?string {
        $base = basename($relative);
        if (strpos($base, '_') === 0) {
            return $base . ' is a system file';
        }
        $menuRef = file_referenced_in_menu($relative);
        if ($menuRef !== null) {
            return $base . ' is in the ' . $menuRef . ' menu';
        }
        return null;
    };
}

// ----------------------------------------------------------------------------
// Per-file blocker for media folder deletes: a file referenced in any page
// prevents deleting the folder it lives in. Receives content-root relative
// paths and strips the subdir prefix for the reference check.
// ----------------------------------------------------------------------------
function editor_media_folder_file_blocker(string $contentDir, string $subdir): callable
{
    return function (string $relative) use ($contentDir, $subdir): ?string {
        $within = substr($relative, strlen($subdir) + 1);
        $refs = editor_check_media_references($contentDir, $subdir, $within);
        if (!empty($refs)) {
            return basename($relative) . ' is used in ' . implode(', ', array_slice($refs, 0, 3));
        }
        return null;
    };
}

// ----------------------------------------------------------------------------
// Normalize a raw menu item path to a content-relative .md path: strip any
// leading slash and ensure a .md extension. Shared by menu membership checks
// and menu-order building so both interpret menu paths identically.
// ----------------------------------------------------------------------------
function editor_normalize_menu_item_path(string $path): string
{
    $normalized = ltrim($path, '/');
    if (!str_ends_with(strtolower($normalized), '.md')) {
        $normalized .= '.md';
    }
    return $normalized;
}

// ----------------------------------------------------------------------------
// Recursively check whether any item in a raw menu tree references the given
// relative .md path. Normalizes paths before comparing.
// ----------------------------------------------------------------------------
function menu_items_contain_path(array $items, string $relativePath): bool
{
    foreach ($items as $item) {
        $itemPath = editor_normalize_menu_item_path($item['path'] ?? '');
        if (strcasecmp($itemPath, $relativePath) === 0) {
            return true;
        }
        if (!empty($item['children']) && menu_items_contain_path($item['children'], $relativePath)) {
            return true;
        }
    }
    return false;
}

// ----------------------------------------------------------------------------
// Build a map of content-relative .md path => rank reflecting the order pages
// appear across all menus (main menu first, then sidebars alphabetically),
// walked depth-first (parent before its children). The first occurrence of a
// path wins. Used to offer a "Menu order" sort in the page list; pages not in
// any menu get no entry and are listed after the menu-ordered ones. Keys are
// lowercased so lookups match regardless of case.
// ----------------------------------------------------------------------------
function editor_build_menu_order(string $contentDir): array
{
    $order = [];
    $rank = 0;
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    foreach ($menuDefs as $def) {
        $menuFile = rtrim($contentDir, '/') . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }
        $items = MenuLoader::parseRaw($menuFile);
        editor_collect_menu_order($items, $order, $rank);
    }
    return $order;
}

// ----------------------------------------------------------------------------
// Depth-first walk a raw menu tree, assigning each referenced .md path the next
// rank if not seen yet. Skips placeholders (#) and external links since they
// reference no .md file. Mutates $order (lowercased path => rank) and $rank.
// ----------------------------------------------------------------------------
function editor_collect_menu_order(array $items, array &$order, int &$rank): void
{
    foreach ($items as $item) {
        $path = (string) ($item['path'] ?? '');
        // Only internal markdown links get a rank — skip "#" and external URLs
        if ($path !== '' && $path !== '#' && preg_match('/^[a-z][a-z0-9+\-.]*:\/\//i', $path) !== 1) {
            $key = strtolower(editor_normalize_menu_item_path($path));
            if (!isset($order[$key])) {
                $order[$key] = $rank++;
            }
        }
        if (!empty($item['children'])) {
            editor_collect_menu_order($item['children'], $order, $rank);
        }
    }
}

// ----------------------------------------------------------------------------
// Build a map of content-relative .md path => list of menu labels the page
// appears in, across all menus. Keys are normalized (lowercased, .md ensured)
// the same way as editor_build_menu_order so lookups match regardless of how
// the menu line wrote the path. Pages in no menu simply get no entry. Used by
// the publish dialog to show each changed page's menu membership.
// ----------------------------------------------------------------------------
function editor_build_menu_membership(string $contentDir): array
{
    $membership = [];
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    foreach ($menuDefs as $key => $def) {
        $menuFile = rtrim($contentDir, '/') . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }
        $label = $def['label'] ?? $key;
        $items = MenuLoader::parseRaw($menuFile);
        editor_collect_menu_membership($items, $membership, $label);
    }
    return $membership;
}

// ----------------------------------------------------------------------------
// Depth-first walk a raw menu tree, recording $label under each referenced .md
// path. Skips placeholders (#) and external links since they reference no .md
// file. Mutates $membership (lowercased path => list of distinct menu labels).
// ----------------------------------------------------------------------------
function editor_collect_menu_membership(array $items, array &$membership, string $label): void
{
    foreach ($items as $item) {
        $path = (string) ($item['path'] ?? '');
        // Only internal markdown links can be in a menu — skip "#" and external URLs
        if ($path !== '' && $path !== '#' && preg_match('/^[a-z][a-z0-9+\-.]*:\/\//i', $path) !== 1) {
            $key = strtolower(editor_normalize_menu_item_path($path));
            if (!isset($membership[$key])) {
                $membership[$key] = [];
            }
            if (!in_array($label, $membership[$key], true)) {
                $membership[$key][] = $label;
            }
        }
        if (!empty($item['children'])) {
            editor_collect_menu_membership($item['children'], $membership, $label);
        }
    }
}

// ----------------------------------------------------------------------------
// Scan all .menu files and update references from an old .md path to a new
// one. Parses each menu into a tree, walks it to replace matching paths,
// re-serializes, and writes back. Returns an array of menu filenames that
// were updated.
// ----------------------------------------------------------------------------
function editor_update_menu_references(string $contentDir, string $oldRelative, string $newRelative): array
{
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    $updatedMenus = [];

    foreach ($menuDefs as $key => $def) {
        $menuFile = $contentDir . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }

        $items = MenuLoader::parseRaw($menuFile);
        $changed = false;
        $items = editor_replace_menu_paths($items, $oldRelative, $newRelative, $changed);

        if ($changed) {
            $content = serialize_menu_items($items);
            file_put_contents($menuFile, $content, LOCK_EX);
            $updatedMenus[] = $def['file'] ?? $key;
        }
    }

    return $updatedMenus;
}

// ----------------------------------------------------------------------------
// Scan all .menu files and rewrite page paths under a moved folder to its new
// location — the folder-level companion of editor_update_menu_references.
// Returns the menu filenames that were updated.
// ----------------------------------------------------------------------------
function editor_update_menu_path_prefix(string $contentDir, string $oldFolder, string $newFolder): array
{
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    $updatedMenus = [];

    foreach ($menuDefs as $key => $def) {
        $menuFile = $contentDir . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }

        $items = MenuLoader::parseRaw($menuFile);
        $changed = false;
        $items = editor_replace_menu_path_prefix($items, $oldFolder, $newFolder, $changed);

        if ($changed) {
            file_put_contents($menuFile, serialize_menu_items($items), LOCK_EX);
            $updatedMenus[] = $def['file'] ?? $key;
        }
    }

    return $updatedMenus;
}

// ----------------------------------------------------------------------------
// Recursively walk a menu item tree and rewrite any path under the old folder
// prefix to the new folder (case-insensitive, keeping the rest of the path).
// Sets $changed to true if any replacement was made.
// ----------------------------------------------------------------------------
function editor_replace_menu_path_prefix(array $items, string $oldFolder, string $newFolder, bool &$changed): array
{
    $oldPrefix = rtrim($oldFolder, '/') . '/';

    foreach ($items as &$item) {
        $itemPath = ltrim(trim((string) ($item['path'] ?? '')), '/');
        if (strncasecmp($itemPath, $oldPrefix, strlen($oldPrefix)) === 0) {
            $item['path'] = rtrim($newFolder, '/') . '/' . substr($itemPath, strlen($oldPrefix));
            $changed = true;
        }
        if (!empty($item['children'])) {
            $item['children'] = editor_replace_menu_path_prefix($item['children'], $oldFolder, $newFolder, $changed);
        }
    }

    return $items;
}

// ----------------------------------------------------------------------------
// Recursively walk a menu item tree and replace any path matching the old
// relative .md path with the new one. Sets $changed to true if any
// replacement was made.
// ----------------------------------------------------------------------------
function editor_replace_menu_paths(array $items, string $oldRelative, string $newRelative, bool &$changed): array
{
    // Normalize for comparison — menu paths may or may not include .md
    $oldNorm = ltrim($oldRelative, '/');
    $oldNoExt = preg_replace('/\.md$/i', '', $oldNorm);
    $newNoExt = preg_replace('/\.md$/i', '', ltrim($newRelative, '/'));

    foreach ($items as &$item) {
        $itemPath = ltrim(trim($item['path'] ?? ''), '/');
        $itemPathNoExt = preg_replace('/\.md$/i', '', $itemPath);

        if (strcasecmp($itemPathNoExt, $oldNoExt) === 0) {
            // Preserve original style: if it had .md, keep .md; otherwise don't
            if (preg_match('/\.md$/i', $item['path'])) {
                $item['path'] = $newRelative;
            } else {
                $item['path'] = $newNoExt;
            }
            $changed = true;
        }

        if (!empty($item['children'])) {
            $item['children'] = editor_replace_menu_paths($item['children'], $oldRelative, $newRelative, $changed);
        }
    }

    return $items;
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
    // Resolve the menu file path from the key (e.g. "main" or "course")
    $menuKey = (string) ($payload['menu'] ?? 'main');
    $menuFile = menu_file_path($menuKey);
    if ($menuFile === null) {
        editor_error_response('Unknown menu file.', 400, 'saving menu ' . $menuKey);
    }

    // Validate and normalize the incoming menu item tree
    $itemsRaw = $payload['items'] ?? null;
    if (!is_array($itemsRaw)) {
        editor_error_response('Menu items must be an array.', 400, 'saving menu ' . $menuKey);
    }

    $normalized = normalize_menu_items($itemsRaw, 0, 6);
    if ($normalized === null) {
        editor_error_response('Invalid menu structure.', 400, 'saving menu ' . $menuKey);
    }

    // Serialize the normalized tree back to the text-based menu format
    $menuContent = serialize_menu_items($normalized);
    if (!write_atomic($menuFile, $menuContent)) {
        editor_error_response('Could not save menu file.', 500, 'saving menu ' . $menuKey);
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
// Set the active theme from config.php. Called by any endpoint that needs
// theme-aware data (design tokens, theme list, etc.). Delegates to
// Theme::initFromConfig() to avoid repeating the ConfigLoader::get + type-check pattern.
// ----------------------------------------------------------------------------
function ensure_active_theme(): void
{
    \LiteMD\Theme::initFromConfig();
}

// ----------------------------------------------------------------------------
// Load config.php, apply a callback to modify it, record the old version in
// the version store, and write the updated array back. Used by settings-save
// and theme-activate to avoid duplicating the load-record-write cycle.
// ----------------------------------------------------------------------------
function save_config(string $contentDir, callable $modify, string $logMessage): void
{
    // Read config fresh from disk (not PHP's require cache) so we don't
    // overwrite changes made earlier in the same request (e.g. by plugin setup)
    $configFile = editor_project_root() . '/config.php';
    $existing = [];
    if (is_file($configFile)) {
        $contents = file_get_contents($configFile);
        $contents = preg_replace('/^<\?php\s*/i', '', $contents);
        $existing = (array) eval($contents);
    }
    $modify($existing);

    // Record the old config.php in the version store before overwriting.
    // The file lives outside content/, but the store keys by relative path
    // string, so "config.php" is simply its key in the journal.
    if (is_file($configFile)) {
        history_record($configFile, 'config.php');
    }

    $export = "<?php\n\nreturn " . var_export_short($existing) . ";\n";
    if (!write_atomic($configFile, $export)) {
        editor_error_response('Could not write config.php.', 500, 'saving config');
        return;
    }
    editor_log($logMessage);
}

// ----------------------------------------------------------------------------
// Map a menu key to its absolute file path by discovering menu files.
// Returns null for unrecognized keys.
// ----------------------------------------------------------------------------
function menu_file_path(string $menuKey): ?string
{
    $contentDir = editor_content_dir();
    $menus = \LiteMD\MenuLoader::discoverMenus($contentDir);

    if (!isset($menus[$menuKey])) {
        return null;
    }

    return $contentDir . '/' . ($menus[$menuKey]['file'] ?? '');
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
