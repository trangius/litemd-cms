<?php
// ----------------------------------------------------------------------------
// Admin login form.
//
// GET  → render the form.
// POST → verify username + password against admins.htpasswd, store the user
//        in the session on success, then redirect to ?next= (validated) or
//        the admin home /admin/.
//
// CSRF protection is intentionally not used on this form: a CSRF token only
// matters once a user is already authenticated, and submitting a victim's
// credentials gains an attacker nothing. The form does protect against
// session fixation by regenerating the session ID on successful login, and
// against open redirects by validating the ?next= parameter.
// ----------------------------------------------------------------------------

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

editor_start_session();

$basePath = editor_detect_base_path();
$adminHome = ($basePath === '' ? '' : $basePath) . '/admin/';

// ----------------------------------------------------------------------------
// Validate a ?next= redirect target. Only same-origin absolute paths are
// allowed — anything else falls back to the admin home. Protocol-relative
// URLs (//evil.com) and full URLs (http://...) are explicitly rejected.
// ----------------------------------------------------------------------------
$sanitizeNext = static function (?string $next) use ($adminHome): string {
    if (!is_string($next) || $next === '') return $adminHome;
    if (strlen($next) > 500) return $adminHome;
    if ($next[0] !== '/') return $adminHome;
    if (isset($next[1]) && $next[1] === '/') return $adminHome;
    if (strpos($next, "\r") !== false || strpos($next, "\n") !== false) return $adminHome;
    return $next;
};

// Already signed in? Skip the form and bounce to the intended destination.
if (editor_current_user() !== null) {
    $dest = $sanitizeNext($_GET['next'] ?? null);
    header('Location: ' . $dest);
    exit;
}

$admins = editor_load_admins();
$configured = !empty($admins);
$error = null;
$submittedUser = '';

// ----------------------------------------------------------------------------
// Handle a sign-in attempt. Walks the admin list once and password_verify()s
// each entry that matches the submitted username. Successful matches store a
// minimal user record in the session and rotate the session ID to defeat
// session fixation attacks.
// ----------------------------------------------------------------------------
if ($configured && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedUser = trim((string) ($_POST['username'] ?? ''));
    $submittedPass = (string) ($_POST['password'] ?? '');

    $matched = null;
    foreach ($admins as $admin) {
        if ($admin['username'] === $submittedUser
            && password_verify($submittedPass, $admin['hash'])) {
            $matched = $admin;
            break;
        }
    }

    if ($matched !== null) {
        $_SESSION['editor_user'] = [
            'username' => $matched['username'],
            'role'     => $matched['role'],
        ];
        session_regenerate_id(true);
        editor_log('Login: ' . $matched['username'] . ' (' . $matched['role'] . ')');

        $dest = $sanitizeNext($_POST['next'] ?? null);
        header('Location: ' . $dest);
        exit;
    }

    // Log the failed attempt and add a small delay to slow brute-force probing.
    // 0.5s is enough to make password spraying impractical without annoying real
    // users who fat-fingered their password.
    editor_log('Failed login attempt for: ' . $submittedUser);
    usleep(500000);
    $error = 'Invalid username or password.';
}

$nextValue = (string) ($_POST['next'] ?? $_GET['next'] ?? '');
$siteName = \LiteMD\ConfigLoader::get('admin_title', 'LiteMD');

// No browser cache for the login page — failed-attempt state shouldn't survive
// a back-button press, and a stale form on a logged-in user is just confusing.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in — <?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="editor.css">
    <!-- Apply saved theme immediately to prevent flash of wrong theme -->
    <script>try{var t=localStorage.getItem('admin-theme');if(t==='dark')document.documentElement.setAttribute('data-theme','dark')}catch(e){}</script>
</head>
<body class="login-body">
    <main class="login-card" role="main">
        <h1 class="login-title"><?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?> Admin</h1>
        <p class="login-subtitle">Sign in to manage your site.</p>

<?php if (!$configured): ?>
        <div class="login-warning">
            No admin users configured. Copy <code>admin/admins.example.htpasswd</code>
            to <code>admin/admins.htpasswd</code> to get started.
        </div>
<?php else: ?>
<?php if ($error !== null): ?>
        <div class="login-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
        <form method="POST" action="" autocomplete="on" class="login-form">
            <input type="hidden" name="next" value="<?= htmlspecialchars($nextValue, ENT_QUOTES, 'UTF-8') ?>">
            <label class="login-label">
                <span>Username</span>
                <input type="text" name="username" required autocomplete="username"
                       <?= $submittedUser === '' ? 'autofocus' : '' ?>
                       value="<?= htmlspecialchars($submittedUser, ENT_QUOTES, 'UTF-8') ?>"
                       class="login-input">
            </label>
            <label class="login-label">
                <span>Password</span>
                <input type="password" name="password" required autocomplete="current-password"
                       <?= $submittedUser !== '' ? 'autofocus' : '' ?>
                       class="login-input">
            </label>
            <button type="submit" class="login-submit">Sign in</button>
        </form>
<?php endif; ?>
    </main>
</body>
</html>
