<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/Menu.php';

use LiteMD\MenuLoader;

// ----------------------------------------------------------------------------
// Check if a relative .md path is referenced in any discovered menu file.
// Returns the menu label if found, or null if not referenced.
// ----------------------------------------------------------------------------
function file_referenced_in_menu(string $relativePath): ?string
{
    $contentDir = editor_content_dir();
    $menuDefs = MenuLoader::discoverMenus($contentDir);

    foreach ($menuDefs as $key => $def) {
        $menuFile = $contentDir . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }

        $items = MenuLoader::parseRaw($menuFile);
        if (menu_items_contain_path($items, $relativePath)) {
            return $def['label'] ?? $key;
        }
    }

    return null;
}

// ----------------------------------------------------------------------------
// Normalize a raw menu item path to a content-relative .md path: strip any
// leading slash and ensure a .md extension. Shared by menu membership checks
// and menu-order building so both interpret menu paths identically.
// ----------------------------------------------------------------------------
function editor_normalize_menu_item_path(string $path): string
{
    $normalized = ltrim($path, '/');
    if (!str_ends_with(strtolower($normalized), '.md')) {
        $normalized .= '.md';
    }
    return $normalized;
}

// ----------------------------------------------------------------------------
// Recursively check whether any item in a raw menu tree references the given
// relative .md path. Normalizes paths before comparing.
// ----------------------------------------------------------------------------
function menu_items_contain_path(array $items, string $relativePath): bool
{
    foreach ($items as $item) {
        $itemPath = editor_normalize_menu_item_path($item['path'] ?? '');
        if (strcasecmp($itemPath, $relativePath) === 0) {
            return true;
        }
        if (!empty($item['children']) && menu_items_contain_path($item['children'], $relativePath)) {
            return true;
        }
    }
    return false;
}

// ----------------------------------------------------------------------------
// Depth-first walk a raw menu tree, calling $visit with each referenced
// page's normalized key (lowercased, .md ensured). Skips placeholders (#)
// and external links since they reference no .md file. Shared by the
// menu-order and menu-membership builders so both interpret menu paths
// identically.
// ----------------------------------------------------------------------------
function editor_walk_menu_page_keys(array $items, callable $visit): void
{
    foreach ($items as $item) {
        $path = (string) ($item['path'] ?? '');
        if ($path !== '' && $path !== '#' && !MenuLoader::isExternalPath($path)) {
            $visit(strtolower(editor_normalize_menu_item_path($path)));
        }
        if (!empty($item['children'])) {
            editor_walk_menu_page_keys($item['children'], $visit);
        }
    }
}

// ----------------------------------------------------------------------------
// Build a map of content-relative .md path => rank reflecting the order pages
// appear across all menus (main menu first, then sidebars alphabetically),
// walked depth-first (parent before its children). The first occurrence of a
// path wins. Used to offer a "Menu order" sort in the page list; pages not in
// any menu get no entry and are listed after the menu-ordered ones. Keys are
// lowercased so lookups match regardless of case.
// ----------------------------------------------------------------------------
function editor_build_menu_order(string $contentDir): array
{
    $order = [];
    $rank = 0;
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    foreach ($menuDefs as $def) {
        $menuFile = rtrim($contentDir, '/') . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }
        $items = MenuLoader::parseRaw($menuFile);
        editor_walk_menu_page_keys($items, function (string $key) use (&$order, &$rank): void {
            if (!isset($order[$key])) {
                $order[$key] = $rank++;
            }
        });
    }
    return $order;
}

// ----------------------------------------------------------------------------
// Build a map of content-relative .md path => list of menu labels the page
// appears in, across all menus. Keys are normalized (lowercased, .md ensured)
// the same way as editor_build_menu_order so lookups match regardless of how
// the menu line wrote the path. Pages in no menu simply get no entry. Used by
// the publish dialog to show each changed page's menu membership.
// ----------------------------------------------------------------------------
function editor_build_menu_membership(string $contentDir): array
{
    $membership = [];
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    foreach ($menuDefs as $key => $def) {
        $menuFile = rtrim($contentDir, '/') . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }
        $label = $def['label'] ?? $key;
        $items = MenuLoader::parseRaw($menuFile);
        // Record this menu's label under every page it references (dedup'd)
        editor_walk_menu_page_keys($items, function (string $key) use (&$membership, $label): void {
            if (!isset($membership[$key])) {
                $membership[$key] = [];
            }
            if (!in_array($label, $membership[$key], true)) {
                $membership[$key][] = $label;
            }
        });
    }
    return $membership;
}

// ----------------------------------------------------------------------------
// Scan all .menu files and update references from an old .md path to a new
// one. Parses each menu into a tree, walks it to replace matching paths,
// re-serializes, and writes back. Returns an array of menu filenames that
// were updated.
// ----------------------------------------------------------------------------
function editor_update_menu_references(string $contentDir, string $oldRelative, string $newRelative): array
{
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    $updatedMenus = [];

    foreach ($menuDefs as $key => $def) {
        $menuFile = $contentDir . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }

        $items = MenuLoader::parseRaw($menuFile);
        $changed = false;
        $items = editor_replace_menu_paths($items, $oldRelative, $newRelative, $changed);

        if ($changed) {
            $content = serialize_menu_items($items);
            file_put_contents($menuFile, $content, LOCK_EX);
            $updatedMenus[] = $def['file'] ?? $key;
        }
    }

    return $updatedMenus;
}

// ----------------------------------------------------------------------------
// Scan all .menu files and rewrite page paths under a moved folder to its new
// location — the folder-level companion of editor_update_menu_references.
// Returns the menu filenames that were updated.
// ----------------------------------------------------------------------------
function editor_update_menu_path_prefix(string $contentDir, string $oldFolder, string $newFolder): array
{
    $menuDefs = MenuLoader::discoverMenus($contentDir);
    $updatedMenus = [];

    foreach ($menuDefs as $key => $def) {
        $menuFile = $contentDir . '/' . ($def['file'] ?? '');
        if (!is_file($menuFile)) {
            continue;
        }

        $items = MenuLoader::parseRaw($menuFile);
        $changed = false;
        $items = editor_replace_menu_path_prefix($items, $oldFolder, $newFolder, $changed);

        if ($changed) {
            file_put_contents($menuFile, serialize_menu_items($items), LOCK_EX);
            $updatedMenus[] = $def['file'] ?? $key;
        }
    }

    return $updatedMenus;
}

// ----------------------------------------------------------------------------
// Recursively walk a menu item tree and rewrite any path under the old folder
// prefix to the new folder (case-insensitive, keeping the rest of the path).
// Sets $changed to true if any replacement was made.
// ----------------------------------------------------------------------------
function editor_replace_menu_path_prefix(array $items, string $oldFolder, string $newFolder, bool &$changed): array
{
    $oldPrefix = rtrim($oldFolder, '/') . '/';

    foreach ($items as &$item) {
        $itemPath = ltrim(trim((string) ($item['path'] ?? '')), '/');
        if (strncasecmp($itemPath, $oldPrefix, strlen($oldPrefix)) === 0) {
            $item['path'] = rtrim($newFolder, '/') . '/' . substr($itemPath, strlen($oldPrefix));
            $changed = true;
        }
        if (!empty($item['children'])) {
            $item['children'] = editor_replace_menu_path_prefix($item['children'], $oldFolder, $newFolder, $changed);
        }
    }

    return $items;
}

// ----------------------------------------------------------------------------
// Recursively walk a menu item tree and replace any path matching the old
// relative .md path with the new one. Sets $changed to true if any
// replacement was made.
// ----------------------------------------------------------------------------
function editor_replace_menu_paths(array $items, string $oldRelative, string $newRelative, bool &$changed): array
{
    // Normalize for comparison — menu paths may or may not include .md
    $oldNorm = ltrim($oldRelative, '/');
    $oldNoExt = preg_replace('/\.md$/i', '', $oldNorm);
    $newNoExt = preg_replace('/\.md$/i', '', ltrim($newRelative, '/'));

    foreach ($items as &$item) {
        $itemPath = ltrim(trim($item['path'] ?? ''), '/');
        $itemPathNoExt = preg_replace('/\.md$/i', '', $itemPath);

        if (strcasecmp($itemPathNoExt, $oldNoExt) === 0) {
            // Preserve original style: if it had .md, keep .md; otherwise don't
            if (preg_match('/\.md$/i', $item['path'])) {
                $item['path'] = $newRelative;
            } else {
                $item['path'] = $newNoExt;
            }
            $changed = true;
        }

        if (!empty($item['children'])) {
            $item['children'] = editor_replace_menu_paths($item['children'], $oldRelative, $newRelative, $changed);
        }
    }

    return $items;
}

// ----------------------------------------------------------------------------
// Save a menu definition file: validate CSRF, normalize the menu item tree,
// serialize it back to the hyphen-based text format, and write atomically.
// ----------------------------------------------------------------------------
/**
 * @param array<string, mixed> $payload
 */
function save_menu_file(array $payload, string $contentDir): array
{
    // Resolve the menu file path from the key (e.g. "main" or "course")
    $menuKey = (string) ($payload['menu'] ?? 'main');
    $menuFile = menu_file_path($menuKey);
    if ($menuFile === null) {
        throw new EditorOperationException('Unknown menu file.', 400, 'saving menu ' . $menuKey);
    }

    // Validate and normalize the incoming menu item tree
    $itemsRaw = $payload['items'] ?? null;
    if (!is_array($itemsRaw)) {
        throw new EditorOperationException('Menu items must be an array.', 400, 'saving menu ' . $menuKey);
    }

    $normalized = normalize_menu_items($itemsRaw, 0, 6);
    if ($normalized === null) {
        throw new EditorOperationException('Invalid menu structure.', 400, 'saving menu ' . $menuKey);
    }

    // Serialize the normalized tree back to the text-based menu format
    $menuContent = serialize_menu_items($normalized);
    if (!write_atomic($menuFile, $menuContent)) {
        throw new EditorOperationException('Could not save menu file.', 500, 'saving menu ' . $menuKey);
    }

    editor_log('Saved ' . $menuKey . ' menu');
    return [
        'ok' => true,
        'menu' => $menuKey,
        'items' => $normalized,
        'pages' => editor_list_md_files($contentDir),
    ];
}

// ----------------------------------------------------------------------------
// Recursively collect all page paths from a parsed menu item tree into an
// associative array mapping path → menu label.
// ----------------------------------------------------------------------------
function collect_menu_paths_recursive(array $items, array &$result, string $menuLabel): void
{
    foreach ($items as $item) {
        $path = $item['path'] ?? '';
        if ($path !== '') {
            $result[$path] = $menuLabel;
        }
        if (!empty($item['children'])) {
            collect_menu_paths_recursive($item['children'], $result, $menuLabel);
        }
    }
}

// ----------------------------------------------------------------------------
// Map a menu key to its absolute file path by discovering menu files.
// Returns null for unrecognized keys.
// ----------------------------------------------------------------------------
function menu_file_path(string $menuKey): ?string
{
    $contentDir = editor_content_dir();
    $menus = \LiteMD\MenuLoader::discoverMenus($contentDir);

    if (!isset($menus[$menuKey])) {
        return null;
    }

    return $contentDir . '/' . ($menus[$menuKey]['file'] ?? '');
}

// ----------------------------------------------------------------------------
// Recursively validate and normalize a menu item array received from the
// client. Sanitizes titles/paths, enforces a maximum nesting depth, and
// returns null if the structure is invalid.
// ----------------------------------------------------------------------------
/**
 * @param array<int, mixed> $items
 * @return array<int, array<string, mixed>>|null
 */
function normalize_menu_items(array $items, int $depth = 0, int $maxDepth = 6): ?array
{
    if ($depth > $maxDepth) {
        return null;
    }

    $normalized = [];

    foreach ($items as $rawItem) {
        if (!is_array($rawItem)) {
            return null;
        }

        $title = isset($rawItem['title']) ? trim((string) $rawItem['title']) : '';
        $path = isset($rawItem['path']) ? trim((string) $rawItem['path']) : '';
        if ($title === '' || $path === '') {
            continue;
        }

        // Prevent malformed line output.
        $title = str_replace(["\n", "\r", ":"], [' ', ' ', ' - '], $title);
        $path = str_replace(["\n", "\r"], '', $path);

        $childrenRaw = $rawItem['children'] ?? [];
        if (!is_array($childrenRaw)) {
            return null;
        }

        $children = normalize_menu_items($childrenRaw, $depth + 1, $maxDepth);
        if ($children === null) {
            return null;
        }

        $normalized[] = [
            'title' => $title,
            'path' => $path,
            'children' => $children,
        ];
    }

    return $normalized;
}

// ----------------------------------------------------------------------------
// Serialize a normalized menu item tree back into the hyphen-prefixed text
// format used by menu definition files (e.g. "-Title:path", "--Child:path").
// ----------------------------------------------------------------------------
/**
 * @param array<int, array<string, mixed>> $items
 */
function serialize_menu_items(array $items, int $depth = 0): string
{
    $lines = [];

    foreach ($items as $item) {
        $title = trim((string) ($item['title'] ?? ''));
        $path = trim((string) ($item['path'] ?? ''));
        if ($title === '' || $path === '') {
            continue;
        }

        $prefix = str_repeat('-', $depth + 1);
        $lines[] = $prefix . $title . ':' . $path;

        $children = $item['children'] ?? [];
        if (is_array($children) && !empty($children)) {
            $childContent = serialize_menu_items($children, $depth + 1);
            if ($childContent !== '') {
                $lines[] = rtrim($childContent, "\n");
            }
        }
    }

    return implode("\n", $lines) . "\n";
}
