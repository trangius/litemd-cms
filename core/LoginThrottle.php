<?php

declare(strict_types=1);

namespace LiteMD;

// Lock out a client IP after repeated failed logins, or other attempts worth rate-limiting
// (registration hits on existing emails, password-reset requests). Attempts live in a JSON
// file under content/, which .htaccess keeps private. Each caller passes its own scope so
// admin and site-user attempts are counted separately.
final class LoginThrottle
{
    public const MAX_FAILURES = 5;
    public const WINDOW_SECONDS = 15 * 60;

    // ----------------------------------------------------------------------------
    // Return the seconds left on this client's lockout for the scope, or 0 when it may
    // try again.
    // ----------------------------------------------------------------------------
    public static function secondsLocked(string $scope): int
    {
        $remaining = 0;
        self::withAttempts(static function (array &$attempts) use ($scope, &$remaining): void {
            $failures = $attempts[self::key($scope)] ?? [];
            if (count($failures) >= self::MAX_FAILURES) {
                $remaining = max(0, min($failures) + self::WINDOW_SECONDS - time());
            }
        });
        return $remaining;
    }

    // ----------------------------------------------------------------------------
    // Count one failed login for this client in the scope.
    // ----------------------------------------------------------------------------
    public static function recordFailure(string $scope): void
    {
        self::withAttempts(static function (array &$attempts) use ($scope): void {
            $attempts[self::key($scope)][] = time();
        });
    }

    // ----------------------------------------------------------------------------
    // Forget this client's failures in the scope after a successful login.
    // ----------------------------------------------------------------------------
    public static function clear(string $scope): void
    {
        self::withAttempts(static function (array &$attempts) use ($scope): void {
            unset($attempts[self::key($scope)]);
        });
    }

    // Hash the scope and IP so the file does not store raw client addresses.
    private static function key(string $scope): string
    {
        return sha1($scope . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    // ----------------------------------------------------------------------------
    // Load the attempts file under an exclusive lock, drop failures older than the window,
    // let the callback read or change it, and write it back.
    // ----------------------------------------------------------------------------
    private static function withAttempts(callable $callback): void
    {
        $path = dirname(__DIR__) . '/content/.login-attempts.json';
        $handle = @fopen($path, 'c+');
        if ($handle === false) return;

        try {
            if (!flock($handle, LOCK_EX)) return;

            // Keep only failures inside the current window.
            $decoded = json_decode((string) stream_get_contents($handle), true);
            $attempts = [];
            $cutoff = time() - self::WINDOW_SECONDS;
            foreach (is_array($decoded) ? $decoded : [] as $key => $times) {
                if (!is_array($times)) continue;
                $recent = array_values(array_filter($times, static function ($t) use ($cutoff): bool {
                    return is_int($t) && $t > $cutoff;
                }));
                if ($recent !== []) $attempts[$key] = $recent;
            }

            $callback($attempts);

            // Rewrite the file in place while still holding the lock.
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($attempts));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
