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
        $targetDir = dirname($target);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            $ok = false;
            continue;
        }
        $tmpPath = $targetDir . '/.' . basename($target) . '.tmp-' . unique_token(8);
        if (!copy($stagingDir . '/' . $relative, $tmpPath) || !rename($tmpPath, $target)) {
            @unlink($tmpPath);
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

    // Remove emptied directories, walking up until a non-empty parent
    foreach (array_keys($dirsToCheck) as $dir) {
        while ($dir !== $publicDir && is_dir($dir) && count(scandir($dir) ?: ['.', '..']) === 2) {
            if (!rmdir($dir)) {
                break;
            }
            $dir = dirname($dir);
        }
    }

    return $ok;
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
