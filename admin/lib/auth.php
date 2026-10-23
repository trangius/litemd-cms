<?php

declare(strict_types=1);

// Start the shared site session with a seven-day lifetime and isolated storage. Call before
// accessing $_SESSION.
function editor_start_session(): void
{
    \LiteMD\Session::start();
}

// Get or create the CSRF token in an active session.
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
// Validate a post-login redirect target. Accept only admin URLs under this install
// ($basePath/admin, $basePath/admin/..., $basePath/admin?...) with no backslashes or
// control characters, so ?next= cannot send a freshly signed-in admin off-site.
// Return the admin home for anything else.
// ----------------------------------------------------------------------------
function editor_sanitize_next(?string $next, string $basePath): string
{
    $adminPrefix = ($basePath === '' ? '' : $basePath) . '/admin';
    $adminHome = $adminPrefix . '/';

    if (!is_string($next) || $next === '' || strlen($next) > 500) return $adminHome;
    if (preg_match('/[\\\\\x00-\x1f\x7f]/', $next) === 1) return $adminHome;
    if (strpos($next, $adminPrefix) !== 0) return $adminHome;

    // The prefix must end at a path or query boundary, not at /adminx or /admin@host.
    $rest = substr($next, strlen($adminPrefix));
    if ($rest !== '' && $rest[0] !== '/' && $rest[0] !== '?') return $adminHome;

    return $next;
}

// Reject a missing or mismatched session CSRF token with HTTP 403.
function editor_require_csrf(string $token): void
{
    $sessionCsrf = $_SESSION['editor_csrf'] ?? '';

    if (!is_string($sessionCsrf) || $sessionCsrf === '' || !hash_equals($sessionCsrf, $token)) {
        editor_error_response('Invalid CSRF token.', 403);
    }
}

// Load and cache username/hash/role entries from admins.htpasswd. Return an empty array if
// missing or unreadable.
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

// Write username:hash:role entries to admins.htpasswd. The read cache is unchanged.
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

// Update an admin's password. Return 'ok', 'not-found', or 'save-failed'.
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
// Fingerprint an admin's stored password hash. The session keeps this stamp so a
// password change (which rehashes with a fresh bcrypt salt) invalidates every other
// session of that admin on its next request.
// ----------------------------------------------------------------------------
function editor_password_stamp(string $hash): string
{
    return hash('sha256', $hash);
}

// Build the session record for a signed-in admin: username, role, and password stamp.
function editor_session_user(array $admin): array
{
    return [
        'username' => $admin['username'],
        'role'     => $admin['role'],
        'auth'     => editor_password_stamp($admin['hash']),
    ];
}

// Return the session's admin username and role, or null.
function editor_current_user(): ?array
{
    return $_SESSION['editor_user'] ?? null;
}

// Report whether a role meets a minimum role (editor < admin < superadmin).
function editor_role_satisfies(string $role, string $minimum): bool
{
    $roleLevel = ['editor' => 0, 'admin' => 1, 'superadmin' => 2];
    return ($roleLevel[$role] ?? 0) >= ($roleLevel[$minimum] ?? 0);
}

// ----------------------------------------------------------------------------
// Log the admin out of this session: drop the user record, rotate the session ID,
// and discard the CSRF token so neither survives for whoever holds the old cookie.
// ----------------------------------------------------------------------------
function editor_logout(): void
{
    unset($_SESSION['editor_user'], $_SESSION['editor_csrf']);
    session_regenerate_id(true);
}

// Return whether admins.htpasswd contains an account.
function editor_auth_is_configured(): bool
{
    $admins = editor_load_admins();
    return count($admins) > 0;
}

// Require an admin session and refresh its role. Return 503 if unconfigured, or 401 for
// unauthenticated API calls; redirect other unauthenticated requests to login.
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

    // Refresh the session user's role from admins.htpasswd and check the password stamp.
    if (isset($_SESSION['editor_user']['username'])
        && is_string($_SESSION['editor_user']['username'])) {
        $username = $_SESSION['editor_user']['username'];
        foreach ($admins as $admin) {
            if ($admin['username'] !== $username) {
                continue;
            }
            // Sessions from before stamps existed adopt the current one; a mismatch means
            // the password changed elsewhere, so this session is no longer trusted.
            $stamp = editor_password_stamp($admin['hash']);
            if (!isset($_SESSION['editor_user']['auth'])) {
                $_SESSION['editor_user']['auth'] = $stamp;
            } elseif (!hash_equals($stamp, (string) $_SESSION['editor_user']['auth'])) {
                break;
            }
            $_SESSION['editor_user']['role'] = $admin['role'];
            return;
        }
        // User was removed from admins.htpasswd or changed password — clear stale session data
        unset($_SESSION['editor_user']);
    }

    // Return JSON 401 for api.php; redirect other requests to login.
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_ends_with($script, '/api.php')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'error' => 'Not authenticated.']);
        exit;
    }

    // Preserve the request URL as ?next= for the login page to validate.
    $basePath = editor_detect_base_path();
    $loginUrl = ($basePath === '' ? '' : $basePath) . '/admin/login';
    $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($requestUri !== '' && strpos($requestUri, '/admin/login') === false) {
        $loginUrl .= '?next=' . urlencode($requestUri);
    }
    header('Location: ' . $loginUrl);
    exit;
}

// Require one of the listed roles after authentication; otherwise return HTTP 403.
function editor_require_role(string ...$roles): void
{
    $user = editor_current_user();
    if ($user === null || !in_array($user['role'], $roles, true)) {
        editor_error_response('Access denied.', 403);
    }
}
