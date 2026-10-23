<?php
// Render the admin login form. On valid credentials, rotate the session ID and redirect to
// a validated ?next= path or the admin home.

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

editor_start_session();

$basePath = editor_detect_base_path();
$adminHome = ($basePath === '' ? '' : $basePath) . '/admin/';

// Accept local absolute redirect paths; fall back to the admin home for other targets.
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

// Verify credentials, store the admin session, and rotate its ID.
if ($configured && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedUser = trim((string) ($_POST['username'] ?? ''));
    $submittedPass = (string) ($_POST['password'] ?? '');

    // Refuse to check passwords while this IP is locked out after repeated failures.
    $lockedFor = \LiteMD\LoginThrottle::secondsLocked('admin');

    $matched = null;
    foreach ($lockedFor > 0 ? [] : $admins as $admin) {
        if ($admin['username'] === $submittedUser
            && password_verify($submittedPass, $admin['hash'])) {
            $matched = $admin;
            break;
        }
    }

    if ($matched !== null) {
        \LiteMD\LoginThrottle::clear('admin');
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

    // Log failed logins, count them toward the lockout, and delay the response by 0.5 seconds.
    if ($lockedFor > 0) {
        editor_log('Login blocked while locked out: ' . $submittedUser);
        $error = 'Too many failed sign-ins. Try again in ' . (int) ceil($lockedFor / 60) . ' minutes.';
    } else {
        editor_log('Failed login attempt for: ' . $submittedUser);
        \LiteMD\LoginThrottle::recordFailure('admin');
        $error = 'Invalid username or password.';
    }
    usleep(500000);
}

$nextValue = (string) ($_POST['next'] ?? $_GET['next'] ?? '');
$siteName = \LiteMD\ConfigLoader::get('admin_title', 'LiteMD');

// Prevent caching login state.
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
