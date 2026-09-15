# MailerLite synchronization

MailerLite is authoritative for the `users.newsletter` flag. Its `active` status
maps to `1`; `unsubscribed`, `unconfirmed`, `bounced`, and `junk` map to `0`.
A confirmed subscriber lookup returning 404 also maps to `0`. Timeouts, rejected
credentials, rate limits, malformed replies, and other failures leave the local
flag unchanged.

## Sync button

In **Advanced → MailerLite**, save the API credentials, then click **Sync from
MailerLite**. Admins and superadmins can run it. It reads each local member's
subscription from MailerLite and corrects local inconsistencies. It does not
create or change subscribers in MailerLite or import remote-only members.

The panel shows checked and corrected counts. You can pause and resume. A failed
request stops the scan and leaves its cursor on the last successfully checked
member; **Resume sync** retries the failed member. Earlier confirmed corrections
remain saved. Reloading the page starts a fresh scan. Members created during a
scan are picked up on the next scan.

Each request checks one member, with a short delay between requests. This keeps
requests bounded and allows pausing. Other API traffic can still cause rate
limiting; wait before resuming when MailerLite reports its limit.

## Automatic changes

- Registration and checkbox changes contact MailerLite first. The local flag is
  updated only from a valid, completed response containing the subscriber's
  actual status. If MailerLite declines reactivation, its inactive status wins.
- Login checks use the same reconciliation logic. Failed checks do not mark the
  session as successfully synced.
- Signed webhooks trigger a fresh lookup, so an older event cannot restore an
  outdated subscription value. Configure the created, updated, and unsubscribed
  events using the URL and signing secret shown in the settings panel.
- If MailerLite succeeds but the local database write fails, the request reports
  an error. No compensating change is sent to MailerLite; run sync to repair the
  local value.

## Implementation and tests

The plugin owns the `newsletter` column in the Users table and keeps its explicit
Users/MySQL dependencies. `Client.php` handles HTTP responses; `Synchronizer.php`
shares the SQL and remote-first update logic across registration, login, toggles,
webhooks, and the sync button. The lazy `mailerlite` service exposes that workflow
without performing network or database work during registration.

Tests use an in-memory SQL database and a supplied HTTP transport. They cover
remote errors, malformed responses, registration failures, confirmed absence,
refused reactivation, local database failures, interrupted scans, permissions,
and browser progress/pause/resume. Tests do not contact live MailerLite accounts.

API behavior follows the official [subscriber endpoints](https://developers.mailerlite.com/api/subscribers)
and [rate-limit documentation](https://developers.mailerlite.com/getting-started#rate-limits).
