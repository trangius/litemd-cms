<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Mailerlite;

use LiteMD\Plugin as PluginRegistry;
use LiteMD\ConfigLoader;
use LiteMD\BasePath;
use LiteMD\Http;
use LiteMD\OperationException;
use LiteMD\ActivityLog;

require_once __DIR__ . '/Synchronizer.php';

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
        (new Client($apiKey))->checkConnection();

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
                    ConfigLoader::update(function (array &$config) {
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

        // Expose the same lazy workflow to hooks, routes, and maintenance callers.
        PluginRegistry::addService('mailerlite', function () {
            return new Synchronizer(PluginRegistry::getService('database'), new Client(self::getApiKey()));
        });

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

        // Reconciliation is an admin operation and uses the normal CSRF gate.
        PluginRegistry::addApiAction('mailerlite-sync', [self::class, 'apiSync'], 'POST', ['admin', 'superadmin']);

        // Add the settings save action.
        PluginRegistry::addApiAction('mailerlite-settings-save', [self::class, 'apiSaveSettings'], 'POST', ['admin', 'superadmin']);
    }

    // Save settings from the admin panel.
    public static function apiSaveSettings(array $payload = []): void
    {
        $apiKey = trim((string) ($payload['api_key'] ?? ''));
        $contactEmail = trim((string) ($payload['contact_email'] ?? ''));
        if ($apiKey === '') {
            Http::errorResponse('API key is required.', 400, 'saving MailerLite settings');
            return;
        }

        // Test the key before saving it.
        (new Client($apiKey))->checkConnection();

        // Update the stored settings.
        self::saveSettings($apiKey, $contactEmail, trim((string) ($payload['webhook_secret'] ?? '')));

        Http::jsonResponse(['ok' => true]);
    }

    // Render the newsletter checkbox.
    public static function renderCheckbox(array $ctx = []): string
    {
        $currentUser = $ctx['currentUser'] ?? null;
        if (!$currentUser) return '';

        if (($_SESSION['newsletter_synced'] ?? null) !== (int) $currentUser['id']
            && self::syncOnLogin((int) $currentUser['id'])) {
            $_SESSION['newsletter_synced'] = (int) $currentUser['id'];
        }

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
    // Adds the user to MailerLite and stores only the status MailerLite confirms.
    // ----------------------------------------------------------------------------
    public static function onUserRegistered(array $ctx = []): string
    {
        $userId = (int) ($ctx['user_id'] ?? 0);
        if ($userId <= 0 || self::getApiKey() === '') return '';
        try {
            self::synchronizer()->setSubscription($userId, true);
            $_SESSION['newsletter_synced'] = $userId;
        } catch (\Throwable $e) {
            // Registration succeeds independently; a failed remote write changes no local flag.
            ActivityLog::write('Newsletter registration was not confirmed for member #' . $userId . '.');
        }
        return '';
    }

    // ========================================================================
    // Login hook — poll MailerLite to reconcile local state
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Called after a user logs in or registers. Checks MailerLite for their
    // current subscription status and updates the local column to match.
    // ----------------------------------------------------------------------------
    public static function syncOnLogin(int $userId): bool
    {
        if (self::getApiKey() === '') return false;
        try {
            self::synchronizer()->syncUser($userId);
            return true;
        } catch (\Throwable $e) {
            // Leave both the local status and the session sync marker untouched on failure.
            return false;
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
        // Use the Users service so deleted members and stale sessions are rejected.
        $auth = PluginRegistry::getService('auth');
        $user = $auth ? $auth->currentUser() : null;
        if (!$user) Http::jsonResponse(['ok' => false, 'error' => 'Not logged in.'], 401);
        $payload = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($payload)) Http::jsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
        self::toggleResponse((int) $user['id'], !empty($payload['subscribe']));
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

        try {
            self::synchronizer()->syncEmail($email);
        } catch (\Throwable $e) {
            self::syncError($e);
        }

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
        return is_string($status) ? Client::subscriptionFlag($status) : null;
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
        $id = (int) ($payload['user_id'] ?? 0);
        if ($id <= 0) Http::errorResponse('Invalid member ID.', 400);
        self::toggleResponse($id, !empty($payload['subscribe']));
    }

    // ========================================================================
    // MailerLite API helper
    // ========================================================================

    // ----------------------------------------------------------------------------
    // Build the shared subscription workflow from the declared database dependency.
    // ----------------------------------------------------------------------------
    private static function synchronizer(): Synchronizer
    {
        return PluginRegistry::getService('mailerlite');
    }

    // Both public and admin toggles return the confirmed status, including refusals.
    private static function toggleResponse(int $userId, bool $subscribe): void
    {
        try {
            $flag = self::synchronizer()->setSubscription($userId, $subscribe);
        } catch (\Throwable $e) {
            self::syncError($e);
        }
        $result = ['ok' => true, 'newsletter' => $flag];
        if ($flag !== (int) $subscribe) {
            $result['ok'] = false;
            $result['error'] = 'MailerLite did not confirm the requested subscription change.';
            $contact = self::getContactEmail();
            if ($contact !== '') $result['error'] .= ' Contact ' . $contact;
        }
        Http::jsonResponse($result);
    }

    // Run one resumable reconciliation step. No MailerLite writes are performed.
    public static function apiSync(array $payload = []): void
    {
        $after = max(0, (int) ($payload['after_id'] ?? 0));
        $max = isset($payload['max_id']) ? max(0, (int) $payload['max_id']) : null;
        try {
            $result = self::synchronizer()->syncNext($after, $max);
        } catch (\Throwable $e) {
            self::syncError($e);
        }
        Http::jsonResponse(['ok' => true] + $result);
    }

    // Keep database details out of responses while preserving actionable upstream failures.
    private static function syncError(\Throwable $error): void
    {
        if ($error instanceof OperationException) {
            Http::errorResponse($error->getMessage(), $error->status, 'syncing MailerLite');
        }
        Http::errorResponse('Could not save the local status. Run sync again to reconcile it.', 500, 'syncing MailerLite');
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
    // Persist the API settings into config.php via the shared
    // ConfigLoader API (reads fresh, records the old config in the version
    // store, writes atomically, and logs). Available in both public and admin
    // contexts. Shared by setup() and apiSaveSettings().
    // ----------------------------------------------------------------------------
    private static function saveSettings(string $apiKey, string $contactEmail, string $webhookSecret): void
    {
        ConfigLoader::updatePlugin('mailerlite', function (array &$settings) use ($apiKey, $contactEmail, $webhookSecret) {
            $settings = [
                'api_key' => $apiKey,
                'contact_email' => $contactEmail,
                'webhook_secret' => $webhookSecret,
            ];
        }, 'Saved MailerLite settings');
    }
}
