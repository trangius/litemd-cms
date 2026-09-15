<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Shared HTTP response utilities used by both the public auth API and the
// admin editor API. Centralizes JSON output, Content-Type, and cache headers.
// ----------------------------------------------------------------------------
final class Http
{
    // ----------------------------------------------------------------------------
    // Send a JSON response with the given HTTP status code and exit. Always
    // disables caching so API consumers get fresh data.
    // ----------------------------------------------------------------------------
    /**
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
