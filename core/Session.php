<?php
declare(strict_types=1);

namespace LiteMD;

final class Session
{
    // One site session, configured identically by public and admin entry points.
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;

        $root = dirname(__DIR__);
        $directory = $root . '/content/.sessions';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the session directory.');
        }
        session_name('litemd_' . substr(hash('sha256', $root), 0, 16));
        session_save_path($directory);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) (7 * 24 * 60 * 60));
        session_set_cookie_params([
            'lifetime' => 7 * 24 * 60 * 60,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if (!session_start()) throw new \RuntimeException('Could not start the session.');
    }
}
