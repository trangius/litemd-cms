<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Glossary;

use LiteMD\Storage;
use LiteMD\Http;
use LiteMD\ActivityLog;
use LiteMD\Plugin as PluginRegistry;
use LiteMD\BasePath;

// Render ^word^ glossary terms as tooltips.
class Plugin
{
    /** @var array<string, string>|null Terms cached for repeated ^word^ matches. */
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

    // Register the ^word^ tag, assets, admin page, and API actions.
    public static function register(): void
    {
        // Remove /admin so asset URLs work on both sides.
        $base = BasePath::detect('/admin');

        // Replace ^word^ or ^word|Display text^ with a tooltip before Markdown rendering.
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

    // Look up ^word^ case-insensitively; an optional |label changes its display text. Leave
    // unknown terms unchanged.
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

    // Save lowercase terms using the tag's allowed letters, numbers, hyphens, and
    // underscores.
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

    // Resolve the glossary file in the current content tree.
    private static function glossaryFile(): string
    {
        return \LiteMD\Content::current() . '/glossary.json';
    }

    // Load and cache lowercase terms once per request for ^word^ rendering.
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
