<?php
// ============================================================================
// CUSTOM TAGS
// ============================================================================
// This file defines how custom <tags> in your markdown pages get converted
// to HTML. The MarkdownRenderer loads this file and applies every tag below
// before Parsedown processes the markdown.
//
// HOW TO ADD A NEW TAG
// --------------------
//   1. Copy an existing tag block below (pick whichever type matches yours)
//   2. Change the 'name' to your new tag name
//   3. For simple wrappers: edit 'open' and 'close'
//      For complex logic: edit the 'handler' function
//   4. Done — no other files need changing
//
// TAG TYPES
// ---------
//
// WRAPPER — wraps content in opening/closing HTML. Three keys:
//   'name'  => the tag name used in markdown (<name>...</name>)
//   'open'  => opening HTML inserted before the content
//   'close' => closing HTML inserted after the content
//
//   Tip: add  markdown="1"  to a wrapper div if the content inside
//   contains markdown that should be parsed (e.g. headings, links, bold).
//
// HANDLER — full control via a PHP callback. Three keys:
//   'name'    => the tag name (used only for documentation; matching is
//                done by the pattern)
//   'pattern' => a full regex that matches the tag in markdown
//   'handler' => function(array $matches): string — receives the regex
//                matches and returns the replacement HTML
//
// NOTES
// -----
// - Tags are case-insensitive: <Hero> and <hero> both work
// - Order does not matter — nested tags are resolved automatically
//   via multiple passes (e.g. <btn> inside <leftimage> works fine)
// - The ::: shortcode syntax (e.g. ::: hero) is a separate system and
//   is NOT affected by this file
// ============================================================================

return [

    // -----------------------------------------------------------------------
    // Hero: wraps content in a hero banner section.
    // Usage:
    //   <hero>
    //   # Page Title
    //   Intro paragraph here
    //   </hero>
    // -----------------------------------------------------------------------
    [
        'name'  => 'hero',
        'open'  => '<section class="hero" markdown="1">',
        'close' => '</section>',
    ],

    // -----------------------------------------------------------------------
    // Cards container: wraps a group of <card> elements in a grid layout.
    // Usage:
    //   <cards>
    //   <card>First card content</card>
    //   <card>Second card content</card>
    //   </cards>
    // -----------------------------------------------------------------------
    [
        'name'  => 'cards',
        'open'  => '<div class="module-overview" markdown="1">',
        'close' => '</div>',
    ],

    // -----------------------------------------------------------------------
    // Card: a single card inside a <cards> container.
    // Usage:
    //   <card>
    //   #### Card Title
    //   Card description text.
    //   </card>
    // -----------------------------------------------------------------------
    [
        'name'  => 'card',
        'open'  => '<div class="module-card" markdown="1">',
        'close' => '</div>',
    ],

    // -----------------------------------------------------------------------
    // Section: wraps content in a content section.
    // Usage:
    //   <section>
    //   ## Section Heading
    //   Section body text.
    //   </section>
    // -----------------------------------------------------------------------
    [
        'name'  => 'section',
        'open'  => '<section class="content-section" markdown="1">',
        'close' => '</section>',
    ],

    // -----------------------------------------------------------------------
    // Button: creates a styled link. Supports two forms:
    //   <btn href="https://example.com">Click me</btn>
    //   <btn>[Click me](https://example.com)</btn>
    // -----------------------------------------------------------------------
    [
        'name'    => 'btn',
        'pattern' => '/<\s*btn(?:\s+href="([^"]+)")?\s*>(.*?)<\s*\/\s*btn\s*>/is',
        'handler' => function (array $matches): string {
            $href = $matches[1] ?? '';
            $content = trim($matches[2]);

            // If no href attribute, try to parse a markdown link from the content
            if (empty($href) && preg_match('/\[([^\]]+)\]\(([^)]+)\)/', $content, $linkMatch)) {
                $text = htmlspecialchars($linkMatch[1], ENT_QUOTES, 'UTF-8');
                $href = htmlspecialchars($linkMatch[2], ENT_QUOTES, 'UTF-8');
            } else {
                $text = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
                $href = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
            }

            return sprintf('<a href="%s" class="resource-link">%s</a>', $href, $text);
        },
    ],

    // -----------------------------------------------------------------------
    // Resource links: extracts markdown links from the content and renders
    // them as a row of styled buttons.
    //
    // Usage:
    //   <resource>
    //   [Video Library](/library/videos)
    //   [Retreat Info](/retreats)
    //   [Contact Us](/contact)
    //   </resource>
    //
    // Also works as <resource-links>...</resource-links>.
    // -----------------------------------------------------------------------
    [
        'name'    => 'resource',
        'pattern' => '/<\s*(resource|resource-links)\s*>(.*?)<\s*\/\s*\1\s*>/is',
        'handler' => function (array $matches): string {
            $content = trim($matches[2]);
            $lines = array_filter(array_map('trim', preg_split('/\r?\n+/', $content) ?: []));
            $links = [];

            foreach ($lines as $line) {
                if (preg_match('/\[(.*?)\]\((.*?)\)/', $line, $linkMatches)) {
                    $text = htmlspecialchars($linkMatches[1], ENT_QUOTES, 'UTF-8');
                    $href = htmlspecialchars($linkMatches[2], ENT_QUOTES, 'UTF-8');
                    $links[] = sprintf('<a href="%s" class="resource-link">%s</a>', $href, $text);
                }
            }

            if (empty($links)) {
                return '';
            }

            return '<div class="resources-section"><div class="resource-links">'
                . implode('', $links) . '</div></div>';
        },
    ],

    // -----------------------------------------------------------------------
    // Left/Right Image: places an image beside text in a flex row.
    //   leftimage  = image on the left, text on the right
    //   rightimage = image on the right, text on the left
    //
    // Usage:
    //   <leftimage src="images/photo.jpg" width="300px">
    //   Description text here (supports markdown).
    //   </leftimage>
    //
    //   <rightimage src="images/photo.jpg">
    //   Text on the left side.
    //   </rightimage>
    //
    // The width attribute is optional and defaults to 300px.
    // -----------------------------------------------------------------------
    [
        'name'    => 'leftimage',
        'pattern' => '/<\s*(leftimage|rightimage)\s+src="([^"]+)"(?:\s+width="([^"]+)")?\s*>(.*?)<\s*\/\s*\1\s*>/is',
        'handler' => function (array $matches): string {
            $type = strtolower($matches[1]);
            $src = htmlspecialchars($matches[2], ENT_QUOTES, 'UTF-8');
            $width = !empty($matches[3]) ? htmlspecialchars($matches[3], ENT_QUOTES, 'UTF-8') : '300px';
            // Content is NOT escaped — it may contain HTML from inner tags
            // (e.g. <btn>) and will be processed by Parsedown via markdown="1"
            $content = trim($matches[4]);

            $cssClass = $type === 'leftimage'
                ? 'content-image-row'
                : 'content-image-row content-image-row--reverse';

            return sprintf(
                '<div class="%s">%s<img src="%s" alt="" style="width: %s;">%s<div markdown="1">%s%s</div>%s</div>',
                $cssClass, "\n", $src, $width, "\n", "\n", $content, "\n"
            );
        },
    ],

];
