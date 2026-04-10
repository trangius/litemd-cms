<?php
// Shared admin layout. Each page sets these before including:
//   $pageTitle    — browser tab title (e.g. "Pages Editor")
//   $pageHeading  — h1 text
//   $pageDesc     — subtitle text (can contain HTML)
//   $activeTab    — which nav tab is active (editor/menus/images/members/help)
//   $pageConfig   — extra keys merged into window.EDITOR_CONFIG
//   $pageScripts  — array of script src paths to load after editor-utils.js
//   $pageContent  — callback function that outputs the page body

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

editor_require_auth();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!isset($_SESSION['editor_csrf']) || !is_string($_SESSION['editor_csrf']) || $_SESSION['editor_csrf'] === '') {
    try {
        $_SESSION['editor_csrf'] = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        $_SESSION['editor_csrf'] = sha1(uniqid('', true));
    }
}

$csrfToken = $_SESSION['editor_csrf'];
$authConfigured = editor_auth_is_configured();
$basePath = editor_detect_base_path();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Merge base config with page-specific config
$extraConfig = isset($pageConfigFn) ? $pageConfigFn() : ($pageConfig ?? []);
$editorConfig = array_merge([
    'apiUrl' => 'api',
    'csrfToken' => $csrfToken,
    'storagePrefix' => \LiteMD\Config::storagePrefix(),
], $extraConfig);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle ?? \LiteMD\Config::get('admin_title', 'LiteMD') . ' Editor', ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="editor.css">
</head>
<body>
    <div class="editor-shell">
        <header class="editor-header">
            <div>
                <h1><?= htmlspecialchars($pageHeading ?? \LiteMD\Config::get('admin_title', 'LiteMD') . ' Editor', ENT_QUOTES, 'UTF-8') ?></h1>
                <p><?= $pageDesc ?? '' ?></p>
            </div>
<?php if (!$authConfigured): ?>
            <p class="editor-warning">
                Basic auth is not configured. Set <code>EDITOR_USER</code> and <code>EDITOR_PASS</code> in <code>admin/config.php</code> to protect this editor.
            </p>
<?php endif; ?>
        </header>

        <?php include __DIR__ . '/topnav.php'; ?>

        <?php if (isset($pageContent)) $pageContent(); ?>

        <?php include __DIR__ . '/status-bar.php'; ?>
    </div>

<?php if (isset($pageAfterShell)) $pageAfterShell(); ?>

    <script>
        window.EDITOR_CONFIG = <?= json_encode($editorConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="editor-utils.js"></script>
<?php foreach (($pageScripts ?? []) as $script): ?>
    <script src="<?= htmlspecialchars($script, ENT_QUOTES, 'UTF-8') ?>"<?= str_ends_with($script, '-editor.js') ? ' defer' : '' ?>></script>
<?php endforeach; ?>
</body>
</html>
