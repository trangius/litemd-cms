<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/Content.php';

// ----------------------------------------------------------------------------
// Content version store.
//
// Every save and delete records the file's previous content here, replacing
// the old .backups/ system. Storage is content-addressed: blobs live in
// content/.history/objects/<sha1> (each distinct content stored exactly once),
// and an append-only journal (content/.history/saves.log, one JSON object per
// line) records which path had which content at which time. The publish
// system (admin/publish.php) reuses the same blob store: each publish writes
// a manifest into content/.history/publishes/ referencing blobs by hash.
// ----------------------------------------------------------------------------

// ----------------------------------------------------------------------------
// Return the absolute path to the version store directory (content/.history).
// ----------------------------------------------------------------------------
function history_dir(): string
{
    return \LiteMD\Content::historyDir();
}

// ----------------------------------------------------------------------------
// Return the absolute path to a blob file for the given sha1 hash.
// ----------------------------------------------------------------------------
function history_blob_path(string $hash): string
{
    return history_dir() . '/objects/' . $hash;
}

// ----------------------------------------------------------------------------
// Return the absolute path to the saves journal file.
// ----------------------------------------------------------------------------
function history_journal_path(): string
{
    return history_dir() . '/saves.log';
}

// ----------------------------------------------------------------------------
// Validate that a string looks like a sha1 hash (40 lowercase hex chars).
// Used by API endpoints before touching the filesystem with a client value.
// ----------------------------------------------------------------------------
function history_is_valid_hash(string $hash): bool
{
    return preg_match('/^[0-9a-f]{40}$/', $hash) === 1;
}

// ----------------------------------------------------------------------------
// Ensure the objects directory exists. Returns false if it cannot be created.
// ----------------------------------------------------------------------------
function history_ensure_objects_dir(): bool
{
    $objectsDir = history_dir() . '/objects';
    return is_dir($objectsDir) || (mkdir($objectsDir, 0775, true) || is_dir($objectsDir));
}

// ----------------------------------------------------------------------------
// Store content as a blob in the object store. Content is addressed by its
// sha1, so storing the same content twice is a no-op (free deduplication).
// Returns the hash on success, or null on write failure.
// ----------------------------------------------------------------------------
function history_store_blob(string $content): ?string
{
    $hash = sha1($content);
    $blobPath = history_blob_path($hash);

    if (is_file($blobPath)) {
        return $hash;
    }
    if (!history_ensure_objects_dir()) {
        return null;
    }
    if (!write_atomic($blobPath, $content)) {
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
function history_store_blob_file(string $absolutePath, string $hash): bool
{
    $blobPath = history_blob_path($hash);
    if (is_file($blobPath)) {
        return true;
    }
    if (!history_ensure_objects_dir()) {
        return false;
    }

    $tmpPath = $blobPath . '.tmp-' . unique_token(8);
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
function history_get_blob(string $hash): ?string
{
    if (!history_is_valid_hash($hash)) {
        return null;
    }
    $blobPath = history_blob_path($hash);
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
function history_journal_entries(?string $relativePath = null): array
{
    $journalPath = history_journal_path();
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
function history_record(string $absolutePath, string $relativePath, string $event = 'save'): ?string
{
    $content = file_get_contents($absolutePath);
    if ($content === false) {
        return null;
    }

    $hash = history_store_blob($content);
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
    if (file_put_contents(history_journal_path(), $entry . "\n", FILE_APPEND | LOCK_EX) === false) {
        return null;
    }

    history_prune($relativePath);

    return $hash;
}

// ----------------------------------------------------------------------------
// Enforce the per-file version limit (max_backups config, -1 = unlimited):
// drop the oldest journal entries for the given path beyond the limit, then
// delete any blobs no longer referenced by the remaining journal or by any
// publish manifest — a published version must never be pruned away.
// ----------------------------------------------------------------------------
function history_prune(string $relativePath): void
{
    $maxVersions = (int) \LiteMD\ConfigLoader::get('max_backups', -1);
    if ($maxVersions < 0) {
        return;
    }

    $entries = history_journal_entries();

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
    if (!write_atomic(history_journal_path(), $lines)) {
        return;
    }

    // Delete dropped blobs unless still referenced — by another journal entry
    // (the same content can be shared thanks to content addressing) or by a
    // publish manifest (published versions are permanent).
    $referenced = [];
    foreach ($kept as $entry) {
        $referenced[$entry['hash']] = true;
    }
    foreach (publish_referenced_hashes() as $hash) {
        $referenced[$hash] = true;
    }
    foreach ($droppedHashes as $hash) {
        if (!isset($referenced[$hash])) {
            @unlink(history_blob_path($hash));
        }
    }
}
