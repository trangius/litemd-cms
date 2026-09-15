<?php
// Copy to custom/tags.php (gitignored) and add definitions. Built-ins live in
// core/custom-tags.php.
// Wrapper: name, open, close; use markdown="1" on wrappers containing Markdown.
// Handler: name, regex pattern, handler(array $matches): string.

return [

    // Wrapper example: <highlight>Markdown text</highlight>.
    // [
    //     'name'  => 'highlight',
    //     'open'  => '<div class="highlight-box" markdown="1">',
    //     'close' => '</div>',
    // ],

    // Handler example: <video src="https://youtube.com/embed/abc123" width="560">Caption</video>. Width defaults to 560.
    // [
    //     'name'    => 'video',
    //     'pattern' => '/<\s*video\s+src="([^"]+)"(?:\s+width="([^"]+)")?\s*>(.*?)<\s*\/\s*video\s*>/is',
    //     'handler' => function (array $matches): string {
    //         $src   = htmlspecialchars($matches[1], ENT_QUOTES, 'UTF-8');
    //         $width = !empty($matches[2]) ? (int) $matches[2] : 560;
    //         $caption = trim($matches[3]);
    //         $html = sprintf(
    //             '<div class="video-embed"><iframe src="%s" width="%d" height="%d" frameborder="0" allowfullscreen></iframe>',
    //             $src, $width, (int) ($width * 9 / 16)
    //         );
    //         if ($caption !== '') {
    //             $html .= '<p class="video-caption" markdown="1">' . $caption . '</p>';
    //         }
    //         $html .= '</div>';
    //         return $html;
    //     },
    // ],

];
