<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/ConfigLoader.php';

// Shared activity log. Keeps the existing log files and rotation format.
final class ActivityLog
{
    /** @var callable|null Supplies optional username/role metadata for this request. */
    private static $actorProvider = null;

    // Admin may attach its authenticated actor; public callers need no provider.
    public static function setActorProvider(?callable $provider): void
    {
        self::$actorProvider = $provider;
    }

    // ----------------------------------------------------------------------------
    // Return the path to the logs directory, creating it if needed.
    // ----------------------------------------------------------------------------
    public static function directory(): string
    {
        $dir = dirname(__DIR__) . '/admin/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }

    // ----------------------------------------------------------------------------
    // Find the current (newest) log file in admin/logs/. Returns null if none exist.
    // Files are named editor-YYYY-MM-DD_HHMMSS.log so alphabetical = chronological.
    // ----------------------------------------------------------------------------
    public static function current(): ?string
    {
        $files = glob(self::directory() . '/editor-*.log');
        if ($files === false || $files === []) {
            return null;
        }
        sort($files);
        return end($files);
    }

    // ----------------------------------------------------------------------------
    // Append a timestamped message to the editor activity log. Log files rotate
    // automatically: each file holds up to 1000 lines, then a new file starts.
    // Files are append-only and never rewritten.
    // ----------------------------------------------------------------------------
    public static function write(string $message): void
    {
        $dir = self::directory();
        $current = self::current();

        // Rotate when the current file hits 1000 lines (or no file exists yet)
        $needsNew = ($current === null);
        if (!$needsNew) {
            $lines = @file($current, FILE_IGNORE_NEW_LINES);
            $lineCount = is_array($lines) ? count($lines) : 0;
            $maxLines = (int) \LiteMD\ConfigLoader::get('log_lines_per_file', 1000);
            $needsNew = ($lineCount >= $maxLines);
        }

        if ($needsNew) {
            $current = $dir . '/editor-' . date('Y-m-d_His') . '.log';
        }

        $timestamp = date('Y-m-d H:i:s');
        // Auto-include the current admin user if available
        $user = (self::$actorProvider !== null ? (self::$actorProvider)() : null);
        $who = $user ? '[' . $user['username'] . ':' . $user['role'] . '] ' : '';
        $line = '[' . $timestamp . '] ' . $who . $message . "\n";

        $isNew = !is_file($current);
        $result = @file_put_contents($current, $line, FILE_APPEND | LOCK_EX);
        if ($result === false) {
            error_log('LiteMD: could not write to editor log: ' . $current);
        } elseif ($isNew) {
            // Make new log files group-writable so both web server and CLI can write
            @chmod($current, 0660);
        }
    }

    // ----------------------------------------------------------------------------
    // Read the last N lines from the editor activity log, returned in newest-first
    // order so the status bar shows recent entries at the top. Reads across
    // multiple rotated files if needed.
    // ----------------------------------------------------------------------------
    public static function tail(int $lines = 20): array
    {
        $files = glob(self::directory() . '/editor-*.log');
        if ($files === false || $files === []) {
            return [];
        }
        sort($files);

        $result = [];
        // Walk files newest-first, collecting lines until we have enough
        for ($i = count($files) - 1; $i >= 0 && count($result) < $lines; $i--) {
            $all = file($files[$i], FILE_IGNORE_NEW_LINES);
            if ($all === false) {
                continue;
            }
            $need = $lines - count($result);
            $chunk = array_slice($all, -$need);
            $result = array_merge(array_reverse($chunk), $result);
        }

        return array_slice($result, 0, $lines);
    }
}
