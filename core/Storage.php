<?php

declare(strict_types=1);

namespace LiteMD;

// Shared filesystem operations. Paths are explicit; callers validate untrusted input.
final class Storage
{
    // Write beside the destination, then rename so readers see a complete file.
    public static function writeAtomic(string $absolutePath, string $content): bool
    {
        $directory = dirname($absolutePath);
        $tmpName = '.' . basename($absolutePath) . '.tmp-' . self::uniqueToken(8);
        $tmpPath = $directory . '/' . $tmpName;

        $written = file_put_contents($tmpPath, $content, LOCK_EX);
        if ($written === false) {
            return false;
        }

        if (!rename($tmpPath, $absolutePath)) {
            @unlink($tmpPath);
            return false;
        }

        return true;
    }

    // Generate a suffix for temporary files without loading the admin environment.
    public static function uniqueToken(int $bytes = 8): string
    {
        try {
            return bin2hex(random_bytes($bytes));
        } catch (\Exception $e) {
            return sha1(uniqid('', true));
        }
    }
}
