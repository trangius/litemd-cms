<?php
declare(strict_types=1);

use LiteMD\ConfigLoader;
use LiteMD\MenuRenderer;

// Guard against undefined variables when this partial is included outside
// the normal front controller flow; provide safe defaults
$mainMenu = $mainMenu ?? [];
$siteName = $siteName ?? ConfigLoader::get('site_name', 'LiteMD');
?>
<!-- Header Navigation -->
<header class="site-header">
    <div class="header-container">

        <!-- Site logo / home link -->
        <div class="logo">
            <h1><a href="<?= htmlspecialchars($basePath . '/', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?></a></h1>
        </div>

        <div class="header-actions">

            <!-- Desktop main navigation rendered from the menu data structure -->
            <nav class="main-nav" aria-label="Main navigation">
                <?= MenuRenderer::renderHeaderMenu($mainMenu) ?>
            </nav>

<?php \LiteMD\Plugin::renderSlot('header-actions', ['isLoggedIn' => $isLoggedIn ?? false, 'currentUser' => $currentUser ?? null]); ?>

            <!-- User account button (rendered by the Users plugin via slot) -->
<?php \LiteMD\Plugin::renderSlot('user-menu', ['isLoggedIn' => $isLoggedIn ?? false, 'currentUser' => $currentUser ?? null]); ?>

            <!-- Theme toggle button: switches between light (sun) and dark (moon) mode -->
<?php include __DIR__ . '/theme-toggle.php'; ?>

            <!-- Hamburger button: opens the mobile menu panel on small screens -->
            <button class="hamburger-btn" type="button" aria-label="Toggle menu" aria-expanded="false">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
    </div>
</header>
