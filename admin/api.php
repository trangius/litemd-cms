<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/actions.php';

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $action = (string) ($_GET['action'] ?? '');
    $route = editor_api_routes()[$method . ' ' . $action] ?? null;

    // Logout remains available for expired admin sessions, with POST and CSRF.
    if ($action === 'logout' && $method !== 'POST') {
        editor_error_response('Logout requires POST.', 405);
    }
    if (empty($route['anonymous'])) editor_require_auth();
    editor_start_session();

    if ($method !== 'GET' && $method !== 'POST') {
        editor_error_response('Method not allowed.', 405);
    }
    $payload = $method === 'POST'
        ? (!empty($route['multipart']) ? $_POST : read_json_payload())
        : [];
    if ($method === 'POST' && ($route['csrf'] ?? true)) {
        editor_require_csrf((string) ($payload['csrf'] ?? ''));
    }
    if ($route !== null && !empty($route['roles'])) {
        editor_require_role(...$route['roles']);
    }
    // Logout should also work when staging storage is unavailable.
    $contentDir = '';
    if (empty($route['anonymous'])) {
        try {
            $contentDir = editor_content_dir();
        } catch (RuntimeException $e) {
            editor_error_response('Content directory is unavailable.', 500);
        }
    }
    if ($route !== null) {
        $route['handler']($payload, $contentDir, ...($route['args'] ?? []));
    } elseif (\LiteMD\Plugin::dispatchApiAction($action, $method, $payload, editor_current_user()['role'] ?? '')) {
        // Plugin handlers may finish without sending a core JSON response.
        exit;
    } else {
        editor_error_response('Unknown ' . $method . ' action: ' . $action, 400);
    }
} catch (EditorOperationException $e) {
    editor_error_response($e->getMessage(), $e->status, $e->context);
}
