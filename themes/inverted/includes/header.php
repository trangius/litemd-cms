<?php
declare(strict_types=1);

use LiteMD\ConfigLoader;
use LiteMD\MenuRenderer;

// Inverted header: render core mobile navigation and the desktop sidebar. CSS selects the
// layout; shared control classes keep event handlers working.
$mainMenu = $mainMenu ?? [];
$siteName = $siteName ?? ConfigLoader::get('site_name', 'LiteMD');

// Render the core header for mobile.
require dirname(__DIR__, 3) . '/core/includes/header.php';
?>
<!-- Inverted theme: desktop sidebar with controls, logo, and main menu. -->
<aside class="console-sidebar" aria-label="Main navigation">
    <div class="console-sidebar-inner">

        <!-- Top controls row: user menu + theme toggle, both left-aligned.
             Uses the exact class names from core header.php so the existing
             JS in assets/js/navigation.js attaches handlers correctly. -->
        <div class="console-sidebar-controls">

<?php \LiteMD\Plugin::renderSlot('header-actions', ['isLoggedIn' => $isLoggedIn ?? false, 'currentUser' => $currentUser ?? null]); ?>

            <!-- User account button (rendered by the Users plugin via slot) -->
<?php \LiteMD\Plugin::renderSlot('user-menu', ['isLoggedIn' => $isLoggedIn ?? false, 'currentUser' => $currentUser ?? null]); ?>

            <!-- Light/dark mode toggle -->
<?php include dirname(__DIR__, 3) . '/core/includes/theme-toggle.php'; ?>

        </div>

        <!-- Logo / home link -->
        <div class="console-logo">
            <a href="<?= htmlspecialchars($basePath . '/', ENT_QUOTES, 'UTF-8') ?>">
                <span class="console-prompt">$&nbsp;</span><?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>

        <!-- Main menu as a tree, expanded around the active item -->
        <nav class="console-main-nav" aria-label="Main">
            <?= MenuRenderer::renderTreeMenu($mainMenu, [
                'expandActive' => true,
            ]) ?>
        </nav>

    </div>
</aside>
