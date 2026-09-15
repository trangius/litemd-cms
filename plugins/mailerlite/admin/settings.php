<?php
// MailerLite plugin settings panel (rendered inside the Advanced page)
$mlConfig = \LiteMD\ConfigLoader::getPluginConfig('mailerlite', []);
$apiKey = $mlConfig['api_key'] ?? '';
$contactEmail = $mlConfig['contact_email'] ?? '';
$basePath = \LiteMD\BasePath::detect('/admin');
$webhookUrl = rtrim(
    (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
    . $basePath, '/'
) . '/newsletter-webhook';
?>
<link rel="stylesheet" href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/plugins/mailerlite/assets/settings.css">

            <div class="advanced-form" style="max-width:500px;padding:1.25rem">
                <h2 class="advanced-section-title" style="margin-top:0">MailerLite Settings</h2>
                <p class="advanced-section-desc">API credentials and webhook configuration for MailerLite integration.</p>

                <label class="advanced-field">
                    <span class="advanced-label">API Key</span>
                    <input type="password" id="mailerlite-api-key" class="advanced-input" value="<?= htmlspecialchars($apiKey, ENT_QUOTES, 'UTF-8') ?>">
                </label>

                <label class="advanced-field">
                    <span class="advanced-label">Contact Email</span>
                    <input type="email" id="mailerlite-contact-email" class="advanced-input" value="<?= htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8') ?>">
                    <span class="advanced-hint">Shown to users who cannot re-subscribe automatically.</span>
                </label>

                <label class="advanced-field">
                    <span class="advanced-label">Webhook signing secret</span>
                    <input type="password" id="mailerlite-webhook-secret" class="advanced-input" value="<?= htmlspecialchars($mlConfig['webhook_secret'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="advanced-hint">Copy the secret from your MailerLite webhook settings. Webhooks are rejected until this is set.</span>
                </label>

                <div class="advanced-field">
                    <span class="advanced-label">Webhook URL</span>
                    <div class="ml-webhook-row">
                        <code class="ml-webhook-url" id="mailerlite-webhook-url"><?= htmlspecialchars($webhookUrl, ENT_QUOTES, 'UTF-8') ?></code>
                        <button type="button" class="ml-webhook-copy" id="mailerlite-copy-btn" title="Copy to clipboard">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                            </svg>
                        </button>
                    </div>
                    <span class="advanced-hint">Paste this into MailerLite under Integrations &rarr; Webhooks. Select <code>subscriber.created</code>, <code>subscriber.updated</code>, and <code>subscriber.unsubscribed</code>.</span>
                </div>

                <div class="advanced-actions">
                    <button class="advanced-btn advanced-btn-primary" id="mailerlite-settings-save">Save</button>
                </div>
                <h2 class="advanced-section-title">Newsletter sync</h2>
                <p class="advanced-section-desc">Check members against MailerLite and correct their local newsletter status. MailerLite is the source of truth. Members absent from MailerLite are marked unsubscribed locally.</p>
                <div class="advanced-actions">
                    <button type="button" class="advanced-btn" id="mailerlite-sync">Sync from MailerLite</button>
                    <button type="button" class="advanced-btn" id="mailerlite-sync-pause" hidden>Pause</button>
                </div>
                <p id="mailerlite-sync-status" class="advanced-hint" role="status" aria-live="polite"></p>
            </div>

<script defer src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/plugins/mailerlite/assets/settings.js?v=<?= filemtime(__DIR__ . '/../assets/settings.js') ?>"></script>
