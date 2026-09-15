<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/vendor/Parsedown.php';
if (file_exists(__DIR__ . '/vendor/ParsedownExtra.php')) {
    require_once __DIR__ . '/vendor/ParsedownExtra.php';
}

// Support image widths such as ![alt](photo.jpg:300px) or :50% in Parsedown and
// ParsedownExtra.
trait ParsedownWidthImage
{
    protected function inlineImage($Excerpt)
    {
        $Inline = parent::inlineImage($Excerpt);
        if (!isset($Inline)) {
            return $Inline;
        }

        // Strip optional ":300px" or ":50%" (with optional surrounding spaces) from src
        $src = $Inline['element']['attributes']['src'] ?? '';
        if (preg_match('/^(.+?)\s*:\s*(\d+(?:\.\d+)?(?:px|%))$/i', trim($src), $m)) {
            $Inline['element']['attributes']['src']   = $m[1];
            $Inline['element']['attributes']['style'] = 'width: ' . $m[2] . ';';
        }

        return $Inline;
    }
}

if (class_exists('\ParsedownExtra')) {
    class ParsedownExtended extends \ParsedownExtra { use ParsedownWidthImage; }
} else {
    class ParsedownExtended extends \Parsedown    { use ParsedownWidthImage; }
}

final class MarkdownRenderer
{
    private \Parsedown $parser;

    // Use the supplied parser or create the default.
    public function __construct(?\Parsedown $parser = null)
    {
        $this->parser = $parser ?? $this->createDefaultParser();
    }

    /**
     * Render Markdown with front matter and custom tags; return HTML, title, and metadata.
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
        $body = $this->normalizeImageWidthSyntax($body);
        $body = $this->convertCustomTags($body);
        $body = $this->wrapSectionsAroundHeadings($body);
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

    // Remove spaces around image width suffixes before Parsedown truncates URLs at spaces.
    private function normalizeImageWidthSyntax(string $body): string
    {
        // Match ![alt](url with optional spaces : size) — url must not contain ) or newlines
        return preg_replace(
            '/!\[([^\]]*)\]\(([^)\n]+?)\s*:\s*(\d+(?:\.\d+)?(?:px|%))\)/i',
            '![$1]($2:$3)',
            $body
        ) ?? $body;
    }

    // Create the extended parser with line breaks enabled.
    private function createDefaultParser(): \Parsedown
    {
        $parser = new ParsedownExtended();
        $parser->setBreaksEnabled(true);

        return $parser;
    }

    /**
     * Find leading --- front matter. Return [block, remainder], or null if incomplete or
     * absent.
     *
     * @return array{0:string,1:string}|null
     */
    private static function locateFrontMatter(string $markdown): ?array
    {
        $trimmed = ltrim($markdown, "\n");
        if (strpos($trimmed, "---\n") !== 0) {
            return null;
        }

        $endPos = strpos($trimmed, "\n---", 4);
        if ($endPos === false) {
            return null;
        }

        return [substr($trimmed, 4, $endPos - 4), substr($trimmed, $endPos + 4)];
    }

    /**
     * Return the Markdown body and parsed front matter.
     *
     * @return array{0:string,1:array<string,string>}
     */
    private function extractFrontMatter(string $markdown): array
    {
        $located = self::locateFrontMatter($markdown);
        if ($located === null) {
            return [$markdown, []];
        }

        [$frontMatter, $remaining] = $located;

        return [ltrim($remaining, "\n"), self::parseFrontMatter($frontMatter)];
    }

    /**
     * Read front matter without rendering the Markdown.
     *
     * @return array<string, string>
     */
    public static function extractMeta(string $markdown): array
    {
        $located = self::locateFrontMatter($markdown);

        return $located === null ? [] : self::parseFrontMatter($located[0]);
    }

    /**
     * Split front matter at each line's first colon and lowercase keys.
     *
     * @return array<string, string>
     */
    private static function parseFrontMatter(string $block): array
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

    // Apply wrapper and handler tags from core, custom/tags.php, and plugins.
    private function convertCustomTags(string $markdown): string
    {
        $tagsFile = __DIR__ . '/custom-tags.php';
        if (!is_file($tagsFile)) {
            return $markdown;
        }

        $tags = require $tagsFile;
        if (!is_array($tags)) {
            return $markdown;
        }

        // Append site tags from custom/tags.php.
        $userTagsFile = dirname(__DIR__) . '/custom/tags.php';
        if (is_file($userTagsFile)) {
            $userTags = require $userTagsFile;
            if (is_array($userTags)) {
                $tags = array_merge($tags, $userTags);
            }
        }

        // Merge custom tags registered by plugins (e.g. <gallery>)
        $pluginTags = \LiteMD\Plugin::customTags();
        if (!empty($pluginTags)) {
            $tags = array_merge($tags, $pluginTags);
        }

        // Repeat for nested tags; stop after 10 passes to limit recursive replacements.
        $maxPasses = 10;
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $before = $markdown;

            foreach ($tags as $tag) {
                if (!is_array($tag) || empty($tag['name'])) continue;

                // Handler tags: use the provided pattern and callback
                if (isset($tag['pattern'], $tag['handler'])) {
                    $markdown = preg_replace_callback(
                        $tag['pattern'],
                        $tag['handler'],
                        $markdown
                    ) ?? $markdown;
                    continue;
                }

                // Wrapper tags: auto-generate regex from the tag name
                if (isset($tag['open'], $tag['close'])) {
                    $name = preg_quote($tag['name'], '/');
                    $open = $tag['open'];
                    $close = $tag['close'];
                    $markdown = preg_replace_callback(
                        '/<\s*' . $name . '\s*>(.*?)<\s*\/\s*' . $name . '\s*>/is',
                        function (array $matches) use ($open, $close): string {
                            return $open . $matches[1] . $close;
                        },
                        $markdown
                    ) ?? $markdown;
                }
            }

            // Stop when no more tags were replaced
            if ($markdown === $before) break;
        }

        return $markdown;
    }

    // Wrap each ## heading and following content in a content-section, ending at the next
    // ## heading.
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

    // Strip HTML indentation so Parsedown does not treat it as an indented code block.
    private function normalizeHtmlIndentation(string $markdown): string
    {
        // Remove horizontal indentation before HTML tags.
        return preg_replace('/^[\t ]+(?=<)/m', '', $markdown) ?? $markdown;
    }

    // Enable Markdown inside divs with an overflow style.
    private function enableMarkdownInDivs(string $markdown): string
    {
        // Add markdown="1" to matching divs.
        return preg_replace(
            '/<div\s+style="([^"]*overflow[^"]*)">/',
            '<div style="$1" markdown="1">',
            $markdown
        ) ?? $markdown;
    }

    // Use the first # heading as the title fallback.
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
