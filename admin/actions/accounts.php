<?php

declare(strict_types=1);

// Add a new admin user. Superadmin only.
function editor_action_admins_add(array $payload, string $contentDir): void
{

    $username = trim((string) ($payload['username'] ?? ''));
    $password = (string) ($payload['password'] ?? '');
    $role = (string) ($payload['role'] ?? '');

    if ($username === '') {
        editor_error_response('Username is required.', 400, 'adding admin');
        return;
    }
    if (preg_match('/[:\n\r]/', $username)) {
        editor_error_response('Username cannot contain colons or newlines.', 400, 'adding admin ' . $username);
        return;
    }
    if ($password === '') {
        editor_error_response('Password is required.', 400, 'adding admin ' . $username);
        return;
    }
    if (!in_array($role, ['editor', 'admin', 'superadmin'], true)) {
        editor_error_response('Invalid role. Must be editor, admin, or superadmin.', 400, 'adding admin ' . $username);
        return;
    }

    $admins = editor_load_admins();

    // Check for duplicate username
    foreach ($admins as $existing) {
        if (strcasecmp($existing['username'], $username) === 0) {
            editor_error_response('An admin with that username already exists.', 400, 'adding admin ' . $username);
            return;
        }
    }

    $admins[] = [
        'username' => $username,
        'hash'     => password_hash($password, PASSWORD_DEFAULT),
        'role'     => $role,
    ];

    if (!editor_save_admins($admins)) {
        editor_error_response('Could not save admins file.', 500, 'adding admin ' . $username);
        return;
    }

    editor_log('Added admin: ' . $username . ' (' . $role . ')');
    editor_json_response(['ok' => true]);
}

// Delete an admin user. Superadmin only. Cannot delete superadmins.
function editor_action_admins_delete(array $payload, string $contentDir): void
{

    $username = trim((string) ($payload['username'] ?? ''));
    if ($username === '') {
        editor_error_response('Username is required.', 400, 'deleting admin');
        return;
    }

    $admins = editor_load_admins();
    $found = false;
    $filtered = [];

    foreach ($admins as $admin) {
        if ($admin['username'] === $username) {
            $found = true;
            if ($admin['role'] === 'superadmin') {
                editor_error_response('Cannot delete a superadmin.', 400, 'deleting admin ' . $username);
                return;
            }
            continue; // skip this admin (delete them)
        }
        $filtered[] = $admin;
    }

    if (!$found) {
        editor_error_response('Admin not found.', 404, 'deleting admin ' . $username);
        return;
    }

    if (!editor_save_admins($filtered)) {
        editor_error_response('Could not save admins file.', 500, 'deleting admin ' . $username);
        return;
    }

    editor_log('Deleted admin: ' . $username);
    editor_json_response(['ok' => true]);
}

// Update an admin's password. Superadmin only.
function editor_action_admins_update_password(array $payload, string $contentDir): void
{

    $username = trim((string) ($payload['username'] ?? ''));
    $password = (string) ($payload['password'] ?? '');

    if ($username === '') {
        editor_error_response('Username is required.', 400, 'updating password');
        return;
    }
    if ($password === '') {
        editor_error_response('Password is required.', 400, 'updating password for ' . $username);
        return;
    }

    $result = editor_set_admin_password($username, $password);
    if ($result === 'not-found') {
        editor_error_response('Admin not found.', 404, 'updating password for ' . $username);
        return;
    }
    if ($result !== 'ok') {
        editor_error_response('Could not save admins file.', 500, 'updating password for ' . $username);
        return;
    }

    editor_log('Updated password for admin: ' . $username);
    editor_json_response(['ok' => true]);
}

// Change the current user's own password. Any role can do this.
function editor_action_change_own_password(array $payload, string $contentDir): void
{
    $password = (string) ($payload['password'] ?? '');
    if ($password === '') {
        editor_error_response('Password is required.', 400, 'changing own password');
        return;
    }

    $currentUser = editor_current_user();
    if ($currentUser === null) {
        editor_error_response('Not authenticated.', 401, 'changing own password');
        return;
    }

    $result = editor_set_admin_password($currentUser['username'], $password);
    if ($result === 'not-found') {
        editor_error_response('Your account was not found.', 404, 'changing own password');
        return;
    }
    if ($result !== 'ok') {
        editor_error_response('Could not save admins file.', 500, 'changing own password');
        return;
    }

    // Clear cached session so the next request re-verifies with the new hash
    unset($_SESSION['editor_user']);

    editor_log('User ' . $currentUser['username'] . ' changed their own password');
    editor_json_response(['ok' => true]);
}

// Return a fresh CSRF token so the client can transparently recover from
// a rare stale-token situation (e.g. session file rotated) without losing work
function editor_action_csrf_refresh(array $payload, string $contentDir): void
{
    editor_json_response([
        'ok'   => true,
        'csrf' => editor_get_or_create_csrf(),
    ]);
}

// List all admin users (username + role only, no hashes). Superadmin only.
function editor_action_admins_list(array $payload, string $contentDir): void
{
    $admins = editor_load_admins();
    $list = [];
    foreach ($admins as $admin) {
        $list[] = [
            'username' => $admin['username'],
            'role'     => $admin['role'],
        ];
    }
    editor_json_response(['ok' => true, 'admins' => $list]);
}

// Handle logout requests.
function editor_action_logout(array $payload, string $contentDir): void
{
    editor_log('Logout');
    unset($_SESSION['editor_user']);
    editor_json_response(['ok' => true]);
}

return [
    'POST admins-add' => ['handler' => 'editor_action_admins_add', 'roles' => ['superadmin']],
    'POST admins-delete' => ['handler' => 'editor_action_admins_delete', 'roles' => ['superadmin']],
    'POST admins-update-password' => ['handler' => 'editor_action_admins_update_password', 'roles' => ['superadmin']],
    'POST change-own-password' => ['handler' => 'editor_action_change_own_password', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET csrf-refresh' => ['handler' => 'editor_action_csrf_refresh', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET admins-list' => ['handler' => 'editor_action_admins_list', 'roles' => ['superadmin']],
    'POST logout' => ['handler' => 'editor_action_logout', 'roles' => [], 'anonymous' => true],
];
