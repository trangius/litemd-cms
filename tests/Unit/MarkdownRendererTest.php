<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit;

use LiteMD\MarkdownRenderer;
use PHPUnit\Framework\TestCase;

// ----------------------------------------------------------------------------
// Tests for MarkdownRenderer: front matter extraction, title detection,
// hero wrapping, shortcodes, custom tags, and section wrapping.
// ----------------------------------------------------------------------------
final class MarkdownRendererTest extends TestCase
{
    private MarkdownRenderer $renderer;
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->renderer = new MarkdownRenderer();
        $this->fixturesDir = dirname(__DIR__) . '/fixtures/markdown';
    }

    // ========================================================================
    // Front matter tests
    // ========================================================================

    public function test_render_extracts_front_matter_title(): void
    {
        $md = "---\ntitle: Hello World\n---\nBody text";
        $result = $this->renderer->render($md);

        $this->assertSame('Hello World', $result['title']);
        $this->assertSame('Hello World', $result['meta']['title']);
    }

    public function test_render_extracts_multiple_meta_keys(): void
    {
        $md = "---\ntitle: Page\nsidebar: course\ndescription: A page\n---\nBody";
        $result = $this->renderer->render($md);

        $this->assertSame('Page', $result['meta']['title']);
        $this->assertSame('course', $result['meta']['sidebar']);
        $this->assertSame('A page', $result['meta']['description']);
    }

    public function test_render_returns_empty_meta_without_front_matter(): void
    {
        $md = "Just some text";
        $result = $this->renderer->render($md);

        $this->assertSame([], $result['meta']);
    }

    public function test_render_handles_unclosed_front_matter(): void
    {
        $md = "---\ntitle: Broken";
        $result = $this->renderer->render($md);

        // Without closing ---, treat as body content, not front matter
        $this->assertSame([], $result['meta']);
    }

    public function test_render_lowercases_meta_keys(): void
    {
        $md = "---\nTitle: Foo\nSIDEBAR: bar\n---\nBody";
        $result = $this->renderer->render($md);

        $this->assertArrayHasKey('title', $result['meta']);
        $this->assertArrayHasKey('sidebar', $result['meta']);
        $this->assertSame('Foo', $result['meta']['title']);
    }

    // ----------------------------------------------------------------------------
    // Front matter body_class and member keys should be accessible in meta.
    // ----------------------------------------------------------------------------
    public function test_render_extracts_all_meta_from_fixture(): void
    {
        $md = file_get_contents($this->fixturesDir . '/frontmatter.md');
        $result = $this->renderer->render($md);

        $this->assertSame('Test Page', $result['meta']['title']);
        $this->assertSame('course', $result['meta']['sidebar']);
        $this->assertSame('A test page', $result['meta']['description']);
        $this->assertSame('yes', $result['meta']['member']);
        $this->assertSame('custom-class', $result['meta']['body_class']);
    }

    // ========================================================================
    // Title detection tests
    // ========================================================================

    public function test_render_detects_title_from_h1(): void
    {
        $md = "# My Page Title\n\nSome content.";
        $result = $this->renderer->render($md);

        $this->assertSame('My Page Title', $result['title']);
    }

    public function test_render_prefers_front_matter_title_over_h1(): void
    {
        $md = "---\ntitle: Front Matter Title\n---\n# H1 Title\nBody";
        $result = $this->renderer->render($md);

        $this->assertSame('Front Matter Title', $result['title']);
    }

    public function test_render_returns_null_title_when_none_found(): void
    {
        $md = "No heading here, just text.";
        $result = $this->renderer->render($md);

        $this->assertNull($result['title']);
    }

    // ========================================================================
    // Hero wrapping tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // When markdown starts with a # heading, it should be wrapped in a
    // <section class="hero"> block.
    // ----------------------------------------------------------------------------
    public function test_render_wraps_leading_h1_in_hero_section(): void
    {
        $md = "# Big Title\nSubtitle text";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="hero"', $result['html']);
    }

    public function test_render_does_not_wrap_hero_without_leading_h1(): void
    {
        $md = "## Not a hero\nJust a section.";
        $result = $this->renderer->render($md);

        $this->assertStringNotContainsString('class="hero"', $result['html']);
    }

    public function test_render_hero_stops_at_blank_line(): void
    {
        $md = "# Title\nSubtitle\n\n## Next Section\nMore content.";
        $result = $this->renderer->render($md);

        // Hero should contain the title and subtitle
        $this->assertStringContainsString('class="hero"', $result['html']);
        // The ## heading should not be inside the hero
        $this->assertStringContainsString('content-section', $result['html']);
    }

    // ========================================================================
    // Shortcode tests
    // ========================================================================

    public function test_render_hero_shortcode(): void
    {
        $md = "::: hero\n# Title\nDescription\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="hero"', $result['html']);
    }

    public function test_render_cards_shortcode(): void
    {
        $md = "::: cards\nSome content\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="module-overview"', $result['html']);
    }

    public function test_render_card_shortcode(): void
    {
        $md = "::: card\nCard content\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="module-card"', $result['html']);
    }

    public function test_render_section_shortcode(): void
    {
        $md = "::: section\nSection content\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="content-section"', $result['html']);
    }

    public function test_render_resource_shortcode(): void
    {
        $md = "::: resource\nResource content\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="resources-section"', $result['html']);
    }

    public function test_render_nested_shortcodes(): void
    {
        $md = "::: cards\n::: card\nCard text\n:::\n::: card\nCard 2\n:::\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('module-overview', $result['html']);
        $this->assertStringContainsString('module-card', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Unclosed shortcodes should auto-close at end of input.
    // ----------------------------------------------------------------------------
    public function test_render_unclosed_shortcode_auto_closes(): void
    {
        $md = "::: hero\nSome content with no closing";
        $result = $this->renderer->render($md);

        // Should still produce valid output with the hero section
        $this->assertStringContainsString('class="hero"', $result['html']);
    }

    public function test_render_shortcode_with_extra_classes(): void
    {
        $md = "::: hero centered\nTitle\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('hero centered', $result['html']);
    }

    // ========================================================================
    // Custom tag tests
    // ========================================================================

    public function test_render_btn_tag_with_href(): void
    {
        $md = '<btn href="https://example.com">Click me</btn>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('href="https://example.com"', $result['html']);
        $this->assertStringContainsString('class="resource-link"', $result['html']);
        $this->assertStringContainsString('Click me', $result['html']);
    }

    public function test_render_btn_tag_with_markdown_link(): void
    {
        $md = '<btn>[Link Text](https://example.com/page)</btn>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('href="https://example.com/page"', $result['html']);
        $this->assertStringContainsString('Link Text', $result['html']);
        $this->assertStringContainsString('class="resource-link"', $result['html']);
    }

    public function test_render_leftimage_tag(): void
    {
        $md = '<leftimage src="images/photo.jpg" width="400px">Description text.</leftimage>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="content-image-row"', $result['html']);
        $this->assertStringContainsString('src="images/photo.jpg"', $result['html']);
        $this->assertStringContainsString('width: 400px', $result['html']);
    }

    public function test_render_rightimage_tag(): void
    {
        $md = '<rightimage src="images/other.jpg">Text here.</rightimage>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('content-image-row--reverse', $result['html']);
    }

    public function test_render_resource_tag_with_links(): void
    {
        $md = "<resource>\n[Video](/videos)\n[Contact](/contact)\n</resource>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="resources-section"', $result['html']);
        $this->assertStringContainsString('class="resource-links"', $result['html']);
        $this->assertStringContainsString('href="/videos"', $result['html']);
        $this->assertStringContainsString('href="/contact"', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Custom tags nested inside each other should be resolved via multi-pass.
    // ----------------------------------------------------------------------------
    public function test_render_nested_custom_tags(): void
    {
        $md = '<leftimage src="img.jpg" width="300px"><btn href="/go">Go</btn></leftimage>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('content-image-row', $result['html']);
        $this->assertStringContainsString('resource-link', $result['html']);
    }

    // ========================================================================
    // Section wrapping tests
    // ========================================================================

    // ----------------------------------------------------------------------------
    // ## headings after a hero should each be wrapped in content-section.
    // ----------------------------------------------------------------------------
    public function test_render_wraps_h2_headings_in_sections(): void
    {
        $md = "# Title\nIntro\n\n## First\nFirst content.\n\n## Second\nSecond content.";
        $result = $this->renderer->render($md);

        // Count content-section occurrences — should have at least 2
        $count = substr_count($result['html'], 'content-section');
        $this->assertGreaterThanOrEqual(2, $count);
    }

    // ========================================================================
    // Edge cases
    // ========================================================================

    public function test_render_empty_string(): void
    {
        $result = $this->renderer->render('');

        $this->assertSame([], $result['meta']);
        $this->assertNull($result['title']);
    }

    public function test_render_normalizes_windows_line_endings(): void
    {
        $md = "---\r\ntitle: Win\r\n---\r\nBody text.";
        $result = $this->renderer->render($md);

        $this->assertSame('Win', $result['meta']['title']);
    }

    // ----------------------------------------------------------------------------
    // Full fixture file test: verifies the complete rendering pipeline
    // processes a file with shortcodes end-to-end.
    // ----------------------------------------------------------------------------
    public function test_render_full_shortcodes_fixture(): void
    {
        $md = file_get_contents($this->fixturesDir . '/shortcodes.md');
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('hero', $result['html']);
        $this->assertStringContainsString('module-overview', $result['html']);
        $this->assertStringContainsString('module-card', $result['html']);
        $this->assertStringContainsString('content-section', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Full fixture file test: verifies the complete rendering pipeline
    // processes custom tags end-to-end.
    // ----------------------------------------------------------------------------
    public function test_render_full_custom_tags_fixture(): void
    {
        $md = file_get_contents($this->fixturesDir . '/custom-tags.md');
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('resource-link', $result['html']);
        $this->assertStringContainsString('content-image-row', $result['html']);
        $this->assertStringContainsString('content-image-row--reverse', $result['html']);
        $this->assertStringContainsString('resources-section', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The resource-links shortcode alias should work the same as resource.
    // ----------------------------------------------------------------------------
    public function test_render_resource_links_shortcode_alias(): void
    {
        $md = "::: resource-links\nContent\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('resources-section', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The leftimage tag should default to 300px width when none is specified.
    // ----------------------------------------------------------------------------
    public function test_render_leftimage_default_width(): void
    {
        $md = '<leftimage src="img.jpg">Text</leftimage>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('width: 300px', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The resource tag with no valid links inside should produce empty output.
    // ----------------------------------------------------------------------------
    public function test_render_resource_tag_with_no_links(): void
    {
        $md = "<resource>\nJust plain text, no links\n</resource>";
        $result = $this->renderer->render($md);

        // No resource-links div when there are no actual markdown links
        $this->assertStringNotContainsString('resource-links', $result['html']);
    }
}
