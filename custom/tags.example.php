<?php
// ============================================================================
// USER CUSTOM TAGS
// ============================================================================
// Add your own custom tags here. Copy this file to custom/tags.php and
// uncomment or add tag definitions below.
//
// This file is gitignored, so your tags survive project updates via git pull.
// The built-in tags (hero, cards, btn, etc.) live in core/custom-tags.php —
// you do not need to edit that file.
//
// There are two tag types:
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
//   'name'    => the tag name (for documentation; matching is done by pattern)
//   'pattern' => a full regex that matches the tag in markdown
//   'handler' => function(array $matches): string — receives the regex
//                matches and returns the replacement HTML
// ============================================================================

return [

    // -----------------------------------------------------------------------
    // EXAMPLE 1: Wrapper tag (simple)
    //
    // Usage in markdown:
    //   <highlight>
    //   This text will be highlighted.
    //   </highlight>
    //
    // Output:
    //   <div class="highlight-box" markdown="1">
    //   This text will be highlighted.
    //   </div>
    // -----------------------------------------------------------------------
    // [
    //     'name'  => 'highlight',
    //     'open'  => '<div class="highlight-box" markdown="1">',
    //     'close' => '</div>',
    // ],

    // -----------------------------------------------------------------------
    // EXAMPLE 2: Handler tag (with attributes and a callback)
    //
    // Usage in markdown:
    //   <video src="https://youtube.com/embed/abc123" width="560">
    //   Optional caption text here.
    //   </video>
    //
    // The width attribute is optional and defaults to 560.
    // -----------------------------------------------------------------------
    // [
    //     'name'    => 'video',
    //     'pattern' => '/<\s*video\s+src="([^"]+)"(?:\s+width="([^"]+)")?\s*>(.*?)<\s*\/\s*video\s*>/is',
    //     'handler' => function (array $matches): string {
    //         $src   = htmlspecialchars($matches[1], ENT_QUOTES, 'UTF-8');
    //         $width = !empty($matches[2]) ? (int) $matches[2] : 560;
    //         $caption = trim($matches[3]);
    //
    //         $html = sprintf(
    //             '<div class="video-embed"><iframe src="%s" width="%d" height="%d" frameborder="0" allowfullscreen></iframe>',
    //             $src, $width, (int) ($width * 9 / 16)
    //         );
    //         if ($caption !== '') {
    //             $html .= '<p class="video-caption" markdown="1">' . $caption . '</p>';
    //         }
    //         $html .= '</div>';
    //
    //         return $html;
    //     },
    // ],

];
