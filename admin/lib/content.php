<?php

declare(strict_types=1);

// Return the project root.
function editor_project_root(): string
{
    return dirname(__DIR__, 2);
}

// Create and resolve content/staging/. Throw if unavailable.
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

// Write a temporary file, then rename it into place.
function write_atomic(string $absolutePath, string $content): bool
{
    return \LiteMD\Storage::writeAtomic($absolutePath, $content);
}

// Generate a random hex filename suffix; fall back to a hash of uniqid().
function unique_token(int $bytes = 8): string
{
    return \LiteMD\Storage::uniqueToken($bytes);
}

// Validate a relative .md path; reject traversal and unsafe characters.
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

    if (strpos($normalized, '..') !== false || \LiteMD\Content::isPluginDataPath($normalized)) {
        return null;
    }

    if (preg_match('#^[A-Za-z0-9._/-]+$#', $normalized) !== 1) {
        return null;
    }

    return $normalized;
}

// ----------------------------------------------------------------------------
// Validate a content-relative path for restoring a deleted file (any extension the
// journal recorded). Reject traversal, unsafe characters, dot segments such as
// .htaccess, and the private plugin data tree. Return the path or null.
// ----------------------------------------------------------------------------
function editor_normalize_restore_path(string $path): ?string
{
    if ($path === '' || $path[0] === '/' || strpos($path, '..') !== false) {
        return null;
    }
    if (preg_match('#[^a-zA-Z0-9._/-]#', $path) === 1 || preg_match('#(^|/)\.#', $path) === 1) {
        return null;
    }
    if (\LiteMD\Content::isPluginDataPath($path)) {
        return null;
    }
    return $path;
}

/**
 * Resolve an existing .md file within the content directory, or return null.
 *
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

    // Reject paths that resolve outside the content directory.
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

/**
 * List sorted relative .md paths, excluding dotted paths and plugin data.
 *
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

        // Check relative paths so dotted installation folders remain usable.
        if (strpos('/' . $relative, '/.') !== false || \LiteMD\Content::isPluginDataPath($relative)) {
            continue;
        }

        $files[] = $relative;
    }

    sort($files, SORT_NATURAL | SORT_FLAG_CASE);

    return $files;
}

// Apply search/replace pairs to Markdown pages, saving changed files. Return their relative
// paths.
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

// Create a folder beneath the selected content or media root.
function editor_create_media_folder(string $contentDir, string $subdir, string $path): array
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'creating folder ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    if ($path === '' || \LiteMD\Content::isPluginDataPath($subdir . '/' . $path) || strpos($path, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $path)) {
        throw new EditorOperationException('Invalid folder name.', 400, $ctx);
    }
    $targetDir = $subdir !== '' ? $contentDir . '/' . $subdir . '/' . $path : $contentDir . '/' . $path;
    if (is_dir($targetDir)) {
        throw new EditorOperationException('Folder already exists.', 400, $ctx);
    }
    if (!mkdir($targetDir, 0775, true)) {
        throw new EditorOperationException('Could not create folder.', 500, $ctx);
    }
    $logLabel = $subdir !== '' ? $subdir . ' folder' : 'page folder';
    editor_log('Created ' . $logLabel . ' ' . $path);
    return ['ok' => true, 'path' => $path];
}

// Resolve a folder beneath the selected content/media root. Reject invalid paths and the
// root itself.
function editor_resolve_folder(string $contentDir, string $subdir, string $path): ?string
{
    $path = normalize_slashes(trim($path, '/'));
    if ($path === '' || \LiteMD\Content::isPluginDataPath($subdir . '/' . $path) || strpos($path, '..') !== false) {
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

// List folder deletion blockers: hidden/unlisted entries and fileBlocker failures.
// visibleExts=null allows all extensions; fileBlocker receives content-relative paths and
// returns an error or null.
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

// Check folder deletion blockers, then record and delete its contents.
function editor_delete_folder(string $contentDir, string $subdir, string $path, ?array $visibleExts, callable $fileBlocker): array
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'deleting folder ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    $absFolder = editor_resolve_folder($contentDir, $subdir, $path);
    if ($absFolder === null) {
        throw new EditorOperationException('Folder not found.', 404, $ctx);
    }

    $blockers = editor_folder_delete_blockers($contentDir, $subdir, $absFolder, $visibleExts, $fileBlocker);
    if (!empty($blockers)) {
        throw new EditorOperationException(editor_folder_blocker_message($blockers), 400, $ctx);
    }

    // Record files before deletion; remove directories from the bottom up.
    $prefixLen = strlen(rtrim($contentDir, '/')) + 1;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absFolder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $absolute = normalize_slashes($item->getPathname());
        if ($item->isDir()) {
            if (!rmdir($absolute)) {
                throw new EditorOperationException('Could not delete folder ' . substr($absolute, $prefixLen) . '.', 500, $ctx);
            }
            continue;
        }
        $relative = substr($absolute, $prefixLen);
        if (history_record($absolute, $relative, 'delete') === null) {
            throw new EditorOperationException('Could not record version of ' . $relative . ' before deleting.', 500, $ctx);
        }
        if (!unlink($absolute)) {
            throw new EditorOperationException('Could not delete ' . $relative . '.', 500, $ctx);
        }
    }
    if (!rmdir($absFolder)) {
        throw new EditorOperationException('Could not delete folder.', 500, $ctx);
    }

    $logLabel = $subdir !== '' ? $subdir . ' folder' : 'page folder';
    editor_log('Deleted ' . $logLabel . ' ' . $path . ' (files kept in history)');
    return ['ok' => true, 'path' => $path];
}

// Show the first three blockers and a count of the rest.
function editor_folder_blocker_message(array $blockers): string
{
    return 'Cannot delete folder: ' . implode('; ', array_slice($blockers, 0, 3))
        . (count($blockers) > 3 ? '; and ' . (count($blockers) - 3) . ' more' : '') . '.';
}

// Check whether a folder can be deleted; throw on blockers.
function editor_folder_delete_check(string $contentDir, string $subdir, string $path, ?array $visibleExts, callable $fileBlocker): array
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'checking folder delete for ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    $absFolder = editor_resolve_folder($contentDir, $subdir, $path);
    if ($absFolder === null) {
        throw new EditorOperationException('Folder not found.', 404, $ctx);
    }
    $blockers = editor_folder_delete_blockers($contentDir, $subdir, $absFolder, $visibleExts, $fileBlocker);
    if (!empty($blockers)) {
        throw new EditorOperationException(editor_folder_blocker_message($blockers), 400, $ctx);
    }
    return ['ok' => true];
}

// Move a folder, numbering name collisions. Reject moves into itself or descendants. Return
// old/new base-relative paths for reference updates; moving to its current parent is a
// no-op.
function editor_move_folder(string $contentDir, string $subdir, string $from, string $to): array
{
    $from = normalize_slashes(trim($from, '/'));
    $to = normalize_slashes(trim($to, '/'));
    $ctx = 'moving folder ' . ($subdir !== '' ? $subdir . '/' : '') . $from;

    if ($to !== '' && (\LiteMD\Content::isPluginDataPath($to) || strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $to))) {
        throw new EditorOperationException('Invalid destination folder.', 400, $ctx);
    }
    $srcAbs = editor_resolve_folder($contentDir, $subdir, $from);
    if ($srcAbs === null) {
        throw new EditorOperationException('Folder not found.', 404, $ctx);
    }
    if ($to === $from || strpos($to . '/', $from . '/') === 0) {
        throw new EditorOperationException('Cannot move a folder into itself.', 400, $ctx);
    }
    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $destDir = $to !== '' ? $baseDir . '/' . $to : $baseDir;
    if (!is_dir($destDir)) {
        throw new EditorOperationException('Destination folder not found.', 404, $ctx);
    }

    // Dropping a folder onto the folder it already lives in is a no-op
    $parent = strpos($from, '/') !== false ? substr($from, 0, strrpos($from, '/')) : '';
    if ($parent === $to) {
        return ['ok' => true, 'from' => $from, 'to' => $from, 'unchanged' => true];
    }

    $name = basename($from);
    $target = $destDir . '/' . $name;
    $counter = 1;
    while (file_exists($target)) {
        $target = $destDir . '/' . $name . '-' . $counter;
        $counter++;
    }
    if (!rename($srcAbs, $target)) {
        throw new EditorOperationException('Could not move folder.', 500, $ctx);
    }

    return [
        'from' => $from,
        'to'   => ($to !== '' ? $to . '/' : '') . basename($target),
    ];
}

// Rename a folder in place and return old/new base-relative paths. Allow case-only renames;
// reject other name collisions.
function editor_rename_folder(string $contentDir, string $subdir, string $from, string $newName): array
{
    $from = normalize_slashes(trim($from, '/'));
    $ctx = 'renaming folder ' . ($subdir !== '' ? $subdir . '/' : '') . $from;

    // Require a safe single-segment folder name.
    $newName = trim($newName);
    if ($newName === '' || \LiteMD\Content::isPluginDataPath($newName) || strpos($newName, '/') !== false || strpos($newName, '..') !== false
        || preg_match('#[^a-zA-Z0-9_-]#', $newName)) {
        throw new EditorOperationException('Invalid folder name.', 400, $ctx);
    }

    $srcAbs = editor_resolve_folder($contentDir, $subdir, $from);
    if ($srcAbs === null) {
        throw new EditorOperationException('Folder not found.', 404, $ctx);
    }

    // Keep the same parent; swap only the leaf name
    $parent = strpos($from, '/') !== false ? substr($from, 0, strrpos($from, '/')) : '';
    $newRelative = ($parent !== '' ? $parent . '/' : '') . $newName;

    // Renaming to the same name is a no-op
    if ($newRelative === $from) {
        return ['ok' => true, 'from' => $from, 'to' => $from, 'unchanged' => true];
    }

    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $destAbs = $baseDir . '/' . $newRelative;
    // Allow case-only renames when both paths resolve to the same folder.
    if (file_exists($destAbs) && normalize_slashes((string) realpath($destAbs)) !== $srcAbs) {
        throw new EditorOperationException('A folder with that name already exists.', 400, $ctx);
    }
    if (!rename($srcAbs, $destAbs)) {
        throw new EditorOperationException('Could not rename folder.', 500, $ctx);
    }

    return ['from' => $from, 'to' => $newRelative];
}

// Copy beside the source as <name>-copy.<ext>, numbering collisions. Return source/new
// paths relative to the selected root. Links are copied unchanged; no history entry is
// added.
function editor_duplicate_file(string $contentDir, string $subdir, string $path): array
{
    $ctx = 'duplicating ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    if ($path === '' || \LiteMD\Content::isPluginDataPath($subdir . '/' . $path) || strpos($path, '..') !== false) {
        throw new EditorOperationException('Invalid file path.', 400, $ctx);
    }
    $baseDir = $subdir !== '' ? $contentDir . '/' . $subdir : $contentDir;
    $srcFull = realpath($baseDir . '/' . ltrim($path, '/'));
    if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($baseDir)) !== 0) {
        throw new EditorOperationException('File not found.', 404, $ctx);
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
        throw new EditorOperationException('Could not duplicate file.', 500, $ctx);
    }

    // Build the new path relative to the subdir base (same folder as the source)
    $relDir = normalize_slashes(dirname($path));
    $newRelative = ($relDir === '.' || $relDir === '')
        ? basename($destFull)
        : ltrim($relDir, '/') . '/' . basename($destFull);

    return ['from' => $path, 'to' => $newRelative];
}

// Detect dotfiles, hidden directories, and non-Markdown files omitted by the page browser.
// Ignore visible directories; return false if unreadable.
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
        // Count hidden entries because they prevent rmdir.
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

/**
 * Validate and save Markdown with conflict checking, version history, and an atomic write.
 *
 * @param array<string, mixed> $payload
 */
function save_file(array $payload, string $contentDir): array
{
    // Resolve and validate the target file path
    $path = (string) ($payload['path'] ?? '');
    $content = isset($payload['content']) ? (string) $payload['content'] : '';

    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        throw new EditorOperationException('Invalid markdown path.', 400, 'saving ' . $path);
    }

    $absolutePath = $resolved['absolute'];
    $relativePath = $resolved['relative'];

    // Read existing content and skip save if unchanged
    $existing = file_get_contents($absolutePath);
    if ($existing === false) {
        throw new EditorOperationException('Could not read existing file before save.', 500, 'saving ' . $relativePath);
    }

    if ($existing === $content) {
        return [
            'ok' => true,
            'path' => $relativePath,
            'updatedAt' => date(DATE_ATOM, filemtime($absolutePath) ?: time()),
            'contentHash' => sha1($content),
            'unchanged' => true,
        ];
    }

    // Compare baseHash with the stored content. Return 409 with content and diff on a
    // mismatch. An empty baseHash skips this check.
    $baseHash = isset($payload['baseHash']) ? (string) $payload['baseHash'] : '';
    if ($baseHash !== '' && sha1($existing) !== $baseHash) {
        return [
            'ok' => false,
            'conflict' => true,
            'error' => 'The page changed on the server since you opened it.',
            'serverContent' => $existing,
            'serverHash' => sha1($existing),
            // del = lines only on the server, add = lines in the editor's version
            'diff' => publish_text_diff($existing, $content),
        ];
    }

    // Record the previous version in the store, then atomically write the new content
    if (history_record($absolutePath, $relativePath) === null) {
        throw new EditorOperationException('Could not record previous version before saving.', 500, 'saving ' . $relativePath);
    }

    if (!write_atomic($absolutePath, $content)) {
        throw new EditorOperationException('Could not write file.', 500, 'saving ' . $relativePath);
    }

    editor_log('Saved ' . $relativePath);
    return [
        'ok' => true,
        'path' => $relativePath,
        'updatedAt' => date(DATE_ATOM, filemtime($absolutePath) ?: time()),
        'contentHash' => sha1($content),
    ];
}

/**
 * Create a new .md file atomically; reject invalid or existing paths.
 *
 * @param array<string, mixed> $payload
 */
function create_file(array $payload, string $contentDir): array
{
    $path = (string) ($payload['path'] ?? '');
    $relative = editor_normalize_relative_md_path($path);
    if ($relative === null) {
        throw new EditorOperationException('Invalid file path. Use only letters, numbers, hyphens, and slashes, ending in .md', 400, 'creating ' . $path);
    }

    $absolutePath = rtrim($contentDir, '/') . '/' . $relative;

    // Prevent overwriting an existing file
    if (is_file($absolutePath)) {
        throw new EditorOperationException('A file with that name already exists.', 400, 'creating ' . $relative);
    }

    // Create parent directories if needed
    $dir = dirname($absolutePath);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new EditorOperationException('Could not create directory.', 500, 'creating ' . $relative);
    }

    // Build default content from _newpage.md, substituting a filename-derived title.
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
        throw new EditorOperationException('Could not create file.', 500, 'creating ' . $relative);
    }

    editor_log('Created ' . $relative);
    return [
        'ok' => true,
        'path' => $relative,
    ];
}

/**
 * Block deletion of system pages, the homepage, menu-linked pages, or an index.md whose
 * folder has other entries.
 *
 * @param array{relative:string,absolute:string} $resolved
 */
function editor_page_delete_blocker(array $resolved): ?string
{
    if (strpos(basename($resolved['relative']), '_') === 0) {
        return 'System files cannot be deleted.';
    }

    if ($resolved['relative'] === 'index.md') {
        return 'Cannot delete the home page (index.md).';
    }

    $menuRef = file_referenced_in_menu($resolved['relative']);
    if ($menuRef !== null) {
        return basename($resolved['relative']) . ' is in the ' . $menuRef . ' menu, so it cannot be deleted. If you really want to delete it, remove it from the menu first.';
    }

    if (basename($resolved['relative']) === 'index.md') {
        $folder = dirname($resolved['absolute']);
        $siblings = array_filter(scandir($folder) ?: [], function ($f) {
            return $f !== '.' && $f !== '..' && $f !== 'index.md';
        });
        if (!empty($siblings)) {
            return 'Cannot delete index.md because the folder still contains other files. Delete or move them first.';
        }
    }

    return null;
}

/**
 * Check deletion blockers, record the page's content, then delete it.
 *
 * @param array<string, mixed> $payload
 */
function delete_file(array $payload, string $contentDir): array
{
    $path = (string) ($payload['path'] ?? '');
    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        throw new EditorOperationException('Invalid markdown path.', 400, 'deleting ' . $path);
    }

    $blocker = editor_page_delete_blocker($resolved);
    if ($blocker !== null) {
        throw new EditorOperationException($blocker, 400, 'deleting ' . $resolved['relative']);
    }

    // Record the page before deletion.
    if (history_record($resolved['absolute'], $resolved['relative'], 'delete') === null) {
        throw new EditorOperationException('Could not record version before deleting.', 500, 'deleting ' . $resolved['relative']);
    }

    if (!unlink($resolved['absolute'])) {
        throw new EditorOperationException('Could not delete file.', 500, 'deleting ' . $resolved['relative']);
    }

    editor_log('Deleted ' . $resolved['relative'] . ' (kept in history)');
    return [
        'ok' => true,
        'path' => $resolved['relative'],
    ];
}

// Block page-folder deletion for system pages or menu references. Input paths are
// content-relative.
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
