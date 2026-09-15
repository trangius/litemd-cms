<?php

declare(strict_types=1);

use LiteMD\MenuLoader;
use LiteMD\MarkdownRenderer;

// Handle menu save requests.
function editor_action_menu_save(array $payload, string $contentDir): void
{
    editor_json_response(save_menu_file($payload, $contentDir));
}

// Create a new empty sidebar menu file
function editor_action_menu_create(array $payload, string $contentDir): void
{
    $name = (string) ($payload['name'] ?? '');
    $name = preg_replace('/[^a-zA-Z0-9-]/', '', $name);
    if ($name === '' || $name === 'main') {
        editor_error_response('Invalid menu name.', 400, 'creating menu');
        return;
    }
    $menuFile = $contentDir . '/_' . $name . '.menu';
    if (is_file($menuFile)) {
        editor_error_response('Menu already exists.', 400, 'creating menu ' . $name);
        return;
    }
    // Attempt to create the new menu file; report failure if the write fails
    if (file_put_contents($menuFile, '') === false) {
        editor_error_response('Could not create menu file.', 500, 'creating menu ' . $name);
        return;
    }
    editor_log('Created menu: ' . $name);
    editor_json_response(['ok' => true, 'key' => $name]);
}

// Delete a sidebar menu file (never allow deleting _main.menu)
function editor_action_menu_delete(array $payload, string $contentDir): void
{
    $key = (string) ($payload['key'] ?? '');
    if ($key === '' || $key === 'main') {
        editor_error_response('Cannot delete the main menu.', 400, 'deleting menu');
        return;
    }
    $menuFile = menu_file_path($key);
    if ($menuFile === null || !is_file($menuFile)) {
        editor_error_response('Menu not found.', 404, 'deleting menu ' . $key);
        return;
    }
    // Attempt to delete the menu file; report failure if removal fails
    if (!unlink($menuFile)) {
        editor_error_response('Could not delete menu file.', 500, 'deleting menu ' . $key);
        return;
    }
    editor_log('Deleted menu: ' . $key);
    editor_json_response(['ok' => true]);
}

// Return the list of discovered menus for the menu editor dropdown
function editor_action_menu_list(array $payload, string $contentDir): void
{
    $menus = MenuLoader::discoverMenus($contentDir);
    $menuList = [];
    foreach ($menus as $key => $def) {
        $menuList[] = [
            'key'   => $key,
            'label' => $def['label'] ?? $key,
            'type'  => $def['type'] ?? '',
            'file'  => $def['file'] ?? '',
        ];
    }
    editor_json_response(['ok' => true, 'menus' => $menuList]);
}

// Retrieve parsed menu structure and available pages for the menu editor
function editor_action_menu_get(array $payload, string $contentDir): void
{
    $menuKey = (string) ($_GET['menu'] ?? 'main');
    $menuFile = menu_file_path($menuKey);

    if ($menuFile === null) {
        editor_error_response('Unknown menu file.', 400, 'getting menu ' . $menuKey);
        return;
    }

    $menuItems = MenuLoader::parseRaw($menuFile);

    // Collect pages referenced in all OTHER menus so the editor can
    // exclude them from the "add item" list by default
    $otherMenuPages = [];
    $allMenus = MenuLoader::discoverMenus($contentDir);
    foreach ($allMenus as $otherKey => $otherDef) {
        if ($otherKey === $menuKey) {
            continue;
        }
        $otherFile = $contentDir . '/' . ($otherDef['file'] ?? '');
        if (!is_file($otherFile)) {
            continue;
        }
        $otherItems = MenuLoader::parseRaw($otherFile);
        collect_menu_paths_recursive($otherItems, $otherMenuPages, $otherDef['label'] ?? $otherKey);
    }

    editor_json_response([
        'ok' => true,
        'menu' => $menuKey,
        'items' => $menuItems,
        'pages' => editor_list_md_files($contentDir),
        'otherMenuPages' => $otherMenuPages,
    ]);
}

return [
    'POST menu-save' => ['handler' => 'editor_action_menu_save', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST menu-create' => ['handler' => 'editor_action_menu_create', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST menu-delete' => ['handler' => 'editor_action_menu_delete', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET menu-list' => ['handler' => 'editor_action_menu_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET menu-get' => ['handler' => 'editor_action_menu_get', 'roles' => ['editor', 'admin', 'superadmin']],
];
