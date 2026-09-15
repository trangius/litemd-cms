<?php

declare(strict_types=1);

namespace LiteMD;

// Shared JSON responses and cache headers for public and admin APIs.
final class Http
{
    /**
     * Send uncached JSON with the supplied HTTP status, then exit.
     *
     * @param array<string, mixed> $data
     */
    public static function jsonResponse(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Log an API failure and send the same JSON error shape in either context.
    public static function errorResponse(string $message, int $status = 400, string $context = ''): void
    {
        require_once __DIR__ . '/ActivityLog.php';
        $detail = ($context !== '' ? $context . ': ' : '') . $message;
        ActivityLog::write(($status >= 500 ? 'ERROR: ' : 'Warning: ') . $detail);
        self::jsonResponse(['ok' => false, 'error' => $message], $status);
    }
}
