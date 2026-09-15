<?php

declare(strict_types=1);

use LiteMD\MenuLoader;
use LiteMD\MarkdownRenderer;

require_once dirname(__DIR__, 2) . '/core/MarkdownRenderer.php';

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

// Handle save requests.
function editor_action_save(array $payload, string $contentDir): void
{
    $result = save_file($payload, $contentDir);
    editor_json_response($result, !empty($result['conflict']) ? 409 : 200);
}

// Move a .md file to a different folder within content/
function editor_action_page_move(array $payload, string $contentDir): void
{
    $from = (string) ($payload['from'] ?? '');
    $to = (string) ($payload['to'] ?? '');
    $to = normalize_slashes(trim($to, '/'));
    if ($from === '' || \LiteMD\Content::isPluginDataPath($from) || strpos($from, '..') !== false) {
        editor_error_response('Invalid source path.', 400, 'moving page');
        return;
    }
    if ($to !== '' && (\LiteMD\Content::isPluginDataPath($to) || strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9._/-]#', $to))) {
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
}

// Rename a page file in place and update any menu references
function editor_action_page_rename(array $payload, string $contentDir): void
{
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
}

// Duplicate a page to a "<name>-copy.md" sibling in the same folder
function editor_action_page_duplicate(array $payload, string $contentDir): void
{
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
}

// Create a subfolder under content/ (delegates to shared helper with empty subdir)
function editor_action_page_create_folder(array $payload, string $contentDir): void
{
    editor_json_response(editor_create_media_folder($contentDir, '', (string) ($payload['path'] ?? '')));
}

// Check whether a page folder (and everything inside it) can be deleted
function editor_action_page_folder_delete_check(array $payload, string $contentDir): void
{
    editor_json_response(editor_folder_delete_check($contentDir, '', (string) ($payload['path'] ?? ''), ['md'], editor_page_folder_file_blocker()));
}

// Delete a page folder and everything inside it (every page is recorded
// in the version store first). Blocked while any page inside is a system
// file or referenced in a menu, or the folder holds files the page
// browser doesn't show.
function editor_action_page_delete_folder(array $payload, string $contentDir): void
{
    editor_json_response(editor_delete_folder($contentDir, '', (string) ($payload['path'] ?? ''), ['md'], editor_page_folder_file_blocker()));
}

// Move a whole folder of pages into another folder. Menu references to
// every page inside are updated to the new location, like page-rename
// does for single files.
function editor_action_page_move_folder(array $payload, string $contentDir): void
{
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
    if (!empty($result['unchanged'])) { editor_json_response($result); }
    $updatedMenus = editor_update_menu_path_prefix($contentDir, $result['from'], $result['to']);

    editor_log('Moved page folder ' . $result['from'] . ' to ' . $result['to']);
    if (!empty($updatedMenus)) {
        editor_log('Updated menu references in: ' . implode(', ', $updatedMenus));
    }
    editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedMenus' => $updatedMenus]);
}

// Rename a page folder in place. Menu references to every page inside are
// rewritten to the new folder, like page-move-folder does for moves.
function editor_action_page_rename_folder(array $payload, string $contentDir): void
{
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
    if (!empty($result['unchanged'])) { editor_json_response($result); }
    $updatedMenus = editor_update_menu_path_prefix($contentDir, $result['from'], $result['to']);

    editor_log('Renamed page folder ' . $result['from'] . ' to ' . $result['to']);
    if (!empty($updatedMenus)) {
        editor_log('Updated menu references in: ' . implode(', ', $updatedMenus));
    }
    editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedMenus' => $updatedMenus]);
}

// Handle preview requests.
function editor_action_preview(array $payload, string $contentDir): void
{
    render_preview($payload);
    return;
}

// Create a new .md file with optional initial content
function editor_action_create(array $payload, string $contentDir): void
{
    editor_json_response(create_file($payload, $contentDir));
}

// Check if a file can be deleted (dry run of the same blockers delete uses)
function editor_action_delete_check(array $payload, string $contentDir): void
{
    $path = (string) ($payload['path'] ?? '');
    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400, 'checking delete for ' . $path);
        return;
    }
    $blocker = editor_page_delete_blocker($resolved);
    if ($blocker !== null) {
        editor_error_response($blocker, 400, 'checking delete for ' . $resolved['relative']);
        return;
    }
    editor_json_response(['ok' => true]);
}

// Delete a .md file after checking it is not referenced in any menu
function editor_action_delete(array $payload, string $contentDir): void
{
    editor_json_response(delete_file($payload, $contentDir));
}

// Handle list requests.
function editor_action_list(array $payload, string $contentDir): void
{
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
        if (strpos($abs, '/.') !== false || \LiteMD\Content::isPluginDataPath(substr($abs, strlen($contentDir) + 1))) continue;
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
}

// Retrieve a single markdown file's content by its relative path
function editor_action_get(array $payload, string $contentDir): void
{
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
}

return [
    'POST save' => ['handler' => 'editor_action_save', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-move' => ['handler' => 'editor_action_page_move', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-rename' => ['handler' => 'editor_action_page_rename', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-duplicate' => ['handler' => 'editor_action_page_duplicate', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-create-folder' => ['handler' => 'editor_action_page_create_folder', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-folder-delete-check' => ['handler' => 'editor_action_page_folder_delete_check', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-delete-folder' => ['handler' => 'editor_action_page_delete_folder', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-move-folder' => ['handler' => 'editor_action_page_move_folder', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST page-rename-folder' => ['handler' => 'editor_action_page_rename_folder', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST preview' => ['csrf' => false, 'handler' => 'editor_action_preview', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST create' => ['handler' => 'editor_action_create', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST delete-check' => ['csrf' => false, 'handler' => 'editor_action_delete_check', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST delete' => ['handler' => 'editor_action_delete', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET list' => ['handler' => 'editor_action_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET get' => ['handler' => 'editor_action_get', 'roles' => ['editor', 'admin', 'superadmin']],
];
