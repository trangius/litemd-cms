<?php
declare(strict_types=1);

use LiteMD\MenuRenderer;

// Initialize menu data with safe defaults and create a working copy of the
// main menu that can be modified for mobile-specific rendering
$mainMenu = $mainMenu ?? [];
$sidebarMenus = $sidebarMenus ?? [];
$mobileMainMenu = $mainMenu;

// For each sidebar menu, try to find a matching item in the main menu by URL
// (comparing against the sidebar's first item). If found, attach a sidebarTrigger
// flag so that item becomes a button that slides in the sidebar view on mobile.
$sidebarTriggersAttached = [];

foreach ($sidebarMenus as $sidebarKey => $sidebar) {
    $sidebarItems = $sidebar['items'] ?? [];
    if (empty($sidebarItems)) {
        continue;
    }

    $triggerUrl = $sidebarItems[0]['url'] ?? '';
    $triggerLabel = $sidebarItems[0]['title'] ?? ($sidebar['label'] ?? $sidebarKey);
    $attached = false;

    // Look for a main menu item whose URL matches the sidebar's first item
    foreach ($mobileMainMenu as &$item) {
        if (($item['url'] ?? '') === $triggerUrl) {
            $item['sidebarTrigger'] = [
                'url' => $triggerUrl,
                'key' => $sidebarKey,
            ];
            $triggerLabel = $item['title'] ?? $triggerLabel;
            $attached = true;
            break;
        }
    }
    unset($item);

    $sidebarTriggersAttached[$sidebarKey] = [
        'attached' => $attached,
        'label'    => $triggerLabel,
        'url'      => $triggerUrl,
    ];
}

// Render the main menu as a tree list for the mobile panel, with sidebar
// trigger data-attributes enabled so JS can handle the slide transition
$mainMenuHtml = MenuRenderer::renderTreeMenu($mobileMainMenu, [
    'expandActive' => true,
    'enableSidebarTriggerAttributes' => true,
]);

// Fallback: for each sidebar whose trigger was NOT attached to an existing
// main-menu item, inject a standalone trigger button at the top of the list
foreach ($sidebarTriggersAttached as $sidebarKey => $triggerInfo) {
    if ($triggerInfo['attached']) {
        continue;
    }

    $triggerLi = '<li class="tree-item">' .
        '<button class="tree-link sidebar-trigger"' .
        ' data-action="show-sidebar-menu"' .
        ' data-sidebar-key="' . htmlspecialchars($sidebarKey, ENT_QUOTES, 'UTF-8') . '"' .
        ' data-sidebar-url="' . htmlspecialchars($triggerInfo['url'], ENT_QUOTES, 'UTF-8') . '">' .
        htmlspecialchars($triggerInfo['label'], ENT_QUOTES, 'UTF-8') .
        '</button>' .
        '</li>';

    if ($mainMenuHtml !== '') {
        // Splice the trigger <li> right after the opening <ul...> tag using plain
        // string ops instead of preg_replace to avoid backreference injection
        // (e.g. $0-$99 in $triggerLi being interpreted as capture groups).
        $insertPos = strpos($mainMenuHtml, '>');
        if ($insertPos !== false) {
            $mainMenuHtml = substr($mainMenuHtml, 0, $insertPos + 1) . $triggerLi . substr($mainMenuHtml, $insertPos + 1);
        }
    } else {
        $mainMenuHtml = '<ul class="tree-list">' . $triggerLi . '</ul>';
    }
}
?>
<!-- Mobile Menu Overlay -->
<div class="mobile-overlay" aria-hidden="true"></div>

<!-- Mobile Menu Panel -->
<aside class="mobile-menu-panel" aria-label="Mobile navigation">
    <div class="mobile-menu-header">
        <button class="back-btn" type="button" aria-label="Back to main menu">
            <svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true">
                <path d="M10 2L4 8l6 6" stroke="currentColor" stroke-width="2" fill="none"/>
            </svg>
            Back to Main Menu
        </button>
    </div>

    <!-- Main Menu View -->
    <nav class="mobile-menu-content" data-menu-view="main">
        <?php if ($mainMenuHtml !== ''): ?>
        <p class="mobile-menu-heading" aria-hidden="false">Main Menu</p>
        <?php endif; ?>
        <?= $mainMenuHtml ?>
    </nav>

<?php
// Render a slide-in view for each sidebar menu
foreach ($sidebarMenus as $sidebarKey => $sidebar):
    $sidebarItems = $sidebar['items'] ?? [];
    if (empty($sidebarItems)) {
        continue;
    }
    $sidebarLabel = $sidebar['label'] ?? $sidebarKey;
    $sidebarHtml = MenuRenderer::renderTreeMenu($sidebarItems, [
        'toggleButtonLabel' => 'Toggle submenu',
    ]);
?>
    <!-- Sidebar View: <?= htmlspecialchars($sidebarLabel, ENT_QUOTES, 'UTF-8') ?> -->
    <nav class="mobile-menu-content" data-menu-view="<?= htmlspecialchars($sidebarKey, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true">
        <?php if ($sidebarHtml !== ''): ?>
        <p class="mobile-menu-heading" aria-hidden="false"><?= htmlspecialchars($sidebarLabel, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?= $sidebarHtml ?>
    </nav>
<?php endforeach; ?>
</aside>
