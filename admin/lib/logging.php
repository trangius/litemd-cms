<?php

declare(strict_types=1);

// Return the path to the logs directory, creating it if needed.
function editor_log_dir(): string
{
    return \LiteMD\ActivityLog::directory();
}

// Return the newest activity log path, or null.
function editor_log_current(): ?string
{
    return \LiteMD\ActivityLog::current();
}

// Append a timestamped log entry; rotate at log_lines_per_file (default 1,000).
function editor_log(string $message): void
{
    \LiteMD\ActivityLog::write($message);
}

// Read the newest N log lines across rotated files, newest first.
function editor_log_tail(int $lines = 20): array
{
    return \LiteMD\ActivityLog::tail($lines);
}
