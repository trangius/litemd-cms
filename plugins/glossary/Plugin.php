<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Glossary;

use LiteMD\Storage;
use LiteMD\Http;
use LiteMD\ActivityLog;
use LiteMD\Plugin as PluginRegistry;
use LiteMD\BasePath;

// Glossary plugin.
// Defines words with descriptions and renders %word% in pages as a hover tooltip.
class Plugin
{
    /** @var array<string, string>|null Cached terms so a page with many %words% reads the file once */
    private static ?array $termsCache = null;

    // Plugin metadata.
    public static function meta(): array
    {
        return [
            'name'        => 'Glossary',
            'version'     => '1.0',
            'description' => 'Define words and descriptions, then write ^word^ in a page to show the description as a tooltip.',
            'author'      => 'LiteMD',
            'requires'    => [],
        ];
    }

    // Nothing to set up — the glossary file is created on first save.
    public static function setup(): void
    {
    }

    // Return the uninstall actions.
    public static function uninstall(): array
    {
        return [
            [
                'description' => 'Delete the glossary data (content/glossary.json).',
                'destructive' => true,
                'execute'     => function () {
                    $file = self::glossaryFile();
                    if (is_file($file)) {
                        unlink($file);
                    }
                },
            ],
        ];
    }

    // Register the %word% tag, assets, admin page, and API actions.
    public static function register(): void
    {
        // Remove /admin so asset URLs work on both sides.
        $base = BasePath::detect('/admin');

        // Replace ^word^ (optionally ^word|Display text^) with a tooltip span.
        // Runs on the raw markdown before Parsedown, like all custom tags.
        // ParsedownExtra footnotes ([^1]) use a single caret inside brackets,
        // so they never match this two-caret pattern.
        PluginRegistry::addCustomTag([
            'name'    => 'glossary',
            'pattern' => '/\^([\p{L}\p{N}_-]+)(?:\|([^^\n]+))?\^/u',
            'handler' => [self::class, 'renderTag'],
        ]);

        // Load the public tooltip assets.
        PluginRegistry::addAsset('css', $base . '/plugins/glossary/assets/glossary.css');
        PluginRegistry::addAsset('js', $base . '/plugins/glossary/assets/glossary.js');

        // Add the admin glossary page.
        PluginRegistry::addAdminPage([
            'slug'        => 'glossary',
            'label'       => 'Glossary',
            'icon'        => '<path d="M5 2.5h10.5v15H5a2 2 0 0 1-2-2v-11a2 2 0 0 1 2-2z" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M3 13.5a2 2 0 0 1 2-2h10.5" fill="none" stroke="currentColor" stroke-width="1.5"/><line x1="6.5" y1="6" x2="12" y2="6" stroke="currentColor" stroke-width="1.5"/>',
            'file'        => __DIR__ . '/admin/page.php',
            'scripts'     => ['../plugins/glossary/admin/page.js'],
            'description' => 'Define words and their descriptions for ^word^ tooltips.',
        ]);

        // Add the glossary API actions.
        PluginRegistry::addApiAction('glossary-get', [self::class, 'apiGet'], 'GET');
        PluginRegistry::addApiAction('glossary-save', [self::class, 'apiSave'], 'POST');
    }

    // ----------------------------------------------------------------------------
    // Render one ^word^ match as a tooltip span. The lookup is case-insensitive
    // (keys are stored lowercase). ^word|Display text^ shows "Display text" but
    // looks up "word" — useful for capitalization or plural forms. Unknown words
    // are left exactly as written so typos stay visible on the page.
    // ----------------------------------------------------------------------------
    public static function renderTag(array $matches): string
    {
        $key = mb_strtolower(trim($matches[1]));
        $display = isset($matches[2]) && trim($matches[2]) !== '' ? trim($matches[2]) : $matches[1];

        $terms = self::loadTerms();
        if (!isset($terms[$key]) || $terms[$key] === '') {
            return $matches[0];
        }

        $word = htmlspecialchars($display, ENT_QUOTES, 'UTF-8');
        $desc = htmlspecialchars($terms[$key], ENT_QUOTES, 'UTF-8');

        // tabindex makes the tooltip keyboard-reachable (shown via :focus in CSS)
        return '<span class="glossary-term" tabindex="0">' . $word
            . '<span class="glossary-tip" role="tooltip">' . $desc . '</span></span>';
    }

    // Return all terms for the admin editor.
    public static function apiGet(array $payload = []): void
    {
        Http::jsonResponse([
            'ok'    => true,
            'terms' => self::loadTerms(),
        ]);
    }

    // ----------------------------------------------------------------------------
    // Save the full term list. Keys are lowercased and must only contain letters,
    // numbers, hyphens, and underscores (the same set the ^word^ pattern matches),
    // so every saved term is actually reachable from a page.
    // ----------------------------------------------------------------------------
    public static function apiSave(array $payload = []): void
    {
        $terms = $payload['terms'] ?? [];
        if (!is_array($terms)) {
            Http::errorResponse('Invalid terms payload.', 400);
            return;
        }

        // Keep only valid keys with non-empty descriptions.
        $cleaned = [];
        foreach ($terms as $word => $desc) {
            $word = mb_strtolower(trim((string) $word));
            $desc = trim((string) $desc);
            if ($word === '' || $desc === '') continue;
            if (!preg_match('/^[\p{L}\p{N}_-]+$/u', $word)) continue;
            $cleaned[$word] = $desc;
        }
        ksort($cleaned);

        $json = json_encode(
            ['terms' => $cleaned === [] ? new \stdClass() : $cleaned],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if (!Storage::writeAtomic(self::glossaryFile(), $json)) {
            Http::errorResponse('Could not save glossary.', 500);
            return;
        }

        self::$termsCache = null;
        ActivityLog::write('Glossary saved (' . count($cleaned) . ' terms)');
        Http::jsonResponse(['ok' => true, 'count' => count($cleaned)]);
    }

    // Return the glossary file path. Context-dependent: the admin reads and
    // writes the staging tree; the live site reads the published snapshot.
    private static function glossaryFile(): string
    {
        return \LiteMD\Content::current() . '/glossary.json';
    }

    // ----------------------------------------------------------------------------
    // Load the term map (lowercase word => description) from the glossary file.
    // Cached for the request since the tag handler runs once per %word% match.
    // ----------------------------------------------------------------------------
    private static function loadTerms(): array
    {
        if (self::$termsCache !== null) {
            return self::$termsCache;
        }

        self::$termsCache = [];
        $file = self::glossaryFile();
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && is_array($data['terms'] ?? null)) {
                self::$termsCache = $data['terms'];
            }
        }

        return self::$termsCache;
    }
}
