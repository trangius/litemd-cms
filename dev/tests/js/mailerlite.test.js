const { loadScripts } = require('./setup');

function panel() {
    document.body.innerHTML = '<input id="mailerlite-api-key"><input id="mailerlite-contact-email">'
        + '<input id="mailerlite-webhook-secret"><button id="mailerlite-settings-save">Save</button>'
        + '<button id="mailerlite-sync">Sync from MailerLite</button><button id="mailerlite-sync-pause" hidden>Pause</button>'
        + '<p id="mailerlite-sync-status"></p>';
    window.EDITOR_CONFIG = { csrfToken: 'csrf' };
    const apiPost = jest.fn();
    window.EditorUtils = { apiPost };
    loadScripts('../plugins/mailerlite/assets/settings.js');
    return { apiPost, button: document.getElementById('mailerlite-sync'), status: document.getElementById('mailerlite-sync-status') };
}

beforeEach(() => { jest.useFakeTimers(); });
afterEach(() => { jest.clearAllTimers(); jest.useRealTimers(); });

test('sync displays progress and uses the returned cursor until complete', async () => {
    const { apiPost, button, status } = panel();
    apiPost.mockResolvedValueOnce({ after_id: 2, max_id: 5, checked: 1, updated: 1, done: false })
        .mockResolvedValueOnce({ after_id: 5, max_id: 5, checked: 1, updated: 0, done: true });
    button.click();
    await Promise.resolve();
    expect(button.disabled).toBe(true);
    expect(status.textContent).toContain('1 checked, 1 corrected');
    await jest.advanceTimersByTimeAsync(600);
    expect(apiPost).toHaveBeenLastCalledWith('mailerlite-sync', { after_id: 2, max_id: 5, csrf: 'csrf' });
    expect(status.textContent).toBe('Sync complete. 2 checked, 1 corrected.');
    expect(button.disabled).toBe(false);
});

test('a failed member leaves the cursor in place and Resume retries it', async () => {
    const { apiPost, button, status } = panel();
    apiPost.mockResolvedValueOnce({ after_id: 1, max_id: 4, checked: 1, updated: 1, done: false })
        .mockRejectedValueOnce(new Error('MailerLite unavailable'));
    button.click();
    await jest.advanceTimersByTimeAsync(600);
    expect(status.textContent).toContain('Sync stopped. 1 checked, 1 corrected.');
    expect(button.textContent).toBe('Resume sync');
    apiPost.mockResolvedValueOnce({ after_id: 4, max_id: 4, checked: 1, updated: 1, done: true });
    button.click();
    await Promise.resolve();
    expect(apiPost).toHaveBeenLastCalledWith('mailerlite-sync', { after_id: 1, max_id: 4, csrf: 'csrf' });
    expect(status.textContent).toBe('Sync complete. 2 checked, 2 corrected.');
});

test('pause waits for the in-flight member and resumes from its confirmed cursor', async () => {
    const { apiPost, button, status } = panel();
    let resolve;
    apiPost.mockImplementationOnce(() => new Promise(done => { resolve = done; }));
    button.click();
    document.getElementById('mailerlite-sync-pause').click();
    resolve({ after_id: 2, max_id: 4, checked: 1, updated: 1, done: false });
    await Promise.resolve();
    expect(status.textContent).toBe('Sync paused. 1 checked, 1 corrected.');
    expect(button.textContent).toBe('Resume sync');
    expect(apiPost).toHaveBeenCalledTimes(1);
});

test('checkbox uses confirmed remote status and blocks overlapping changes', async () => {
    document.body.innerHTML = '<div><label class="auth-newsletter-label"><input type="checkbox" class="auth-newsletter-checkbox"></label>'
        + '<span class="auth-newsletter-error" hidden></span></div>';
    let resolve;
    window.fetch = jest.fn(() => new Promise(done => { resolve = done; }));
    loadScripts('../plugins/mailerlite/assets/mailerlite.js');
    const checkbox = document.querySelector('input');
    checkbox.checked = true;
    checkbox.dispatchEvent(new Event('change'));
    expect(checkbox.disabled).toBe(true);
    resolve({ json: () => Promise.resolve({ ok: false, newsletter: 0, error: 'MailerLite declined' }) });
    await jest.runAllTimersAsync();
    expect(checkbox.checked).toBe(false);
    expect(checkbox.disabled).toBe(false);
    expect(document.querySelector('.auth-newsletter-error').textContent).toBe('MailerLite declined');
});
