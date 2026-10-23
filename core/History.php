<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/Content.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/ConfigLoader.php';

// Content-addressed versions and publication references, shared by plugins and admin.
final class History
{
    // Return the absolute path to the version store directory (content/.history).
    public static function directory(): string
    {
        return \LiteMD\Content::historyDir();
    }

    // Return the absolute path to a blob file for the given sha1 hash.
    public static function blobPath(string $hash): string
    {
        return self::directory() . '/objects/' . $hash;
    }

    // Return the absolute path to the saves journal file.
    public static function journalPath(): string
    {
        return self::directory() . '/saves.log';
    }

    // Accept only 40 lowercase hex characters before using a hash in a path.
    public static function isValidHash(string $hash): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $hash) === 1;
    }

    // Ensure the objects directory exists. Returns false if it cannot be created.
    public static function ensureObjectsDir(): bool
    {
        $objectsDir = self::directory() . '/objects';
        return is_dir($objectsDir) || (mkdir($objectsDir, 0775, true) || is_dir($objectsDir));
    }

    // Store content by SHA-1, reusing existing blobs. Return the hash, or null on failure.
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

    // Copy a file to the blob store atomically without loading it into memory. The caller
    // supplies its SHA-1. Return whether the blob exists.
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

    // Read a blob by hash; return null if invalid, missing, or unreadable.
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

    // Read journal entries oldest first, optionally filtered by path; skip malformed lines.
    // Fields: ts, event, path, hash, size.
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

        // Skip malformed entries and filter by path when requested.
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

    // Return the newest journal entry for a path, or null when it was never recorded.
    public static function latestEntry(string $relativePath): ?array
    {
        $entries = self::journalEntries($relativePath);
        return $entries === [] ? null : end($entries);
    }

    // Record a file before changing or deleting it, then prune old versions. Return its
    // hash, or null on failure.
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

    // Keep at most max_backups entries per path (-1 means unlimited). Remove dropped blobs
    // only if no journal or publish references them.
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

        // Keep blobs still referenced by any journal entry or publish manifest.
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

    // Return the directory holding publish manifests.
    public static function manifestsDir(): string
    {
        return self::directory() . '/publishes';
    }

    // Read valid publish manifests oldest first.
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

    // Collect manifest hashes so pruning preserves published versions.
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
