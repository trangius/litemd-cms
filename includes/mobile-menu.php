<?php
declare(strict_types=1);

use LiteMD\MenuRenderer;

// Initialize menu data with safe defaults and create a working copy of the
// main menu that can be modified for mobile-specific rendering
$mainMenu = $mainMenu ?? [];
$courseMenu = $courseMenu ?? [];
$mobileMainMenu = $mainMenu;

// Set up the course trigger button defaults. The course trigger is a special
// menu item in the mobile main menu that, when tapped, slides in the course
// sub-menu instead of navigating directly.
$courseTriggerLabel = 'Course';
$courseTriggerUrl = $courseMenu[0]['url'] ?? '/course';
$courseTriggerAttached = false;

// If a course menu exists, try to find a matching item in the main menu by URL
// and attach a courseTrigger flag to it. This turns that main-menu link into a
// button that opens the course sub-menu on mobile instead of navigating away.
if (!empty($courseMenu)) {
    $courseTriggerLabel = $courseMenu[0]['title'] ?? $courseTriggerLabel;
    $courseTriggerUrl = $courseMenu[0]['url'] ?? $courseTriggerUrl;

    foreach ($mobileMainMenu as &$item) {
        if (($item['url'] ?? '') === $courseTriggerUrl) {
            $item['courseTrigger'] = [
                'url' => $courseTriggerUrl,
            ];
            $courseTriggerLabel = $item['title'] ?? $courseTriggerLabel;
            $courseTriggerAttached = true;
            break;
        }
    }
    unset($item);
}

// Render the main menu as a tree list for the mobile panel, with course
// trigger data-attributes enabled so JS can handle the slide transition
$mainMenuHtml = MenuRenderer::renderTreeMenu($mobileMainMenu, [
    'expandActive' => false,
    'enableCourseTriggerAttributes' => true,
]);

// Fallback: if no existing main-menu item matched the course URL, inject a
// standalone course trigger button at the top of the main menu list
if (!empty($courseMenu) && !$courseTriggerAttached) {
    $courseTriggerLi = '<li class="tree-item">' .
        '<button class="tree-link course-trigger" data-action="show-course-menu" data-course-url="' . htmlspecialchars($courseTriggerUrl, ENT_QUOTES, 'UTF-8') . '">' .
        htmlspecialchars($courseTriggerLabel, ENT_QUOTES, 'UTF-8') .
        '</button>' .
        '</li>';

    if ($mainMenuHtml !== '') {
        $mainMenuHtml = preg_replace('/^<ul([^>]*)>/', '<ul$1>' . $courseTriggerLi, $mainMenuHtml, 1) ?? $mainMenuHtml;
    } else {
        $mainMenuHtml = '<ul class="tree-list">' . $courseTriggerLi . '</ul>';
    }
}

// Render the course menu tree for the mobile slide-in course view
$courseMenuHtml = MenuRenderer::renderTreeMenu($courseMenu, [
    'toggleButtonLabel' => 'Toggle course submenu',
]);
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

    <!-- Course Tree View -->
    <nav class="mobile-menu-content" data-menu-view="course" aria-hidden="true">
        <?php if ($courseMenuHtml !== ''): ?>
        <p class="mobile-menu-heading" aria-hidden="false">Course Menu</p>
        <?php endif; ?>
        <?= $courseMenuHtml ?>
    </nav>
</aside>
