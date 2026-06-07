<?php
$pageTitle = 'Editor Help';
$pageDesc = 'A quick guide to writing pages, publishing, and recovering old versions.';
$activeTab = 'help';
$pageScripts = ['help.js'];

$pageContent = function () {
?>
        <!-- Sub-tab navigation — same structure and classes as the Advanced page -->
        <nav class="advanced-tabs" aria-label="Help sections">
            <button type="button" class="scroll-arrow scroll-arrow--left" aria-label="Scroll left" hidden>
                <svg width="12" height="12" viewBox="0 0 12 12"><path d="M8 2L4 6l4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
            </button>
            <div class="scroll-track">
                <button class="advanced-tab is-active" data-tab="writing">Writing</button>
                <button class="advanced-tab" data-tab="menus">Menus</button>
                <button class="advanced-tab" data-tab="tags">Special Tags</button>
                <button class="advanced-tab" data-tab="publishing">Publishing</button>
                <button class="advanced-tab" data-tab="history">History &amp; Trash</button>
            </div>
            <button type="button" class="scroll-arrow scroll-arrow--right" aria-label="Scroll right" hidden>
                <svg width="12" height="12" viewBox="0 0 12 12"><path d="M4 2l4 4-4 4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
            </button>
        </nav>

        <!-- Writing: page settings and markdown formatting -->
        <section class="advanced-panel" id="panel-writing">
        <div class="help-content">

            <h2>Creating a Page</h2>
            <p>On the <strong>Pages</strong> tab, the new-page button at the top of the file list creates a page. The file name becomes the page's address — <code>about-us.md</code> is shown at <code>/about-us</code>.</p>
            <p>A new page is not linked from anywhere yet. To put it in the navigation, open the <strong>Menus</strong> tab, press <strong>New menu item</strong>, and pick the page.</p>
            <p>To organise pages into folders, use the new-folder button, then drag pages onto a folder — or select pages (and folders) and use the <strong>Move selected</strong> button to send them anywhere. Folders work the same way under the Images and Files tabs.</p>

            <h2>Page Settings</h2>
            <p>Every page can start with a settings block at the very top. It looks like this:</p>
            <pre class="help-code">---
title: My Page Title
submenu: course
---</pre>
            <table class="help-table">
                <tr><td><strong>title</strong></td><td>The name shown in the browser tab</td></tr>
                <tr><td><strong>submenu</strong></td><td>Which sidebar menu to show. Use a menu key (e.g. <code>course</code>). Default is no sidebar</td></tr>
                <tr><td><strong>description</strong></td><td>Short text shown by search engines and social shares. If omitted, one is generated from the page content</td></tr>
                <tr><td><strong>member</strong></td><td>Set to <code>yes</code> to make the page visible only to logged-in members (needs the Users plugin)</td></tr>
            </table>

            <h2>Text Formatting</h2>
            <table class="help-table">
                <tr><td><code># Heading</code></td><td>Big heading (page title)</td></tr>
                <tr><td><code>## Heading</code></td><td>Section heading</td></tr>
                <tr><td><code>### Heading</code></td><td>Smaller heading</td></tr>
                <tr><td><code>**bold text**</code></td><td><strong>bold text</strong></td></tr>
                <tr><td><code>*italic text*</code></td><td><em>italic text</em></td></tr>
                <tr><td><code>[link text](http://example.com)</code></td><td>A clickable link</td></tr>
            </table>

            <h2>Links to a Heading</h2>
            <p>You can link straight to a heading on a page — handy for a "table of contents" at the top, or a "Return to top" link at the bottom.</p>
            <p>First, give the heading a short name in curly braces. This name is the anchor; it must be one word with no spaces (use hyphens):</p>
            <pre class="help-code">## Cultivating Calm {#calm}</pre>
            <p>Then link to it by putting a <code>#</code> in front of that name:</p>
            <pre class="help-code">[Jump to Cultivating Calm](#calm)</pre>
            <table class="help-table">
                <tr><td><code>{#name}</code></td><td>After a heading, gives it an anchor named <code>name</code></td></tr>
                <tr><td><code>[text](#name)</code></td><td>A link that jumps to that heading on the same page</td></tr>
                <tr><td><code>[text](other-page#name)</code></td><td>A link that jumps to a heading on a different page</td></tr>
            </table>
            <p>The heading text can be as long as you like; only the name in braces has the no-spaces rule. Headings do not get anchors automatically — you only get one when you add <code>{#name}</code> yourself.</p>

            <h2>Lists</h2>
            <pre class="help-code">- First item
- Second item
- Third item

1. Numbered item
2. Another item</pre>

            <h2>Images</h2>
            <p>The image button in the editor toolbar lets you upload or pick an image and inserts the code for you. This is what it looks like:</p>
            <pre class="help-code">![description](images/photo.webp)</pre>
            <p>Add <code>:300px</code> or <code>:50%</code> after the file name to set the image width:</p>
            <pre class="help-code">![description](images/photo.webp:300px)</pre>

            <h2>Horizontal Line</h2>
            <pre class="help-code">---</pre>
            <p>(Three dashes on their own line, with a blank line above — not inside the settings block)</p>

        </div>
        </section>

        <!-- Menus: the main menu, sub menus (sidebars), and the submenu front matter -->
        <section class="advanced-panel" id="panel-menus" hidden>
        <div class="help-content">

            <h2>The Main Menu</h2>
            <p>The site's top navigation bar comes from the <strong>main</strong> menu. Edit it on the <strong>Menus</strong> tab: press <strong>New menu item</strong>, pick a page, and it appears in the navigation. Select an item in the tree to change its title or remove it. Changes save automatically.</p>
            <p>Items can be nested: <strong>Move In</strong> makes the selected item a child of the item above it, <strong>Move Out</strong> lifts it back out, and <strong>Move Up / Move Down</strong> reorder it. In the main menu, child items appear as a dropdown under their parent.</p>

            <h2>Sub Menus (Sidebars)</h2>
            <p>A sub menu is a separate menu shown as a sidebar on the left — useful for a section with many pages, like a course or a documentation area.</p>
            <p>To create one, press the <strong>&#x22EE;</strong> button next to the menu selector and choose <strong>New sub menu</strong>. Give it a short lowercase name (e.g. <code>course</code>) — that name is the menu's <em>key</em>. Then switch to it in the selector and add pages exactly like in the main menu.</p>

            <h2>Showing a Sub Menu on a Page</h2>
            <p>Pages have no sidebar by default. A page opts in by naming the menu's key in the settings block at the very top of its markdown:</p>
            <pre class="help-code">---
title: Week 1
submenu: course
---</pre>
            <p>Add that line to every page that should show the sidebar — usually all the pages in that section. A page without it shows no sidebar, even if the page is listed in the sub menu.</p>

            <h2>Good to Know</h2>
            <table class="help-table">
                <tr><td><strong>Menu titles</strong></td><td>The title in the menu is separate from the page's own title — keep menu titles short</td></tr>
                <tr><td><strong>One menu per page</strong></td><td>The add dialog hides pages that are already in a menu. Tick "Show pages already in menus" to add a page in more than one place</td></tr>
                <tr><td><strong>Protected pages</strong></td><td>A page that is in a menu cannot be deleted — remove it from the menu first. Moving or renaming it is fine: menus update automatically</td></tr>
                <tr><td><strong>Deleting a sub menu</strong></td><td>The <strong>&#x22EE;</strong> button also has <strong>Delete sub menu</strong>. The main menu cannot be deleted</td></tr>
                <tr><td><strong>On phones</strong></td><td>All menus move into the &#9776; panel; a sub menu slides in as its own view there</td></tr>
            </table>

        </div>
        </section>

        <!-- Special tags: layout extras beyond normal markdown -->
        <section class="advanced-panel" id="panel-tags" hidden>
        <div class="help-content">

            <h2>Special Tags</h2>
            <p>These are extras that go beyond normal formatting.</p>

            <h3>Button</h3>
            <p>Creates a styled button link.</p>
            <pre class="help-code">&lt;btn href="/course"&gt;Start the Course&lt;/btn&gt;</pre>
            <p>Or with a markdown link inside:</p>
            <pre class="help-code">&lt;btn&gt;[Start the Course](/course)&lt;/btn&gt;</pre>

            <h3>Image with Text</h3>
            <p>Places an image to the left or right of your text.</p>
            <pre class="help-code">&lt;leftimage src="images/photo.webp" width="250px"&gt;
Your text goes here. It will appear
next to the image.
&lt;/leftimage&gt;</pre>
            <p>Use <code>&lt;rightimage&gt;</code> to put the image on the right side instead.</p>
            <p>Use <code>&lt;centerimage&gt;</code> to place an image centered on the page with no text beside it:</p>
            <pre class="help-code">&lt;centerimage src="images/photo.webp" width="400px"&gt;&lt;/centerimage&gt;</pre>

            <h3>Resource Links</h3>
            <p>Creates a row of styled links, useful for downloads or references.</p>
            <pre class="help-code">&lt;resource&gt;
[Download PDF](/files/guide.pdf)
[Watch Video](https://youtube.com/...)
&lt;/resource&gt;</pre>

            <h3>Cards</h3>
            <p>Creates a grid of boxes — good for showing course modules or features.</p>
            <pre class="help-code">&lt;cards&gt;

&lt;card&gt;
### Module 1
Description of the first module.
&lt;/card&gt;

&lt;card&gt;
### Module 2
Description of the second module.
&lt;/card&gt;

&lt;/cards&gt;</pre>

            <h3>Hero Section</h3>
            <p>Turns a heading and the text below it into a centered banner — usually at the top of a page:</p>
            <pre class="help-code">&lt;hero&gt;
# Welcome
A short introduction to the page.
&lt;/hero&gt;</pre>

        </div>
        </section>

        <!-- Publishing: staging, preview, and making changes public -->
        <section class="advanced-panel" id="panel-publishing" hidden>
        <div class="help-content">

            <h2>Drafts and the Public Site</h2>
            <p>Nothing you do in the editor is visible to visitors. Every save, upload, and menu change lands in a <strong>staging area</strong> — a private working copy of the whole site. The public site only changes when you press <strong>Publish</strong>.</p>
            <p>That means you can edit freely: rewrite a page over several days, try things out, change menus around — visitors keep seeing the last published version until you decide the new state is ready.</p>
            <p>Pages, images, and files with changes that are not yet public show a small amber dot in the file lists.</p>

            <h2>Preview</h2>
            <p>The <strong>Preview</strong> button (top right) opens the staged site in a new tab, exactly as it will look when published — same menus, same images, same theme. An orange bar at the top reminds you that you are looking at the preview, with a link to compare against the public site.</p>
            <p>Only logged-in editors can see the preview. Visitors who guess the address are sent to the login page.</p>

            <h2>Publish</h2>
            <p>The <strong>Publish</strong> button (top right) shows everything that differs from the public site before anything happens:</p>
            <table class="help-table">
                <tr><td><strong style="color:#15653f">+</strong></td><td>New files that will be added</td></tr>
                <tr><td><strong style="color:#92400e">~</strong></td><td>Changed files that will be updated</td></tr>
                <tr><td><strong style="color:#b42318">−</strong></td><td>Files that will be removed from the public site</td></tr>
            </table>
            <p>You can add a short message describing the publish — it is saved in the publish history, so future-you knows what "fixed the course pages" was about. Then everything goes live at once: what you saw in the preview is exactly what visitors get.</p>
            <p>If there is nothing to publish, the button offers a <em>re-sync</em> instead, which double-checks that the public site matches the last publish.</p>

            <h2>Good to Know</h2>
            <table class="help-table">
                <tr><td><strong>Half-finished pages</strong></td><td>A new page that is not in any menu is unreachable on the public site even after publishing — visitors have no link to it. Existing pages, though, go live as-is, so finish a rewrite (or restore the old version) before publishing</td></tr>
                <tr><td><strong>Urgent fix mid-rewrite</strong></td><td>Open the page's Versions, restore the last published version, publish your urgent fix, then restore your draft from Versions and keep working</td></tr>
            </table>

        </div>
        </section>

        <!-- History: per-page versions, publish history, rollback, trash -->
        <section class="advanced-panel" id="panel-history" hidden>
        <div class="help-content">

            <h2>Page Versions</h2>
            <p>Every time you save a page, the previous version is kept. The <strong>Versions</strong> button in the editor toolbar shows the full timeline of the open page — every save, newest first. Select a version to read it (as markdown or rendered), and <strong>Restore</strong> to bring it back. Your current version is saved first, so restoring never loses anything.</p>
            <p>The top entry is always the page's <strong>current</strong> version, tagged <strong>★ Published</strong> when it is what visitors see, or <strong>not published yet</strong> when it is a pending draft. Older entries marked <strong>★ Published</strong> are the exact versions that went live, with the publish message shown when you hover them.</p>

            <h2>Publish History</h2>
            <p>The <strong>Publishes</strong> tab in the top navigation lists every publish — when, by whom, with what message, and how many files were added, changed, or removed. Expand a publish to see the exact files; click a page or menu file to see precisely what changed in it, line by line.</p>

            <h2>Restoring an Older Publish</h2>
            <p>Each publish has a <strong>Restore this version to staging</strong> button. It rewrites the staging area to match that published state — the public site is not touched. Review the result in the Preview, then press Publish to make it live. Your current staging versions are kept in each page's history, so a restore is never destructive.</p>

            <h2>Deleted Files</h2>
            <p>Deleting a page (or an image, a file, or a whole folder) removes it from the site, but the content is kept. The <strong>Deleted files</strong> button at the bottom of the page list opens the trash: everything deleted, newest first, each with a <strong>Restore</strong> button that puts the file back where it was.</p>

            <h2>How Many Versions Are Kept?</h2>
            <p>Every version is kept unless a limit is set under Advanced → Max Versions (the limit is per file; -1 means unlimited). Published versions are never thrown away, no matter how old.</p>

        </div>
        </section>
<?php };

require __DIR__ . '/includes/layout.php';
