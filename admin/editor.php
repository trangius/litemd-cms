<?php
$pageTitle = 'Pages Editor';
$pageHeading = 'Content Editor';
$pageDesc = 'Edit markdown in <code>/content</code> with preview and backups on save.';
$activeTab = 'editor';
$pageScripts = ['vendor/codemirror-bundle.js', 'file-browser.js', 'media-picker.js', 'pages-editor.js'];

// Called by layout after $basePath is set — returns extra config keys
$pageConfigFn = function () use (&$basePath) {
    require_once dirname(__DIR__) . '/src/Theme.php';

    $prefix = $basePath === '' ? '' : $basePath;
    $projectRoot = dirname(__DIR__);

    // Build the same inline theme tokens that index.php emits, so the
    // preview iframe sees the active theme's colors and fonts
    \LiteMD\Theme::setActive(
        is_string(\LiteMD\Config::get('theme')) ? (string) \LiteMD\Config::get('theme') : 'classic'
    );
    $themeConfig = array_merge(
        \LiteMD\Theme::tokens(),
        (array) \LiteMD\Config::get('theme_overrides', [])
    );
    $themeMap = [
        'primary_base'   => '--primary-base',
        'primary_dark'   => '--primary-dark',
        'primary_light'  => '--primary-light',
        'text'           => '--text',
        'text_light'     => '--text-light',
        'background'     => '--background',
        'background_alt' => '--background-alt',
        'border'         => '--border',
        'font_heading'   => '--font-heading',
        'font_body'      => '--font-body',
        'border_radius'  => '--border-radius',
    ];
    $themeDecls = [];
    foreach ($themeMap as $configKey => $cssVar) {
        if (isset($themeConfig[$configKey]) && $themeConfig[$configKey] !== '') {
            $value = str_replace('</', '', (string) $themeConfig[$configKey]);
            $themeDecls[] = $cssVar . ': ' . $value;
        }
    }
    $previewThemeStyle = !empty($themeDecls)
        ? ':root { ' . implode('; ', $themeDecls) . '; }'
        : '';

    // Collect any extra CSS files the theme/site provide
    $extraCssHrefs = [];
    $activeTheme = \LiteMD\Theme::getActive();
    if ($activeTheme !== null && is_file($projectRoot . '/custom/themes/' . $activeTheme . '/assets/css/custom.css')) {
        $extraCssHrefs[] = $prefix . '/custom/themes/' . $activeTheme . '/assets/css/custom.css';
    }
    if (is_file($projectRoot . '/custom/assets/css/custom.css')) {
        $extraCssHrefs[] = $prefix . '/custom/assets/css/custom.css';
    }
    if (is_file($projectRoot . '/content/custom.css')) {
        $extraCssHrefs[] = $basePath . '/content/custom.css';
    }
    // Admin design overrides CSS — must load last to win the cascade
    $designOverrides = \LiteMD\Theme::designPath();
    if (is_file($designOverrides)) {
        if ($activeTheme !== null) {
            $extraCssHrefs[] = $prefix . '/custom/themes/' . $activeTheme . '/design-overrides.css';
        } else {
            $extraCssHrefs[] = $prefix . '/custom/design-overrides.css';
        }
    }

    return [
        'previewCssHref' => $prefix . '/assets/css/styles.css',
        'previewBaseHref' => $basePath === '' ? '/' : $basePath . '/',
        'previewThemeStyle' => $previewThemeStyle,
        'previewExtraCssHrefs' => $extraCssHrefs,
        'imagesBaseUrl' => $prefix . '/content/images/',
        'filesBaseUrl' => $prefix . '/content/files/',
    ];
};

$pageContent = function () {
?>
        <div class="editor-layout">
            <aside class="editor-sidebar" id="pages-browser-container">
            </aside>

            <section class="editor-main">
                <div class="editor-toolbar">
                    <div class="toolbar-left">
                        <strong id="current-file">No file selected</strong>
                        <span id="dirty-indicator" aria-live="polite"></span>
                    </div>
                    <div class="toolbar-actions">
                        <button id="toggle-preview-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M1 10s3.5-7 9-7 9 7 9 7-3.5 7-9 7-9-7-9-7z" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="10" cy="10" r="3" fill="none" stroke="currentColor" stroke-width="1.5"/></svg><span class="toggle-label">Hide Preview</span></button>
                        <button id="history-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><circle cx="10" cy="10" r="7" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10 6v4l3 2" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>History</button>
                        <button id="reload-btn" type="button" disabled><svg class="toolbar-icon" viewBox="0 0 20 20"><path d="M3 10a7 7 0 0 1 13-3.5M17 10a7 7 0 0 1-13 3.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M16 3v4h-4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 17v-4h4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Reload</button>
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
                    <button type="button" data-action="leftimage" title="Image with Text"><svg viewBox="0 0 20 20" width="16" height="16"><rect x="1" y="4" width="8" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><line x1="12" y1="6" x2="19" y2="6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="12" y1="9" x2="19" y2="9" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="12" y1="12" x2="17" y2="12" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg></button>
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
