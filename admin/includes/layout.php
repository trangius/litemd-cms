<?php
// Shared admin layout. Each page sets these before including:
//   $pageTitle    — browser tab title (e.g. "Pages Editor")
//   $pageHeading  — h1 text
//   $pageDesc     — subtitle text (can contain HTML)
//   $activeTab    — which nav tab is active (editor/menus/images/members/help)
//   $pageScripts  — array of script src paths to load after editor-utils.js
//   $pageContent  — callback function that outputs the page body

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

editor_require_auth();

editor_start_session();

$csrfToken = editor_get_or_create_csrf();
$authConfigured = editor_auth_is_configured();
$basePath = editor_detect_base_path();
$currentUser = editor_current_user();
$currentUserRole = $currentUser['role'] ?? 'editor';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Collect custom tag names from built-in and user-defined tag files so the
// editor can syntax-highlight them dynamically.
$customTagNames = [];
$builtinTagsFile = dirname(__DIR__, 2) . '/src/CustomTags.php';
if (is_file($builtinTagsFile)) {
    $builtinTags = require $builtinTagsFile;
    if (is_array($builtinTags)) {
        foreach ($builtinTags as $t) {
            if (is_array($t) && !empty($t['name'])) $customTagNames[] = $t['name'];
        }
    }
}
$userTagsFile = dirname(__DIR__, 2) . '/custom/tags.php';
if (is_file($userTagsFile)) {
    $userTags = require $userTagsFile;
    if (is_array($userTags)) {
        foreach ($userTags as $t) {
            if (is_array($t) && !empty($t['name'])) $customTagNames[] = $t['name'];
        }
    }
}

// Merge base config with page-specific config
$extraConfig = isset($pageConfigFn) ? $pageConfigFn() : [];
$editorConfig = array_merge([
    'apiUrl' => 'api',
    'csrfToken' => $csrfToken,
    'storagePrefix' => \LiteMD\Config::storagePrefix(),
    'userRole' => $currentUserRole,
    'userName' => $currentUser['username'] ?? '',
    'customTagNames' => array_values(array_unique($customTagNames)),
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
                <!-- Intentionally unescaped: pages pass trusted HTML (e.g. <code>) -->
                <p><?= $pageDesc ?? '' ?></p>
            </div>
<?php if (!$authConfigured): ?>
            <p class="editor-warning">
                No admin users configured. Check <code>admin/admins.htpasswd</code> — it should be auto-created on first run.
            </p>
<?php endif; ?>
<?php if ($currentUser): ?>
            <!-- User menu: icon button + dropdown for password change and logout -->
            <div class="user-menu">
                <button class="user-menu-toggle" id="user-menu-toggle" title="<?= htmlspecialchars($currentUser['username'], ENT_QUOTES, 'UTF-8') ?>">
                    <svg class="user-menu-icon" viewBox="0 0 20 20"><circle cx="10" cy="7" r="3.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M3 18v-1.5C3 13.5 6 11 10 11s7 2.5 7 5.5V18" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                </button>
                <div class="user-menu-dropdown" id="user-menu-dropdown">
                    <div class="user-menu-name"><?= htmlspecialchars($currentUser['username'], ENT_QUOTES, 'UTF-8') ?> <span class="user-menu-role"><?= htmlspecialchars($currentUserRole, ENT_QUOTES, 'UTF-8') ?></span></div>
                    <button class="user-menu-item" id="user-menu-change-pw">Change password</button>
                    <div id="user-menu-pw-form"></div>
                    <button class="user-menu-item user-menu-logout" id="user-menu-logout">Log out</button>
                </div>
            </div>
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
