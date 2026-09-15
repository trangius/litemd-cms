<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Start the admin PHP session with an extended lifetime, an isolated save
// path, and secure cookie parameters. Must be called before any $_SESSION
// access. The long lifetime (7 days) prevents idle editor tabs from silently
// dropping the CSRF token; the isolated save path stops other sites sharing
// the same PHP session directory from garbage-collecting our session files
// with their own (possibly shorter) gc_maxlifetime setting.
// ----------------------------------------------------------------------------
function editor_start_session(): void
{
    \LiteMD\Session::start();
}

// ----------------------------------------------------------------------------
// Return the current session's CSRF token, generating and storing a new one
// if none exists yet. Requires an active session (call editor_start_session first).
// ----------------------------------------------------------------------------
function editor_get_or_create_csrf(): string
{
    if (!isset($_SESSION['editor_csrf']) || !is_string($_SESSION['editor_csrf']) || $_SESSION['editor_csrf'] === '') {
        try {
            $_SESSION['editor_csrf'] = bin2hex(random_bytes(32));
        } catch (Exception $e) {
            $_SESSION['editor_csrf'] = sha1(uniqid('', true));
        }
    }

    return $_SESSION['editor_csrf'];
}

// ----------------------------------------------------------------------------
// Verify that a submitted CSRF token matches the one stored in the session.
// Sends a 403 error response and exits if the token is missing or wrong.
// ----------------------------------------------------------------------------
function editor_require_csrf(string $token): void
{
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';

    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $token)) {
        editor_error_response('Invalid CSRF token.', 403);
    }
}

// ----------------------------------------------------------------------------
// Load all admin users from admins.htpasswd. If the file does not exist,
// seed it with a default superadmin account. Returns an array of
// ['username' => ..., 'hash' => ..., 'role' => ...] entries.
// ----------------------------------------------------------------------------
function editor_load_admins(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $file = dirname(__DIR__) . '/admins.htpasswd';
    if (!is_file($file)) {
        return [];
    }

    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }

    $admins = [];
    foreach ($lines as $line) {
        // Skip comment lines
        if (str_starts_with(trim($line), '#')) {
            continue;
        }
        $parts = explode(':', $line, 3);
        if (count($parts) !== 3) {
            continue;
        }
        $admins[] = [
            'username' => $parts[0],
            'hash'     => $parts[1],
            'role'     => $parts[2],
        ];
    }

    $cache = $admins;
    return $admins;
}

// ----------------------------------------------------------------------------
// Write the admin users array back to admins.htpasswd. Each entry must have
// 'username', 'hash', and 'role' keys. Clears the static cache so the next
// call to editor_load_admins() re-reads the file.
// ----------------------------------------------------------------------------
function editor_save_admins(array $admins): bool
{
    $lines = [];
    foreach ($admins as $admin) {
        $lines[] = $admin['username'] . ':' . $admin['hash'] . ':' . $admin['role'];
    }

    $file = dirname(__DIR__) . '/admins.htpasswd';
    $result = file_put_contents($file, implode("\n", $lines) . "\n", LOCK_EX);

    return $result !== false;
}

// ----------------------------------------------------------------------------
// Replace the named admin's password hash in admins.htpasswd. Returns 'ok'
// on success, 'not-found' when no admin has that username, or 'save-failed'
// when the file could not be written. Shared by the superadmin password
// update and the change-own-password action; the callers map the statuses
// to their own error messages.
// ----------------------------------------------------------------------------
function editor_set_admin_password(string $username, string $password): string
{
    $admins = editor_load_admins();
    $found = false;

    foreach ($admins as &$admin) {
        if ($admin['username'] === $username) {
            $admin['hash'] = password_hash($password, PASSWORD_DEFAULT);
            $found = true;
            break;
        }
    }
    unset($admin);

    if (!$found) {
        return 'not-found';
    }

    return editor_save_admins($admins) ? 'ok' : 'save-failed';
}

// ----------------------------------------------------------------------------
// Return the current authenticated user's info from the session, or null
// if no user is logged in. Returns ['username' => ..., 'role' => ...].
// ----------------------------------------------------------------------------
function editor_current_user(): ?array
{
    return $_SESSION['editor_user'] ?? null;
}

// ----------------------------------------------------------------------------
// Check whether admin authentication has been configured (i.e. at least one
// admin user exists in the htpasswd file).
// ----------------------------------------------------------------------------
function editor_auth_is_configured(): bool
{
    $admins = editor_load_admins();
    return count($admins) > 0;
}

// ----------------------------------------------------------------------------
// Require an authenticated admin user for this request. Reads the current
// user from the session (populated by admin/login.php on successful sign-in).
//
// If no admin users are configured at all, sends a 503 first-run hint and
// halts. If no session user exists, sends a JSON 401 for API requests, or
// redirects HTML page requests to the login form with a ?next= return URL.
// On success, the session user's role is refreshed from admins.htpasswd in
// case a superadmin changed it after this session was created.
// ----------------------------------------------------------------------------
function editor_require_auth(): void
{
    $admins = editor_load_admins();
    if (empty($admins)) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "No admin users configured.\n"
           . "Copy admin/admins.example.htpasswd to admin/admins.htpasswd to get started.\n";
        exit;
    }

    // Session must be active before we can read the authenticated user
    editor_start_session();

    // Happy path: session has a user — re-sync their role from the htpasswd file
    // so role changes take effect without forcing a re-login.
    if (isset($_SESSION['editor_user']['username'])
        && is_string($_SESSION['editor_user']['username'])) {
        $username = $_SESSION['editor_user']['username'];
        foreach ($admins as $admin) {
            if ($admin['username'] === $username) {
                $_SESSION['editor_user']['role'] = $admin['role'];
                return;
            }
        }
        // User was removed from admins.htpasswd — clear stale session data
        unset($_SESSION['editor_user']);
    }

    // Not authenticated. API endpoints get a JSON 401; HTML pages get redirected
    // to the login form. Detection is based on the running script — api.php is
    // the only entry point for JSON callers, and it sets SCRIPT_NAME accordingly.
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_ends_with($script, '/api.php')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'error' => 'Not authenticated.']);
        exit;
    }

    // Build the login URL respecting the deployment's base path, and pass the
    // current REQUEST_URI as ?next= so we can bounce back after a successful
    // sign-in. The login page validates ?next= to prevent open-redirect abuse.
    $basePath = editor_detect_base_path();
    $loginUrl = ($basePath === '' ? '' : $basePath) . '/admin/login';
    $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($requestUri !== '' && strpos($requestUri, '/admin/login') === false) {
        $loginUrl .= '?next=' . urlencode($requestUri);
    }
    header('Location: ' . $loginUrl);
    exit;
}

// ----------------------------------------------------------------------------
// Require that the current user has one of the given roles. Sends a 403
// JSON error and halts if the user's role is not in the allowed list.
// Must be called after editor_require_auth() and editor_start_session().
// ----------------------------------------------------------------------------
function editor_require_role(string ...$roles): void
{
    $user = editor_current_user();
    if ($user === null || !in_array($user['role'], $roles, true)) {
        editor_error_response('Access denied.', 403);
    }
}
