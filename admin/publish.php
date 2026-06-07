<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/Content.php';

// ----------------------------------------------------------------------------
// Publish system: copies the staging tree (content/staging/) to the public
// tree (content/public/) as a whole-site snapshot, and records each publish
// as a manifest in content/.history/publishes/<id>.json referencing file
// contents by blob hash (shared with the version store in history.php).
//
// Every step is idempotent: blobs are content-addressed (re-storing is a
// no-op), the manifest is written atomically, and the sync compares actual
// public-tree state against staging — so a crashed publish is fixed by
// simply running publish again.
// ----------------------------------------------------------------------------

// ----------------------------------------------------------------------------
// Return the directory holding publish manifests.
// ----------------------------------------------------------------------------
function publish_manifests_dir(): string
{
    return history_dir() . '/publishes';
}

// ----------------------------------------------------------------------------
// Scan the staging tree and return [relative path => sha1] for every file.
// Dotted files and folders are skipped (there should be none — staging holds
// only site files — but .DS_Store and editor temp files can appear).
// ----------------------------------------------------------------------------
function publish_scan_staging(): array
{
    $stagingDir = \LiteMD\Content::stagingDir();
    $files = [];
    if (!is_dir($stagingDir)) {
        return $files;
    }

    $prefixLength = strlen(rtrim($stagingDir, '/')) + 1;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stagingDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = substr(normalize_slashes($file->getPathname()), $prefixLength);
        if (!is_string($relative) || $relative === '' || strpos('/' . $relative, '/.') !== false) {
            continue;
        }
        $hash = sha1_file($file->getPathname());
        if ($hash !== false) {
            $files[$relative] = $hash;
        }
    }

    ksort($files, SORT_NATURAL | SORT_FLAG_CASE);
    return $files;
}

// ----------------------------------------------------------------------------
// List all publish manifests, oldest first. Each is the decoded JSON array;
// unreadable or malformed manifests are skipped.
// ----------------------------------------------------------------------------
function publish_list_manifests(): array
{
    $dir = publish_manifests_dir();
    if (!is_dir($dir)) {
        return [];
    }
    $files = glob($dir . '/*.json') ?: [];
    sort($files, SORT_NATURAL);

    $manifests = [];
    foreach ($files as $file) {
        $raw = file_get_contents($file);
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (is_array($data) && isset($data['files'])) {
            $manifests[] = $data;
        }
    }
    return $manifests;
}

// ----------------------------------------------------------------------------
// Return the most recent publish manifest, or null if nothing was published yet.
// ----------------------------------------------------------------------------
function publish_last_manifest(): ?array
{
    $manifests = publish_list_manifests();
    return empty($manifests) ? null : end($manifests);
}

// ----------------------------------------------------------------------------
// Collect every blob hash referenced by any publish manifest. Used by
// history_prune() so published versions are never garbage-collected.
// ----------------------------------------------------------------------------
function publish_referenced_hashes(): array
{
    $hashes = [];
    foreach (publish_list_manifests() as $manifest) {
        foreach (($manifest['files'] ?? []) as $hash) {
            $hashes[$hash] = true;
        }
    }
    return array_keys($hashes);
}

// ----------------------------------------------------------------------------
// Check whether a single staging file's current content is what the last
// publish put live — the cheap per-file complement to publish_changes(),
// which hashes the whole staging tree. Exact but cheap: a missing manifest
// entry, missing public copy, or size mismatch means unpublished; an mtime at
// or before the public copy's means untouched since the publish snapshot
// (every editor write bumps the staging mtime past the publish-time copy).
// Only a file touched after the publish with an unchanged size needs an
// actual hash comparison — so large media files are normally never hashed.
// $publishedFiles is the last manifest's path => hash map, loaded once by
// the caller.
// ----------------------------------------------------------------------------
function file_is_published(string $absolute, string $relative, array $publishedFiles): bool
{
    $manifestHash = $publishedFiles[$relative] ?? null;
    if ($manifestHash === null) {
        return false;
    }
    $publicFile = \LiteMD\Content::publicDir() . '/' . $relative;
    if (!is_file($publicFile)) {
        return false;
    }
    if (filesize($absolute) !== filesize($publicFile)) {
        return false;
    }
    if ((filemtime($absolute) ?: 0) <= (filemtime($publicFile) ?: 0)) {
        return true;
    }
    return sha1_file($absolute) === $manifestHash;
}

// ----------------------------------------------------------------------------
// Compute added/modified/deleted lists between the last manifest's files and
// a fresh staging scan. Returns ['added' => [], 'modified' => [], 'deleted' => []].
// ----------------------------------------------------------------------------
function publish_changes(array $staged, ?array $lastManifest): array
{
    $previous = $lastManifest['files'] ?? [];
    $changes = ['added' => [], 'modified' => [], 'deleted' => []];

    foreach ($staged as $path => $hash) {
        if (!isset($previous[$path])) {
            $changes['added'][] = $path;
        } elseif ($previous[$path] !== $hash) {
            $changes['modified'][] = $path;
        }
    }
    foreach ($previous as $path => $hash) {
        if (!isset($staged[$path])) {
            $changes['deleted'][] = $path;
        }
    }

    return $changes;
}

// ----------------------------------------------------------------------------
// Sync the public tree to match the staging scan exactly: copy files whose
// content differs (or are missing), delete public files no longer in staging,
// and remove directories left empty. State-based rather than diff-based, so
// it always converges regardless of what a previous (possibly crashed) sync
// left behind. Returns false if any file operation failed.
// ----------------------------------------------------------------------------
function publish_sync_public(array $staged): bool
{
    $stagingDir = rtrim(\LiteMD\Content::stagingDir(), '/');
    $publicDir = rtrim(\LiteMD\Content::publicDir(), '/');
    $ok = true;

    if (!is_dir($publicDir) && !mkdir($publicDir, 0775, true) && !is_dir($publicDir)) {
        return false;
    }

    // Copy new and changed files (tmp + rename so the live site never sees a
    // partially-copied file)
    foreach ($staged as $relative => $hash) {
        $target = $publicDir . '/' . $relative;
        if (is_file($target) && sha1_file($target) === $hash) {
            continue;
        }
        if (!publish_install_file($stagingDir . '/' . $relative, $target)) {
            $ok = false;
        }
    }

    // Delete public files that are no longer in staging, collecting their
    // directories so emptied ones can be removed afterwards
    $prefixLength = strlen($publicDir) + 1;
    $dirsToCheck = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($publicDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $absolute = normalize_slashes($item->getPathname());
        $relative = substr($absolute, $prefixLength);
        if (!is_string($relative) || $relative === '') {
            continue;
        }
        if ($item->isFile() && !isset($staged[$relative]) && strpos('/' . $relative, '/.') === false) {
            if (!unlink($absolute)) {
                $ok = false;
            }
            $dirsToCheck[dirname($absolute)] = true;
        }
    }

    publish_remove_empty_dirs($publicDir, array_keys($dirsToCheck));

    return $ok;
}

// ----------------------------------------------------------------------------
// Install a file at a target path: create parent directories, copy to a temp
// name, and rename into place so readers never see a partial file. Shared by
// the public sync (copying from staging) and rollback (copying from the blob
// store).
// ----------------------------------------------------------------------------
function publish_install_file(string $sourceAbs, string $targetAbs): bool
{
    $targetDir = dirname($targetAbs);
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
        return false;
    }
    $tmpPath = $targetDir . '/.' . basename($targetAbs) . '.tmp-' . unique_token(8);
    if (!copy($sourceAbs, $tmpPath) || !rename($tmpPath, $targetAbs)) {
        @unlink($tmpPath);
        return false;
    }
    return true;
}

// ----------------------------------------------------------------------------
// Remove directories left empty after deletions, walking each one up until a
// non-empty parent or the base directory. Shared by the public sync and rollback.
// ----------------------------------------------------------------------------
function publish_remove_empty_dirs(string $baseDir, array $dirs): void
{
    foreach ($dirs as $dir) {
        while ($dir !== $baseDir && is_dir($dir) && count(scandir($dir) ?: ['.', '..']) === 2) {
            if (!rmdir($dir)) {
                break;
            }
            $dir = dirname($dir);
        }
    }
}

// ----------------------------------------------------------------------------
// Look up a single publish manifest by id. The id is validated against the
// timestamp format publish_run() generates, so it can never traverse paths.
// ----------------------------------------------------------------------------
function publish_get_manifest(string $id): ?array
{
    if (preg_match('/^\d{8}-\d{6}(-\d+)?$/', $id) !== 1) {
        return null;
    }
    $file = publish_manifests_dir() . '/' . $id . '.json';
    if (!is_file($file)) {
        return null;
    }
    $raw = file_get_contents($file);
    $data = $raw !== false ? json_decode($raw, true) : null;
    return (is_array($data) && isset($data['files'])) ? $data : null;
}

// ----------------------------------------------------------------------------
// Return the manifest published immediately before the given one, or null if
// it was the first publish. Used to diff a publish against its predecessor.
// ----------------------------------------------------------------------------
function publish_previous_manifest(string $id): ?array
{
    $previous = null;
    foreach (publish_list_manifests() as $manifest) {
        if (($manifest['id'] ?? '') === $id) {
            return $previous;
        }
        $previous = $manifest;
    }
    return null;
}

// ----------------------------------------------------------------------------
// Line-based diff between two text versions (null = file absent on that
// side). Returns rows of ['t' => 'ctx'|'add'|'del', 's' => line]. Uses an
// LCS table on the changed middle (common prefix/suffix trimmed first);
// falls back to whole-block del/add when the middle is too large for the
// O(n*m) table to be reasonable.
// ----------------------------------------------------------------------------
function publish_text_diff(?string $old, ?string $new): array
{
    $a = $old === null ? [] : explode("\n", $old);
    $b = $new === null ? [] : explode("\n", $new);

    // Trim the common prefix and suffix so the LCS table only covers the
    // actually-changed middle section
    $start = 0;
    $maxStart = min(count($a), count($b));
    while ($start < $maxStart && $a[$start] === $b[$start]) {
        $start++;
    }
    $endA = count($a);
    $endB = count($b);
    while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
        $endA--;
        $endB--;
    }

    $rows = [];
    for ($i = 0; $i < $start; $i++) {
        $rows[] = ['t' => 'ctx', 's' => $a[$i]];
    }

    $midA = array_slice($a, $start, $endA - $start);
    $midB = array_slice($b, $start, $endB - $start);
    $n = count($midA);
    $m = count($midB);

    if ($n * $m > 250000) {
        // Middle too large for the DP table — coarse but correct fallback
        foreach ($midA as $line) {
            $rows[] = ['t' => 'del', 's' => $line];
        }
        foreach ($midB as $line) {
            $rows[] = ['t' => 'add', 's' => $line];
        }
    } elseif ($n > 0 || $m > 0) {
        // Build the LCS length table, then backtrack to emit diff rows
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $midA[$i] === $midB[$j]
                    ? $lcs[$i + 1][$j + 1] + 1
                    : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($midA[$i] === $midB[$j]) {
                $rows[] = ['t' => 'ctx', 's' => $midA[$i]];
                $i++;
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $rows[] = ['t' => 'del', 's' => $midA[$i]];
                $i++;
            } else {
                $rows[] = ['t' => 'add', 's' => $midB[$j]];
                $j++;
            }
        }
        for (; $i < $n; $i++) {
            $rows[] = ['t' => 'del', 's' => $midA[$i]];
        }
        for (; $j < $m; $j++) {
            $rows[] = ['t' => 'add', 's' => $midB[$j]];
        }
    }

    for ($i = $endA; $i < count($a); $i++) {
        $rows[] = ['t' => 'ctx', 's' => $a[$i]];
    }

    return $rows;
}

// ----------------------------------------------------------------------------
// Restore a published state into the staging tree: overwrite files that
// differ, delete staging files the manifest doesn't contain, and record every
// overwritten or deleted file in the version store first so nothing is lost.
// The public tree is NOT touched — the admin reviews the restored staging in
// the preview and publishes when satisfied. Returns a summary array.
// ----------------------------------------------------------------------------
function publish_rollback(array $manifest): array
{
    $stagingDir = rtrim(\LiteMD\Content::stagingDir(), '/');
    $target = $manifest['files'] ?? [];
    $current = publish_scan_staging();
    $restored = 0;
    $deleted = 0;
    $failed = [];

    // Write files that are missing or differ from the published state
    foreach ($target as $relative => $hash) {
        if (($current[$relative] ?? null) === $hash) {
            continue;
        }
        $blobPath = history_blob_path($hash);
        if (!is_file($blobPath)) {
            $failed[] = $relative;
            continue;
        }
        $absolute = $stagingDir . '/' . $relative;
        // Record the current staging version before overwriting
        if (is_file($absolute) && history_record($absolute, $relative, 'rollback') === null) {
            $failed[] = $relative;
            continue;
        }
        if (!publish_install_file($blobPath, $absolute)) {
            $failed[] = $relative;
            continue;
        }
        $restored++;
    }

    // Delete staging files that did not exist in the published state
    $dirsToCheck = [];
    foreach ($current as $relative => $hash) {
        if (isset($target[$relative])) {
            continue;
        }
        $absolute = $stagingDir . '/' . $relative;
        if (history_record($absolute, $relative, 'delete') === null || !unlink($absolute)) {
            $failed[] = $relative;
            continue;
        }
        $dirsToCheck[dirname($absolute)] = true;
        $deleted++;
    }

    publish_remove_empty_dirs($stagingDir, array_keys($dirsToCheck));

    return [
        'ok'       => empty($failed),
        'restored' => $restored,
        'deleted'  => $deleted,
        'failed'   => $failed,
    ];
}

// ----------------------------------------------------------------------------
// Run a full publish: scan staging, store blobs for new content, write a
// manifest (only when something changed since the last one), and sync the
// public tree. Returns a summary array; 'manifest' is null when there was
// nothing new to record (the sync still runs, repairing public if needed).
// ----------------------------------------------------------------------------
function publish_run(string $message, string $author): array
{
    $staged = publish_scan_staging();
    $stagingDir = rtrim(\LiteMD\Content::stagingDir(), '/');
    $changes = publish_changes($staged, publish_last_manifest());
    $hasChanges = !empty($changes['added']) || !empty($changes['modified']) || !empty($changes['deleted']);

    $manifest = null;
    if ($hasChanges) {
        // Store blobs first — idempotent, so a crash here just means some
        // blobs already exist when publish is re-run
        foreach ($staged as $relative => $hash) {
            if (!history_store_blob_file($stagingDir . '/' . $relative, $hash)) {
                return ['ok' => false, 'error' => 'Could not store version of ' . $relative];
            }
        }

        // Write the manifest atomically. The id is timestamp-based; a counter
        // suffix avoids collisions if two publishes land in the same second.
        $dir = publish_manifests_dir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Could not create publishes directory.'];
        }
        $id = date('Ymd-His');
        $suffix = 1;
        while (is_file($dir . '/' . $id . '.json')) {
            $id = date('Ymd-His') . '-' . (++$suffix);
        }
        $manifest = [
            'id'      => $id,
            'ts'      => time(),
            'author'  => $author,
            'message' => $message,
            'files'   => $staged,
            'changes' => $changes,
        ];
        $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!write_atomic($dir . '/' . $id . '.json', $json)) {
            return ['ok' => false, 'error' => 'Could not write publish manifest.'];
        }
    }

    if (!publish_sync_public($staged)) {
        return ['ok' => false, 'error' => 'Some files could not be copied to the public site. Run publish again.'];
    }

    return [
        'ok'       => true,
        'id'       => $manifest['id'] ?? null,
        'changes'  => $changes,
        'total'    => count($staged),
        'noChanges' => !$hasChanges,
    ];
}
