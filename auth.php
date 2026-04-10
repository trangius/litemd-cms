<?php

declare(strict_types=1);

require_once __DIR__ . '/src/Auth.php';

use LiteMD\Auth;

Auth::start();

// Only accept POST requests with a JSON body
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload)) {
    json_response(['ok' => false, 'error' => 'Invalid request.'], 400);
}

$action = (string) ($payload['action'] ?? '');

// Route to the appropriate auth handler
if ($action === 'login') {
    $result = Auth::login(
        (string) ($payload['email'] ?? ''),
        (string) ($payload['password'] ?? '')
    );
    json_response($result, $result['ok'] ? 200 : 401);
}

if ($action === 'register') {
    $result = Auth::register(
        (string) ($payload['email'] ?? ''),
        (string) ($payload['password'] ?? '')
    );
    json_response($result, $result['ok'] ? 201 : 400);
}

if ($action === 'logout') {
    Auth::logout();
    json_response(['ok' => true]);
}

if ($action === 'newsletter') {
    if (!Auth::isLoggedIn()) {
        json_response(['ok' => false, 'error' => 'Not logged in.'], 401);
    }
    $value = !empty($payload['subscribe']) ? 1 : 0;
    Auth::updateNewsletter($value);
    json_response(['ok' => true, 'newsletter' => $value]);
}

if ($action === 'delete-account') {
    if (!Auth::isLoggedIn()) {
        json_response(['ok' => false, 'error' => 'Not logged in.'], 401);
    }
    Auth::deleteCurrentUser();
    Auth::logout();
    json_response(['ok' => true]);
}

if ($action === 'status') {
    $user = Auth::currentUser();
    json_response([
        'ok' => true,
        'loggedIn' => $user !== null,
        'user' => $user,
    ]);
}

json_response(['ok' => false, 'error' => 'Unknown action.'], 400);

// ----------------------------------------------------------------------------
// Send a JSON response with the given HTTP status code and exit.
// ----------------------------------------------------------------------------
function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
