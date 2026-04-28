<?php

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Test bootstrap: autoloader, polyfills, and vendor pre-loading.
// No Composer — just a simple class map for the LiteMD namespace.
// ----------------------------------------------------------------------------

define('PROJECT_ROOT', dirname(__DIR__, 2));

// Load polyfills first (str_starts_with, str_ends_with, etc.)
require_once PROJECT_ROOT . '/core/polyfills.php';

// Pre-load Parsedown (MarkdownRenderer does this too, but belt-and-suspenders)
require_once PROJECT_ROOT . '/core/vendor/Parsedown.php';
if (file_exists(PROJECT_ROOT . '/core/vendor/ParsedownExtra.php')) {
    require_once PROJECT_ROOT . '/core/vendor/ParsedownExtra.php';
}

// Class map for LiteMD namespace — MenuLoader lives in Menu.php,
// everything else matches its class name
$classMap = [
    'LiteMD\\MenuLoader' => PROJECT_ROOT . '/core/Menu.php',
];

spl_autoload_register(function (string $class) use ($classMap): void {
    // Check explicit map first (handles MenuLoader -> Menu.php mismatch)
    if (isset($classMap[$class])) {
        require_once $classMap[$class];
        return;
    }

    // Standard PSR-4-style loading for LiteMD\ namespace
    $prefix = 'LiteMD\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = PROJECT_ROOT . '/core/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
