<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Return the path to the logs directory, creating it if needed.
// ----------------------------------------------------------------------------
function editor_log_dir(): string
{
    return \LiteMD\ActivityLog::directory();
}

// ----------------------------------------------------------------------------
// Find the current (newest) log file in admin/logs/. Returns null if none exist.
// Files are named editor-YYYY-MM-DD_HHMMSS.log so alphabetical = chronological.
// ----------------------------------------------------------------------------
function editor_log_current(): ?string
{
    return \LiteMD\ActivityLog::current();
}

// ----------------------------------------------------------------------------
// Append a timestamped message to the editor activity log. Log files rotate
// automatically: each file holds up to 1000 lines, then a new file starts.
// Files are append-only and never rewritten.
// ----------------------------------------------------------------------------
function editor_log(string $message): void
{
    \LiteMD\ActivityLog::write($message);
}

// ----------------------------------------------------------------------------
// Read the last N lines from the editor activity log, returned in newest-first
// order so the status bar shows recent entries at the top. Reads across
// multiple rotated files if needed.
// ----------------------------------------------------------------------------
function editor_log_tail(int $lines = 20): array
{
    return \LiteMD\ActivityLog::tail($lines);
}
