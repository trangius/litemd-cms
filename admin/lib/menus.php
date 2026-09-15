<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/Menu.php';

use LiteMD\MenuLoader;

// Return the first menu label referencing a page, or null.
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

// Normalize menu paths to content-relative .md paths for membership and ordering.
function editor_normalize_menu_item_path(string $path): string
{
    $normalized = ltrim($path, '/');
    if (!str_ends_with(strtolower($normalized), '.md')) {
        $normalized .= '.md';
    }
    return $normalized;
}

// Search the menu tree for a normalized Markdown path.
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

// Visit normalized, lowercase page keys depth-first; skip placeholders and external links.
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

// Rank pages by first menu occurrence: main menu, then alphabetical sidebars, each
// depth-first. Keys are lowercase; unlisted pages have no rank.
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

// Map normalized lowercase page paths to their menu labels. Omit pages in no menu.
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

// Rewrite a page's paths in discovered menus. Return changed menu filenames.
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

// Rewrite menu paths under a moved folder. Return changed menu filenames.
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

// Replace folder prefixes case-insensitively throughout the tree; set changed if any match.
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

// Replace matching page paths throughout the tree; set changed if any match.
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

/**
 * Validate and normalize a menu tree, then write it atomically in hyphen format.
 *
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

// Map referenced page paths to the menu label.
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

// Resolve a discovered menu key to a path, or null.
function menu_file_path(string $menuKey): ?string
{
    $contentDir = editor_content_dir();
    $menus = \LiteMD\MenuLoader::discoverMenus($contentDir);

    if (!isset($menus[$menuKey])) {
        return null;
    }

    return $contentDir . '/' . ($menus[$menuKey]['file'] ?? '');
}

/**
 * Validate menu titles, paths, and nesting depth; return null for invalid input.
 *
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

/**
 * Serialize the tree as -Title:path lines, adding hyphens for depth.
 *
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
