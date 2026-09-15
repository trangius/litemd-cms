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

use LiteMD\Plugin as PluginRegistry;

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
PluginRegistry::addToSlot('header-actions', [self::class, 'renderHeader']);

// Claim a URL — your handler runs instead of the normal markdown page
PluginRegistry::addRoute('/my-plugin/action', [self::class, 'handleAction']);

// Add a page to the admin nav
PluginRegistry::addAdminPage([
    'slug'  => 'my-plugin',
    'label' => 'My Plugin',
    'file'  => __DIR__ . '/admin/page.php',
]);

// Add CSS or JS to every page
PluginRegistry::addAsset('css', '/plugins/my-plugin/assets/style.css');
PluginRegistry::addAsset('js', '/plugins/my-plugin/assets/script.js');

// Provide a shared service other plugins can use
PluginRegistry::addService('database', [self::class, 'connect']);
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

## Events

Use events to announce something that happened. Use slots to produce HTML and
filters to transform values.

```php
// Register a listener in your plugin's register() method.
PluginRegistry::addListener('user-registered', [self::class, 'onUserRegistered']);

// The Users plugin dispatches this after saving and logging in a new member.
PluginRegistry::dispatchEvent('user-registered', ['user_id' => $userId, 'email' => $email]);
```

Listeners receive the context array and run synchronously in registration order.
Return values are ignored; listeners should return `void` and must not print
output. An event with no listeners does nothing. Exceptions propagate and stop
dispatch, so listeners must catch failures that should not interrupt the caller.
MailerLite catches subscription failures so account creation still succeeds.

`user-registered` currently carries the new member's integer `user_id` and trimmed
`email`. It fires only after successful registration, not login or a rejected
registration. Plugins listening for it should declare a dependency on Users.

## Admin media picker

Plugin admin pages can reuse the shared picker. Include `file-browser.js` and
`media-picker.js` before your page script in the admin page's `scripts` array.
The admin layout loads `EditorUtils` for you.

```js
openMediaPicker({
    title: "Add Images",
    rootLabel: "images",
    listAction: "images-list",
    listKey: "images",
    baseUrl: "/admin/staging/images/", // prepend the site's base path if needed
    showThumbnails: true,
    multiple: true,
    buttons: [{ label: "Add Selected", callback: function (paths) { /* add images */ } }],
});
```

With `multiple: true`, clicks toggle selection across folders and search results.
The callback receives an array of paths relative to the media root, in selection
order. Gallery adds the `images/` prefix when storing these paths, and keeps its
own description fields and duplicate checks. The picker previews staged images.

Without `multiple`, the callback receives `(path, description, width)` as before.
Width controls are enabled with `showWidth: true`. Multiple selection hides the
description and width fields. Cancelling never calls the callback; reopening
starts with an empty selection.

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

`PluginRegistry::addApiAction($action, $handler, $method, $roles)` accepts an explicit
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

## Startup and data upgrades

`register()` must only register callbacks and assets. Do not connect to services,
query databases, run migrations, or make network calls during registration.
Installed prerequisites load first. Missing, incompatible, or circular
dependencies leave the admin available for repair; public requests fail closed.

An optional, idempotent `upgrade(): void` method appears as **Run upgrade**
in the superadmin plugin list. Call it from `setup()` too if a fresh install
needs the same schema. Existing Users installations can run this action to add
any missing password-reset columns. Each column is checked independently so a
partially completed upgrade can be retried. Uninstall is refused while installed
plugins depend on the target; cleanup exceptions leave the plugin installed for retry.

## Private plugin data

Use `Content::pluginDataDir($slug, $contentDir = null)` for files that belong to
the site's content snapshots but must not be downloaded directly:

```php
$dir = \LiteMD\Content::pluginDataDir('my-plugin');
// Admin: content/staging/_plugins/my-plugin/
// Public: content/public/_plugins/my-plugin/
```

The helper uses the active content tree by default. Pass the supplied
`contentDir` explicitly in media-reference hooks. It validates the plugin name
and rejects symlinked storage directories; it does not create directories or
write files. Create the directory in setup or an explicit write operation.
Plugins must still validate filenames within it and reject file symlinks.

The `_plugins` path segment is reserved from ordinary page and folder editing.
Its files participate in publishing, history and rollback like other content.
Keep credentials and runtime state out of this directory: configuration belongs
in plugin settings, and database-backed state remains in the database.

The root access rules make `content/` private by default. Only published
`images/`, `files/` and `custom.css` are served directly; staged media requires
admin authentication. This protects both standard plugin storage and older
plugin directories without naming individual plugins in `.htaccess`.

### Existing Gallery installations

Run **Advanced → Plugins → Gallery → Run upgrade** as a superadmin. Gallery
moves `galleries/` to `_plugins/gallery/` independently in the staging and public
trees, plus the legacy unsplit content tree if present. This does not publish
draft edits or rewrite gallery contents. It can be rerun after a partial failure.
An existing nonempty destination stops the upgrade rather than overwriting data;
resolve that duplicate directory before retrying.

Until the upgrade runs, Gallery reads and edits its protected legacy directory.
It also supports legacy paths restored from older publish manifests. New
installations and newly created data use the standard private location. Ordinary
requests never migrate files. Media-reference reports and history records use
the actual relative storage path.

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


## Shared core APIs

Core loads these classes alongside the plugin registry in public and admin
requests. CLI callers can `require_once` `core/Plugin.php` to load the shared
APIs, without loading `admin/bootstrap.php`. Registration only declares hooks;
perform writes in an explicit setup, upgrade, or request handler.

| API | Contract |
| --- | --- |
| `ConfigLoader::getPluginConfig($slug, $default)` | Read this plugin's settings. |
| `ConfigLoader::updatePlugin($slug, $modify, $message)` | Update this plugin's settings, preserving other plugins and site settings. |
| `ConfigLoader::update($modify, $message)` | Update the site configuration, including removing a plugin section. |
| `Storage::writeAtomic($absolutePath, $contents)` | Replace a file atomically; return `true` on success, `false` on failure. The parent directory must exist. |
| `History::record($absolutePath, $relativePath, $event = 'save')` | Record existing content before a change; return its hash or `null` on failure. |
| `ActivityLog::write($message)` | Append a non-sensitive activity message using the existing log format. |
| `Http::jsonResponse($data, $status = 200)` | Send JSON and finish the request. |
| `Http::errorResponse($message, $status = 400, $context = '')` | Log an error, send the standard JSON error response, and finish the request. |

Configuration callbacks mutate an array by reference. Updates read the latest
file under an exclusive lock, record its previous version, write atomically,
and refresh the request cache. A callback exception leaves the file unchanged;
storage/history failures throw `LiteMD\OperationException`. Callbacks should
only modify their supplied array; do not call another configuration update
inside one. The empty `.config.lock` file is retained between updates.

```php
use LiteMD\ConfigLoader;

ConfigLoader::updatePlugin('my-plugin', function (array &$settings): void {
    $settings['enabled'] = true;
}, 'Updated my-plugin settings');
```

Storage APIs use explicit paths. Continue using `Content::current()` or an
explicit hook-provided content directory, and validate user-supplied filenames
before constructing paths. Atomic writes do not automatically record history:
call `History::record()` before replacing existing versioned content. Published
blobs remain protected when history is pruned, even outside admin requests.

The logger works without a session. Admin supplies an optional actor callback
for username/role labels; public and CLI callers can log without it. It keeps
the existing `admin/logs/` location. Do not log credentials or request payloads.

Use `Http` only at HTTP boundaries. Reusable plugin operations should return
results or throw `OperationException`, so they also work in filters and CLI
commands. These APIs do not grant permissions: admin actions still use the
registry's role checks and CSRF gate; public handlers must enforce their own
access rules.

Plugins should not call `save_config()`, `write_atomic()`, `history_record()`,
`editor_log()`, or other global admin helpers. Those wrappers exist for older
admin callers and delegate to the same core implementations.
