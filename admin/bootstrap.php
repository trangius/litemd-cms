<?php

declare(strict_types=1);

// Load polyfills, site config, plugin system, and shared utilities
require_once dirname(__DIR__) . '/core/polyfills.php';
require_once dirname(__DIR__) . '/core/ConfigLoader.php';
require_once dirname(__DIR__) . '/core/BasePath.php';
require_once dirname(__DIR__) . '/core/Http.php';
require_once dirname(__DIR__) . '/core/Session.php';
require_once dirname(__DIR__) . '/core/LoginThrottle.php';
require_once dirname(__DIR__) . '/core/Content.php';
require_once dirname(__DIR__) . '/core/Plugin.php';
require_once dirname(__DIR__) . '/core/PluginLoader.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/publish.php';

// Load reusable operations before plugins register their admin extensions.
require_once __DIR__ . '/lib/OperationException.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/content.php';
require_once __DIR__ . '/lib/media.php';
require_once __DIR__ . '/lib/menus.php';
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/logging.php';
require_once __DIR__ . '/lib/navigation.php';

// Keep admin logins and edits off plain HTTP and on the canonical host when configured.
\LiteMD\Http::enforceCanonicalOrigin();

// Supply actor metadata without making the shared logger depend on admin code.
\LiteMD\ActivityLog::setActorProvider('editor_current_user');

// Plugins must see the staging tree throughout admin requests.
\LiteMD\Content::setCurrent(\LiteMD\Content::stagingDir());
\LiteMD\PluginLoader::loadInstalled();
