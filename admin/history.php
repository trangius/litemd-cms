<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/History.php';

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
    return \LiteMD\History::directory();
}

// ----------------------------------------------------------------------------
// Return the absolute path to a blob file for the given sha1 hash.
// ----------------------------------------------------------------------------
function history_blob_path(string $hash): string
{
    return \LiteMD\History::blobPath($hash);
}

// ----------------------------------------------------------------------------
// Return the absolute path to the saves journal file.
// ----------------------------------------------------------------------------
function history_journal_path(): string
{
    return \LiteMD\History::journalPath();
}

// ----------------------------------------------------------------------------
// Validate that a string looks like a sha1 hash (40 lowercase hex chars).
// Used by API endpoints before touching the filesystem with a client value.
// ----------------------------------------------------------------------------
function history_is_valid_hash(string $hash): bool
{
    return \LiteMD\History::isValidHash($hash);
}

// ----------------------------------------------------------------------------
// Ensure the objects directory exists. Returns false if it cannot be created.
// ----------------------------------------------------------------------------
function history_ensure_objects_dir(): bool
{
    return \LiteMD\History::ensureObjectsDir();
}

// ----------------------------------------------------------------------------
// Store content as a blob in the object store. Content is addressed by its
// sha1, so storing the same content twice is a no-op (free deduplication).
// Returns the hash on success, or null on write failure.
// ----------------------------------------------------------------------------
function history_store_blob(string $content): ?string
{
    return \LiteMD\History::storeBlob($content);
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
    return \LiteMD\History::storeBlobFile($absolutePath, $hash);
}

// ----------------------------------------------------------------------------
// Read a blob's content by hash. Returns null if the hash is malformed,
// the blob is missing, or the read fails.
// ----------------------------------------------------------------------------
function history_get_blob(string $hash): ?string
{
    return \LiteMD\History::getBlob($hash);
}

// ----------------------------------------------------------------------------
// Read journal entries, oldest first. Each entry is an associative array:
// ['ts' => int, 'event' => 'save'|'delete', 'path' => string, 'hash' => string,
// 'size' => int]. Pass a relative path to get only that file's entries.
// Malformed lines are skipped.
// ----------------------------------------------------------------------------
function history_journal_entries(?string $relativePath = null): array
{
    return \LiteMD\History::journalEntries($relativePath);
}

// ----------------------------------------------------------------------------
// Record a file's current content in the version store before it is changed
// or deleted: store the content as a blob and append a journal entry. Prunes
// old versions beyond the max_backups config limit. Returns the blob hash on
// success, or null on failure.
// ----------------------------------------------------------------------------
function history_record(string $absolutePath, string $relativePath, string $event = 'save'): ?string
{
    return \LiteMD\History::record($absolutePath, $relativePath, $event);
}

// ----------------------------------------------------------------------------
// Enforce the per-file version limit (max_backups config, -1 = unlimited):
// drop the oldest journal entries for the given path beyond the limit, then
// delete any blobs no longer referenced by the remaining journal or by any
// publish manifest — a published version must never be pruned away.
// ----------------------------------------------------------------------------
function history_prune(string $relativePath): void
{
    \LiteMD\History::prune($relativePath);
}
