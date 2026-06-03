<?php
$pageTitle = 'Editor Help';
$pageDesc = 'A quick guide to writing and formatting pages.';
$activeTab = 'help';
$pageScripts = [];

$pageContent = function () {
?>
        <div class="help-content">

            <h2>Page Settings</h2>
            <p>Every page can start with a settings block at the very top. It looks like this:</p>
            <pre class="help-code">---
title: My Page Title
sidebar: auto
member: yes
---</pre>
            <table class="help-table">
                <tr><td><strong>title</strong></td><td>The name shown in the browser tab</td></tr>
                <tr><td><strong>submenu</strong></td><td>Which sidebar menu to show. Use a menu key (e.g. <code>course</code>). Default is no sidebar</td></tr>
                <tr><td><strong>member</strong></td><td>Set to <code>yes</code> to make the page visible only to logged-in members</td></tr>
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
            <pre class="help-code">![description](images/photo.webp)</pre>

            <h2>Horizontal Line</h2>
            <pre class="help-code">---</pre>
            <p>(Three dashes on their own line, with a blank line above — not inside the settings block)</p>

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
            <p>Automatically created when your page starts with a <code># Heading</code>. The heading and the text right below it become a centered hero banner.</p>
            <p>You can also create one manually anywhere:</p>
            <pre class="help-code">&lt;hero&gt;
# Welcome
A short introduction to the page.
&lt;/hero&gt;</pre>

        </div>
<?php };

require __DIR__ . '/includes/layout.php';
