<?php
// Core tab definitions come from a shared file so the dashboard (index.php)
// and this top-nav stay in sync without duplicating SVG icon markup.
$coreTabs = require __DIR__ . '/nav-tabs.php';

// Help is pinned to the far right and lives outside the shared list
$helpTab = ['label' => 'Help', 'icon' => '<circle cx="10" cy="10" r="7.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M7.5 8a2.5 2.5 0 0 1 4.5 1.5c0 1.5-2 2-2 3" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><circle cx="10" cy="14.5" r="0.75" fill="currentColor"/>'];

// Merge plugin-registered tabs after core tabs
$pluginTabs = editor_get_plugin_nav_tabs();

// Role hierarchy for filtering both core and plugin tabs
$roleLevel = ['editor' => 0, 'admin' => 1, 'superadmin' => 2];
$userLevel = $roleLevel[$currentUserRole ?? 'editor'] ?? 0;
?>
<nav class="editor-topnav" aria-label="Editor mode">
    <!-- Left scroll arrow (shown by JS when track overflows) -->
    <button type="button" class="scroll-arrow scroll-arrow--left" aria-label="Scroll left" hidden>
        <svg width="12" height="12" viewBox="0 0 12 12"><path d="M8 2L4 6l4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
    </button>

    <!-- Scrollable track: core tabs + plugin tabs -->
    <div class="topnav-track scroll-track">
<?php foreach ($coreTabs as $slug => $tab):
    // Skip tabs the current user's role is too low for
    $requiredLevel = $roleLevel[$tab['role'] ?? 'editor'] ?? 0;
    if ($userLevel < $requiredLevel) continue;
    // The 'href' field overrides the slug — used by the Home tab which links to '.'
    $href = $tab['href'] ?? $slug;
?>
        <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="topnav-btn<?= ($activeTab ?? '') === $slug ? ' is-active' : '' ?>"><svg class="topnav-icon" viewBox="0 0 20 20"><?= $tab['icon'] ?></svg><?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
<?php foreach ($pluginTabs as $tab):
    $slug = $tab['slug'] ?? '';
    if ($slug === '') continue;
    $requiredLevel = $roleLevel[$tab['role'] ?? 'editor'] ?? 0;
    if ($userLevel < $requiredLevel) continue;
?>
        <a href="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>" class="topnav-btn<?= ($activeTab ?? '') === $slug ? ' is-active' : '' ?>"><svg class="topnav-icon" viewBox="0 0 20 20"><?= $tab['icon'] ?? '' ?></svg><?= htmlspecialchars($tab['label'] ?? $slug, ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
    </div>

    <!-- Right scroll arrow (shown by JS when more tabs overflow to the right) -->
    <button type="button" class="scroll-arrow scroll-arrow--right" aria-label="Scroll right" hidden>
        <svg width="12" height="12" viewBox="0 0 12 12"><path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
    </button>

    <!-- Preview pinned to far right: the staged site rendered at /admin/staging -->
    <a href="staging/" target="_blank" rel="noopener" class="topnav-btn topnav-btn--pinned" title="Preview the staged site before publishing"><svg class="topnav-icon" viewBox="0 0 20 20"><path d="M2 10s3-5.5 8-5.5S18 10 18 10s-3 5.5-8 5.5S2 10 2 10z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><circle cx="10" cy="10" r="2.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>Preview</a>

    <!-- Publish pinned to far right (next to Help): copies staging to the public site -->
    <button type="button" id="topnav-publish-btn" class="topnav-btn topnav-btn--pinned" title="Publish staged changes to the public site"><svg class="topnav-icon" viewBox="0 0 20 20"><path d="M10 14V5M6 8.5L10 4.5l4 4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 15.5h12" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>Publish</button>

    <!-- Help pinned to far right -->
    <a href="help" target="_blank" rel="noopener" class="topnav-btn topnav-btn--pinned<?= ($activeTab ?? '') === 'help' ? ' is-active' : '' ?>"><svg class="topnav-icon" viewBox="0 0 20 20"><?= $helpTab['icon'] ?></svg><?= htmlspecialchars($helpTab['label'], ENT_QUOTES, 'UTF-8') ?></a>
</nav>
