<?php
require_once __DIR__ . '/bootstrap.php';

// Auth must happen before the role check (editor_require_auth starts the
// session and stores the authenticated user so editor_current_user works)
editor_require_auth();

// Only admin and superadmin can access the Advanced page
$currentUser = editor_current_user();
$currentUserRole = $currentUser['role'] ?? 'editor';
if ($currentUserRole === 'editor') {
    http_response_code(403);
    echo 'Access denied.';
    exit;
}

$pageTitle = 'Advanced';
$pageDesc = 'Site settings, theme management, and admin users.';
$activeTab = 'advanced';
$pageScripts = ['theme-editor.js', 'advanced-editor.js'];

// Pass preview dark mode flag so preview iframes can be forced light/dark
$pageConfigFn = function () {
    require_once dirname(__DIR__) . '/core/Theme.php';
    \LiteMD\Theme::initFromConfig();
    return ['previewDarkMode' => \LiteMD\Theme::isPreviewDarkMode()];
};

$pageContent = function () use ($currentUserRole) {
?>
        <!-- Sub-tab navigation -->
        <nav class="advanced-tabs" aria-label="Advanced sections">
            <button type="button" class="scroll-arrow scroll-arrow--left" aria-label="Scroll left" hidden>
                <svg width="12" height="12" viewBox="0 0 12 12"><path d="M8 2L4 6l4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
            </button>
            <div class="scroll-track">
                <button class="advanced-tab is-active" data-tab="settings">Settings</button>
                <button class="advanced-tab" data-tab="theme">Theme</button>
<?php if ($currentUserRole === 'superadmin'): ?>
                <button class="advanced-tab" data-tab="plugins">Plugins</button>
<?php endif; ?>
<?php if ($currentUserRole === 'superadmin'): ?>
                <button class="advanced-tab" data-tab="admins">Admins</button>
<?php endif; ?>
<?php foreach (\LiteMD\Plugin::advancedTabs() as $pluginTab): ?>
                <button class="advanced-tab" data-tab="<?= htmlspecialchars($pluginTab['slug'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($pluginTab['label'], ENT_QUOTES, 'UTF-8') ?></button>
<?php endforeach; ?>
            </div>
            <button type="button" class="scroll-arrow scroll-arrow--right" aria-label="Scroll right" hidden>
                <svg width="12" height="12" viewBox="0 0 12 12"><path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
            </button>
        </nav>

        <!-- Settings panel: controls on left, preview on right -->
        <section class="advanced-panel" id="panel-settings">
            <div class="themes-layout">
                <aside class="themes-sidebar">
                    <h2 class="advanced-section-title" style="margin-top:0">Site Settings</h2>
                    <p class="advanced-section-desc">Stored in <code>config.php</code>, applies site-wide.</p>

                    <div class="advanced-form" id="settings-form">
                        <label class="advanced-field">
                            <span class="advanced-label">Site Name</span>
                            <input type="text" id="setting-site_name" class="advanced-input" data-key="site_name">
                            <span class="advanced-hint">Shown in the browser title bar and header.</span>
                        </label>

                        <label class="advanced-field">
                            <span class="advanced-label">Storage Prefix</span>
                            <input type="text" id="setting-storage_prefix" class="advanced-input" data-key="storage_prefix">
                            <span class="advanced-hint">Prefix for localStorage/cookie keys.</span>
                        </label>

                        <label class="advanced-field">
                            <span class="advanced-label">Max Versions</span>
                            <input type="number" id="setting-max_backups" class="advanced-input advanced-input-short" data-key="max_backups">
                            <span class="advanced-hint">Versions kept per file. -1 for unlimited.</span>
                        </label>

                        <label class="advanced-field" style="flex-direction:row;align-items:center;gap:0.5rem">
                            <input type="checkbox" id="setting-preview_dark_mode" data-key="preview_dark_mode" style="width:auto">
                            <span class="advanced-label" style="text-transform:none;letter-spacing:0">Prefer dark mode in preview</span>
                        </label>
                        <span class="advanced-hint" style="margin-top:-0.75rem">Only applies if the active theme supports dark mode.</span>

                        <div class="advanced-actions">
                            <button class="advanced-btn advanced-btn-primary" id="settings-save">Save Settings</button>
                        </div>
                    </div>
                </aside>

                <div class="themes-preview">
                    <iframe id="settings-preview-iframe" class="themes-preview-iframe"></iframe>
                </div>
            </div>
        </section>

        <!-- Theme panel with nested sub-tabs -->
        <section class="advanced-panel" id="panel-theme" hidden>
            <!-- Sub-sub-tab navigation for the theme panel -->
            <nav class="theme-subtabs" aria-label="Theme sections">
                <button type="button" class="scroll-arrow scroll-arrow--left" aria-label="Scroll left" hidden>
                    <svg width="12" height="12" viewBox="0 0 12 12"><path d="M8 2L4 6l4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
                </button>
                <div class="scroll-track">
                    <button class="theme-subtab is-active" data-subtab="themes">Select Theme</button>
                    <button class="theme-subtab" data-subtab="customize">Customize</button>
                    <button class="theme-subtab" data-subtab="css">CSS</button>
                </div>
                <button type="button" class="scroll-arrow scroll-arrow--right" aria-label="Scroll right" hidden>
                    <svg width="12" height="12" viewBox="0 0 12 12"><path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
                </button>
            </nav>

            <!-- Themes browser: sidebar list + preview iframe -->
            <div class="theme-subpanel" id="theme-panel-themes">
                <div class="themes-layout">
                    <aside class="themes-sidebar">
                        <h2 class="advanced-section-title">Themes</h2>
                        <p class="advanced-section-desc">Click to preview. Use "Activate" to apply.</p>
                        <div id="themes-list" class="themes-list">
                            <!-- Populated by JS -->
                        </div>
                    </aside>
                    <div class="themes-preview" id="themes-preview-container">
                        <iframe id="themes-preview-iframe" class="themes-preview-iframe"></iframe>
                    </div>
                </div>
            </div>

            <!-- Customize Theme sub-panel: controls on left, live preview on right -->
            <div class="theme-subpanel" id="theme-panel-customize" hidden>
                <div class="themes-layout">
                    <!-- Left: design controls -->
                    <aside class="themes-sidebar">
                        <div class="advanced-panel-header" style="flex-direction:column;align-items:stretch;gap:0.5rem">
                            <div>
                                <h2 class="advanced-section-title" style="margin-top:0">Customize</h2>
                                <p class="advanced-section-desc">
                                    <span id="design-theme-name"></span>
                                </p>
                            </div>
                            <div class="advanced-actions">
                                <button class="advanced-btn advanced-btn-danger advanced-btn-small" id="design-reset">Reset</button>
                                <button class="advanced-btn advanced-btn-primary advanced-btn-small" id="design-save">Save</button>
                            </div>
                        </div>
                        <div class="advanced-form" id="design-form">
                            <h3 class="advanced-section-subtitle">Colors</h3>
                            <div class="design-grid design-grid-1" id="design-colors"></div>
                            <h3 class="advanced-section-subtitle">Typography</h3>
                            <div class="design-grid design-grid-1" id="design-fonts"></div>
                            <h3 class="advanced-section-subtitle">Shape</h3>
                            <div id="design-shape"></div>
                        </div>
                    </aside>

                    <!-- Right: live preview -->
                    <div class="themes-preview">
                        <iframe id="customize-preview-iframe" class="themes-preview-iframe"></iframe>
                    </div>
                </div>
            </div>

            <!-- CSS sub-panel: editor on left, preview on right -->
            <div class="theme-subpanel" id="theme-panel-css" hidden>
                <div class="themes-layout">
                    <aside class="themes-sidebar themes-sidebar--css">
                        <div class="advanced-panel-header" style="flex-direction:column;align-items:stretch;gap:0.5rem">
                            <div>
                                <h2 class="advanced-section-title" style="margin-top:0">Custom CSS</h2>
                                <p class="advanced-section-desc">Injected after the main stylesheet. Saved to <code>content/custom.css</code>.</p>
                            </div>
                            <div class="advanced-actions">
                                <button class="advanced-btn advanced-btn-primary advanced-btn-small" id="css-save">Save CSS</button>
                            </div>
                        </div>
                        <textarea id="css-editor" class="advanced-code-editor" spellcheck="false" placeholder="/* Add your custom CSS here */"></textarea>
                    </aside>

                    <div class="themes-preview">
                        <iframe id="css-preview-iframe" class="themes-preview-iframe"></iframe>
                    </div>
                </div>
            </div>
        </section>

<?php if ($currentUserRole === 'superadmin'): ?>
        <!-- Admins panel (superadmin only) -->
        <!-- Plugins panel: list available plugins, install/uninstall -->
        <section class="advanced-panel" id="panel-plugins" hidden>
            <div class="advanced-panel-inner">
                <h2 class="advanced-section-title">Plugins</h2>
                <p class="advanced-section-desc">Install or remove plugins. Plugins live in the <code>plugins/</code> folder.</p>
                <table class="plugins-table" id="plugins-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Version</th>
                            <th>Description</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="plugins-tbody">
                        <!-- Populated by JS -->
                    </tbody>
                </table>
                <p class="plugins-empty" id="plugins-empty" hidden>No plugins found. Clone a plugin repo into <code>plugins/</code> to get started.</p>
            </div>
        </section>

        <section class="advanced-panel" id="panel-admins" hidden>
            <div class="advanced-panel-inner">
                <h2 class="advanced-section-title">Admin Users</h2>
                <p class="advanced-section-desc">Manage who can log into the editor and what they can access.</p>

                <!-- Existing admins table -->
                <table class="admins-table" id="admins-table">
                    <thead>
                        <tr>
                            <th>Username</th>
                            <th>Role</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="admins-tbody">
                        <!-- Populated by JS -->
                    </tbody>
                </table>

                <!-- Add admin form (collapsed by default) -->
                <details class="admins-add-details">
                <summary class="advanced-section-subtitle">Add Admin</summary>
                <div class="advanced-form" id="admins-add-form">
                    <label class="advanced-field">
                        <span class="advanced-label">Username</span>
                        <input type="text" id="admin-new-username" class="advanced-input" autocomplete="off">
                    </label>
                    <label class="advanced-field">
                        <span class="advanced-label">Password</span>
                        <input type="password" id="admin-new-password" class="advanced-input" autocomplete="new-password">
                    </label>
                    <label class="advanced-field">
                        <span class="advanced-label">Role</span>
                        <select id="admin-new-role" class="advanced-input advanced-input-short">
                            <option value="editor">editor</option>
                            <option value="admin">admin</option>
                            <option value="superadmin">superadmin</option>
                        </select>
                        <span class="advanced-hint">
                            <b>editor</b> &mdash; content editing only.<br>
                            <b>admin</b> &mdash; content + advanced settings.<br>
                            <b>superadmin</b> &mdash; everything, including managing other admins.
                        </span>
                    </label>
                    <div class="advanced-actions">
                        <button class="advanced-btn advanced-btn-primary" id="admins-add-btn">Add Admin</button>
                    </div>
                </div>
                </details>
            </div>
        </section>
<?php endif; ?>

<?php foreach (\LiteMD\Plugin::advancedTabs() as $pluginTab): ?>
        <!-- Plugin settings panel: <?= htmlspecialchars($pluginTab['label'], ENT_QUOTES, 'UTF-8') ?> -->
        <section class="advanced-panel" id="panel-<?= htmlspecialchars($pluginTab['slug'], ENT_QUOTES, 'UTF-8') ?>" hidden>
            <div class="advanced-panel-inner">
<?php if (!empty($pluginTab['file']) && is_file($pluginTab['file'])): ?>
<?php include $pluginTab['file']; ?>
<?php else: ?>
            <p>Settings file not found.</p>
<?php endif; ?>
            </div>
        </section>
<?php endforeach; ?>

        <!-- Setup form modal (shown when a plugin defines setup_fields) -->
        <div class="plugin-modal-overlay" id="plugin-setup-overlay" hidden>
            <div class="plugin-modal">
                <h3 class="plugin-modal-title">Install <span id="plugin-setup-name"></span></h3>
                <form id="plugin-setup-form" class="plugin-setup-form"></form>
                <div class="plugin-modal-buttons">
                    <button class="advanced-btn" id="plugin-setup-cancel">Cancel</button>
                    <button class="advanced-btn advanced-btn-primary" id="plugin-setup-confirm">Install</button>
                </div>
            </div>
        </div>

        <!-- Uninstall confirmation modal -->
        <div class="plugin-modal-overlay" id="plugin-modal-overlay" hidden>
            <div class="plugin-modal">
                <h3 class="plugin-modal-title">Uninstall <span id="plugin-modal-name"></span></h3>
                <p>The following actions will be performed:</p>
                <ul class="plugin-modal-actions" id="plugin-modal-actions"></ul>
                <div class="plugin-modal-buttons">
                    <button class="advanced-btn" id="plugin-modal-cancel">Cancel</button>
                    <button class="advanced-btn advanced-btn-danger" id="plugin-modal-confirm">Uninstall</button>
                </div>
            </div>
        </div>

<?php };

require __DIR__ . '/includes/layout.php';
