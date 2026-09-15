<?php

// Convert the first Markdown link to an escaped resource-link, or null. Use a closure
// because this file is required on each render.
$markdownLinkButton = function (string $text): ?string {
    if (!preg_match('/\[([^\]]+)\]\(([^)]+)\)/', $text, $m)) {
        return null;
    }
    return sprintf(
        '<a href="%s" class="resource-link">%s</a>',
        htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8')
    );
};

return [

    // Wrap Markdown in a hero banner section.
    [
        'name'  => 'hero',
        'open'  => '<section class="hero" markdown="1">',
        'close' => '</section>',
    ],

    // Card grid: <cards><card>First</card><card>Second</card></cards>.
    [
        'name'  => 'cards',
        'open'  => '<div class="module-overview" markdown="1">',
        'close' => '</div>',
    ],

    // One card inside a <cards> grid; supports Markdown.
    [
        'name'  => 'card',
        'open'  => '<div class="module-card" markdown="1">',
        'close' => '</div>',
    ],

    // Wrap Markdown in a content section.
    [
        'name'  => 'section',
        'open'  => '<section class="content-section" markdown="1">',
        'close' => '</section>',
    ],

    // Styled link: <btn href="/page">Text</btn> or <btn>[Text](/page)</btn>.
    [
        'name'    => 'btn',
        'pattern' => '/<\s*btn(?:\s+href="([^"]+)")?\s*>(.*?)<\s*\/\s*btn\s*>/is',
        'handler' => function (array $matches) use ($markdownLinkButton): string {
            $href = $matches[1] ?? '';
            $content = trim($matches[2]);

            // If no href attribute, try to parse a markdown link from the content
            if (empty($href)) {
                $link = $markdownLinkButton($content);
                if ($link !== null) {
                    return $link;
                }
            }

            return sprintf(
                '<a href="%s" class="resource-link">%s</a>',
                htmlspecialchars($href, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($content, ENT_QUOTES, 'UTF-8')
            );
        },
    ],

    // Render Markdown links as a button row: <resource>[One](/one) [Two](/two)</resource>.
    // Alias: resource-links.
    [
        'name'    => 'resource',
        'pattern' => '/<\s*(resource|resource-links)\s*>(.*?)<\s*\/\s*\1\s*>/is',
        'handler' => function (array $matches) use ($markdownLinkButton): string {
            $content = trim($matches[2]);
            $lines = array_filter(array_map('trim', preg_split('/\r?\n+/', $content) ?: []));
            $links = [];

            foreach ($lines as $line) {
                $link = $markdownLinkButton($line);
                if ($link !== null) {
                    $links[] = $link;
                }
            }

            if (empty($links)) {
                return '';
            }

            return '<div class="resources-section"><div class="resource-links">'
                . implode('', $links) . '</div></div>';
        },
    ],

    // leftimage/rightimage place an image beside text; centerimage centers it alone.
    // Example: <leftimage src="images/photo.jpg" width="300px">Markdown text</leftimage>.
    // Width defaults to 300px.
    [
        'name'    => 'leftimage',
        'pattern' => '/<\s*(leftimage|rightimage|centerimage)\s+src="([^"]+)"(?:\s+width="([^"]+)")?\s*>(.*?)<\s*\/\s*\1\s*>/is',
        'handler' => function (array $matches): string {
            $type = strtolower($matches[1]);
            $src = htmlspecialchars($matches[2], ENT_QUOTES, 'UTF-8');
            $width = !empty($matches[3]) ? htmlspecialchars($matches[3], ENT_QUOTES, 'UTF-8') : '300px';
            // Keep nested HTML for Parsedown to process through markdown="1".
            $content = trim($matches[4]);

            // Center variant has no side text — render as a standalone centered image block
            if ($type === 'centerimage') {
                return sprintf(
                    '<div class="content-image-center"><img src="%s" alt="" style="width: %s;"></div>',
                    $src, $width
                );
            }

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
