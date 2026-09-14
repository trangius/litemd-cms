<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Mailerlite;

use LiteMD\Plugin as PluginRegistry;
use LiteMD\ConfigLoader;
use LiteMD\BasePath;
use LiteMD\Http;

// MailerLite plugin.
// Syncs the site newsletter setting with MailerLite.
class Plugin
{
    // Plugin metadata.
    public static function meta(): array
    {
        return [
            'name'        => 'MailerLite',
            'version'     => '1.0',
            'description' => 'Newsletter subscription synced with MailerLite.',
            'author'      => 'LiteMD',
            'requires'    => [['mysql', '1.0'], ['users', '1.0']],
            'setup_fields' => [
                ['name' => 'api_key', 'label' => 'MailerLite API key', 'type' => 'text', 'required' => true],
                ['name' => 'contact_email', 'label' => 'Contact email (shown if re-subscribe fails)', 'type' => 'email'],
            ],
        ];
    }

    // Save the API settings and add the newsletter column.
    public static function setup(array $data = []): string
    {
        $apiKey = trim((string) ($data['api_key'] ?? ''));
        $contactEmail = trim((string) ($data['contact_email'] ?? ''));
        if ($apiKey === '') {
            throw new \RuntimeException('MailerLite API key is required.');
        }

        // Test the API key before saving it.
        $response = self::mailerliteRequest('GET', 'subscribers?limit=1', [], $apiKey);
        if ($response === null) {
            throw new \RuntimeException('Could not connect to MailerLite. Check your API key.');
        }

        // Save the settings into config.php.
        self::saveSettings($apiKey, $contactEmail, trim((string) ($data['webhook_secret'] ?? '')));

        // Add the newsletter column to users.
        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            throw new \RuntimeException('Database service not available.');
        }

        // Add the column only when it is missing.
        $cols = $pdo->query('SHOW COLUMNS FROM users LIKE "newsletter"')->fetchAll();
        if (empty($cols)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN newsletter TINYINT DEFAULT 0');
        }

        return 'Connected to MailerLite and added newsletter column.';
    }

    // Return the uninstall actions.
    public static function uninstall(): array
    {
        return [
            [
                'description' => 'Remove newsletter column from users table and API key from config',
                'destructive' => true,
                'execute'     => function () {
                    // Remove the newsletter column.
                    $pdo = PluginRegistry::getService('database');
                    if ($pdo) {
                        try {
                            $pdo->exec('ALTER TABLE users DROP COLUMN newsletter');
                        } catch (\Throwable $e) {
                            // Ignore the error when the column is already gone.
                        }
                    }

                    // Remove the stored settings.
                    save_config(function (array &$config) {
                        unset($config['plugins']['mailerlite']);
                    }, 'Removed MailerLite settings from config');
                },
            ],
        ];
    }

    // Register slots, routes, assets, and API actions.
    public static function register(): void
    {
        // Remove /admin so asset URLs work on both sides.
        $base = BasePath::detect('/admin');

        // Sync the newsletter status once per login session.
        if (isset($_SESSION['user_id']) && is_int($_SESSION['user_id'])
            && ($_SESSION['newsletter_synced'] ?? null) !== $_SESSION['user_id']) {

            $pdo = PluginRegistry::getService('database');
            if ($pdo) {
                $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ?');
                $stmt->execute([$_SESSION['user_id']]);
                $row = $stmt->fetch();
                if ($row) {
                    self::syncOnLogin($_SESSION['user_id'], $row['email']);
                    $_SESSION['newsletter_synced'] = $_SESSION['user_id'];
                }
            }
        }

        // Subscribe new users automatically.
        PluginRegistry::addToSlot('user-registered', [self::class, 'onUserRegistered']);

        // Add the checkbox to the auth dropdown.
        PluginRegistry::addToSlot('auth-dropdown-extras', [self::class, 'renderCheckbox']);

        // Load the checkbox assets.
        PluginRegistry::addAsset('js', $base . '/plugins/mailerlite/assets/mailerlite.js');
        PluginRegistry::addAsset('css', $base . '/plugins/mailerlite/assets/mailerlite.css');

        // Add the public toggle route.
        PluginRegistry::addRoute('/newsletter-toggle', [self::class, 'handleToggleRoute']);

        // Add the webhook route.
        PluginRegistry::addRoute('/newsletter-webhook', [self::class, 'handleWebhook']);

        // Add the admin toggle action.
        PluginRegistry::addApiAction('newsletter-toggle', [self::class, 'apiToggle'], 'POST');

        // Add the Advanced settings tab.
        PluginRegistry::addAdvancedTab([
            'slug'  => 'mailerlite',
            'label' => 'MailerLite',
            'file'  => __DIR__ . '/admin/settings.php',
        ]);

        // Add the settings save action.
        PluginRegistry::addApiAction('mailerlite-settings-save', [self::class, 'apiSaveSettings'], 'POST', ['admin', 'superadmin']);
    }

    // Save settings from the admin panel.
    public static function apiSaveSettings(array $payload = []): void
    {
        $apiKey = trim((string) ($payload['api_key'] ?? ''));
        $contactEmail = trim((string) ($payload['contact_email'] ?? ''));
        if ($apiKey === '') {
            editor_error_response('API key is required.', 400, 'saving MailerLite settings');
            return;
        }

        // Test the key before saving it.
        $response = self::mailerliteRequest('GET', 'subscribers?limit=1', [], $apiKey);
        if ($response === null) {
            editor_error_response('Could not connect to MailerLite. Check your API key.', 400, 'saving MailerLite settings');
            return;
        }

        // Update the stored settings.
        self::saveSettings($apiKey, $contactEmail, trim((string) ($payload['webhook_secret'] ?? '')));

        editor_json_response(['ok' => true]);
    }

    // Render the newsletter checkbox.
    public static function renderCheckbox(array $ctx = []): string
    {
        $currentUser = $ctx['currentUser'] ?? null;
        if (!$currentUser) return '';

        // Read the newsletter field directly from this plugin's column.
        $pdo = PluginRegistry::getService('database');
        $isSubscribed = false;
        if ($pdo) {
            $stmt = $pdo->prepare('SELECT newsletter FROM users WHERE id = ?');
            $stmt->execute([$currentUser['id']]);
            $row = $stmt->fetch();
            $isSubscribed = $row && !empty($row['newsletter']);
        }

        ob_start();
        include __DIR__ . '/includes/checkbox.php';
        return ob_get_clean();
    }

    // ========================================================================
    // Registration hook — auto-subscribe new users
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Called via the 'user-registered' slot after a new account is created.
    // Adds the user to MailerLite and sets the local newsletter flag to 1.
    // ----------------------------------------------------------------------------
    public static function onUserRegistered(array $ctx = []): string
    {
        $userId = (int) ($ctx['user_id'] ?? 0);
        $email = (string) ($ctx['email'] ?? '');
        if ($userId <= 0 || $email === '') return '';

        $apiKey = self::getApiKey();
        if ($apiKey === '') return '';

        // Add to MailerLite
        $response = self::mailerliteRequest('POST', 'subscribers', [
            'email' => $email,
            'status' => 'active',
        ], $apiKey);

        // Update local flag (even if MailerLite fails, we set it so the
        // checkbox shows checked — the login sync will reconcile later)
        $pdo = PluginRegistry::getService('database');
        if ($pdo) {
            $stmt = $pdo->prepare('UPDATE users SET newsletter = 1 WHERE id = ?');
            $stmt->execute([$userId]);
        }

        // Mark session as synced so we don't poll MailerLite again immediately
        $_SESSION['newsletter_synced'] = $_SESSION['user_id'];

        return '';
    }

    // ========================================================================
    // Login hook — poll MailerLite to reconcile local state
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Called after a user logs in or registers. Checks MailerLite for their
    // current subscription status and updates the local column to match.
    // ----------------------------------------------------------------------------
    public static function syncOnLogin(int $userId, string $email): void
    {
        $apiKey = self::getApiKey();
        if ($apiKey === '') return;

        $response = self::mailerliteRequest('GET', 'subscribers/' . urlencode($email), [], $apiKey);

        $isActive = false;
        if ($response !== null && isset($response['data']['status'])) {
            $isActive = ($response['data']['status'] === 'active');
        }

        // Update local column
        $pdo = PluginRegistry::getService('database');
        if ($pdo) {
            $stmt = $pdo->prepare('UPDATE users SET newsletter = ? WHERE id = ?');
            $stmt->execute([$isActive ? 1 : 0, $userId]);
        }
    }

    // ========================================================================
    // Public toggle route — called from the auth dropdown checkbox
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Handle POST to /newsletter-toggle from logged-in users toggling the
    // checkbox in the auth dropdown.
    // ----------------------------------------------------------------------------
    public static function handleToggleRoute(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            Http::jsonResponse(['ok' => false, 'error' => 'Method not allowed.'], 405);
        }

        // Require login
        if (!isset($_SESSION['user_id']) || !is_int($_SESSION['user_id'])) {
            Http::jsonResponse(['ok' => false, 'error' => 'Not logged in.'], 401);
        }

        $payload = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            Http::jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
        }

        // Only allow users to toggle their own subscription
        $userId = $_SESSION['user_id'];
        $subscribe = !empty($payload['subscribe']);

        // Get the user's email
        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            Http::jsonResponse(['ok' => false, 'error' => 'Database not available.'], 500);
        }

        $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            Http::jsonResponse(['ok' => false, 'error' => 'User not found.'], 404);
        }

        $apiKey = self::getApiKey();
        $email = $user['email'];

        // Update MailerLite first
        if ($subscribe) {
            $response = self::mailerliteRequest('POST', 'subscribers', [
                'email' => $email,
                'status' => 'active',
            ], $apiKey);
        } else {
            $response = self::mailerliteRequest('PUT', 'subscribers/' . urlencode($email), [
                'status' => 'unsubscribed',
            ], $apiKey);
        }

        if ($response === null) {
            Http::jsonResponse(['ok' => false, 'error' => 'Could not reach MailerLite.'], 502);
        }

        // Check the actual status MailerLite set — it may differ from what
        // we requested (e.g. MailerLite won't re-subscribe someone who
        // previously unsubscribed via their own unsubscribe link)
        $actualStatus = $response['data']['status'] ?? '';
        $actuallyActive = ($actualStatus === 'active');

        // Update local column to match what MailerLite actually did
        $stmt = $pdo->prepare('UPDATE users SET newsletter = ? WHERE id = ?');
        $stmt->execute([$actuallyActive ? 1 : 0, $userId]);

        // If we tried to subscribe but MailerLite refused, tell the user
        if ($subscribe && !$actuallyActive) {
            $contactEmail = self::getContactEmail();
            $msg = 'This email was previously unsubscribed and cannot be re-subscribed automatically.';
            if ($contactEmail !== '') {
                $msg .= ' Contact ' . $contactEmail;
            }
            Http::jsonResponse([
                'ok' => false,
                'error' => $msg,
                'newsletter' => 0,
            ]);
        }

        Http::jsonResponse(['ok' => true, 'newsletter' => $actuallyActive ? 1 : 0]);
    }

    // ========================================================================
    // Webhook handler — MailerLite notifies us of changes
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Handle incoming webhook from MailerLite. Updates the local newsletter
    // column when a subscriber's status changes.
    // ----------------------------------------------------------------------------
    public static function handleWebhook(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            Http::jsonResponse(['ok' => false, 'error' => 'Method not allowed.'], 405);
        }
        $raw = (string) file_get_contents('php://input');
        $secret = (string) (ConfigLoader::getPluginConfig('mailerlite')['webhook_secret'] ?? '');
        if (!self::verifyWebhook($raw, (string) ($_SERVER['HTTP_SIGNATURE'] ?? ''), $secret)) {
            Http::jsonResponse(['ok' => false, 'error' => 'Invalid webhook signature.'], 403);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            Http::jsonResponse(['ok' => false, 'error' => 'Invalid payload.'], 400);
        }

        $email = (string) ($payload['email'] ?? '');
        $subscribed = self::webhookSubscription($payload);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $subscribed === null) {
            Http::jsonResponse(['ok' => true, 'message' => 'Event ignored.']);
        }

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            Http::jsonResponse(['ok' => false, 'error' => 'Database not available.'], 500);
        }

        // Update local column based on event type
        $stmt = $pdo->prepare('UPDATE users SET newsletter = ? WHERE email = ?');
        $stmt->execute([$subscribed, $email]);

        Http::jsonResponse(['ok' => true]);
    }

    // MailerLite signs the exact request bytes with the webhook signing secret.
    // https://developers.mailerlite.com/api/webhooks#security
    public static function verifyWebhook(string $raw, string $signature, string $secret): bool
    {
        return $secret !== '' && hash_equals(hash_hmac('sha256', $raw, $secret), $signature);
    }

    public static function webhookSubscription(array $payload): ?int
    {
        $event = $payload['event'] ?? '';
        if ($event === 'subscriber.unsubscribed') return 0;
        if (!in_array($event, ['subscriber.created', 'subscriber.updated'], true)) return null;
        $status = $payload['status'] ?? '';
        if ($status === 'active') return 1;
        return in_array($status, ['unsubscribed', 'bounced', 'junk', 'unconfirmed'], true) ? 0 : null;
    }

    // ========================================================================
    // Admin API — toggle subscription
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Toggle a user's newsletter subscription. Called from the frontend
    // checkbox and the admin panel.
    // ----------------------------------------------------------------------------
    public static function apiToggle(array $payload = []): void
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $subscribe = !empty($payload['subscribe']);

        if ($userId <= 0) {
            editor_error_response('Invalid user ID.', 400, 'toggling newsletter');
            return;
        }

        // Get the user's email
        $pdo = PluginRegistry::getService('database');
        $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            editor_error_response('User not found.', 404, 'toggling newsletter');
            return;
        }

        $apiKey = self::getApiKey();
        $email = $user['email'];

        if ($subscribe) {
            $response = self::mailerliteRequest('POST', 'subscribers', [
                'email' => $email,
                'status' => 'active',
            ], $apiKey);
        } else {
            $response = self::mailerliteRequest('PUT', 'subscribers/' . urlencode($email), [
                'status' => 'unsubscribed',
            ], $apiKey);
        }

        if ($response === null) {
            editor_error_response('Could not reach MailerLite.', 502, ($subscribe ? 'subscribing ' : 'unsubscribing ') . $email);
            return;
        }

        // Check the actual status MailerLite set
        $actualStatus = $response['data']['status'] ?? '';
        $actuallyActive = ($actualStatus === 'active');

        // Update local column to match what MailerLite actually did
        $stmt = $pdo->prepare('UPDATE users SET newsletter = ? WHERE id = ?');
        $stmt->execute([$actuallyActive ? 1 : 0, $userId]);

        if ($subscribe && !$actuallyActive) {
            $contactEmail = self::getContactEmail();
            $msg = 'This email was previously unsubscribed and cannot be re-subscribed automatically.';
            if ($contactEmail !== '') {
                $msg .= ' Contact ' . $contactEmail;
            }
            editor_error_response($msg, 400, 'subscribing ' . $email);
            return;
        }

        editor_json_response(['ok' => true, 'newsletter' => $actuallyActive ? 1 : 0]);
    }

    // ========================================================================
    // MailerLite API helper
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Make a request to the MailerLite API (v2). Returns the decoded JSON
    // response or null on failure.
    // ----------------------------------------------------------------------------
    private static function mailerliteRequest(string $method, string $endpoint, array $body = [], string $apiKey = ''): ?array
    {
        if ($apiKey === '') {
            $apiKey = self::getApiKey();
        }
        if ($apiKey === '') return null;

        $url = 'https://connect.mailerlite.com/api/' . ltrim($endpoint, '/');

        $headers = [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        } elseif ($method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }

        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $httpCode >= 500) {
            return null;
        }

        return json_decode($result, true) ?: [];
    }

    // ----------------------------------------------------------------------------
    // Get the MailerLite API key from config.
    // ----------------------------------------------------------------------------
    private static function getApiKey(): string
    {
        $pluginConfig = ConfigLoader::getPluginConfig('mailerlite', []);
        return (string) ($pluginConfig['api_key'] ?? '');
    }

    // ----------------------------------------------------------------------------
    // Get the contact email shown when re-subscribe fails.
    // ----------------------------------------------------------------------------
    private static function getContactEmail(): string
    {
        $pluginConfig = ConfigLoader::getPluginConfig('mailerlite', []);
        return (string) ($pluginConfig['contact_email'] ?? '');
    }

    // ----------------------------------------------------------------------------
    // Persist the API settings into config.php via the admin's shared
    // save_config helper (reads fresh, records the old config in the version
    // store, writes atomically, and logs). Only runs in admin API context,
    // where save_config is always loaded. Shared by setup() and apiSaveSettings().
    // ----------------------------------------------------------------------------
    private static function saveSettings(string $apiKey, string $contactEmail, string $webhookSecret): void
    {
        save_config(function (array &$config) use ($apiKey, $contactEmail, $webhookSecret) {
            if (!isset($config['plugins'])) {
                $config['plugins'] = [];
            }
            $config['plugins']['mailerlite'] = [
                'api_key' => $apiKey,
                'contact_email' => $contactEmail,
                'webhook_secret' => $webhookSecret,
            ];
        }, 'Saved MailerLite settings');
    }
}
