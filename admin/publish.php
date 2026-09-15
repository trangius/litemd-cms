<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/Content.php';

// Publish staging files to public and record SHA-1 manifests in
// content/.history/publishes/. Sync checks actual public files so a retry can repair an
// interrupted publish.

// Return the directory holding publish manifests.
function publish_manifests_dir(): string
{
    return \LiteMD\History::manifestsDir();
}

// Map staging file paths to SHA-1 hashes, excluding dotted paths.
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

// Read valid publish manifests oldest first.
function publish_list_manifests(): array
{
    return \LiteMD\History::manifests();
}

// Return the most recent publish manifest, or null if nothing was published yet.
function publish_last_manifest(): ?array
{
    $manifests = publish_list_manifests();
    return empty($manifests) ? null : end($manifests);
}

// Collect manifest hashes so history pruning preserves published versions.
function publish_referenced_hashes(): array
{
    return \LiteMD\History::publishedHashes();
}

// Estimate publish state from the manifest, size, and mtime; hash only newer same-size
// files. Assumes matching-size files no newer than public are unchanged.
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

// Compare staging hashes with the last manifest; return added, modified, and deleted paths.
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

// Copy changed files into public, delete unstaged files except dotted paths, and remove
// empty parents. Return false on copy/delete failure.
function publish_sync_public(array $staged): bool
{
    $stagingDir = rtrim(\LiteMD\Content::stagingDir(), '/');
    $publicDir = rtrim(\LiteMD\Content::publicDir(), '/');
    $ok = true;

    if (!is_dir($publicDir) && !mkdir($publicDir, 0775, true) && !is_dir($publicDir)) {
        return false;
    }

    // Copy changed files through temporary files and rename.
    foreach ($staged as $relative => $hash) {
        $target = $publicDir . '/' . $relative;
        if (is_file($target) && sha1_file($target) === $hash) {
            continue;
        }
        if (!publish_install_file($stagingDir . '/' . $relative, $target)) {
            $ok = false;
        }
    }

    // Delete unstaged public files and collect their parent directories for cleanup.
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

// Create parent directories and copy through a temporary file, then rename into place.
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

// Remove empty parent directories up to the base directory.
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

// Load a manifest by its validated timestamp-based ID, or return null.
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

// Return the preceding publish manifest, or null.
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

// Diff text lines (null means absent) into {t: ctx|add|del, s: line} rows. Trim matching
// ends; use whole-block deletion/addition when the middle table would exceed 250,000 cells.
function publish_text_diff(?string $old, ?string $new): array
{
    $a = $old === null ? [] : explode("\n", $old);
    $b = $new === null ? [] : explode("\n", $new);

    // Trim matching ends before building the diff table.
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

// Restore a publish into staging, recording overwritten/deleted files first. Return
// restored/deleted counts and failures.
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

// Store staging blobs, write a manifest for new changes, and sync public. Return a summary;
// id is null when no new manifest was needed.
function publish_run(string $message, string $author): array
{
    $staged = publish_scan_staging();
    $stagingDir = rtrim(\LiteMD\Content::stagingDir(), '/');
    $changes = publish_changes($staged, publish_last_manifest());
    $hasChanges = !empty($changes['added']) || !empty($changes['modified']) || !empty($changes['deleted']);

    $manifest = null;
    if ($hasChanges) {
        // Reuse stored blobs when retrying an interrupted publish.
        foreach ($staged as $relative => $hash) {
            if (!history_store_blob_file($stagingDir . '/' . $relative, $hash)) {
                return ['ok' => false, 'error' => 'Could not store version of ' . $relative];
            }
        }

        // Write the manifest atomically; add a suffix if the timestamp ID already exists.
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
