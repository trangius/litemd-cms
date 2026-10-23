<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/History.php';

// Admin wrappers for LiteMD\History: SHA-1 blobs and a pruned save journal, also used by
// publish manifests.

// Return the absolute path to the version store directory (content/.history).
function history_dir(): string
{
    return \LiteMD\History::directory();
}

// Return the absolute path to a blob file for the given sha1 hash.
function history_blob_path(string $hash): string
{
    return \LiteMD\History::blobPath($hash);
}

// Return the absolute path to the saves journal file.
function history_journal_path(): string
{
    return \LiteMD\History::journalPath();
}

// Accept only 40 lowercase hex characters before using a hash in a path.
function history_is_valid_hash(string $hash): bool
{
    return \LiteMD\History::isValidHash($hash);
}

// Ensure the objects directory exists. Returns false if it cannot be created.
function history_ensure_objects_dir(): bool
{
    return \LiteMD\History::ensureObjectsDir();
}

// Store content by SHA-1, reusing existing blobs. Return the hash, or null on failure.
function history_store_blob(string $content): ?string
{
    return \LiteMD\History::storeBlob($content);
}

// Copy a file to the blob store atomically without loading it into memory. The caller
// supplies its SHA-1. Return whether the blob exists.
function history_store_blob_file(string $absolutePath, string $hash): bool
{
    return \LiteMD\History::storeBlobFile($absolutePath, $hash);
}

// Read a blob by hash; return null if invalid, missing, or unreadable.
function history_get_blob(string $hash): ?string
{
    return \LiteMD\History::getBlob($hash);
}

// Read journal entries oldest first, optionally filtered by path; skip malformed lines.
// Fields: ts, event, path, hash, size.
function history_journal_entries(?string $relativePath = null): array
{
    return \LiteMD\History::journalEntries($relativePath);
}

// Return the newest journal entry for a path, or null when it was never recorded.
function history_latest_entry(string $relativePath): ?array
{
    return \LiteMD\History::latestEntry($relativePath);
}

// Record a file before changing or deleting it, then prune old versions. Return its hash,
// or null on failure.
function history_record(string $absolutePath, string $relativePath, string $event = 'save'): ?string
{
    return \LiteMD\History::record($absolutePath, $relativePath, $event);
}

// Keep at most max_backups entries per path (-1 means unlimited). Remove dropped blobs only
// if no journal or publish references them.
function history_prune(string $relativePath): void
{
    \LiteMD\History::prune($relativePath);
}
