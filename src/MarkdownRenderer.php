<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/../vendor/Parsedown.php';
if (file_exists(__DIR__ . '/../vendor/ParsedownExtra.php')) {
    require_once __DIR__ . '/../vendor/ParsedownExtra.php';
}

final class MarkdownRenderer
{
    private \Parsedown $parser;

    // ----------------------------------------------------------------------------
    // Constructor: accept an optional Parsedown instance or create the default
    // parser (preferring ParsedownExtra when available).
    // ----------------------------------------------------------------------------
    public function __construct(?\Parsedown $parser = null)
    {
        $this->parser = $parser ?? $this->createDefaultParser();
    }

    // ----------------------------------------------------------------------------
    // Main entry point: transform raw markdown into HTML. Handles front matter
    // extraction, custom tag conversion, shortcodes, hero wrapping, and
    // Parsedown rendering. Returns HTML, title, and metadata.
    // ----------------------------------------------------------------------------
    /**
     * Render markdown content to HTML and extract metadata.
     *
     * @return array{
     *     html: string,
     *     title: ?string,
     *     meta: array<string, string>
     * }
     */
    public function render(string $markdown): array
    {
        // Normalize line endings and run the full processing pipeline
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        [$body, $meta] = $this->extractFrontMatter($normalized);
        $body = $this->convertCustomTags($body);
        $body = $this->wrapHeroFromHeading($body);
        $body = $this->applyShortcodes($body);
        $body = $this->enableMarkdownInDivs($body);
        $body = $this->normalizeHtmlIndentation($body);

        // Convert the processed markdown to HTML and determine the page title
        $html = $this->parser->text($body);
        $title = $meta['title'] ?? $this->detectFirstHeading($body);

        return [
            'html' => $html,
            'title' => $title,
            'meta' => $meta,
        ];
    }

    // ----------------------------------------------------------------------------
    // Create the default Parsedown parser, using ParsedownExtra if available,
    // with line breaks enabled for better readability.
    // ----------------------------------------------------------------------------
    private function createDefaultParser(): \Parsedown
    {
        if (class_exists('\ParsedownExtra')) {
            $parser = new \ParsedownExtra();
        } else {
            $parser = new \Parsedown();
        }
        $parser->setBreaksEnabled(true);

        return $parser;
    }

    // ----------------------------------------------------------------------------
    // Extract YAML-style front matter delimited by --- from the top of the
    // markdown string. Returns the remaining body and parsed key-value metadata.
    // ----------------------------------------------------------------------------
    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function extractFrontMatter(string $markdown): array
    {
        $trimmed = ltrim($markdown, "\n");
        if (strpos($trimmed, "---\n") !== 0) {
            return [$markdown, []];
        }

        $endPos = strpos($trimmed, "\n---", 4);
        if ($endPos === false) {
            return [$markdown, []];
        }

        $frontMatter = substr($trimmed, 4, $endPos - 4);
        $remaining = substr($trimmed, $endPos + 4);
        $meta = $this->parseFrontMatter($frontMatter);

        return [ltrim($remaining, "\n"), $meta];
    }

    // ----------------------------------------------------------------------------
    // Parse a block of front matter text into an associative array of
    // lowercase key => value pairs, splitting each line on the first colon.
    // ----------------------------------------------------------------------------
    /**
     * @return array<string, string>
     */
    private function parseFrontMatter(string $block): array
    {
        $meta = [];
        $lines = preg_split('/\r?\n/', trim($block)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }

            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if ($key === '') {
                continue;
            }

            $meta[strtolower($key)] = $value;
        }

        return $meta;
    }

    // ----------------------------------------------------------------------------
    // Process triple-colon shortcode directives (e.g. ::: hero, ::: cards).
    // Converts shortcode fences into HTML wrapper elements using a stack to
    // track nesting.
    // ----------------------------------------------------------------------------
    private function applyShortcodes(string $markdown): string
    {
        $lines = explode("\n", $markdown);
        $result = [];
        /** @var array<int, array{close:string,type:string}> $stack */
        $stack = [];

        // Process each line: handle closing markers, explicit close directives,
        // opening directives, and pass-through content lines
        foreach ($lines as $line) {
            $trimmed = trim($line);

            // Bare ::: closes the most recent shortcode
            if ($trimmed === ':::') {
                $this->appendClosingTag($result, $stack);
                continue;
            }

            if (preg_match('/^:::\s*(.*)$/', $trimmed, $matches)) {
                $directive = $matches[1];

                // ::: end or ::: close also closes the most recent shortcode
                if ($directive === '' || strtolower($directive) === 'end' || strtolower($directive) === 'close') {
                    $this->appendClosingTag($result, $stack);
                    continue;
                }

                // :::/type closes a specific shortcode type by name
                if (preg_match('/^\/\s*(\w+)/', $directive, $closeMatch)) {
                    $this->appendClosingTag($result, $stack, strtolower($closeMatch[1]));
                    continue;
                }

                // Otherwise it is an opening shortcode directive
                [$openTag, $closeTag, $type] = $this->openShortcode($directive);
                if ($openTag !== null && $closeTag !== null && $type !== null) {
            $result[] = $openTag;
            $stack[] = ['close' => $closeTag, 'type' => $type];
            continue;
        }
            }

            $result[] = $line;
        }

        // Close any remaining unclosed shortcodes at end of input
        while (!empty($stack)) {
            $closing = array_pop($stack);
            if ($closing !== null && $closing['close'] !== '') {
                $result[] = $closing['close'];
            }
        }

        return implode("\n", $result);
    }

    // ----------------------------------------------------------------------------
    // If the document starts with a level-1 heading, wrap it and any
    // immediately following paragraph text in a <section class="hero"> block.
    // Remaining content below the hero is wrapped in content sections.
    // ----------------------------------------------------------------------------
    private function wrapHeroFromHeading(string $markdown): string
    {
        $lines = explode("\n", ltrim($markdown, "\n"));
        if (empty($lines)) {
            return $markdown;
        }

        if (strpos($lines[0], '# ') !== 0) {
            return $markdown;
        }

        // Collect consecutive non-blank, non-heading lines after the h1 as hero content
        $heroLines = [];
        $heroLines[] = $lines[0];
        $i = 1;

        while ($i < count($lines)) {
            $line = $lines[$i];
            if (trim($line) === '') {
                // Stop hero block when encountering blank line after collecting some content
                break;
            }

            if (strpos($line, '#') === 0) {
                // Next heading – stop
                break;
            }

            $heroLines[] = $line;
            $i++;
        }

        // Wrap the collected hero lines in a <section> and process the rest of the body
        $heroBlock = implode("\n", $heroLines);

        $heroHtml = '<section class="hero" markdown="1">' . "\n" . $heroBlock . "\n" . '</section>';

        $body = implode("\n", array_slice($lines, $i + 1));
        $body = $this->wrapSectionsAroundHeadings($body);

        return $heroHtml . "\n" . $body;
    }

    // ----------------------------------------------------------------------------
    // Convert custom HTML-like tags (<btn>, <leftimage>, <rightimage>,
    // <resource>, <hero>, <cards>, <card>) into their standard HTML or
    // shortcode equivalents before Parsedown processes the markdown.
    // ----------------------------------------------------------------------------
    private function convertCustomTags(string $markdown): string
    {
        // Handle btn tags - support both href attribute and markdown link inside
        $markdown = preg_replace_callback(
            '/<\s*btn(?:\s+href="([^"]+)")?\s*>(.*?)<\s*\/\s*btn\s*>/is',
            function (array $matches): string {
                $href = $matches[1] ?? '';
                $content = trim($matches[2]);

                // If no href attribute, check if content is a markdown link
                if (empty($href) && preg_match('/\[([^\]]+)\]\(([^)]+)\)/', $content, $linkMatch)) {
                    $text = htmlspecialchars($linkMatch[1], ENT_QUOTES, 'UTF-8');
                    $href = htmlspecialchars($linkMatch[2], ENT_QUOTES, 'UTF-8');
                } else {
                    $text = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
                    $href = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
                }

                return sprintf('<a href="%s" class="resource-link">%s</a>', $href, $text);
            },
            $markdown
        ) ?? $markdown;

        // Handle leftimage and rightimage tags: wrap content in a flex layout
        $markdown = preg_replace_callback(
            '/<\s*(leftimage|rightimage)\s+src="([^"]+)"(?:\s+width="([^"]+)")?\s*>(.*?)<\s*\/\s*\1\s*>/is',
            function (array $matches): string {
                $type = strtolower($matches[1]);
                $src = htmlspecialchars($matches[2], ENT_QUOTES, 'UTF-8');
                $width = !empty($matches[3]) ? htmlspecialchars($matches[3], ENT_QUOTES, 'UTF-8') : '300px';
                $content = htmlspecialchars(trim($matches[4]), ENT_QUOTES, 'UTF-8');

                $cssClass = $type === 'leftimage' ? 'content-image-row' : 'content-image-row content-image-row--reverse';

                return sprintf(
                    '<div class="%s">%s<img src="%s" alt="" style="width: %s;">%s<div markdown="1">%s%s</div>%s</div>',
                    $cssClass,
                    "\n",
                    $src,
                    $width,
                    "\n",
                    "\n",
                    $content,
                    "\n"
                );
            },
            $markdown
        ) ?? $markdown;

        // Handle resource/resource-links tags: extract markdown links into styled buttons
        $markdown = preg_replace_callback(
            '/<\s*(resource|resource-links)\s*>(.*?)<\s*\/\s*\1\s*>/is',
            function (array $matches): string {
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

                return '<div class="resources-section"><div class="resource-links">' . implode('', $links) . '</div></div>';
            },
            $markdown
        ) ?? $markdown;

        // Convert remaining custom HTML tags to triple-colon shortcode syntax
        $patterns = [
            '/<\s*hero\s*>/i' => '::: hero',
            '/<\s*\/\s*hero\s*>/i' => ':::/hero',
            '/<\s*cards\s*>/i' => '::: cards',
            '/<\s*\/\s*cards\s*>/i' => ':::/cards',
            '/<\s*card\s*>/i' => '::: card',
            '/<\s*\/\s*card\s*>/i' => ':::/card',
        ];

        $markdown = preg_replace(array_keys($patterns), array_values($patterns), $markdown) ?? $markdown;

        // Apply user-defined custom tags from content/custom-tags.json
        $markdown = $this->applyCustomTagDefinitions($markdown);

        return $markdown;
    }

    // ----------------------------------------------------------------------------
    // Apply user-defined custom tags from content/custom-tags.json. Each tag
    // definition has a name, opening HTML, and closing HTML. The tag
    // <name>...</name> in markdown is replaced with the defined HTML wrappers.
    // ----------------------------------------------------------------------------
    private function applyCustomTagDefinitions(string $markdown): string
    {
        $tagsFile = dirname(__DIR__) . '/content/custom-tags.json';
        if (!is_file($tagsFile)) {
            return $markdown;
        }

        $raw = file_get_contents($tagsFile);
        if ($raw === false) {
            return $markdown;
        }

        $tags = json_decode($raw, true);
        if (!is_array($tags) || empty($tags)) {
            return $markdown;
        }

        foreach ($tags as $tag) {
            if (!is_array($tag) || empty($tag['name'])) continue;
            $name = preg_quote($tag['name'], '/');
            $open = $tag['open'] ?? '';
            $close = $tag['close'] ?? '';

            // Replace <tagname>content</tagname> with the custom HTML wrappers
            $markdown = preg_replace_callback(
                '/<\s*' . $name . '\s*>(.*?)<\s*\/\s*' . $name . '\s*>/is',
                function (array $matches) use ($open, $close): string {
                    return $open . $matches[1] . $close;
                },
                $markdown
            ) ?? $markdown;
        }

        return $markdown;
    }

    // ----------------------------------------------------------------------------
    // Wrap each ## heading and the content following it in a
    // <section class="content-section"> element, closing the previous section
    // when a new heading is encountered.
    // ----------------------------------------------------------------------------
    private function wrapSectionsAroundHeadings(string $body): string
    {
        $lines = explode("\n", $body);
        $result = [];
        $insideSection = false;

        foreach ($lines as $line) {
            if (preg_match('/^\s*##\s+/', $line)) {
                if ($insideSection) {
                    $result[] = '</section>';
                }
                $result[] = '<section class="content-section" markdown="1">';
                $insideSection = true;
            }

            $result[] = $line;
        }

        if ($insideSection) {
            $result[] = '</section>';
        }

        return implode("\n", $result);
    }

    // ----------------------------------------------------------------------------
    // Map a shortcode directive name (e.g. "hero", "cards", "card") to its
    // opening HTML tag, closing HTML tag, and type identifier. Returns nulls
    // for unrecognized directive types.
    // ----------------------------------------------------------------------------
    private function openShortcode(string $directive): array
    {
        $parts = preg_split('/\s+/', trim($directive));
        if ($parts === false || $parts === []) {
            return [null, null, null];
        }

        $type = strtolower(array_shift($parts));
        $extraClasses = array_filter($parts, static fn ($part) => $part !== '');

        switch ($type) {
            case 'hero':
                $classes = array_merge(['hero'], $extraClasses);
                return [
                    '<section class="' . implode(' ', $classes) . '" markdown="1">',
                    '</section>',
                    'hero',
                ];

            case 'section':
                $base = array_merge(['content-section'], $extraClasses);
                return [
                    '<section class="' . implode(' ', $base) . '" markdown="1">',
                    '</section>',
                    'section',
                ];

            case 'cards':
                $classes = array_merge(['module-overview'], $extraClasses);
                return [
                    '<div class="' . implode(' ', $classes) . '" markdown="1">',
                    '</div>',
                    'cards',
                ];

            case 'card':
                $classes = array_merge(['module-card'], $extraClasses);
                return [
                    '<div class="' . implode(' ', $classes) . '" markdown="1">',
                    '</div>',
                    'card',
                ];

            case 'resource':
            case 'resource-links':
                $linkClasses = array_merge(['resource-links'], $extraClasses);
                return [
                    '<div class="resources-section"><div class="' . implode(' ', $linkClasses) . '">',
                    '</div></div>',
                    'resource',
                ];

            default:
                return [null, null, null];
        }
    }

    // ----------------------------------------------------------------------------
    // Pop closing tags from the shortcode stack. If a specific type is given,
    // close tags until that type is found; otherwise close only the topmost.
    // ----------------------------------------------------------------------------
    /**
     * @param array<int, array{close:string,type:string}> $stack
     */
    private function appendClosingTag(array &$result, array &$stack, ?string $type = null): void
    {
        while (!empty($stack)) {
            $closing = array_pop($stack);
            if ($closing === null) {
                continue;
            }

            $result[] = $closing['close'];

            if ($type === null || $type === $closing['type']) {
                break;
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Strip leading whitespace from HTML lines to prevent Parsedown from
    // treating indented HTML as fenced code blocks.
    // ----------------------------------------------------------------------------
    private function normalizeHtmlIndentation(string $markdown): string
    {
        // Parsedown treats indented HTML as code blocks. Strip leading horizontal
        // whitespace from HTML lines so existing templates render correctly.
        return preg_replace('/^[\t ]+(?=<)/m', '', $markdown) ?? $markdown;
    }

    // ----------------------------------------------------------------------------
    // Add markdown="1" to div elements that use overflow styles, so
    // ParsedownExtra will process markdown content inside them.
    // ----------------------------------------------------------------------------
    private function enableMarkdownInDivs(string $markdown): string
    {
        // Add markdown="1" to divs with overflow style so ParsedownExtra processes markdown inside them
        return preg_replace(
            '/<div\s+style="([^"]*overflow[^"]*)">/',
            '<div style="$1" markdown="1">',
            $markdown
        ) ?? $markdown;
    }

    // ----------------------------------------------------------------------------
    // Scan lines for the first level-1 heading (# ...) and return its text.
    // Used as a fallback title when front matter does not specify one.
    // ----------------------------------------------------------------------------
    private function detectFirstHeading(string $markdown): ?string
    {
        $lines = explode("\n", $markdown);

        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (strpos($trimmed, '# ') === 0) {
                return trim(substr($trimmed, 2));
            }
        }

        return null;
    }
}
