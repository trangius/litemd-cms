<?php
declare(strict_types=1);

use LiteMD\ConfigLoader;
use LiteMD\MenuRenderer;

// Console theme header override. Renders BOTH the core header AND the
// console-specific vertical left sidebar — CSS decides which is visible
// based on viewport width. On mobile (below 1025px) the core .site-header
// and mobile-menu machinery show up and everything behaves exactly like the
// ocean / papyrus themes (the desktop-only restructured layout is hidden).
// On desktop, the console-sidebar replaces the core header visually.
//
// The class names on the user menu and theme toggle elements are preserved
// exactly from the core header so the existing public-site JS
// (navigation.js) still wires up the dropdown, login form, and toggle.
$mainMenu = $mainMenu ?? [];
$siteName = $siteName ?? ConfigLoader::get('site_name', 'LiteMD');

// Emit the core .site-header markup first so the mobile layout has
// something to render (hamburger, core main-nav, etc.). dirname(__DIR__, 3)
// walks up from this file: includes -> inverted -> themes -> root.
require dirname(__DIR__, 3) . '/core/includes/header.php';
?>
<!-- Console theme: vertical left sidebar with top controls + logo + main menu -->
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
