<?php
$pageTitle = 'Edit Pages';
$pageDesc = 'Edit markdown in <code>/content/staging</code> with preview and version history on save.';
$activeTab = 'editor';
// Load component factories before the deferred editor entry script.
$pageScripts = [
    'vendor/codemirror-bundle.js', 'file-browser.js', 'media-picker.js',
    'pages/editor-view.js', 'pages/documents.js', 'pages/merge.js',
    'pages/preview.js', 'pages/history.js', 'pages/toolbar.js', 'pages-editor.js',
];

// Called by layout after $basePath is set — returns extra config keys
$pageConfigFn = function () use (&$basePath) {
    require_once dirname(__DIR__) . '/core/Theme.php';

    $prefix = $basePath === '' ? '' : $basePath;

    // Theme tokens are now in the theme's custom.css — no inline style needed.
    // Just collect the CSS files for the preview iframe.
    \LiteMD\Theme::initFromConfig();
    $extraCssHrefs = \LiteMD\Theme::collectCssHrefs($prefix, true);

    // Include plugin assets (e.g. glossary tooltips, gallery grid) so plugin
    // markup renders in the preview iframe the same way as on the public site.
    // Plugins are already registered — layout.php loads bootstrap.php first.
    $extraCssHrefs = array_merge($extraCssHrefs, \LiteMD\Plugin::assets('css'));
    $pluginJsSrcs = \LiteMD\Plugin::assets('js');

    // Cache-bust the base stylesheet by its modification time so edits to
    // styles.css show up in the preview iframe immediately (the theme/custom
    // CSS above is already busted via collectCssHrefs's second argument).
    $baseCss = dirname(__DIR__) . '/core/assets/css/styles.css';
    $baseCssVer = is_file($baseCss) ? '?v=' . filemtime($baseCss) : '';

    return [
        'previewCssHref' => $prefix . '/core/assets/css/styles.css' . $baseCssVer,
        // The preview iframe resolves relative URLs (images/x.png) under
        // /admin/staging/ so media shows the staged version, not the published one
        'previewBaseHref' => $prefix . '/admin/staging/',
        'previewExtraCssHrefs' => $extraCssHrefs,
        'previewPluginJsSrcs' => $pluginJsSrcs,
        'previewDarkMode' => \LiteMD\Theme::isPreviewDarkMode(),
        'imagesBaseUrl' => $prefix . '/admin/staging/images/',
        'filesBaseUrl' => $prefix . '/admin/staging/files/',
    ];
};

$pageContent = function () {
?>
        <div class="editor-layout">
            <aside class="editor-sidebar">
                <div id="pages-browser-container"></div>
                <!-- Trash: lists deleted files from the version store, with restore -->
                <button type="button" id="deleted-files-btn" class="deleted-files-btn"><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M4 6h12M8 6V4.5A1.5 1.5 0 0 1 9.5 3h1A1.5 1.5 0 0 1 12 4.5V6M6 6l.8 10.2A1.5 1.5 0 0 0 8.3 17.5h3.4a1.5 1.5 0 0 0 1.5-1.3L14 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Deleted files</button>
            </aside>

            <section class="editor-main">
                <!-- Open-file tabs. Uses the shared scrollable-nav mechanism
                     (.scroll-arrow / .scroll-track + EditorUtils.initScrollableNav):
                     the arrows appear only when the tabs overflow the row. -->
                <div class="editor-tabs" id="editor-tabs">
                    <button type="button" class="scroll-arrow scroll-arrow--left" aria-label="Scroll tabs left" hidden>
                        <svg width="12" height="12" viewBox="0 0 12 12"><path d="M8 2L4 6l4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
                    </button>
                    <div class="scroll-track" id="tab-strip"></div>
                    <button type="button" class="scroll-arrow scroll-arrow--right" aria-label="Scroll tabs right" hidden>
                        <svg width="12" height="12" viewBox="0 0 12 12"><path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
                    </button>
                </div>

                <div class="editor-toolbar">
                    <div class="toolbar-left">
                        <strong id="current-file">No file selected</strong>
                        <span id="dirty-indicator" aria-live="polite"></span>
                    </div>
                    <div class="toolbar-actions">
                        <button id="toggle-preview-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M1 10s3.5-7 9-7 9 7 9 7-3.5 7-9 7-9-7-9-7z" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="10" cy="10" r="3" fill="none" stroke="currentColor" stroke-width="1.5"/></svg><span class="toggle-label">Hide Preview</span></button>
                        <button id="history-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><circle cx="10" cy="10" r="7" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10 6v4l3 2" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Versions</button>
                        <button id="save-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M15 17H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h8l4 4v8a2 2 0 0 1-2 2z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M6 3v4h7V3" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="6" y="11" width="8" height="4" rx="0.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>Save</button>
                    </div>
                </div>

                <div class="editor-format-toolbar" id="format-toolbar">
                    <button type="button" data-action="bold" title="Bold"><svg viewBox="0 0 20 20" width="16" height="16"><path d="M5 3h5a4 4 0 0 1 0 8H5zm0 8h6a4 4 0 0 1 0 8H5z" fill="none" stroke="currentColor" stroke-width="2"/></svg></button>
                    <button type="button" data-action="italic" title="Italic"><svg viewBox="0 0 20 20" width="16" height="16"><line x1="12" y1="3" x2="8" y2="17" stroke="currentColor" stroke-width="2"/><line x1="7" y1="3" x2="13" y2="3" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="17" x2="12" y2="17" stroke="currentColor" stroke-width="1.5"/></svg></button>
                    <button type="button" data-action="link" title="Link"><svg viewBox="0 0 20 20" width="16" height="16"><path d="M8 12l4-4" stroke="currentColor" stroke-width="1.5"/><path d="M11 7l1-1a3 3 0 0 1 4 4l-1 1" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M9 13l-1 1a3 3 0 0 1-4-4l1-1" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg></button>
                    <button type="button" data-action="image" title="Insert Image"><svg viewBox="0 0 20 20" width="16" height="16"><rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg></button>
                    <button type="button" data-action="file" title="Insert File Link"><svg viewBox="0 0 20 20" width="16" height="16"><path d="M4 3h8l4 4v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="7" y1="11" x2="13" y2="11" stroke="currentColor" stroke-width="1.2" stroke-linecap="round"/><line x1="7" y1="14" x2="11" y2="14" stroke="currentColor" stroke-width="1.2" stroke-linecap="round"/></svg></button>
                    <button type="button" data-action="heading" title="Heading"><svg viewBox="0 0 20 20" width="16" height="16"><path d="M4 3v14M16 3v14M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
                    <button type="button" data-action="list" title="List"><svg viewBox="0 0 20 20" width="16" height="16"><circle cx="4" cy="5" r="1.5" fill="currentColor"/><circle cx="4" cy="10" r="1.5" fill="currentColor"/><circle cx="4" cy="15" r="1.5" fill="currentColor"/><line x1="8" y1="5" x2="17" y2="5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="8" y1="10" x2="17" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><line x1="8" y1="15" x2="17" y2="15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg></button>
                    <button type="button" data-action="hr" title="Horizontal Rule"><svg viewBox="0 0 20 20" width="16" height="16"><line x1="2" y1="10" x2="18" y2="10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
                    <span class="format-separator"></span>
                    <button type="button" data-action="hero" title="Hero Section"><svg viewBox="0 0 20 20" width="16" height="16"><rect x="2" y="3" width="16" height="14" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="6" y1="8" x2="14" y2="8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="7" y1="12" x2="13" y2="12" stroke="currentColor" stroke-width="1" stroke-linecap="round"/></svg></button>
                    <button type="button" data-action="cards" title="Cards"><svg viewBox="0 0 20 20" width="16" height="16"><rect x="1" y="3" width="8" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><rect x="11" y="3" width="8" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><rect x="1" y="11" width="8" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><rect x="11" y="11" width="8" height="6" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/></svg></button>
                    <button type="button" data-action="btn" title="Button Link"><svg viewBox="0 0 20 20" width="16" height="16"><rect x="2" y="6" width="16" height="8" rx="3" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="7" y1="10" x2="13" y2="10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg></button>

                </div>

                <div class="editor-panes">
                    <div class="markdown-editor">
                        <textarea id="editor-text" spellcheck="false" placeholder="Choose a file from the left list"></textarea>
                    </div>
                    <div id="pane-splitter" role="separator" aria-orientation="vertical" aria-label="Resize editor and preview"></div>
                    <iframe id="preview-frame" title="Markdown preview"></iframe>
                </div>

            </section>
        </div>
<?php };

require __DIR__ . '/includes/layout.php';
