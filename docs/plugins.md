# Creating a Plugin

## File layout

Create a folder under `plugins/` with a `Plugin.php` file:

```
plugins/
  my-plugin/
    Plugin.php
    admin/
      page.php        # optional admin page
    assets/
      style.css       # optional public CSS
      script.js       # optional public JS
    README.md
```

## Plugin.php

Your `Plugin.php` must declare a class with four static methods:

```php
<?php
namespace LiteMD\Plugins\MyPlugin;

use LiteMD\Plugin;

class Plugin
{
    public static function meta(): array
    {
        return [
            'name'        => 'My Plugin',
            'version'     => '1.0',
            'description' => 'What it does.',
            'author'      => 'Your Name',
            'requires'    => [],  // e.g. [['mysql', '1.0']]
        ];
    }

    public static function setup(): void
    {
        // Runs once when the user clicks Install.
        // Create DB tables, write default config, etc.
    }

    public static function uninstall(): array
    {
        // Return a list of cleanup actions. Nothing destructive runs here —
        // just describe what would happen. The admin shows these to the user
        // before they confirm.
        return [
            [
                'description' => 'Remove my-plugin config',
                'destructive' => false,
                'execute'     => function () { /* do it */ },
            ],
        ];
    }

    public static function register(): void
    {
        // Runs on every request when installed. Register slots, routes,
        // admin pages, assets, and services here.
    }
}
```

## What you can register

In `register()`, call these to hook into the site:

```php
// Put HTML into a named slot in the page template
Plugin::addToSlot('header-actions', [self::class, 'renderHeader']);

// Claim a URL — your handler runs instead of the normal markdown page
Plugin::addRoute('/my-plugin/action', [self::class, 'handleAction']);

// Add a page to the admin nav
Plugin::addAdminPage([
    'slug'  => 'my-plugin',
    'label' => 'My Plugin',
    'file'  => __DIR__ . '/admin/page.php',
]);

// Add CSS or JS to every page
Plugin::addAsset('css', '/plugins/my-plugin/assets/style.css');
Plugin::addAsset('js', '/plugins/my-plugin/assets/script.js');

// Provide a shared service other plugins can use
Plugin::addService('database', [self::class, 'connect']);
```

## Available slots

These are the named spots in the page template where your plugin can inject HTML:

- `header-actions` — top-right of the public site header
- `auth-dropdown-extras` — inside the user dropdown (provided by the Users plugin)
- `head-extras` — before `</head>` (CSS, meta tags)
- `body-end-extras` — before `</body>` (JS, widgets)
- `sidebar-extras` — bottom of the sidebar
- `page-before-content` — before the markdown content
- `page-after-content` — after the markdown content

## Dependencies

If your plugin needs another plugin installed first, list it in `meta()`:

```php
'requires' => [
    ['mysql', '1.0'],
    ['users', '1.0'],
],
```

The install button is grayed out until all requirements are met. Version checking uses PHP's `version_compare()`.

## Reading your config

Plugins store settings in `config.php` under `plugins.<slug>`. Read them with:

```php
$config = \LiteMD\ConfigLoader::getPluginConfig('my-plugin');
$apiKey = $config['api_key'] ?? '';
```

## Publishing

A plugin is just a git repo that gets cloned into `plugins/<slug>/`. Users install with:

```
cd plugins/
git clone https://github.com/you/litemd-my-plugin my-plugin
```

Then click Install in Admin > Advanced > Plugins.

## Admin API permissions

`Plugin::addApiAction($action, $handler, $method, $roles)` accepts an explicit
role list. The default permits authenticated editors, admins, and superadmins.
Use `['admin', 'superadmin']` for settings and `['superadmin']` for destructive
administration. Core checks roles before calling the handler; POST actions also
require a CSRF token. Plugin installation and removal require superadmin access.

## Sessions

Use `LiteMD\Session::start()` when a plugin needs a session. Core and plugins
share a site-specific, securely configured session in `content/.sessions/`.
Only remove your own session keys on logout; never destroy the site's session.
The session name replaces the legacy default cookie, so existing visitors and
admins must sign in again after upgrading.

## Startup and database upgrades

`register()` must only register callbacks and assets. Do not connect to services,
query databases, run migrations, or make network calls during registration.
Installed prerequisites load first. Missing, incompatible, or circular
dependencies leave the admin available for repair; public requests fail closed.

An optional, idempotent `upgrade(): void` method appears as **Update database**
in the superadmin plugin list. Call it from `setup()` too if a fresh install
needs the same schema. Existing Users installations can run this action to add
any missing password-reset columns. Each column is checked independently so a
partially completed upgrade can be retried. Uninstall is refused while installed
plugins depend on the target; cleanup exceptions leave the plugin installed for retry.

## Menu labels and media references

Themes should render menu text with `MenuRenderer::renderLabel($item)`. It escapes
ordinary text, then runs the `menu_label` filter with `['item' => $item]` as
context. Plugins may return trusted HTML decorations around the escaped label.
Users supplies its own lock markup and stylesheet through this hook.
Preserve `header-actions` and `sidebar-extras` in every visible theme layout;
responsive layouts may render a slot more than once.

Plugins with media references in their own storage can register these filters:

- `media_references`: receives an array of referring paths and context containing
  `contentDir`, `subdir`, and `path`. Append plugin data paths that use the file.
  Both the deletion check and the actual deletion consult this filter.
- `media_references_update`: receives updated paths and context containing
  `contentDir`, `subdir`, `from`, `to`, and `prefix`. Update your references after
  a media rename/move and append the changed data paths. `prefix: true` means a
  whole folder moved; match its trailing slash, not similarly named siblings.

Always use the supplied `contentDir`; the admin updates staging, leaving the
published snapshot unchanged until the next publish. Gallery implements both
filters and records previous JSON versions before rewriting them.
