<?php

declare(strict_types=1);

namespace LiteMD;

// Core capabilities available to plugins in public, admin, and CLI contexts.
require_once __DIR__ . '/ConfigLoader.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/Http.php';
require_once __DIR__ . '/OperationException.php';

// Register plugin callbacks and resources for rendering, requests, and events.
final class Plugin
{
    /** @var array<string, callable[]> Named slots — each key maps to a list of callbacks */
    private static array $slots = [];

    /** @var array<string, callable[]> Named event listeners, called in registration order */
    private static array $listeners = [];

    /** @var array<string, callable> URL patterns mapped to handler callables */
    private static array $routes = [];

    /** @var array<int, array{slug: string, label: string, file: string}> Plugin admin pages */
    private static array $adminPages = [];

    /** @var array{js: string[], css: string[]} Plugin asset URLs */
    private static array $assets = ['js' => [], 'css' => []];

    /** @var array<string, callable> Named services (e.g. 'database' => connect callable) */
    private static array $services = [];

    /** @var array<int, array> Custom markdown tags registered by plugins */
    private static array $customTags = [];

    /** @var array<string, array{handler: callable, method: string, roles: string[]}> Plugin API actions */
    private static array $apiActions = [];

    /** @var array<int, array{slug: string, label: string, file: string}> Plugin sub-tabs for the Advanced page */
    private static array $advancedTabs = [];

    /** @var array<string, callable[]> Named filters — each key maps to a list of callbacks
     *  that receive (value, ctx) and return a possibly-modified value. */
    private static array $filters = [];

    // Registration

    // Register a slot callback whose return value is rendered as HTML.
    public static function addToSlot(string $name, callable $callback): void
    {
        self::$slots[$name][] = $callback;
    }

    // Listen for a notification. Listener return values are ignored.
    public static function addListener(string $name, callable $callback): void
    {
        self::$listeners[$name][] = $callback;
    }

    // Register an exact URL path before Markdown routing.
    public static function addRoute(string $pattern, callable $handler): void
    {
        self::$routes[$pattern] = $handler;
    }

    // Add a page to the admin. Shows up in the admin nav bar.
    public static function addAdminPage(array $page): void
    {
        self::$adminPages[] = $page;
    }

    // Add a JS or CSS file to the page. Core prints the <script> or <link> tag.
    public static function addAsset(string $type, string $url): void
    {
        if ($type === 'js' || $type === 'css') {
            self::$assets[$type][] = $url;
        }
    }

    // Register a service provider, called by getService(name).
    public static function addService(string $name, callable $provider): void
    {
        self::$services[$name] = $provider;
    }

    // Register a wrapper (name/open/close) or handler (name/pattern/handler) Markdown tag.
    public static function addCustomTag(array $tag): void
    {
        self::$customTags[] = $tag;
    }

    // Register an admin API action with method and allowed roles. admin/api.php checks
    // authentication and POST CSRF before dispatch.
    public static function addApiAction(string $action, callable $handler, string $method = 'GET', array $roles = ['editor', 'admin', 'superadmin']): void
    {
        self::$apiActions[$action] = ['handler' => $handler, 'method' => $method, 'roles' => $roles];
    }

    public static function apiActionAllowed(string $action, string $role): bool
    {
        return isset(self::$apiActions[$action]) && in_array($role, self::$apiActions[$action]['roles'], true);
    }

    // Register a plugin settings tab on the Advanced page.
    public static function addAdvancedTab(array $tab): void
    {
        self::$advancedTabs[] = $tab;
    }

    // Register callback(value, ctx); its return value feeds the next filter in registration
    // order.
    public static function addFilter(string $name, callable $callback): void
    {
        self::$filters[$name][] = $callback;
    }

    // Dispatch and lookup

    // Print each registered slot callback's HTML.
    public static function renderSlot(string $name, array $ctx = []): void
    {
        if (empty(self::$slots[$name])) {
            return;
        }
        foreach (self::$slots[$name] as $callback) {
            echo (string) call_user_func($callback, $ctx);
        }
    }

    // Notify listeners synchronously; exceptions propagate to the caller.
    public static function dispatchEvent(string $name, array $ctx = []): void
    {
        foreach (self::$listeners[$name] ?? [] as $callback) {
            call_user_func($callback, $ctx);
        }
    }

    // Run the first exact path match, ignoring the query string. Return whether handled.
    public static function dispatchRoute(string $requestUri): bool
    {
        // Strip query string for matching
        $path = strtok($requestUri, '?');
        foreach (self::$routes as $pattern => $handler) {
            if ($path === $pattern) {
                call_user_func($handler);
                return true;
            }
        }
        return false;
    }

    // Get all plugin admin pages (for rendering the admin nav).
    public static function adminPages(): array
    {
        return self::$adminPages;
    }

    // Get all plugin sub-tabs for the Advanced admin page.
    public static function advancedTabs(): array
    {
        return self::$advancedTabs;
    }

    // Get all plugin JS or CSS URLs.
    public static function assets(string $type): array
    {
        return self::$assets[$type] ?? [];
    }

    // Call the named service provider, or return default if unregistered.
    public static function getService(string $name, $default = null)
    {
        if (!isset(self::$services[$name])) {
            return $default;
        }
        return call_user_func(self::$services[$name]);
    }

    // Return plugin tags for merging with core and user tags.
    public static function customTags(): array
    {
        return self::$customTags;
    }

    // Dispatch a plugin API action after core routing. Return true if handled.
    public static function dispatchApiAction(string $action, string $method, array $payload = [], string $role = ''): bool
    {
        if (!isset(self::$apiActions[$action])) {
            return false;
        }
        $entry = self::$apiActions[$action];
        if ($entry['method'] !== $method) {
            return false;
        }
        if (!self::apiActionAllowed($action, $role)) {
            Http::jsonResponse(['ok' => false, 'error' => 'Access denied.'], 403);
        }
        call_user_func($entry['handler'], $payload);
        return true;
    }

    // Pass value through each filter in order with ctx. Return it unchanged when none
    // exist.
    public static function applyFilters(string $name, $value, array $ctx = [])
    {
        if (empty(self::$filters[$name])) {
            return $value;
        }
        foreach (self::$filters[$name] as $callback) {
            $value = call_user_func($callback, $value, $ctx);
        }
        return $value;
    }
}
