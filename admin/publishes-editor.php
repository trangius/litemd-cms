<?php
$pageTitle = 'Publish History';
$pageDesc = 'Every publish to the public site — expand one to see what changed, view diffs, or restore it to staging.';
$activeTab = 'publishes';
$pageScripts = ['publishes-editor.js'];

$pageContent = function () {
?>
        <div id="publishes-list" class="publishes-list">
            <div class="history-empty">Loading…</div>
        </div>
<?php
};

require __DIR__ . '/includes/layout.php';
