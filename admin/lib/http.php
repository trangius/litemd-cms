<?php

declare(strict_types=1);

// Detect the install URL prefix, stripping /admin from the script directory.
function editor_detect_base_path(): string
{
    return \LiteMD\BasePath::detect('/admin');
}

// Prefix root-relative href/src URLs with the install path.
function editor_apply_base_path_to_html(string $html, string $basePath): string
{
    return \LiteMD\BasePath::applyToHtml($html, $basePath);
}

/**
 * Send uncached JSON with the given status, then exit.
 *
 * @param array<string, mixed> $payload
 */
function editor_json_response(array $payload, int $status = 200): void
{
    \LiteMD\Http::jsonResponse($payload, $status);
}

// Send an ok=false JSON error and exit. context describes the attempted operation.
function editor_error_response(string $message, int $status = 400, string $context = ''): void
{
    \LiteMD\Http::errorResponse($message, $status, $context);
}

/**
 * Decode the JSON request body; return [] if empty, or reject invalid JSON.
 *
 * @return array<string, mixed>
 */
function read_json_payload(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        editor_error_response('Invalid JSON payload.', 400);
    }

    return $decoded;
}
