<?php

declare(strict_types=1);

// List media files and folders, optionally filtering extensions. Files include publish
// state.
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

// Delete a file within a media subdirectory. Validates path safety.
function editor_delete_media_file(string $contentDir, string $subdir, string $path): array
{
    $ctx = 'deleting ' . $subdir . '/' . $path;
    if ($path === '' || strpos($path, '..') !== false) {
        throw new EditorOperationException('Invalid file path.', 400, $ctx);
    }
    $baseDir = $contentDir . '/' . $subdir;
    $fullPath = realpath($baseDir . '/' . ltrim($path, '/'));
    if ($fullPath === false || !is_file($fullPath) || strpos($fullPath, realpath($baseDir)) !== 0) {
        throw new EditorOperationException('File not found.', 404, $ctx);
    }
    $references = editor_check_media_references($contentDir, $subdir, ltrim($path, '/'));
    if ($references !== []) {
        throw new EditorOperationException('File is used in: ' . implode(', ', $references) . '. Remove references first.', 409, $ctx);
    }
    // Record media before deletion for history and trash.
    if (history_record($fullPath, $subdir . '/' . ltrim($path, '/'), 'delete') === null) {
        throw new EditorOperationException('Could not record version before deleting.', 500, $ctx);
    }
    if (!unlink($fullPath)) {
        throw new EditorOperationException('Could not delete file.', 500, $ctx);
    }
    editor_log('Deleted ' . $subdir . '/' . $path . ' (kept in history)');
    return ['ok' => true, 'path' => $path];
}

// Move a file within a media subdirectory to a different folder.
function editor_move_media_file(string $contentDir, string $subdir, string $from, string $to): array
{
    $ctx = 'moving ' . $subdir . '/' . $from;
    if ($from === '' || strpos($from, '..') !== false) {
        throw new EditorOperationException('Invalid source path.', 400, $ctx);
    }
    $to = normalize_slashes(trim($to, '/'));
    if ($to !== '' && (strpos($to, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $to))) {
        throw new EditorOperationException('Invalid destination folder.', 400, $ctx);
    }
    $baseDir = $contentDir . '/' . $subdir;
    $srcFull = realpath($baseDir . '/' . ltrim($from, '/'));
    if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($baseDir)) !== 0) {
        throw new EditorOperationException('File not found.', 404, $ctx);
    }
    $destDir = $to !== '' ? $baseDir . '/' . $to : $baseDir;
    if (!is_dir($destDir)) {
        throw new EditorOperationException('Destination folder not found.', 404, $ctx);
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
        throw new EditorOperationException('Could not move file.', 500, $ctx);
    }
    $newRelative = $to !== '' ? $to . '/' . basename($destFull) : basename($destFull);

    // Update references in all .md files that link to the old path
    $updatedPages = editor_update_media_references($contentDir, $subdir, $from, $newRelative);

    editor_log('Moved ' . $subdir . '/' . $from . ' to ' . $subdir . '/' . $newRelative);
    if (!empty($updatedPages)) {
        editor_log('Updated references in: ' . implode(', ', $updatedPages));
    }
    return ['ok' => true, 'from' => $from, 'to' => $newRelative, 'updatedPages' => $updatedPages];
}

// Rename a media file, update Markdown references, and return its path and changed pages.
function editor_rename_media_file(string $contentDir, string $subdir, string $from, string $newName): array
{
    $ctx = 'renaming ' . $subdir . '/' . $from;
    if ($from === '' || strpos($from, '..') !== false) {
        throw new EditorOperationException('Invalid source path.', 400, $ctx);
    }
    $newName = trim($newName);
    if ($newName === '' || strpos($newName, '/') !== false || strpos($newName, '..') !== false) {
        throw new EditorOperationException('Invalid file name.', 400, $ctx);
    }
    if (preg_match('#[^a-zA-Z0-9._-]#', $newName)) {
        throw new EditorOperationException('File name contains invalid characters.', 400, $ctx);
    }

    $baseDir = $contentDir . '/' . $subdir;
    $srcFull = realpath($baseDir . '/' . ltrim($from, '/'));
    if ($srcFull === false || !is_file($srcFull) || strpos($srcFull, realpath($baseDir)) !== 0) {
        throw new EditorOperationException('File not found.', 404, $ctx);
    }

    $dir = dirname($srcFull);
    $destFull = $dir . '/' . $newName;

    // No change — return early
    if ($srcFull === $destFull) {
        return ['ok' => true, 'from' => $from, 'to' => $from, 'updatedPages' => []];
    }

    if (is_file($destFull)) {
        throw new EditorOperationException('A file with that name already exists.', 400, $ctx);
    }

    if (!rename($srcFull, $destFull)) {
        throw new EditorOperationException('Could not rename file.', 500, $ctx);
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
    return ['ok' => true, 'from' => $from, 'to' => $newRelative, 'updatedPages' => $updatedPages];
}

// Rewrite relative and legacy /content/ references to a moved media file. Return changed
// page paths.
function editor_update_media_references(string $contentDir, string $subdir, string $oldRelative, string $newRelative): array
{
    return editor_update_media_reference_paths($contentDir, $subdir, $oldRelative, $newRelative, false);
}

// Return pages that reference a media file, using the same path variants as reference
// updates.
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

    return \LiteMD\Plugin::applyFilters('media_references', $referencingPages, [
        'contentDir' => $contentDir, 'subdir' => $subdir, 'path' => $path,
    ]);
}

// Rewrite references under a moved media folder. Return changed page paths.
function editor_update_media_reference_prefix(string $contentDir, string $subdir, string $oldFolder, string $newFolder): array
{
    return editor_update_media_reference_paths($contentDir, $subdir, $oldFolder, $newFolder, true);
}

// Rewrite core page references, then let plugins update their own data formats.
function editor_update_media_reference_paths(string $contentDir, string $subdir, string $from, string $to, bool $prefix): array
{
    $suffix = $prefix ? '/' : '';
    $oldPath = $subdir . '/' . $from . $suffix;
    $newPath = $subdir . '/' . $to . $suffix;
    $updated = editor_rewrite_page_references($contentDir,
        ['/content/' . $oldPath, $oldPath], ['/content/' . $newPath, $newPath]);
    return \LiteMD\Plugin::applyFilters('media_references_update', $updated, [
        'contentDir' => $contentDir, 'subdir' => $subdir,
        'from' => $from, 'to' => $to, 'prefix' => $prefix,
    ]);
}

// Block media-folder deletion when a contained file is referenced by a page.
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
