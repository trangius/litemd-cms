<?php
$pageTitle = 'Menu Editor';
$pageHeading = 'Menu Editor';
$pageDesc = 'Edit site navigation menus visually.';
$activeTab = 'menus';
$pageScripts = ['menus-editor.js'];

$pageContent = function () {
?>
        <section class="menu-editor">
            <div class="menu-editor-toolbar">
                <div class="menu-toolbar-left">
                    <label for="menu-file-select">Menu file:</label>
                    <select id="menu-file-select">
                        <!-- Populated dynamically from discovered menu files -->
                    </select>
                    <div class="menu-overflow-wrapper">
                        <button id="menu-overflow-btn" type="button" class="menu-overflow-btn" aria-label="Menu actions" aria-expanded="false">&#x22EE;</button>
                        <div class="menu-overflow-popover" id="menu-overflow-popover" hidden>
                            <button id="menu-create-btn" type="button">New menu</button>
                            <button id="menu-delete-btn" type="button" class="danger" disabled>Delete menu</button>
                        </div>
                    </div>
                    <span id="menu-dirty-indicator" aria-live="polite"></span>
                </div>
                <div class="menu-toolbar-actions">
                    <button id="menu-reload-btn" type="button"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M3 10a7 7 0 0 1 13-3.5M17 10a7 7 0 0 1-13 3.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M16 3v4h-4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 17v-4h4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Reload</button>
                    <button id="menu-save-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M15 17H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h8l4 4v8a2 2 0 0 1-2 2z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M6 3v4h7V3" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="6" y="11" width="8" height="4" rx="0.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>Save Menu</button>
                </div>
            </div>

            <div class="menu-editor-layout">
                <aside class="menu-tree-panel">
                    <div class="sidebar-header">
                        <span class="menu-tree-label">Menu Items</span>
                        <button id="menu-add-btn" type="button" class="sidebar-action-btn" title="Add page to menu"><svg class="toolbar-icon" viewBox="0 0 20 20"><line x1="3" y1="5" x2="11" y2="5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="10" x2="9" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="3" y1="15" x2="11" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="15" y1="7" x2="15" y2="13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="12" y1="10" x2="18" y2="10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>New menu item</button>
                    </div>
                    <ul id="menu-tree"></ul>
                </aside>

                <section class="menu-details-panel">
                    <h3>Selected Menu Item</h3>
                    <div class="menu-form-row">
                        <label for="menu-item-title">Title</label>
                        <input id="menu-item-title" type="text" placeholder="Menu title">
                    </div>
                    <div class="menu-form-row">
                        <label for="menu-item-path">Page</label>
                        <select id="menu-item-path"></select>
                    </div>
                    <div class="menu-actions-row">
                        <button id="menu-move-up-btn" type="button"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M10 4v12M5 9l5-5 5 5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Move Up</button>
                        <button id="menu-move-down-btn" type="button"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M10 16V4M5 11l5 5 5-5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Move Down</button>
                        <button id="menu-remove-btn" type="button" class="danger"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M5 6h10l-1 11H6L5 6z" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="3" y1="6" x2="17" y2="6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M8 6V4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>Remove</button>
                    </div>

                    <p class="menu-help-text">Select an item in the tree to edit. Use "+ New menu item" to add pages.</p>
                </section>
            </div>

        </section>
<?php };

$pageAfterShell = function () {
?>
    <!-- Add Menu Item Modal -->
    <div class="create-modal-overlay" id="add-menu-modal" hidden>
        <div class="create-modal">
            <h3>Add Page to Menu</h3>

            <label class="add-menu-checkbox-row">
                <input type="checkbox" id="add-menu-show-all">
                Show pages already in menu
            </label>

            <div class="create-modal-tree" id="add-menu-page-list"></div>

            <p class="create-modal-hint" id="add-menu-hint"></p>

            <div class="create-modal-actions">
                <button type="button" id="add-menu-cancel" class="create-modal-btn">Cancel</button>
                <button type="button" id="add-menu-add-child" class="create-modal-btn" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M6 4v8h8" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><line x1="14" y1="8" x2="14" y2="16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="10" y1="12" x2="18" y2="12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add as Child</button>
                <button type="button" id="add-menu-add-root" class="create-modal-btn create-modal-btn-primary" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><line x1="10" y1="4" x2="10" y2="16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="4" y1="10" x2="16" y2="10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add as Root</button>
            </div>
        </div>
    </div>
<?php };

require __DIR__ . '/includes/layout.php';
