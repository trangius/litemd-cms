<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Gallery;

use LiteMD\Storage;
use LiteMD\OperationException;
use LiteMD\Http;
use LiteMD\History;
use LiteMD\ActivityLog;
use LiteMD\Plugin as PluginRegistry;
use LiteMD\BasePath;
use LiteMD\Content;

// Gallery plugin.
// Stores galleries as JSON files and renders them with <gallery>slug</gallery>.
class Plugin
{
    // Plugin metadata.
    public static function meta(): array
    {
        return [
            'name'        => 'Gallery',
            'version'     => '1.0',
            'description' => 'Create image galleries and embed them in pages.',
            'author'      => 'LiteMD',
            'requires'    => [],
        ];
    }

    // Create private storage after migrating any existing galleries.
    public static function setup(): void
    {
        self::upgrade();
        $dir = self::galleryDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new OperationException('Could not create Gallery storage.', 500);
        }
    }

    // Explicit maintenance only: never move data during register() or rendering.
    // Move each tree independently so unpublished edits never become public.
    public static function upgrade(): void
    {
        foreach ([Content::stagingDir(), Content::publicDir(), Content::root()] as $tree) {
            $legacy = $tree . '/galleries';
            $target = Content::pluginDataDir('gallery', $tree);
            if (is_link($legacy)) {
                throw new OperationException('Legacy Gallery storage must not be a symbolic link.', 500);
            }
            if (!is_dir($legacy)) continue;
            foreach (scandir($legacy) ?: [] as $entry) {
                if (is_link($legacy . '/' . $entry)) {
                    throw new OperationException('Remove symbolic links from legacy Gallery storage before upgrading.', 500);
                }
            }
            // Never overwrite another copy, including a partially migrated site.
            if (file_exists($target) && (!is_dir($target) || count(scandir($target) ?: []) > 2)) {
                throw new OperationException('Both legacy and private Gallery storage exist in ' . $tree . '. Resolve the conflict before upgrading.', 409);
            }
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true)) {
                throw new OperationException('Could not create private plugin storage.', 500);
            }
            if (is_dir($target) && !rmdir($target)) {
                throw new OperationException('Could not replace empty Gallery storage.', 500);
            }
            if (!rename($legacy, $target)) {
                throw new OperationException('Could not migrate Gallery storage in ' . $tree . '.', 500);
            }
        }
    }

    // Return the uninstall actions.
    public static function uninstall(): array
    {
        return [
            [
                'description' => 'Delete Gallery data from the active content tree. Images will not be deleted.',
                'destructive' => true,
                'execute'     => function () {
                    $dir = self::galleryDir();
                    if (!is_dir($dir)) return;
                    // Delete the gallery files, then the folder.
                    foreach (glob($dir . '/*.json') as $file) {
                        unlink($file);
                    }
                    rmdir($dir);
                },
            ],
        ];
    }

    // Register the tag, assets, admin page, and API actions.
    public static function register(): void
    {
        // Remove /admin so asset URLs work on both sides.
        $base = BasePath::detect('/admin');

        // Render the gallery tag on the public site.
        PluginRegistry::addCustomTag([
            'name'    => 'gallery',
            'pattern' => '/<\s*gallery\s*>(.*?)<\s*\/\s*gallery\s*>/is',
            'handler' => [self::class, 'renderTag'],
        ]);

        // Load the public gallery assets.
        PluginRegistry::addAsset('css', $base . '/plugins/gallery/assets/gallery.css');
        PluginRegistry::addAsset('js', $base . '/plugins/gallery/assets/gallery.js');

        // Add the admin galleries page.
        PluginRegistry::addAdminPage([
            'slug'        => 'gallery',
            'label'       => 'Galleries',
            'icon'        => '<rect x="2" y="2" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="11" y="2" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="2" y="11" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="11" y="11" width="7" height="7" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/>',
            'file'        => __DIR__ . '/admin/page.php',
            'scripts'     => ['file-browser.js', 'media-picker.js', '../plugins/gallery/admin/page.js'],
            'description' => 'Create and manage image galleries.',
        ]);

        PluginRegistry::addFilter('media_references', [self::class, 'mediaReferences']);
        PluginRegistry::addFilter('media_references_update', [self::class, 'updateMediaReferences']);

        // Add the gallery API actions.
        PluginRegistry::addApiAction('gallery-list', [self::class, 'apiList'], 'GET');
        PluginRegistry::addApiAction('gallery-get', [self::class, 'apiGet'], 'GET');
        PluginRegistry::addApiAction('gallery-save', [self::class, 'apiSave'], 'POST');
        PluginRegistry::addApiAction('gallery-delete', [self::class, 'apiDelete'], 'POST');
    }

    // Render one gallery tag.
    public static function renderTag(array $matches): string
    {
        $slug = trim($matches[1]);
        $gallery = self::loadGallery($slug);
        if ($gallery === null || empty($gallery['images'])) {
            return '<!-- gallery "' . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . '" not found or empty -->';
        }

        // Remove /admin so public image URLs stay correct.
        $base = BasePath::detect('/admin');
        $html = '<div class="litemd-gallery" data-gallery="' . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . '">';
        $html .= '<div class="litemd-gallery-grid">';

        foreach ($gallery['images'] as $i => $img) {
            $src = htmlspecialchars($base . '/' . ($img['src'] ?? ''), ENT_QUOTES, 'UTF-8');
            $desc = htmlspecialchars($img['description'] ?? '', ENT_QUOTES, 'UTF-8');
            $html .= '<figure class="litemd-gallery-item" data-index="' . $i . '">';
            $html .= '<img src="' . $src . '" alt="' . $desc . '" loading="lazy">';
            if ($desc !== '') {
                $html .= '<figcaption>' . $desc . '</figcaption>';
            }
            $html .= '</figure>';
        }

        $html .= '</div></div>';
        return $html;
    }

    // Return the gallery list.
    public static function apiList(array $payload = []): void
    {
        Http::jsonResponse([
            'ok'        => true,
            'galleries' => self::listGalleries(),
        ]);
    }

    // Return one gallery by slug.
    public static function apiGet(array $payload = []): void
    {
        $slug = (string) ($_GET['slug'] ?? '');
        if (self::galleryPath($slug) === null) {
            Http::errorResponse('Missing gallery slug.', 400);
            return;
        }

        $gallery = self::loadGallery($slug);
        if ($gallery === null) {
            Http::errorResponse('Gallery not found.', 404);
            return;
        }

        Http::jsonResponse(['ok' => true, 'gallery' => $gallery]);
    }

    // Create or update one gallery.
    public static function apiSave(array $payload = []): void
    {
        $slug = trim((string) ($payload['slug'] ?? ''));
        if (self::galleryPath($slug) === null) {
            Http::errorResponse('Gallery identifier is required.', 400);
            return;
        }

        $images = $payload['images'] ?? [];
        if (!is_array($images)) {
            $images = [];
        }

        // Keep only the fields this plugin uses.
        $cleaned = [];
        foreach ($images as $img) {
            if (!is_array($img) || empty($img['src'])) continue;
            $cleaned[] = [
                'src'         => (string) $img['src'],
                'description' => (string) ($img['description'] ?? ''),
            ];
        }

        $data = [
            'images' => $cleaned,
        ];

        if (!self::saveGallery($slug, $data)) {
            Http::errorResponse('Could not save gallery.', 500);
            return;
        }

        ActivityLog::write('Gallery saved: ' . $slug);
        Http::jsonResponse(['ok' => true, 'slug' => $slug]);
    }

    // Delete one gallery by slug.
    public static function apiDelete(array $payload = []): void
    {
        $slug = trim((string) ($payload['slug'] ?? ''));
        if (self::galleryPath($slug) === null) {
            Http::errorResponse('Missing gallery slug.', 400);
            return;
        }

        $file = self::galleryPath($slug);
        if ($file === null || !is_file($file)) {
            Http::errorResponse('Gallery not found.', 404);
            return;
        }

        unlink($file);
        ActivityLog::write('Gallery deleted: ' . $slug);
        Http::jsonResponse(['ok' => true]);
    }

    // Return the galleries folder path. Context-dependent: the admin reads and
    // writes the staging tree; the live site reads the published snapshot.
    private static function galleryDir(?string $contentDir = null): string
    {
        $tree = $contentDir ?? Content::current();
        $private = Content::pluginDataDir('gallery', $tree);
        $legacy = $tree . '/galleries';
        // Old installations and restored pre-migration publishes remain readable.
        // The generic content access rule protects this location too.
        return is_dir($legacy) || is_link($legacy) ? $legacy : $private;
    }

    // All entry points share slug validation; never follow plugin data symlinks.
    private static function galleryPath(string $slug, ?string $contentDir = null): ?string
    {
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,99}\z/', $slug)) return null;
        $dir = self::galleryDir($contentDir);
        $file = $dir . '/' . $slug . '.json';
        return is_link($dir) || is_link($file) ? null : $file;
    }

    // Load one gallery JSON file.
    private static function loadGallery(string $slug, ?string $contentDir = null): ?array
    {
        $file = self::galleryPath($slug, $contentDir);
        if ($file === null || !is_file($file)) return null;

        $json = file_get_contents($file);
        if ($json === false) return null;

        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    // Save one gallery as JSON.
    private static function saveGallery(string $slug, array $data, ?string $contentDir = null): bool
    {
        $file = self::galleryPath($slug, $contentDir);
        if ($file === null) return false;
        $dir = self::galleryDir($contentDir);
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) return false;

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return Storage::writeAtomic($file, $json);
    }

    private static function readGalleries(?string $contentDir = null): iterable
    {
        $dir = self::galleryDir($contentDir);
        if (is_link($dir)) return;
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $slug = basename($file, '.json');
            $data = self::loadGallery($slug, $contentDir);
            if ($data !== null) yield $slug => $data;
        }
    }

    private static function sourcePath(string $src): string
    {
        $path = ltrim($src, '/');
        return str_starts_with($path, 'content/') ? substr($path, 8) : $path;
    }

    public static function mediaReferences(array $references, array $ctx): array
    {
        $path = $ctx['subdir'] . '/' . $ctx['path'];
        foreach (self::readGalleries($ctx['contentDir']) as $slug => $gallery) {
            foreach ($gallery['images'] ?? [] as $image) {
                if (self::sourcePath($image['src'] ?? '') === $path) {
                    $references[] = self::relativeGalleryPath($slug, $ctx['contentDir']);
                    break;
                }
            }
        }
        return array_values(array_unique($references));
    }

    public static function updateMediaReferences(array $updated, array $ctx): array
    {
        $oldPath = $ctx['subdir'] . '/' . $ctx['from'] . ($ctx['prefix'] ? '/' : '');
        $newPath = $ctx['subdir'] . '/' . $ctx['to'] . ($ctx['prefix'] ? '/' : '');
        foreach (self::readGalleries($ctx['contentDir']) as $slug => $gallery) {
            $changed = false;
            foreach ($gallery['images'] ?? [] as $index => $image) {
                $src = $image['src'] ?? '';
                $path = self::sourcePath($src);
                if ($ctx['prefix'] ? str_starts_with($path, $oldPath) : $path === $oldPath) {
                    $leading = substr($src, 0, strlen($src) - strlen($path));
                    $gallery['images'][$index]['src'] = $leading . $newPath . substr($path, strlen($oldPath));
                    $changed = true;
                }
            }
            if (!$changed) continue;
            $relative = self::relativeGalleryPath($slug, $ctx['contentDir']);
            $file = self::galleryPath($slug, $ctx['contentDir']);
            if (History::record($file, $relative) === null || !self::saveGallery($slug, $gallery, $ctx['contentDir'])) {
                throw new OperationException('Could not update references in ' . $relative, 500);
            }
            $updated[] = $relative;
        }
        return array_values(array_unique($updated));
    }

    // List all gallery files.
    private static function listGalleries(): array
    {
        $galleries = [];
        foreach (self::readGalleries() as $slug => $data) {
            $galleries[] = [
                'slug'       => $slug,
                'imageCount' => count($data['images'] ?? []),
            ];
        }

        // Sort by slug.
        usort($galleries, function ($a, $b) {
            return strcasecmp($a['slug'], $b['slug']);
        });

        return $galleries;
    }

    private static function relativeGalleryPath(string $slug, string $contentDir): string
    {
        return substr(self::galleryDir($contentDir), strlen(rtrim($contentDir, '/')) + 1) . '/' . $slug . '.json';
    }
}
