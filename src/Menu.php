<?php

declare(strict_types=1);

namespace LiteMD;

final class MenuLoader
{
    // ----------------------------------------------------------------------------
    // Load and parse a menu definition file into a nested array structure.
    // Each line uses leading hyphens to indicate hierarchy depth.
    // ----------------------------------------------------------------------------
    /**
     * Load a hierarchical menu definition from a text file using
     * leading hyphens to indicate depth (e.g. -, --, ---).
     *
     * @param string $filePath     Absolute path to the menu text file.
     * @param string $contentDir   Absolute path to the markdown content directory.
     * @param string $basePath     URL prefix when the site runs in a subdirectory (e.g. "/blog").
     *
     * @return array<int, array<string, mixed>>
     */
    public static function load(string $filePath, string $contentDir, string $basePath = ''): array
    {
        $basePath = self::normalizeBasePath($basePath);
        $rawItems = self::parseRaw($filePath);

        return self::enrichItems($rawItems, $contentDir, $basePath, 0);
    }

    // ----------------------------------------------------------------------------
    // Parse a menu file into a simple nested tree of {title, path, children}
    // items. This is the single source of truth for reading the hyphen-based
    // menu format. Used directly by the admin editor and indirectly by load()
    // which enriches the raw items with URLs, slugs, and md-existence flags.
    // ----------------------------------------------------------------------------
    /**
     * @return array<int, array{title:string, path:string, children:array}>
     */
    public static function parseRaw(string $filePath): array
    {
        if (!is_file($filePath)) {
            return [];
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        $root = [];
        $stack = [];

        // Iterate each line, skip blanks and comments, parse depth/title/path
        foreach ($lines as $rawLine) {
            $line = trim($rawLine);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parsed = self::parseLine($line);
            if ($parsed === null) {
                continue;
            }

            [$depth, $title, $path] = $parsed;
            $item = ['title' => $title, 'path' => $path, 'children' => []];

            // Top-level items go directly into the root array
            if ($depth === 0) {
                $root[] = $item;
                $stack = [];
                $stack[0] = &$root[array_key_last($root)];
                continue;
            }

            // Nest child items under their parent using the depth stack
            $parentDepth = $depth - 1;
            if (!isset($stack[$parentDepth])) {
                continue;
            }

            $parent = &$stack[$parentDepth];
            $parent['children'][] = $item;

            while (count($stack) > $depth) {
                array_pop($stack);
            }

            $stack = array_slice($stack, 0, $depth + 1, true);
            $stack[$depth] = &$parent['children'][array_key_last($parent['children'])];
        }

        $stack = [];
        return $root;
    }

    // ----------------------------------------------------------------------------
    // Convert raw {title, path, children} items into full menu items with URL,
    // slug, mdPath, mdExists, depth, isActive, and isAncestor fields.
    // ----------------------------------------------------------------------------
    /**
     * @param array<int, array{title:string, path:string, children:array}> $rawItems
     * @return array<int, array<string, mixed>>
     */
    private static function enrichItems(array $rawItems, string $contentDir, string $basePath, int $depth): array
    {
        $result = [];
        foreach ($rawItems as $raw) {
            $item = self::createItem($raw['title'], $raw['path'], $contentDir, $basePath);
            $item['depth'] = $depth;
            $item['children'] = self::enrichItems($raw['children'], $contentDir, $basePath, $depth + 1);
            $result[] = $item;
        }
        return $result;
    }

    // ----------------------------------------------------------------------------
    // Recursively walk the menu tree and flag items matching the current slug
    // as active, and their parent items as ancestors.
    // ----------------------------------------------------------------------------
    /**
     * Mark active items based on the current slug.
     * Adds boolean flags `isActive` and `isAncestor` to each item.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public static function markActive(array &$items, ?string $slug): void
    {
        // When no slug is provided, reset all flags to inactive
        if ($slug === null || $slug === '') {
            foreach ($items as &$item) {
                $item['isActive'] = false;
                $item['isAncestor'] = false;
                if (!empty($item['children'])) {
                    self::markActive($item['children'], $slug);
                }
            }

            return;
        }

        // Compare each item's slug; propagate ancestor flag upward from children
        foreach ($items as &$item) {
            $isActive = self::slugEquals($item['slug'] ?? null, $slug);
            $item['isActive'] = $isActive;
            $item['isAncestor'] = false;

            if (!empty($item['children'])) {
                self::markActive($item['children'], $slug);
                foreach ($item['children'] as $child) {
                    if (!empty($child['isActive']) || !empty($child['isAncestor'])) {
                        $item['isAncestor'] = true;
                        break;
                    }
                }
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Recursively walk the menu tree and set a 'memberOnly' flag on items whose
    // linked .md file contains "member: yes" in its front matter.
    // ----------------------------------------------------------------------------
    public static function markMemberOnly(array &$items, string $contentDir): void
    {
        foreach ($items as &$item) {
            $item['memberOnly'] = false;

            // Check the linked .md file for member: yes in front matter
            $mdPath = $item['mdPath'] ?? null;
            if ($mdPath !== null) {
                $fullPath = rtrim($contentDir, '/') . '/' . $mdPath;
                if (is_file($fullPath)) {
                    $content = (string) file_get_contents($fullPath);
                    if (preg_match('/^---\s*\n(.*?)\n---/s', $content, $m)) {
                        if (preg_match('/^member\s*:\s*yes\s*$/mi', $m[1])) {
                            $item['memberOnly'] = true;
                        }
                    }
                }
            }

            if (!empty($item['children'])) {
                self::markMemberOnly($item['children'], $contentDir);
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Search the menu tree depth-first and return the first item whose slug
    // matches the given value, or null if not found.
    // ----------------------------------------------------------------------------
    /**
     * Locate the first menu item that matches the provided slug.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public static function findBySlug(array $items, ?string $slug): ?array
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        foreach ($items as $item) {
            if (self::slugEquals($item['slug'] ?? null, $slug)) {
                return $item;
            }

            if (!empty($item['children'])) {
                $match = self::findBySlug($item['children'], $slug);
                if ($match !== null) {
                    return $match;
                }
            }
        }

        return null;
    }

    // ----------------------------------------------------------------------------
    // Parse a single menu line into its depth level, display title, and
    // file path by splitting on leading hyphens and the colon separator.
    // ----------------------------------------------------------------------------
    /**
     * Extract depth, title and path components from a menu line.
     *
     * @return array{0:int,1:string,2:string}|null
     */
    private static function parseLine(string $line): ?array
    {
        $hyphenCount = strspn($line, '-');
        if ($hyphenCount === 0) {
            return null;
        }

        $depth = max(0, $hyphenCount - 1);
        $remainder = ltrim(substr($line, $hyphenCount));
        if ($remainder === '') {
            return null;
        }

        $separatorPos = strpos($remainder, ':');
        if ($separatorPos === false) {
            return null;
        }

        $title = trim(substr($remainder, 0, $separatorPos));
        $path = trim(substr($remainder, $separatorPos + 1));

        if ($title === '' || $path === '') {
            return null;
        }

        return [$depth, $title, $path];
    }

    // ----------------------------------------------------------------------------
    // Build a canonical menu item array from a title and path. Resolves
    // internal markdown paths to URLs and checks whether the .md file exists.
    // ----------------------------------------------------------------------------
    /**
     * Build the canonical representation for a menu entry.
     *
     * @return array<string, mixed>
     */
    private static function createItem(string $title, string $path, string $contentDir, string $basePath): array
    {
        $mdRelative = null;
        $slug = null;
        $url = '#';

        $normalizedPath = trim($path);

        // Determine URL type: placeholder, external, or internal markdown path
        if ($normalizedPath === '#') {
            $url = '#';
        } elseif (preg_match('/^[a-z][a-z0-9+\-.]*:\/\//i', $normalizedPath) === 1) {
            // External URL (http:, https:, mailto:, etc.)
            $url = $normalizedPath;
        } else {
            // Normalize internal path: ensure .md extension, strip content/ prefix,
            // derive slug and build the final internal URL
            $normalizedPath = str_replace('\\', '/', ltrim($normalizedPath, '/'));

            if ($normalizedPath === '') {
                $normalizedPath = 'index.md';
            }

            if (substr($normalizedPath, -1) === '/') {
                $normalizedPath .= 'index.md';
            }

            if (!str_ends_with($normalizedPath, '.md')) {
                $normalizedPath .= '.md';
            }

            if (str_starts_with($normalizedPath, 'content/')) {
                $mdRelative = substr($normalizedPath, strlen('content/'));
            } else {
                $mdRelative = $normalizedPath;
            }

            $slug = preg_replace('/\.md$/i', '', $mdRelative) ?? '';
            $slug = ltrim($slug, '/');

            $url = self::buildInternalUrl($slug, $basePath);
        }

        // Assemble the item array with all required fields
        $item = [
            'title' => $title,
            'url' => $url,
            'slug' => $slug,
            'mdPath' => $mdRelative,
            'children' => [],
            'depth' => 0,
            'isActive' => false,
            'isAncestor' => false,
        ];

        // Check whether the referenced markdown file actually exists on disk
        if ($mdRelative !== null) {
            $fullPath = rtrim($contentDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $mdRelative;
            $item['mdExists'] = is_file($fullPath);
        } else {
            $item['mdExists'] = false;
        }

        return $item;
    }

    // ----------------------------------------------------------------------------
    // Compare two slugs for equality after normalizing trailing /index segments.
    // ----------------------------------------------------------------------------
    private static function slugEquals(?string $itemSlug, string $target): bool
    {
        if ($itemSlug === null || $itemSlug === '') {
            return false;
        }

        $normalItemSlug = self::normalizeSlug($itemSlug);
        $normalTarget = self::normalizeSlug($target);

        return $normalItemSlug === $normalTarget;
    }

    // ----------------------------------------------------------------------------
    // Strip leading/trailing slashes and collapse trailing /index so that
    // "foo/index" and "foo" are treated as equivalent slugs.
    // ----------------------------------------------------------------------------
    private static function normalizeSlug(string $slug): string
    {
        $slug = trim($slug, '/');

        if ($slug === '') {
            return 'index';
        }

        if (str_ends_with($slug, '/index')) {
            return substr($slug, 0, -strlen('/index'));
        }

        return $slug;
    }

    // ----------------------------------------------------------------------------
    // Sanitize the base path: ensure a leading slash, strip trailing slashes,
    // and return an empty string for root-level deployments.
    // ----------------------------------------------------------------------------
    private static function normalizeBasePath(string $basePath): string
    {
        $basePath = str_replace('\\', '/', trim($basePath));

        if ($basePath === '' || $basePath === '.' || $basePath === '/') {
            return '';
        }

        if ($basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }

        return rtrim($basePath, '/');
    }

    // ----------------------------------------------------------------------------
    // Construct a site-relative URL from a slug and optional base path prefix.
    // The "index" slug maps to the root of the base path.
    // ----------------------------------------------------------------------------
    private static function buildInternalUrl(string $slug, string $basePath): string
    {
        $slug = ltrim($slug, '/');

        if ($basePath === '') {
            return $slug === 'index' ? '/' : '/' . $slug;
        }

        $prefix = rtrim($basePath, '/');

        if ($slug === 'index') {
            return $prefix . '/';
        }

        return $prefix . '/' . $slug;
    }
    // ----------------------------------------------------------------------------
    // Discover all menu files in the content directory by scanning for _*.menu
    // files. Returns a keyed array where _main.menu is type "header" and all
    // others are type "sidebar". Keys are derived from filenames.
    // ----------------------------------------------------------------------------
    public static function discoverMenus(string $contentDir): array
    {
        $menus = [];
        $pattern = rtrim($contentDir, '/') . '/_*.menu';
        $files = glob($pattern);
        if ($files === false) {
            return [];
        }

        // Sort so _main.menu comes first, rest alphabetical
        usort($files, function ($a, $b) {
            $aIsMain = basename($a) === '_main.menu';
            $bIsMain = basename($b) === '_main.menu';
            if ($aIsMain) return -1;
            if ($bIsMain) return 1;
            return strcmp($a, $b);
        });

        foreach ($files as $filePath) {
            $basename = basename($filePath);
            // Strip leading _ and .menu suffix to get the key
            $key = preg_replace('/^_|\.menu$/i', '', $basename);
            if ($key === '') {
                continue;
            }

            $isMain = ($key === 'main');
            $label = $isMain
                ? 'Main Menu'
                : ucwords(str_replace('-', ' ', $key));

            $menus[$key] = [
                'file'  => $basename,
                'type'  => $isMain ? 'header' : 'sidebar',
                'label' => $label,
            ];
        }

        return $menus;
    }
}

// Polyfills are now in src/polyfills.php, loaded early by both
// the front controller and admin bootstrap.
