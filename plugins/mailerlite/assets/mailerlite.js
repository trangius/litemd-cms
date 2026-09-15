// Newsletter plugin: handles the subscription checkbox toggle in the
// auth dropdown. Posts to the newsletter-toggle API action via the
// admin API endpoint (for CSRF-free public use, we use a dedicated route).
(function () {
    "use strict";

    function init() {
        var checkboxes = document.querySelectorAll('.auth-newsletter-checkbox');
        if (checkboxes.length === 0) return;

        var baseUrl = (document.querySelector('base') || {}).href || '';
        var apiBase = baseUrl ? baseUrl.replace(/\/$/, '') + '/newsletter-toggle' : 'newsletter-toggle';

        checkboxes.forEach(function (checkbox) {
            // Find the error message element near this checkbox
            var errorEl = checkbox.closest('.auth-newsletter-label')
                ?.parentElement?.querySelector('.auth-newsletter-error');

            checkbox.addEventListener('change', function () {
                var subscribe = checkbox.checked;
                checkbox.disabled = true;

                // Clear any previous error
                if (errorEl) {
                    errorEl.hidden = true;
                    errorEl.textContent = '';
                }

                fetch(apiBase, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        subscribe: subscribe
                    })
                })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    // A confirmed remote status wins even when MailerLite declined the request.
                    checkbox.checked = typeof data.newsletter === 'number' ? data.newsletter === 1 : (data.ok ? subscribe : !subscribe);
                    if (!data.ok) {
                        // Display the error beside the confirmed (or unchanged) checkbox.
                        if (errorEl && data.error) {
                            errorEl.textContent = data.error;
                            errorEl.hidden = false;
                        }
                    }
                })
                .catch(function () {
                    // Revert on network error
                    checkbox.checked = !subscribe;
                }).finally(function () { checkbox.disabled = false; });
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
