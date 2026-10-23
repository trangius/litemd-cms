<?php

declare(strict_types=1);

namespace LiteMD;

// Shared JSON responses and cache headers for public and admin APIs.
final class Http
{
    // ----------------------------------------------------------------------------
    // Report whether the request arrived over HTTPS, directly or through a TLS proxy.
    // X-Forwarded-Proto is only trusted when the direct peer is a private or reserved
    // address (a proxy on the host's network); a visitor can send that header too.
    // ----------------------------------------------------------------------------
    public static function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string) $https) !== 'off') return true;

        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $peerIsPublic = filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        if ($peer === '' || $peerIsPublic) return false;
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    // ----------------------------------------------------------------------------
    // Return the site's scheme and host, e.g. https://www.example.org. Uses config
    // site_origin when set, so links in emails cannot be pointed elsewhere by a forged
    // Host header; otherwise falls back to the request's own scheme and host.
    // ----------------------------------------------------------------------------
    public static function origin(): string
    {
        require_once __DIR__ . '/ConfigLoader.php';
        $configured = trim((string) ConfigLoader::get('site_origin', ''));
        if ($configured !== '') return rtrim($configured, '/');
        return (self::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    // ----------------------------------------------------------------------------
    // Redirect to the site's canonical address. When config force_https is on, plain-HTTP
    // requests move to HTTPS. When config site_origin is set, requests for another host
    // (e.g. without www) move to that origin, so every visitor shares one address and one
    // set of cookies. Both are off by default so local installs keep working.
    // ----------------------------------------------------------------------------
    public static function enforceCanonicalOrigin(): void
    {
        require_once __DIR__ . '/ConfigLoader.php';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (PHP_SAPI === 'cli' || $host === '') return;

        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $configured = trim((string) ConfigLoader::get('site_origin', ''));

        // Send requests for any other host to the configured origin.
        if ($configured !== '') {
            $parts = parse_url($configured);
            $canonicalHost = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if ($canonicalHost !== '' && strcasecmp($host, $canonicalHost) !== 0) {
                header('Location: ' . self::origin() . $uri, true, 301);
                exit;
            }
        }

        if (self::isHttps() || !ConfigLoader::get('force_https', false)) return;
        header('Location: https://' . $host . $uri, true, 301);
        exit;
    }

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
