<?php

declare(strict_types=1);

// Explicit core routes. Feature files own both their GET and POST handlers.
function editor_api_routes(): array
{
    static $routes;
    if ($routes !== null) return $routes;
    $routes = [];
    foreach (['pages', 'menus', 'media', 'history', 'publishing', 'settings', 'accounts', 'plugins'] as $feature) {
        $routes += require __DIR__ . '/actions/' . $feature . '.php';
    }
    return $routes;
}
