<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Users;

use LiteMD\Plugin as PluginRegistry;
use LiteMD\BasePath;
use LiteMD\Http;
use LiteMD\MarkdownRenderer;

// Users plugin.
// Adds login, registration, password reset, and member management.
class Plugin
{
    // Plugin metadata.
    public static function meta(): array
    {
        return [
            'name'        => 'Users',
            'version'     => '1.0',
            'description' => 'User registration, login, and member management.',
            'author'      => 'LiteMD',
            'requires'    => [['mysql', '1.0']],
        ];
    }

    // Create the users table.
    public static function setup(array $data = []): string
    {
        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            throw new \RuntimeException('Database service not available. Install the MySQL plugin first.');
        }

        $pdo->exec('CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(255) UNIQUE NOT NULL,
            password VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        self::upgrade();
        return 'Users table created.';
    }

    public static function upgrade(): void
    {
        require_once __DIR__ . '/Auth.php';
        Auth::ensureResetColumns();
    }

    // Return the uninstall actions.
    public static function uninstall(): array
    {
        return [
            [
                'description' => 'Drop the users table and all user data',
                'destructive' => true,
                'execute'     => function () {
                    $pdo = PluginRegistry::getService('database');
                    if ($pdo) {
                        $pdo->exec('DROP TABLE IF EXISTS users');
                    }
                },
            ],
        ];
    }

    // Register routes, services, assets, and admin hooks.
    public static function register(): void
    {
        require_once __DIR__ . '/Auth.php';

        // Start the session so auth state is ready.
        Auth::start();

        // Remove /admin so asset URLs work on both sides.
        $base = BasePath::detect('/admin');

        // Expose the auth service to the rest of the app.
        PluginRegistry::addService('auth', function () {
            return new class {
                public function isLoggedIn(): bool {
                    return Auth::isLoggedIn();
                }
                public function currentUser(): ?array {
                    return Auth::currentUser();
                }
            };
        });

        // Add the auth JSON route.
        PluginRegistry::addRoute('/auth', [self::class, 'handleAuthRoute']);

        // Add the header user-menu slot.
        PluginRegistry::addToSlot('user-menu', [self::class, 'renderUserMenu']);

        // Replace member-only pages with the membersonly template when the
        // visitor is not logged in. Core has no knowledge of membership —
        // this filter is what makes meta: "member: yes" do anything.
        PluginRegistry::addFilter('page_render', [self::class, 'filterMembersOnly']);

        // Tag menu items pointing at member-only pages with locked=true when
        // the visitor is anonymous, so our label filter prepends a lock icon. The
        // generic 'locked' flag means other plugins could decorate items the
        // same way for their own gating concepts.
        PluginRegistry::addFilter('menu_items', [self::class, 'filterMenuItems']);
        PluginRegistry::addFilter('menu_label', [self::class, 'decorateMenuLabel']);

        // Load the public auth assets.
        PluginRegistry::addAsset('css', $base . '/plugins/users/assets/users.css');
        PluginRegistry::addAsset('js', $base . '/plugins/users/assets/users.js');

        // Add the admin members page.
        PluginRegistry::addAdminPage([
            'slug'        => 'members',
            'label'       => 'Users',
            'icon'        => '<circle cx="10" cy="7" r="3" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M4 17v-1a6 6 0 0 1 12 0v1" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>',
            'file'        => __DIR__ . '/admin/page.php',
            'scripts'     => ['../plugins/users/admin/page.js'],
            'description' => 'View and manage registered members.',
        ]);

        // Add the reset-password page route.
        PluginRegistry::addRoute('/reset-password', [self::class, 'handleResetPasswordPage']);

        // Add the admin member actions.
        PluginRegistry::addApiAction('members-list', [self::class, 'apiMembersList'], 'GET');
        PluginRegistry::addApiAction('member-delete', [self::class, 'apiMemberDelete'], 'POST');
        PluginRegistry::addApiAction('member-set-password', [self::class, 'apiMemberSetPassword'], 'POST');

        // Add SMTP settings under Advanced.
        PluginRegistry::addAdvancedTab([
            'slug'  => 'users-smtp',
            'label' => 'Users',
            'file'  => __DIR__ . '/admin/settings.php',
        ]);
        PluginRegistry::addApiAction('users-smtp-save', [self::class, 'apiSmtpSave'], 'POST', ['admin', 'superadmin']);
        PluginRegistry::addApiAction('users-smtp-test', [self::class, 'apiSmtpTest'], 'POST', ['admin', 'superadmin']);
    }

    // Handle POST requests to /auth.
    public static function handleAuthRoute(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'POST') {
            Http::jsonResponse(['ok' => false, 'error' => 'Method not allowed.'], 405);
        }

        $payload = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            Http::jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
        }

        $action = (string) ($payload['action'] ?? '');

        if ($action === 'login') {
            $result = Auth::login(
                (string) ($payload['email'] ?? ''),
                (string) ($payload['password'] ?? '')
            );
            Http::jsonResponse($result, $result['ok'] ? 200 : 401);
        }

        if ($action === 'register') {
            $result = Auth::register(
                (string) ($payload['email'] ?? ''),
                (string) ($payload['password'] ?? '')
            );
            Http::jsonResponse($result, $result['ok'] ? 201 : 400);
        }

        if ($action === 'logout') {
            Auth::logout();
            Http::jsonResponse(['ok' => true]);
        }

        if ($action === 'change-password') {
            if (!Auth::isLoggedIn()) {
                Http::jsonResponse(['ok' => false, 'error' => 'Not logged in.'], 401);
            }
            $result = Auth::changePassword(
                (string) ($payload['current_password'] ?? ''),
                (string) ($payload['new_password'] ?? '')
            );
            Http::jsonResponse($result, $result['ok'] ? 200 : 400);
        }

        if ($action === 'delete-account') {
            if (!Auth::isLoggedIn()) {
                Http::jsonResponse(['ok' => false, 'error' => 'Not logged in.'], 401);
            }
            Auth::deleteCurrentUser();
            Auth::logout();
            Http::jsonResponse(['ok' => true]);
        }

        if ($action === 'forgot-password') {
            $result = Auth::forgotPassword((string) ($payload['email'] ?? ''));
            Http::jsonResponse($result);
        }

        if ($action === 'reset-password') {
            $result = Auth::resetPassword(
                (string) ($payload['token'] ?? ''),
                (string) ($payload['new_password'] ?? '')
            );
            Http::jsonResponse($result, $result['ok'] ? 200 : 400);
        }

        if ($action === 'status') {
            $user = Auth::currentUser();
            Http::jsonResponse([
                'ok' => true,
                'loggedIn' => $user !== null,
                'user' => $user,
            ]);
        }

        Http::jsonResponse(['ok' => false, 'error' => 'Unknown action.'], 400);
    }

    // Render the header user menu.
    public static function renderUserMenu(array $ctx = []): string
    {
        $isLoggedIn = $ctx['isLoggedIn'] ?? false;
        $currentUser = $ctx['currentUser'] ?? null;

        ob_start();
        include __DIR__ . '/includes/user-menu.php';
        return ob_get_clean();
    }

    // ----------------------------------------------------------------------------
    // page_render filter callback. When a page declares "member: yes" in its
    // front matter and the visitor is not logged in, substitute the rendered
    // HTML/title with the members-only template. Template lookup order:
    //   1) content/_membersonly.md (admin override, editable via the page editor)
    //   2) plugins/users/_membersonly.md (shipped default)
    //   3) hardcoded fallback (when neither file exists)
    // Returns the (possibly modified) $rendered array.
    // ----------------------------------------------------------------------------
    public static function filterMembersOnly(array $rendered, array $ctx): array
    {
        $meta = $ctx['meta'] ?? [];
        $isLoggedIn = !empty($ctx['isLoggedIn']);
        $contentDir = (string) ($ctx['contentDir'] ?? '');

        // No substitution unless the page asks for it AND the visitor is anonymous.
        if (strtolower((string) ($meta['member'] ?? '')) !== 'yes' || $isLoggedIn) {
            return $rendered;
        }

        // Resolve the template: prefer the admin override, fall back to the
        // plugin-shipped default. Both are optional; a hardcoded message is
        // used if neither file is present.
        $override = $contentDir !== '' ? rtrim($contentDir, '/') . '/_membersonly.md' : '';
        $default = __DIR__ . '/_membersonly.md';

        $templatePath = null;
        if ($override !== '' && is_file($override)) {
            $templatePath = $override;
        } elseif (is_file($default)) {
            $templatePath = $default;
        }

        if ($templatePath !== null) {
            $renderer = new MarkdownRenderer();
            $sub = $renderer->render((string) file_get_contents($templatePath));
            $rendered['html'] = $sub['html'] ?? '';
            $rendered['title'] = $sub['title'] ?? 'Members Only';
        } else {
            $rendered['html'] = '<section class="hero"><h1>Members Only</h1>'
                . '<p>Please log in to view this page.</p></section>';
            $rendered['title'] = 'Members Only';
        }

        return $rendered;
    }

    // ----------------------------------------------------------------------------
    // menu_items filter callback. When the visitor is logged in, do nothing —
    // members see no locks. Otherwise walk the tree and set $item['locked']
    // for any item whose linked .md file declares "member: yes" in front
    // matter; our menu_label filter turns that flag into a lock icon.
    // ----------------------------------------------------------------------------
    public static function filterMenuItems(array $items, array $ctx): array
    {
        if (!empty($ctx['isLoggedIn'])) {
            return $items;
        }
        $contentDir = (string) ($ctx['contentDir'] ?? '');
        if ($contentDir === '') {
            return $items;
        }
        self::markLockedRecursive($items, $contentDir);
        return $items;
    }

    // ----------------------------------------------------------------------------
    // Walk a menu tree, reading each item's linked .md file and setting
    // 'locked' = true when front matter says "member: yes". Recurses into
    // children so nested submenu items are tagged too.
    // ----------------------------------------------------------------------------
    private static function markLockedRecursive(array &$items, string $contentDir): void
    {
        foreach ($items as &$item) {
            $mdPath = $item['mdPath'] ?? null;
            if ($mdPath !== null) {
                $fullPath = rtrim($contentDir, '/') . '/' . $mdPath;
                if (is_file($fullPath)) {
                    $meta = MarkdownRenderer::extractMeta((string) file_get_contents($fullPath));
                    if (strtolower((string) ($meta['member'] ?? '')) === 'yes') {
                        $item['locked'] = true;
                    }
                }
            }
            if (!empty($item['children'])) {
                self::markLockedRecursive($item['children'], $contentDir);
            }
        }
    }

    public static function decorateMenuLabel(string $label, array $ctx): string
    {
        if (empty($ctx['item']['locked'])) return $label;
        return '<svg class="member-lock-icon" width="12" height="12" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4" fill="none" stroke="currentColor" stroke-width="2"/></svg>' . ' ' . $label;
    }

    // Return all members for the admin table.
    public static function apiMembersList(array $payload = []): void
    {
        $pdo = PluginRegistry::getService('database');
        // Read all columns so plugin-added user fields still show up.
        $stmt = $pdo->query('SELECT * FROM users ORDER BY email ASC');
        $members = $stmt->fetchAll();

        // Hide secrets before sending the data to the browser.
        foreach ($members as &$member) {
            unset($member['password'], $member['reset_token'], $member['reset_token_expires_at']);
        }
        unset($member);
        editor_json_response([
            'ok' => true,
            'members' => $members,
        ]);
    }

    // Delete one member by id.
    public static function apiMemberDelete(array $payload = []): void
    {
        $id = (int) ($payload['id'] ?? 0);
        if ($id <= 0) {
            editor_error_response('Invalid member ID.', 400, 'deleting member');
            return;
        }
        $pdo = PluginRegistry::getService('database');
        $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            editor_error_response('Member not found.', 404, 'deleting member #' . $id);
            return;
        }
        editor_log('Deleted member #' . $id);
        editor_json_response(['ok' => true, 'id' => $id]);
    }

    // Set a new password for one member.
    public static function apiMemberSetPassword(array $payload = []): void
    {
        $id = (int) ($payload['id'] ?? 0);
        $password = (string) ($payload['password'] ?? '');

        if ($id <= 0) {
            editor_error_response('Invalid member ID.', 400, 'setting password');
            return;
        }
        if (strlen($password) < Auth::MIN_PASSWORD_LENGTH) {
            editor_error_response('Password must be at least ' . Auth::MIN_PASSWORD_LENGTH . ' characters.', 400, 'setting password');
            return;
        }

        $pdo = PluginRegistry::getService('database');
        $hash = Auth::hashPassword($password);
        $stmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
        $stmt->execute([$hash, $id]);

        if ($stmt->rowCount() === 0) {
            editor_error_response('Member not found.', 404, 'setting password for member #' . $id);
            return;
        }

        editor_log('Set password for member #' . $id);
        editor_json_response(['ok' => true, 'id' => $id]);
    }

    // Serve the public reset-password page.
    public static function handleResetPasswordPage(): void
    {
        $token = (string) ($_GET['token'] ?? '');
        $basePath = BasePath::detect();
        $baseHref = rtrim($basePath, '/') . '/';
        $siteName = \LiteMD\ConfigLoader::get('site_name', 'LiteMD');

        // Load the active theme CSS so the page matches the site.
        $cssHrefs = [];
        if (class_exists('\\LiteMD\\Theme')) {
            \LiteMD\Theme::initFromConfig();
            $cssHrefs = \LiteMD\Theme::collectCssHrefs($basePath);
        }

        include __DIR__ . '/includes/reset-password-page.php';
    }

    // Save the SMTP settings.
    public static function apiSmtpSave(array $payload = []): void
    {
        $smtp = [
            'use_api'      => !empty($payload['use_api']),
            'api_key'      => trim((string) ($payload['api_key'] ?? '')),
            'host'         => trim((string) ($payload['host'] ?? '')),
            'port'         => (int) ($payload['port'] ?? 587),
            'encryption'   => (string) ($payload['encryption'] ?? 'tls'),
            'username'     => trim((string) ($payload['username'] ?? '')),
            'password'     => (string) ($payload['password'] ?? ''),
            'from_email'   => trim((string) ($payload['from_email'] ?? '')),
            'from_name'    => trim((string) ($payload['from_name'] ?? '')),
            'email_footer' => trim((string) ($payload['email_footer'] ?? '')),
        ];

        // Validate the selected mail mode.
        if ($smtp['use_api'] && $smtp['api_key'] === '') {
            editor_error_response('API key is required when using MailerSend Web API.', 400, 'saving SMTP settings');
            return;
        }
        if (!$smtp['use_api'] && $smtp['host'] === '') {
            editor_error_response('SMTP host is required.', 400, 'saving SMTP settings');
            return;
        }
        if ($smtp['from_email'] === '') {
            editor_error_response('From email is required.', 400, 'saving SMTP settings');
            return;
        }

        save_config(function (array &$config) use ($smtp) {
            if (!isset($config['plugins'])) {
                $config['plugins'] = [];
            }
            if (!isset($config['plugins']['users'])) {
                $config['plugins']['users'] = [];
            }
            $config['plugins']['users']['smtp'] = $smtp;
        }, 'Updated SMTP settings');

        editor_json_response(['ok' => true]);
    }

    // Send a test email.
    public static function apiSmtpTest(array $payload = []): void
    {
        $testEmail = trim((string) ($payload['test_email'] ?? ''));
        if ($testEmail === '') {
            editor_error_response('Test email address is required.', 400, 'sending test email');
            return;
        }

        require_once __DIR__ . '/Mailer.php';

        try {
            $siteName = \LiteMD\ConfigLoader::get('site_name', 'LiteMD');
            Mailer::send($testEmail, 'Test email from ' . $siteName, '<p>If you can read this, SMTP is working correctly.</p>');
        } catch (\Throwable $e) {
            editor_error_response($e->getMessage(), 500, 'sending test email');
            return;
        }

        editor_json_response(['ok' => true]);
    }
}
