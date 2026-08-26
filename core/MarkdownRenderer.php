<?php

declare(strict_types=1);

namespace LiteMD;

require_once __DIR__ . '/vendor/Parsedown.php';
if (file_exists(__DIR__ . '/vendor/ParsedownExtra.php')) {
    require_once __DIR__ . '/vendor/ParsedownExtra.php';
}

// ----------------------------------------------------------------------------
// ParsedownExtended: extends ParsedownExtra (or Parsedown) to support an
// optional width suffix appended to the image src with a colon:
//
//   ![alt](images/photo.jpg:300px)
//   ![alt](images/photo.jpg:50%)
//
// Spaces around the colon are trimmed, so "photo.jpg : 300px" also works.
// The suffix is stripped from the src and applied as style="width:...".
//
// A trait holds the override so we can extend either ParsedownExtra or the
// base Parsedown without duplicating the method body.
// ----------------------------------------------------------------------------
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
    // extraction, custom tag conversion, and Parsedown rendering.
    // Returns HTML, title, and metadata.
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

    // ----------------------------------------------------------------------------
    // Normalise image width syntax before Parsedown runs. Parsedown's URL parser
    // stops at spaces, so "image.jpg : 350px" would be truncated to "image.jpg".
    // This collapses any spaces around the colon separator so all variants:
    //   image.jpg:350px  /  image.jpg :350px  /  image.jpg: 350px  /  image.jpg : 350px
    // become the canonical "image.jpg:350px" that inlineImage() expects.
    // ----------------------------------------------------------------------------
    private function normalizeImageWidthSyntax(string $body): string
    {
        // Match ![alt](url with optional spaces : size) — url must not contain ) or newlines
        return preg_replace(
            '/!\[([^\]]*)\]\(([^)\n]+?)\s*:\s*(\d+(?:\.\d+)?(?:px|%))\)/i',
            '![$1]($2:$3)',
            $body
        ) ?? $body;
    }

    // ----------------------------------------------------------------------------
    // Create the default Parsedown parser, using ParsedownExtra if available,
    // with line breaks enabled for better readability.
    // ----------------------------------------------------------------------------
    private function createDefaultParser(): \Parsedown
    {
        $parser = new ParsedownExtended();
        $parser->setBreaksEnabled(true);

        return $parser;
    }

    // ----------------------------------------------------------------------------
    // Locate the YAML-style front matter block delimited by --- at the top of
    // a markdown string. Returns [block, remainder] or null when the string
    // has no complete front matter. The single place that knows the delimiter
    // format; extractFrontMatter() and extractMeta() both build on it.
    // ----------------------------------------------------------------------------
    /**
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

    // ----------------------------------------------------------------------------
    // Extract YAML-style front matter delimited by --- from the top of the
    // markdown string. Returns the remaining body and parsed key-value metadata.
    // ----------------------------------------------------------------------------
    /**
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

    // ----------------------------------------------------------------------------
    // Extract only the front matter metadata from a markdown string, without
    // rendering. Used by Menu.php to check page properties (e.g. member: yes)
    // without duplicating the front matter parsing logic.
    // ----------------------------------------------------------------------------
    /**
     * @return array<string, string>
     */
    public static function extractMeta(string $markdown): array
    {
        $located = self::locateFrontMatter($markdown);

        return $located === null ? [] : self::parseFrontMatter($located[0]);
    }

    // ----------------------------------------------------------------------------
    // Parse a block of front matter text into an associative array of
    // lowercase key => value pairs, splitting each line on the first colon.
    // ----------------------------------------------------------------------------
    /**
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

    // ----------------------------------------------------------------------------
    // Apply custom tag definitions from core/custom-tags.php. Supports two types:
    // wrapper tags (simple open/close HTML) and handler tags (regex + callback).
    // See custom-tags.php for how to add new tags.
    // ----------------------------------------------------------------------------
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

        // Merge user-defined custom tags from custom/tags.php (gitignored,
        // so users can add their own tags without touching core files).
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

        // Run tags in a loop so nested tags (e.g. <btn> inside <leftimage>)
        // are resolved regardless of array order. Capped at 10 passes to
        // guard against infinite loops from mutually-recursive tags.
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
