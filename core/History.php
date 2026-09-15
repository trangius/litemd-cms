<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/Content.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/ConfigLoader.php';

// Content-addressed versions and publication references, shared by plugins and admin.
final class History
{
    // ----------------------------------------------------------------------------
    // Return the absolute path to the version store directory (content/.history).
    // ----------------------------------------------------------------------------
    public static function directory(): string
    {
        return \LiteMD\Content::historyDir();
    }

    // ----------------------------------------------------------------------------
    // Return the absolute path to a blob file for the given sha1 hash.
    // ----------------------------------------------------------------------------
    public static function blobPath(string $hash): string
    {
        return self::directory() . '/objects/' . $hash;
    }

    // ----------------------------------------------------------------------------
    // Return the absolute path to the saves journal file.
    // ----------------------------------------------------------------------------
    public static function journalPath(): string
    {
        return self::directory() . '/saves.log';
    }

    // ----------------------------------------------------------------------------
    // Validate that a string looks like a sha1 hash (40 lowercase hex chars).
    // Used by API endpoints before touching the filesystem with a client value.
    // ----------------------------------------------------------------------------
    public static function isValidHash(string $hash): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $hash) === 1;
    }

    // ----------------------------------------------------------------------------
    // Ensure the objects directory exists. Returns false if it cannot be created.
    // ----------------------------------------------------------------------------
    public static function ensureObjectsDir(): bool
    {
        $objectsDir = self::directory() . '/objects';
        return is_dir($objectsDir) || (mkdir($objectsDir, 0775, true) || is_dir($objectsDir));
    }

    // ----------------------------------------------------------------------------
    // Store content as a blob in the object store. Content is addressed by its
    // sha1, so storing the same content twice is a no-op (free deduplication).
    // Returns the hash on success, or null on write failure.
    // ----------------------------------------------------------------------------
    public static function storeBlob(string $content): ?string
    {
        $hash = sha1($content);
        $blobPath = self::blobPath($hash);

        if (is_file($blobPath)) {
            return $hash;
        }
        if (!self::ensureObjectsDir()) {
            return null;
        }
        if (!Storage::writeAtomic($blobPath, $content)) {
            return null;
        }

        return $hash;
    }

    // ----------------------------------------------------------------------------
    // Store a file as a blob without loading it into memory (used by publish for
    // media files). The hash must be the file's sha1 (sha1_file), computed by the
    // caller so a scan that already hashed the file doesn't hash it twice.
    // Copies to a temp name and renames so a crash never leaves a partial blob.
    // Returns true if the blob exists when done.
    // ----------------------------------------------------------------------------
    public static function storeBlobFile(string $absolutePath, string $hash): bool
    {
        $blobPath = self::blobPath($hash);
        if (is_file($blobPath)) {
            return true;
        }
        if (!self::ensureObjectsDir()) {
            return false;
        }

        $tmpPath = $blobPath . '.tmp-' . Storage::uniqueToken(8);
        if (!copy($absolutePath, $tmpPath)) {
            return false;
        }
        if (!rename($tmpPath, $blobPath)) {
            @unlink($tmpPath);
            return false;
        }

        return true;
    }

    // ----------------------------------------------------------------------------
    // Read a blob's content by hash. Returns null if the hash is malformed,
    // the blob is missing, or the read fails.
    // ----------------------------------------------------------------------------
    public static function getBlob(string $hash): ?string
    {
        if (!self::isValidHash($hash)) {
            return null;
        }
        $blobPath = self::blobPath($hash);
        if (!is_file($blobPath)) {
            return null;
        }
        $content = file_get_contents($blobPath);
        return $content === false ? null : $content;
    }

    // ----------------------------------------------------------------------------
    // Read journal entries, oldest first. Each entry is an associative array:
    // ['ts' => int, 'event' => 'save'|'delete', 'path' => string, 'hash' => string,
    // 'size' => int]. Pass a relative path to get only that file's entries.
    // Malformed lines are skipped.
    // ----------------------------------------------------------------------------
    public static function journalEntries(?string $relativePath = null): array
    {
        $journalPath = self::journalPath();
        if (!is_file($journalPath)) {
            return [];
        }

        $lines = file($journalPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        // Decode each line, keeping only well-formed entries (and only the
        // requested path's entries when a filter is given)
        $entries = [];
        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || !isset($entry['path'], $entry['hash'])) {
                continue;
            }
            if ($relativePath !== null && $entry['path'] !== $relativePath) {
                continue;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    // ----------------------------------------------------------------------------
    // Record a file's current content in the version store before it is changed
    // or deleted: store the content as a blob and append a journal entry. Prunes
    // old versions beyond the max_backups config limit. Returns the blob hash on
    // success, or null on failure.
    // ----------------------------------------------------------------------------
    public static function record(string $absolutePath, string $relativePath, string $event = 'save'): ?string
    {
        $content = file_get_contents($absolutePath);
        if ($content === false) {
            return null;
        }

        $hash = self::storeBlob($content);
        if ($hash === null) {
            return null;
        }

        // Append one JSON line to the journal
        $entry = json_encode([
            'ts'    => time(),
            'event' => $event,
            'path'  => $relativePath,
            'hash'  => $hash,
            'size'  => strlen($content),
        ], JSON_UNESCAPED_SLASHES);
        if (file_put_contents(self::journalPath(), $entry . "\n", FILE_APPEND | LOCK_EX) === false) {
            return null;
        }

        self::prune($relativePath);

        return $hash;
    }

    // ----------------------------------------------------------------------------
    // Enforce the per-file version limit (max_backups config, -1 = unlimited):
    // drop the oldest journal entries for the given path beyond the limit, then
    // delete any blobs no longer referenced by the remaining journal or by any
    // publish manifest — a published version must never be pruned away.
    // ----------------------------------------------------------------------------
    public static function prune(string $relativePath): void
    {
        $maxVersions = (int) \LiteMD\ConfigLoader::get('max_backups', -1);
        if ($maxVersions < 0) {
            return;
        }

        $entries = self::journalEntries();

        // Count this path's entries; nothing to do when within the limit
        $pathCount = 0;
        foreach ($entries as $entry) {
            if ($entry['path'] === $relativePath) {
                $pathCount++;
            }
        }
        if ($pathCount <= $maxVersions) {
            return;
        }

        // Walk oldest-first, dropping this path's entries until within the limit
        $toDrop = $pathCount - $maxVersions;
        $kept = [];
        $droppedHashes = [];
        foreach ($entries as $entry) {
            if ($toDrop > 0 && $entry['path'] === $relativePath) {
                $droppedHashes[] = $entry['hash'];
                $toDrop--;
                continue;
            }
            $kept[] = $entry;
        }

        // Rewrite the journal with only the kept entries
        $lines = '';
        foreach ($kept as $entry) {
            $lines .= json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n";
        }
        if (!Storage::writeAtomic(self::journalPath(), $lines)) {
            return;
        }

        // Delete dropped blobs unless still referenced — by another journal entry
        // (the same content can be shared thanks to content addressing) or by a
        // publish manifest (published versions are permanent).
        $referenced = [];
        foreach ($kept as $entry) {
            $referenced[$entry['hash']] = true;
        }
        foreach (self::publishedHashes() as $hash) {
            $referenced[$hash] = true;
        }
        foreach ($droppedHashes as $hash) {
            if (!isset($referenced[$hash])) {
                @unlink(self::blobPath($hash));
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Return the directory holding publish manifests.
    // ----------------------------------------------------------------------------
    public static function manifestsDir(): string
    {
        return self::directory() . '/publishes';
    }

    // ----------------------------------------------------------------------------
    // List all publish manifests, oldest first. Each is the decoded JSON array;
    // unreadable or malformed manifests are skipped.
    // ----------------------------------------------------------------------------
    public static function manifests(): array
    {
        $dir = self::manifestsDir();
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
    // Collect every blob hash referenced by any publish manifest. Used by
    // self::prune() so published versions are never garbage-collected.
    // ----------------------------------------------------------------------------
    public static function publishedHashes(): array
    {
        $hashes = [];
        foreach (self::manifests() as $manifest) {
            foreach (($manifest['files'] ?? []) as $hash) {
                $hashes[$hash] = true;
            }
        }
        return array_keys($hashes);
    }
}
