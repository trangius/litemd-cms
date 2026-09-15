<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Return the absolute path to the project root directory (two levels up from admin/lib/).
// ----------------------------------------------------------------------------
function editor_project_root(): string
{
    return dirname(__DIR__, 2);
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
// Create a subfolder within a media subdirectory (or directly under content/
// when $subdir is empty, e.g. for page folders).
// ----------------------------------------------------------------------------
function editor_create_media_folder(string $contentDir, string $subdir, string $path): array
{
    $path = normalize_slashes(trim($path, '/'));
    $ctx = 'creating folder ' . ($subdir !== '' ? $subdir . '/' : '') . $path;
    if ($path === '' || strpos($path, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $path)) {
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
// counterpart of the per-file delete-check actions. Returns ok when the
// folder could be deleted, or throws with the blocker message.
// ----------------------------------------------------------------------------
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

// ----------------------------------------------------------------------------
// Move a folder (with everything inside it) into another folder via a single
// directory rename. Validates both ends, refuses to move a folder into itself
// or its own subtree, and auto-numbers on a name collision like file moves.
// Returns the base-relative old and new folder paths; the caller updates
// menu / page references and sends the response. A drop onto the folder's
// current parent returns an unchanged result.
// ----------------------------------------------------------------------------
function editor_move_folder(string $contentDir, string $subdir, string $from, string $to): array
{
    $from = normalize_slashes(trim($from, '/'));
    $to = normalize_slashes(trim($to, '/'));
    $ctx = 'moving folder ' . ($subdir !== '' ? $subdir . '/' : '') . $from;

    if ($to !== '' && (strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $to))) {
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

// ----------------------------------------------------------------------------
// Rename a folder in place: change its leaf name while keeping it under the
// same parent — the folder-level companion of editor_rename_media_file.
// Returns the base-relative old and new folder paths; the caller rewrites menu
// / page references and sends the response. A rename to the same name returns
// an unchanged result. A case-only rename is allowed: a destination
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
    // Block name clashes, but allow a case-only rename where the destination
    // resolves back to the same folder (case-insensitive filesystems).
    if (file_exists($destAbs) && normalize_slashes((string) realpath($destAbs)) !== $srcAbs) {
        throw new EditorOperationException('A folder with that name already exists.', 400, $ctx);
    }
    if (!rename($srcAbs, $destAbs)) {
        throw new EditorOperationException('Could not rename folder.', 500, $ctx);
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
// Save a markdown file: validate CSRF token, resolve the path, record the
// existing file in the version store, then atomically write the new content.
// ----------------------------------------------------------------------------
/**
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

    // Optimistic-concurrency check: the client sends the sha1 of the version it
    // started from. If the file on disk has since changed to something else, this
    // save would silently clobber that change — instead, report a 409 conflict and
    // hand back the current content + a diff so the client can let the user resolve
    // it. An absent/empty baseHash skips the check (back-compat).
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

// ----------------------------------------------------------------------------
// Create a new .md file. Validates the path, ensures it does not already exist,
// and writes initial content (or an empty file) atomically.
// ----------------------------------------------------------------------------
/**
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
        throw new EditorOperationException('Could not create file.', 500, 'creating ' . $relative);
    }

    editor_log('Created ' . $relative);
    return [
        'ok' => true,
        'path' => $relative,
    ];
}

// ----------------------------------------------------------------------------
// Collect the reason a page cannot be deleted, or null when deletion is safe.
// Shared by the delete-check action (dry run) and delete_file() so the
// pre-check and the actual delete can never disagree. The blockers:
//   - Underscore-prefixed files are system files and cannot be deleted
//   - The root index.md is the homepage and the source of site-wide SEO
//     fallbacks (description, og_image), so it must never be deleted
//   - A page referenced in a menu must be removed from the menu first
//   - A folder's index.md can only go when the folder holds nothing else
// ----------------------------------------------------------------------------
/**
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

// ----------------------------------------------------------------------------
// Delete a .md file. Runs the shared delete blockers (system files, homepage,
// menu references, non-empty index.md folders) before removing it. Records
// the file in the version store before deletion.
// ----------------------------------------------------------------------------
/**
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

    // Record the file in the version store before deleting, so it stays recoverable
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
