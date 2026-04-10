<?php
$pageTitle = 'Advanced';
$pageHeading = 'Advanced';
$pageDesc = 'Site settings, custom CSS, and custom shortcode tags.';
$activeTab = 'advanced';
$pageScripts = ['advanced-editor.js'];

$pageContent = function () {
?>
        <!-- Sub-tab navigation -->
        <nav class="advanced-tabs" aria-label="Advanced sections">
            <button class="advanced-tab is-active" data-tab="settings">Settings</button>
            <button class="advanced-tab" data-tab="css">CSS</button>
            <button class="advanced-tab" data-tab="custom-tags">Custom Tags</button>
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
                        <span class="advanced-label">Admin Title</span>
                        <input type="text" id="setting-admin_title" class="advanced-input" data-key="admin_title">
                        <span class="advanced-hint">Prefix for admin page titles.</span>
                    </label>

                    <label class="advanced-field">
                        <span class="advanced-label">Auth Realm</span>
                        <input type="text" id="setting-auth_realm" class="advanced-input" data-key="auth_realm">
                        <span class="advanced-hint">Text shown in the HTTP Basic auth popup.</span>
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

        <!-- CSS panel -->
        <section class="advanced-panel" id="panel-css" hidden>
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
        </section>

        <!-- Custom Tags panel -->
        <section class="advanced-panel" id="panel-custom-tags" hidden>
            <div class="advanced-panel-inner">
                <h2 class="advanced-section-title">Custom Tags</h2>
                <p class="advanced-section-desc">
                    Define custom shortcode tags that wrap content in HTML.
                    Use <code>&lt;mytag&gt;...&lt;/mytag&gt;</code> in your markdown pages.
                    Saved to <code>content/custom-tags.json</code>.
                </p>

                <div class="custom-tags-list" id="custom-tags-list">
                    <!-- Populated by JS -->
                </div>

                <div class="advanced-actions">
                    <button class="advanced-btn" id="custom-tag-add">+ Add Tag</button>
                    <button class="advanced-btn advanced-btn-primary" id="custom-tags-save">Save Tags</button>
                </div>
            </div>
        </section>
<?php };

require __DIR__ . '/includes/layout.php';
