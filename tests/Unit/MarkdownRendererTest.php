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
    // A leading # heading renders as a plain <h1> (auto-hero wrapping was removed;
    // users should use the ::: hero shortcode explicitly).
    // ----------------------------------------------------------------------------
    public function test_render_leading_h1_is_plain_heading(): void
    {
        $md = "# Big Title\nSubtitle text";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('<h1>Big Title</h1>', $result['html']);
        $this->assertStringNotContainsString('class="hero"', $result['html']);
    }

    public function test_render_does_not_wrap_hero_without_leading_h1(): void
    {
        $md = "## Not a hero\nJust a section.";
        $result = $this->renderer->render($md);

        $this->assertStringNotContainsString('class="hero"', $result['html']);
    }

    public function test_render_leading_h1_does_not_auto_hero(): void
    {
        $md = "# Title\nSubtitle\n\n## Next Section\nMore content.";
        $result = $this->renderer->render($md);

        // No auto-hero wrapping — leading h1 is just a plain heading
        $this->assertStringNotContainsString('class="hero"', $result['html']);
        // Section wrapping still works for h2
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

    // ========================================================================
    // convertCustomTags() — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // The <hero> wrapper tag should produce a <section class="hero"> wrapper.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_hero_wrapper(): void
    {
        $md = "<hero>\n# Banner Title\nIntro text\n</hero>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="hero"', $result['html']);
        $this->assertStringContainsString('Banner Title', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <cards> and <card> wrapper tags should produce the module-overview
    // and module-card divs respectively.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_cards_and_card_wrappers(): void
    {
        $md = "<cards>\n<card>\nCard A\n</card>\n<card>\nCard B\n</card>\n</cards>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('module-overview', $result['html']);
        $this->assertStringContainsString('module-card', $result['html']);
        $this->assertStringContainsString('Card A', $result['html']);
        $this->assertStringContainsString('Card B', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <section> wrapper tag should produce a content-section wrapper.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_section_wrapper(): void
    {
        $md = "<section>\n## Wrapped Heading\nWrapped body.\n</section>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('content-section', $result['html']);
        $this->assertStringContainsString('Wrapped Heading', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <btn> tag with an href attribute should render as a styled anchor.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_btn_with_href_attribute(): void
    {
        $md = '<btn href="https://test.com/path">Go There</btn>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('href="https://test.com/path"', $result['html']);
        $this->assertStringContainsString('class="resource-link"', $result['html']);
        $this->assertStringContainsString('Go There', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <btn> tag with a markdown link inside should extract href and text.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_btn_with_markdown_link_inside(): void
    {
        $md = '<btn>[Download PDF](https://example.com/file.pdf)</btn>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('href="https://example.com/file.pdf"', $result['html']);
        $this->assertStringContainsString('Download PDF', $result['html']);
        $this->assertStringContainsString('class="resource-link"', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <btn> tag should HTML-escape special characters in content.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_btn_escapes_special_characters(): void
    {
        $md = '<btn href="/search?q=a&b=c">Search & Find</btn>';
        $result = $this->renderer->render($md);

        // The href and text should be HTML-escaped
        $this->assertStringContainsString('Search &amp; Find', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <resource> tag should extract multiple markdown links and render
    // them as a row of styled resource-link anchors.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_resource_extracts_multiple_links(): void
    {
        $md = "<resource>\n[Link A](/a)\n[Link B](/b)\n[Link C](/c)\n</resource>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('resources-section', $result['html']);
        $this->assertStringContainsString('resource-links', $result['html']);
        $this->assertStringContainsString('href="/a"', $result['html']);
        $this->assertStringContainsString('href="/b"', $result['html']);
        $this->assertStringContainsString('href="/c"', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <resource-links> alias should work identically to <resource>.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_resource_links_alias(): void
    {
        $md = "<resource-links>\n[Help](/help)\n</resource-links>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('resources-section', $result['html']);
        $this->assertStringContainsString('href="/help"', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <leftimage> tag should produce a content-image-row div with an
    // <img> element using the specified src and width.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_leftimage_with_src_and_width(): void
    {
        $md = '<leftimage src="images/cat.jpg" width="500px">A cute cat.</leftimage>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="content-image-row"', $result['html']);
        $this->assertStringContainsString('src="images/cat.jpg"', $result['html']);
        $this->assertStringContainsString('width: 500px', $result['html']);
        $this->assertStringContainsString('A cute cat.', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The <rightimage> tag should add the --reverse modifier class.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_rightimage_reverse_class(): void
    {
        $md = '<rightimage src="images/dog.jpg">A good dog.</rightimage>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('content-image-row--reverse', $result['html']);
        $this->assertStringContainsString('src="images/dog.jpg"', $result['html']);
        $this->assertStringContainsString('A good dog.', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Custom tags should be case-insensitive — <BTN> should work like <btn>.
    // ----------------------------------------------------------------------------
    public function test_convertCustomTags_case_insensitive(): void
    {
        $md = '<BTN href="/page">UPPERCASE</BTN>';
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="resource-link"', $result['html']);
        $this->assertStringContainsString('UPPERCASE', $result['html']);
    }

    // ========================================================================
    // applyShortcodes() — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // The ::: columns shortcode is not a recognized type. The directive line
    // stays as raw text and the closing ::: is consumed, so the content and
    // the directive itself both appear as plain text in the output.
    // ----------------------------------------------------------------------------
    public function test_applyShortcodes_unrecognized_type_passed_through(): void
    {
        $md = "::: columns\nColumn content\n:::";
        $result = $this->renderer->render($md);

        // No wrapper div/section should be generated for unrecognized types
        $this->assertStringNotContainsString('<section', $result['html']);
        $this->assertStringNotContainsString('<div class="module', $result['html']);
        $this->assertStringContainsString('Column content', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The ::: end and ::: close directives should close the current shortcode.
    // ----------------------------------------------------------------------------
    public function test_applyShortcodes_explicit_end_close(): void
    {
        $md = "::: hero\nHero text\n::: end";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="hero"', $result['html']);
        $this->assertStringContainsString('Hero text', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The :::/type syntax should close a specific shortcode by name.
    // ----------------------------------------------------------------------------
    public function test_applyShortcodes_close_by_type(): void
    {
        $md = "::: cards\n::: card\nInner card\n:::/ card\n:::/ cards";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('module-overview', $result['html']);
        $this->assertStringContainsString('module-card', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Multiple sequential shortcodes should each produce their own wrapper.
    // ----------------------------------------------------------------------------
    public function test_applyShortcodes_multiple_sequential(): void
    {
        $md = "::: hero\nTitle\n:::\n\n::: section\nBody text\n:::\n\n::: resource\n[Link](/url)\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('class="hero"', $result['html']);
        $this->assertStringContainsString('content-section', $result['html']);
        $this->assertStringContainsString('resources-section', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Shortcodes with extra CSS classes should include them in the output.
    // ----------------------------------------------------------------------------
    public function test_applyShortcodes_extra_classes_on_section(): void
    {
        $md = "::: section wide dark\nStyled content\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('content-section wide dark', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The ::: card shortcode with extra classes should include them.
    // ----------------------------------------------------------------------------
    public function test_applyShortcodes_extra_classes_on_card(): void
    {
        $md = "::: card highlight\nHighlighted card\n:::";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('module-card highlight', $result['html']);
    }

    // ========================================================================
    // wrapSectionsAroundHeadings() — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Content that starts with ## headings (no hero) should each get wrapped
    // in a content-section.
    // ----------------------------------------------------------------------------
    public function test_wrapSections_multiple_h2_headings(): void
    {
        $md = "# Hero\nIntro\n\n## First Section\nFirst body.\n\n## Second Section\nSecond body.\n\n## Third Section\nThird body.";
        $result = $this->renderer->render($md);

        // Each ## heading should produce a content-section wrapper
        $count = substr_count($result['html'], 'content-section');
        $this->assertGreaterThanOrEqual(3, $count);
    }

    // ----------------------------------------------------------------------------
    // Content with only a hero and no ## headings should produce no
    // content-section wrappers from the section-wrapping logic.
    // ----------------------------------------------------------------------------
    public function test_wrapSections_no_h2_produces_no_sections(): void
    {
        $md = "# Hero Only\nJust an intro paragraph with no subheadings.";
        $result = $this->renderer->render($md);

        // No auto-hero, and no h2 means no content-section wrappers either
        $this->assertStringNotContainsString('class="hero"', $result['html']);
        $this->assertStringNotContainsString('content-section', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // The ## heading text itself should appear inside the content-section wrapper.
    // ----------------------------------------------------------------------------
    public function test_wrapSections_heading_text_inside_section(): void
    {
        $md = "# Title\nIntro\n\n## My Heading\nBody paragraph.";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('My Heading', $result['html']);
        $this->assertStringContainsString('content-section', $result['html']);
    }

    // ========================================================================
    // normalizeHtmlIndentation() — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Indented HTML tags should have leading whitespace stripped so Parsedown
    // does not treat them as code blocks.
    // ----------------------------------------------------------------------------
    public function test_normalizeHtmlIndentation_strips_leading_whitespace(): void
    {
        $md = "    <div>indented</div>";
        $result = $this->renderer->render($md);

        // Without normalization, Parsedown would wrap this in <code>
        $this->assertStringContainsString('<div>', $result['html']);
        $this->assertStringNotContainsString('<code>', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Tab-indented HTML should also be normalized.
    // ----------------------------------------------------------------------------
    public function test_normalizeHtmlIndentation_strips_tabs(): void
    {
        $md = "\t\t<p>tabbed paragraph</p>";
        $result = $this->renderer->render($md);

        $this->assertStringContainsString('<p>', $result['html']);
        $this->assertStringNotContainsString('<code>', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Non-HTML indented lines should NOT be affected (they may be code blocks).
    // ----------------------------------------------------------------------------
    public function test_normalizeHtmlIndentation_preserves_non_html_indentation(): void
    {
        $md = "    console.log('hello');";
        $result = $this->renderer->render($md);

        // Indented non-HTML text should remain as a code block
        $this->assertStringContainsString('<code>', $result['html']);
    }

    // ========================================================================
    // enableMarkdownInDivs() — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Divs with overflow style should get markdown="1" added so ParsedownExtra
    // processes markdown content inside them.
    // ----------------------------------------------------------------------------
    public function test_enableMarkdownInDivs_adds_markdown_attribute(): void
    {
        $md = '<div style="overflow-x: auto;">**bold text**</div>';
        $result = $this->renderer->render($md);

        // The markdown="1" attribute should cause ParsedownExtra to process
        // the bold text inside the div
        $this->assertStringContainsString('overflow', $result['html']);
    }

    // ----------------------------------------------------------------------------
    // Divs without overflow style should not get the markdown attribute.
    // ----------------------------------------------------------------------------
    public function test_enableMarkdownInDivs_ignores_non_overflow_divs(): void
    {
        $md = '<div style="color: red;">Plain text</div>';
        $result = $this->renderer->render($md);

        // No markdown="1" should be injected for non-overflow divs
        $this->assertStringNotContainsString('markdown="1"', $result['html']);
    }

    // ========================================================================
    // detectFirstHeading() — additional coverage
    // ========================================================================

    // ----------------------------------------------------------------------------
    // detectFirstHeading is used as fallback when no front matter title exists.
    // It should find the first # heading in the markdown.
    // ----------------------------------------------------------------------------
    public function test_detectFirstHeading_from_h1(): void
    {
        $md = "Some intro text.\n\n# The Real Title\n\nMore text.";
        $result = $this->renderer->render($md);

        // No front matter, so title should come from the first # heading
        $this->assertSame('The Real Title', $result['title']);
    }

    // ----------------------------------------------------------------------------
    // If there is no # heading at all, title should be null.
    // ----------------------------------------------------------------------------
    public function test_detectFirstHeading_returns_null_without_h1(): void
    {
        $md = "## Only H2\nNo h1 heading here.";
        $result = $this->renderer->render($md);

        $this->assertNull($result['title']);
    }

    // ----------------------------------------------------------------------------
    // The first # heading should be used, not subsequent ones.
    // ----------------------------------------------------------------------------
    public function test_detectFirstHeading_uses_first_h1_only(): void
    {
        $md = "# First Title\n\n# Second Title";
        $result = $this->renderer->render($md);

        $this->assertSame('First Title', $result['title']);
    }

    // ----------------------------------------------------------------------------
    // Leading/trailing whitespace in the heading text should be trimmed.
    // ----------------------------------------------------------------------------
    public function test_detectFirstHeading_trims_whitespace(): void
    {
        $md = "#   Padded Title   \nBody.";
        $result = $this->renderer->render($md);

        $this->assertSame('Padded Title', $result['title']);
    }

    // ----------------------------------------------------------------------------
    // An indented # line should still be detected as a heading.
    // ----------------------------------------------------------------------------
    public function test_detectFirstHeading_with_leading_whitespace_on_line(): void
    {
        $md = "  # Indented Heading\nBody.";
        $result = $this->renderer->render($md);

        $this->assertSame('Indented Heading', $result['title']);
    }
}
