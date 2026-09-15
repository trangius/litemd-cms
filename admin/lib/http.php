<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Auto-detect the URL base path from the current script name so the editor
// works correctly in subdirectory deployments (e.g. /cms). Delegates to
// the shared BasePath utility, stripping the /admin segment.
// ----------------------------------------------------------------------------
function editor_detect_base_path(): string
{
    return \LiteMD\BasePath::detect('/admin');
}

// ----------------------------------------------------------------------------
// Rewrite root-relative href and src attributes in rendered HTML to include
// the base path prefix, so assets and links resolve correctly in subdirectories.
// Delegates to the shared BasePath utility.
// ----------------------------------------------------------------------------
function editor_apply_base_path_to_html(string $html, string $basePath): string
{
    return \LiteMD\BasePath::applyToHtml($html, $basePath);
}

// ----------------------------------------------------------------------------
// Send a JSON response with the given payload and HTTP status code, then exit.
// Disables caching to ensure the editor always gets fresh data. Delegates to
// the shared Http utility.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function editor_json_response(array $payload, int $status = 200): void
{
    \LiteMD\Http::jsonResponse($payload, $status);
}

// ----------------------------------------------------------------------------
// Convenience wrapper to send a JSON error response with ok=false and exit.
// Optional $context describes what operation was attempted (e.g. "saving index.md").
// ----------------------------------------------------------------------------
function editor_error_response(string $message, int $status = 400, string $context = ''): void
{
    $logMsg = ($context !== '' ? $context . ': ' : '') . $message;
    // 500+ = real system error, anything else = user mistake / validation
    if ($status >= 500) {
        editor_log('ERROR: ' . $logMsg);
    } else {
        editor_log('Warning: ' . $logMsg);
    }
    editor_json_response([
        'ok' => false,
        'error' => $message,
    ], $status);
}

// ----------------------------------------------------------------------------
// Read and decode the raw JSON body from php://input. Returns an empty
// array if no body is present; sends an error response for malformed JSON.
// ----------------------------------------------------------------------------
/**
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
