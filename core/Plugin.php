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

// ----------------------------------------------------------------------------
// Plugins register callbacks and resources here. Core and plugins use them
// to render pages, handle requests, and announce events.
// ----------------------------------------------------------------------------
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

    // === Plugins call these to register themselves ===

    // ----------------------------------------------------------------------------
    // Add a callback to a named slot. When core renders that slot, this callback
    // runs and its return value is printed as HTML.
    // ----------------------------------------------------------------------------
    public static function addToSlot(string $name, callable $callback): void
    {
        self::$slots[$name][] = $callback;
    }

    // Listen for a notification. Listener return values are ignored.
    public static function addListener(string $name, callable $callback): void
    {
        self::$listeners[$name][] = $callback;
    }

    // ----------------------------------------------------------------------------
    // Claim a URL. When someone visits this path, the plugin handles it instead
    // of the normal markdown page lookup.
    // ----------------------------------------------------------------------------
    public static function addRoute(string $pattern, callable $handler): void
    {
        self::$routes[$pattern] = $handler;
    }

    // ----------------------------------------------------------------------------
    // Add a page to the admin. Shows up in the admin nav bar.
    // ----------------------------------------------------------------------------
    public static function addAdminPage(array $page): void
    {
        self::$adminPages[] = $page;
    }

    // ----------------------------------------------------------------------------
    // Add a JS or CSS file to the page. Core prints the <script> or <link> tag.
    // ----------------------------------------------------------------------------
    public static function addAsset(string $type, string $url): void
    {
        if ($type === 'js' || $type === 'css') {
            self::$assets[$type][] = $url;
        }
    }

    // ----------------------------------------------------------------------------
    // Provide a shared service other plugins can use. MySQL plugin registers
    // 'database', and any plugin that needs a DB calls getService('database').
    // ----------------------------------------------------------------------------
    public static function addService(string $name, callable $provider): void
    {
        self::$services[$name] = $provider;
    }

    // ----------------------------------------------------------------------------
    // Add a custom markdown tag. Same format as core/custom-tags.php — either a
    // wrapper tag (name/open/close) or a handler tag (name/pattern/handler).
    // ----------------------------------------------------------------------------
    public static function addCustomTag(array $tag): void
    {
        self::$customTags[] = $tag;
    }

    // ----------------------------------------------------------------------------
    // Add an API action that admin JS can call via apiGet/apiPost. The action
    // name is matched in admin/api.php, and the handler runs with admin auth
    // and CSRF already checked.
    // ----------------------------------------------------------------------------
    public static function addApiAction(string $action, callable $handler, string $method = 'GET', array $roles = ['editor', 'admin', 'superadmin']): void
    {
        self::$apiActions[$action] = ['handler' => $handler, 'method' => $method, 'roles' => $roles];
    }

    public static function apiActionAllowed(string $action, string $role): bool
    {
        return isset(self::$apiActions[$action]) && in_array($role, self::$apiActions[$action]['roles'], true);
    }

    // ----------------------------------------------------------------------------
    // Add a sub-tab to the Advanced admin page. Shows up alongside Settings,
    // Theme, Plugins, and Admins. Used for plugin settings panels.
    // ----------------------------------------------------------------------------
    public static function addAdvancedTab(array $tab): void
    {
        self::$advancedTabs[] = $tab;
    }

    // ----------------------------------------------------------------------------
    // Register a filter callback. When core calls applyFilters($name, $value, $ctx)
    // the callback receives ($value, $ctx) and must return the (possibly modified)
    // value. Filters run in registration order; each one's output is the next
    // one's input. Lets plugins observe/transform values without core knowing
    // about them (e.g. members-only substitution).
    // ----------------------------------------------------------------------------
    public static function addFilter(string $name, callable $callback): void
    {
        self::$filters[$name][] = $callback;
    }

    // === Core calls these to use what plugins registered ===

    // ----------------------------------------------------------------------------
    // Print the HTML for a slot. Runs every callback registered for that name.
    // Does nothing if no plugin registered for it.
    // ----------------------------------------------------------------------------
    public static function renderSlot(string $name, array $ctx = []): void
    {
        if (empty(self::$slots[$name])) {
            return;
        }
        foreach (self::$slots[$name] as $callback) {
            echo (string) call_user_func($callback, $ctx);
        }
    }

    // Notify listeners synchronously. Exceptions propagate to the caller;
    // listeners should handle failures that must not interrupt the operation.
    public static function dispatchEvent(string $name, array $ctx = []): void
    {
        foreach (self::$listeners[$name] ?? [] as $callback) {
            call_user_func($callback, $ctx);
        }
    }

    // ----------------------------------------------------------------------------
    // Check if any plugin wants to handle this URL. Returns true if one did,
    // false if not (so normal markdown routing continues).
    // ----------------------------------------------------------------------------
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

    // ----------------------------------------------------------------------------
    // Get all plugin admin pages (for rendering the admin nav).
    // ----------------------------------------------------------------------------
    public static function adminPages(): array
    {
        return self::$adminPages;
    }

    // ----------------------------------------------------------------------------
    // Get all plugin sub-tabs for the Advanced admin page.
    // ----------------------------------------------------------------------------
    public static function advancedTabs(): array
    {
        return self::$advancedTabs;
    }

    // ----------------------------------------------------------------------------
    // Get all plugin JS or CSS URLs.
    // ----------------------------------------------------------------------------
    public static function assets(string $type): array
    {
        return self::$assets[$type] ?? [];
    }

    // ----------------------------------------------------------------------------
    // Get a shared service by name (e.g. 'database' returns a PDO connection).
    // Returns $default if nobody registered that service.
    // ----------------------------------------------------------------------------
    public static function getService(string $name, $default = null)
    {
        if (!isset(self::$services[$name])) {
            return $default;
        }
        return call_user_func(self::$services[$name]);
    }

    // ----------------------------------------------------------------------------
    // Get all custom tags registered by plugins (merged into the tag list
    // alongside core and user tags in MarkdownRenderer::convertCustomTags).
    // ----------------------------------------------------------------------------
    public static function customTags(): array
    {
        return self::$customTags;
    }

    // ----------------------------------------------------------------------------
    // Try to run a plugin API action. Returns true if the action was handled.
    // Called from admin/api.php as a fallback after core actions.
    // ----------------------------------------------------------------------------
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

    // ----------------------------------------------------------------------------
    // Run every callback registered for $name through a reducer. Each callback
    // receives the current $value plus $ctx and returns the next $value. If no
    // callbacks are registered, $value passes through unchanged. The mixed
    // type lets callers filter strings, arrays, or any other shape they want.
    // ----------------------------------------------------------------------------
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
