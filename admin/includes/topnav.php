<?php
// Core tab definitions (Help is separated and pinned to the far right)
$coreTabs = [
    'editor'   => ['label' => 'Pages',    'icon' => '<path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="10" x2="14" y2="10" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="13" x2="12" y2="13" stroke="currentColor" stroke-width="1.5"/>'],
    'menus'    => ['label' => 'Menus',     'icon' => '<line x1="3" y1="5" x2="17" y2="5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="10" x2="17" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="15" x2="17" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>'],
    'images'   => ['label' => 'Images',    'icon' => '<rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>'],
    'files'    => ['label' => 'Files',     'icon' => '<path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/>'],
    'members'  => ['label' => 'Members',   'icon' => '<circle cx="10" cy="7" r="3" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M4 17v-1a6 6 0 0 1 12 0v1" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>'],
    'advanced' => ['label' => 'Advanced',  'icon' => '<path d="M8.3 2h3.4l.5 2.3a6 6 0 0 1 1.7 1l2.1-.9 1.7 3-1.6 1.4a6 6 0 0 1 0 2l1.6 1.4-1.7 3-2.1-.9a6 6 0 0 1-1.7 1L11.7 18H8.3l-.5-2.3a6 6 0 0 1-1.7-1l-2.1.9-1.7-3 1.6-1.4a6 6 0 0 1 0-2L2.3 7.8 4 4.8l2.1.9a6 6 0 0 1 1.7-1z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><circle cx="10" cy="10" r="2.5" fill="none" stroke="currentColor" stroke-width="1.5"/>',  'role' => 'admin'],
];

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
<?php foreach ($coreTabs as $href => $tab):
    // Skip tabs the current user's role is too low for
    $requiredLevel = $roleLevel[$tab['role'] ?? 'editor'] ?? 0;
    if ($userLevel < $requiredLevel) continue;
?>
        <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="topnav-btn<?= ($activeTab ?? '') === $href ? ' is-active' : '' ?>"><svg class="topnav-icon" viewBox="0 0 20 20"><?= $tab['icon'] ?></svg><?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?></a>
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

    <!-- Help pinned to far right -->
    <a href="help" class="topnav-btn topnav-btn--pinned<?= ($activeTab ?? '') === 'help' ? ' is-active' : '' ?>"><svg class="topnav-icon" viewBox="0 0 20 20"><?= $helpTab['icon'] ?></svg><?= htmlspecialchars($helpTab['label'], ENT_QUOTES, 'UTF-8') ?></a>
</nav>
