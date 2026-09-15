// MailerLite settings and resumable, read-only checks against the remote service.
(function () {
    "use strict";
    const save = document.getElementById("mailerlite-settings-save");
    const sync = document.getElementById("mailerlite-sync");
    const pause = document.getElementById("mailerlite-sync-pause");
    const status = document.getElementById("mailerlite-sync-status");
    if (!save || !sync) return;
    let progress = null;
    let running = false;
    let paused = false;
    const credentials = ["mailerlite-api-key", "mailerlite-contact-email", "mailerlite-webhook-secret"]
        .map(id => document.getElementById(id));
    const csrf = () => (window.EDITOR_CONFIG || {}).csrfToken || "";
    const summary = () => progress.checked + " checked, " + progress.updated + " corrected.";

    // Copy the webhook URL using the existing clipboard affordance.
    const copy = document.getElementById("mailerlite-copy-btn");
    if (copy) copy.addEventListener("click", function () {
        navigator.clipboard.writeText(document.getElementById("mailerlite-webhook-url").textContent)
            .then(function () {
                copy.classList.add("ml-copied");
                setTimeout(() => copy.classList.remove("ml-copied"), 1500);
            }).catch(() => { status.textContent = "Could not copy the webhook URL."; });
    });

    // Changing credentials starts a fresh scan; never resume under a different account.
    save.addEventListener("click", async function () {
        if (running) return;
        save.disabled = sync.disabled = true;
        try {
            await EditorUtils.apiPost("mailerlite-settings-save", {
                api_key: credentials[0].value, contact_email: credentials[1].value,
                webhook_secret: credentials[2].value, csrf: csrf(),
            });
            progress = null;
            sync.textContent = "Sync from MailerLite";
            status.textContent = "MailerLite settings saved.";
        } catch (error) {
            status.textContent = error.message || "Failed to save settings.";
        } finally {
            save.disabled = sync.disabled = false;
        }
    });

    pause.addEventListener("click", function () {
        paused = true;
        pause.disabled = true;
        status.textContent = "Pausing after the current member…";
    });

    // Retain the last confirmed cursor on error. Earlier confirmed corrections remain valid.
    sync.addEventListener("click", async function () {
        if (running) return;
        running = true;
        paused = false;
        progress = progress || { after_id: 0, checked: 0, updated: 0 };
        save.disabled = sync.disabled = true;
        credentials.forEach(input => { input.disabled = true; });
        pause.hidden = false;
        pause.disabled = false;
        status.textContent = "Checking MailerLite… " + summary();
        try {
            while (!paused) {
                const response = await EditorUtils.apiPost("mailerlite-sync", {
                    after_id: progress.after_id, max_id: progress.max_id, csrf: csrf(),
                });
                progress.after_id = response.after_id;
                progress.max_id = response.max_id;
                progress.checked += response.checked;
                progress.updated += response.updated;
                status.textContent = "Checking MailerLite… " + summary();
                if (response.done) {
                    status.textContent = "Sync complete. " + summary();
                    progress = null;
                    break;
                }
                // Stay below MailerLite's 120 requests/minute limit for this scan.
                // Other traffic can still cause a 429; in that case stop and allow retry.
                if (!paused) await new Promise(resolve => setTimeout(resolve, 600));
            }
            if (paused && progress) status.textContent = "Sync paused. " + summary();
        } catch (error) {
            status.textContent = "Sync stopped. " + summary() + " " + (error.message || "Could not check MailerLite. Retry to continue.");
        } finally {
            running = false;
            save.disabled = sync.disabled = false;
            credentials.forEach(input => { input.disabled = false; });
            pause.hidden = true;
            sync.textContent = progress ? "Resume sync" : "Sync from MailerLite";
        }
    });
})();
