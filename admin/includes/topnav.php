<?php
$tabs = [
    'editor'  => ['label' => 'Pages',   'icon' => '<path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="10" x2="14" y2="10" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="13" x2="12" y2="13" stroke="currentColor" stroke-width="1.5"/>'],
    'menus'   => ['label' => 'Menus',    'icon' => '<line x1="3" y1="5" x2="17" y2="5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="10" x2="17" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="15" x2="17" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>'],
    'images'  => ['label' => 'Images',   'icon' => '<rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>'],
    'files'   => ['label' => 'Files',    'icon' => '<path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/>'],
    'members'  => ['label' => 'Members',  'icon' => '<circle cx="10" cy="7" r="3" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M4 17v-1a6 6 0 0 1 12 0v1" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>'],
    'advanced' => ['label' => 'Advanced', 'icon' => '<circle cx="10" cy="10" r="2" fill="currentColor"/><circle cx="10" cy="10" r="6" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="10" y1="2" x2="10" y2="4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="10" y1="16" x2="10" y2="18" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="2" y1="10" x2="4" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="16" y1="10" x2="18" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>'],
    'help'     => ['label' => 'Help',     'icon' => '<circle cx="10" cy="10" r="7.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M7.5 8a2.5 2.5 0 0 1 4.5 1.5c0 1.5-2 2-2 3" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><circle cx="10" cy="14.5" r="0.75" fill="currentColor"/>'],
];
?>
<nav class="editor-topnav" aria-label="Editor mode">
<?php foreach ($tabs as $href => $tab): ?>
<?php // Hide the Advanced tab from editor users (only admin/superadmin can see it)
if ($href === 'advanced' && ($currentUserRole ?? 'editor') === 'editor') continue; ?>
    <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="topnav-btn<?= ($activeTab ?? '') === $href ? ' is-active' : '' ?>"><svg class="topnav-icon" viewBox="0 0 20 20"><?= $tab['icon'] ?></svg><?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?></a>
<?php endforeach; ?>
</nav>
