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
$pageHeading = 'Advanced';
$pageDesc = 'Site settings, theme management, and admin users.';
$activeTab = 'advanced';
$pageScripts = ['theme-editor.js', 'advanced-editor.js'];

$pageContent = function () use ($currentUserRole) {
?>
        <!-- Sub-tab navigation -->
        <nav class="advanced-tabs" aria-label="Advanced sections">
            <button class="advanced-tab is-active" data-tab="settings">Settings</button>
            <button class="advanced-tab" data-tab="theme">Theme</button>
<?php if ($currentUserRole === 'superadmin'): ?>
            <button class="advanced-tab" data-tab="admins">Admins</button>
<?php endif; ?>
        </nav>

        <!-- Settings panel -->
        <section class="advanced-panel" id="panel-settings">
            <div class="advanced-panel-inner">
                <h2 class="advanced-section-title">Site Settings</h2>
                <p class="advanced-section-desc">These settings are stored in <code>config.php</code> and apply site-wide.</p>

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
                        <span class="advanced-label">Max Backups</span>
                        <input type="number" id="setting-max_backups" class="advanced-input advanced-input-short" data-key="max_backups">
                        <span class="advanced-hint">Per-file backup limit. -1 for unlimited.</span>
                    </label>

                    <label class="advanced-field">
                        <span class="advanced-label">Max Log Lines</span>
                        <input type="number" id="setting-max_log_lines" class="advanced-input advanced-input-short" data-key="max_log_lines">
                        <span class="advanced-hint">Editor log line limit. -1 for unlimited.</span>
                    </label>

                    <div class="advanced-actions">
                        <button class="advanced-btn advanced-btn-primary" id="settings-save">Save Settings</button>
                    </div>
                </div>
            </div>
        </section>

        <!-- Theme panel with nested sub-tabs -->
        <section class="advanced-panel" id="panel-theme" hidden>
            <!-- Sub-sub-tab navigation for the theme panel -->
            <nav class="theme-subtabs" aria-label="Theme sections">
                <button class="theme-subtab is-active" data-subtab="themes">Themes</button>
                <button class="theme-subtab" data-subtab="customize">Customize Theme</button>
                <button class="theme-subtab" data-subtab="css">CSS</button>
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

            <!-- Customize Theme sub-panel -->
            <div class="theme-subpanel" id="theme-panel-customize" hidden>
                <div class="advanced-panel-inner advanced-panel-design">
                    <div class="advanced-panel-header">
                        <div>
                            <h2 class="advanced-section-title">Customize Theme</h2>
                            <p class="advanced-section-desc">
                                Visual overrides for the active theme. Saved per-theme to <code>design.json</code>.
                                <span id="design-theme-name"></span>
                            </p>
                        </div>
                        <div class="advanced-actions">
                            <button class="advanced-btn advanced-btn-danger" id="design-reset">Reset to Defaults</button>
                            <button class="advanced-btn advanced-btn-primary" id="design-save">Save Design</button>
                        </div>
                    </div>
                    <div class="advanced-form" id="design-form">
                        <h3 class="advanced-section-subtitle">Colors</h3>
                        <div class="design-grid" id="design-colors"></div>
                        <h3 class="advanced-section-subtitle">Typography</h3>
                        <div class="design-grid design-grid-2" id="design-fonts"></div>
                        <h3 class="advanced-section-subtitle">Shape</h3>
                        <div id="design-shape"></div>
                    </div>
                </div>
            </div>

            <!-- CSS sub-panel -->
            <div class="theme-subpanel" id="theme-panel-css" hidden>
                <div class="advanced-panel-inner advanced-panel-editor">
                    <div class="advanced-panel-header">
                        <div>
                            <h2 class="advanced-section-title">Custom CSS</h2>
                            <p class="advanced-section-desc">Injected into the public site after the main stylesheet. Saved to <code>content/custom.css</code>.</p>
                        </div>
                        <div class="advanced-actions">
                            <button class="advanced-btn advanced-btn-primary" id="css-save">Save CSS</button>
                        </div>
                    </div>
                    <textarea id="css-editor" class="advanced-code-editor" spellcheck="false" placeholder="/* Add your custom CSS here */"></textarea>
                </div>
            </div>
        </section>

<?php if ($currentUserRole === 'superadmin'): ?>
        <!-- Admins panel (superadmin only) -->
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

<?php };

require __DIR__ . '/includes/layout.php';
