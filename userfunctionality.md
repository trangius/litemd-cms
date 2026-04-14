# User Functionality — Documentation for Plugin Rebuild

This documents the complete user/auth system as it existed in core before being
extracted into the `mysql` and `users` plugins. Use this as a blueprint for
rebuilding the functionality.

---

## 1. Database Schema

```sql
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    newsletter TINYINT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

- Passwords stored as bcrypt hashes (`password_hash($pw, PASSWORD_BCRYPT)`)
- Database credentials come from `admin/config.php`: `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`

---

## 2. Database Connection (`src/Database.php`)

Singleton PDO with these options:

```php
$dsn = 'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4';

$pdo = new \PDO($dsn, $user, $pass, [
    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    \PDO::ATTR_EMULATE_PREPARES   => false,
]);
```

---

## 3. Auth Class (`src/Auth.php`)

Namespace `LiteMD`. Static methods, all using `Database::connect()` for PDO.

### `start()`
Starts a PHP session if not already active (`session_status() !== PHP_SESSION_ACTIVE`).

### `isLoggedIn(): bool`
Returns `isset($_SESSION['user_id']) && is_int($_SESSION['user_id'])`.

### `currentUser(): ?array`
Queries `SELECT id, email, newsletter, created_at FROM users WHERE id = ?` with
`$_SESSION['user_id']`. Returns the row or null. Never exposes the password hash.

### `login(string $email, string $password): array`
- Trims email, validates non-empty
- Queries `SELECT id, password FROM users WHERE email = ?`
- Verifies with `password_verify()`
- On success: `session_regenerate_id(true)`, sets `$_SESSION['user_id']`
- Returns `['ok' => true]` or `['ok' => false, 'error' => '...']`

### `register(string $email, string $password): array`
- Trims email, validates non-empty
- Validates email format (`filter_var(FILTER_VALIDATE_EMAIL)`)
- Validates password length >= 8
- Checks uniqueness: `SELECT id FROM users WHERE email = ?`
- Inserts: `INSERT INTO users (email, password) VALUES (?, ?)` with bcrypt hash
- Auto-login: `session_regenerate_id(true)`, sets `$_SESSION['user_id']` to `lastInsertId()`
- Returns `['ok' => true]` or `['ok' => false, 'error' => '...']`

### `updateNewsletter(int $value): void`
`UPDATE users SET newsletter = ? WHERE id = ?` (value clamped to 0/1).
No-op if not logged in.

### `deleteCurrentUser(): void`
`DELETE FROM users WHERE id = ?` using `$_SESSION['user_id']`.
No-op if not logged in.

### `logout(): void`
Clears `$_SESSION`, expires the session cookie (if cookies enabled),
calls `session_destroy()`.

---

## 4. Public Auth Endpoint (`auth.php`)

POST-only JSON API. Reads `php://input` as JSON. Routes by `action` field.

| Action | Behavior | Status |
|--------|----------|--------|
| `login` | `Auth::login(email, password)` | 200/401 |
| `register` | `Auth::register(email, password)` | 201/400 |
| `logout` | `Auth::logout()` | 200 |
| `newsletter` | Requires login. `Auth::updateNewsletter(subscribe ? 1 : 0)` | 200/401 |
| `delete-account` | Requires login. `Auth::deleteCurrentUser()` then `Auth::logout()` | 200/401 |
| `status` | Returns `{ok, loggedIn, user}` | 200 |

Uses `Http::jsonResponse()` for output.

---

## 5. User Menu HTML (`includes/user-menu.php`)

Included by `includes/header.php` (core) and
`custom/themes/inverted/includes/header.php` (console theme sidebar).

Two states based on `$isLoggedIn`:

**Logged in:** Shows email, newsletter checkbox, `auth-dropdown-extras` slot,
logout button, remove-account button.

**Logged out:** Shows login form and register form (toggled via JS).

Key: includes `Plugin::renderSlot('auth-dropdown-extras', ...)` inside the
logged-in panel for other plugins to inject content.

Full HTML structure:

```html
<div class="user-menu-wrapper">
    <button class="user-btn" ...>
        <svg class="user-icon" ...>...</svg>
        <!-- green dot when logged in -->
    </button>
    <div class="auth-dropdown" aria-hidden="true">
        <!-- logged in: email, newsletter, slot, logout, remove -->
        <!-- logged out: login form, register form -->
    </div>
</div>
```

---

## 6. Admin Member Management

### API actions (in `admin/api.php`)

**`members-list` (GET):**
```php
$stmt = $pdo->query('SELECT id, email, newsletter, created_at FROM users ORDER BY email ASC');
```

**`member-newsletter` (POST):**
```php
$stmt = $pdo->prepare('UPDATE users SET newsletter = ? WHERE id = ?');
$stmt->execute([$value, $id]);
```

**`member-delete` (POST):**
```php
$stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
```
Returns 404 if `rowCount() === 0`.

### Admin page (`admin/members-editor.php`)

Simple table page with search, sortable columns (email, newsletter, created_at),
and delete buttons. Uses the standard admin layout.

### Admin JS (`admin/members-editor.js`)

220-line IIFE using `EditorUtils.apiGet/apiPost/escapeHtml/handleError`.
Features: search filter, column sorting (asc/desc), inline newsletter checkbox
toggle, delete with confirmation dialog.

### Admin CSS (in `admin/editor.css`)

`.members-panel`, `.members-toolbar`, `.members-table`, `.newsletter-toggle`,
`.newsletter-badge`, `.badge-yes`, `.badge-no`, `.empty-row`,
`.member-delete-btn`, plus dark-mode overrides.

### Topnav entry

`'members'` in `$coreTabs` array in `admin/includes/topnav.php` with the
person icon SVG.

---

## 7. Core Integration Points (`index.php`)

```php
// Session and auth state (lines 34-37)
Auth::start();
$isLoggedIn = Auth::isLoggedIn();
$currentUser = $isLoggedIn ? Auth::currentUser() : null;

// Menu member-only marking (line 60)
if (!$isLoggedIn) {
    MenuLoader::markMemberOnly($items, $contentDir);
}

// Member-only page gating (lines 153-165)
if (strtolower($meta['member'] ?? '') === 'yes' && !$isLoggedIn) {
    // show _membersonly.md or fallback HTML
}
```

`$isLoggedIn` and `$currentUser` are passed to templates via scope.

---

## 8. Public JS (`assets/js/navigation.js`)

`initAuthDropdown()` function (~170 lines). Handles:
- Toggle dropdown on button click
- Position dropdown for fixed-position layouts (console sidebar)
- Close on outside click or Escape
- Login/register form submissions via `fetch()` to `/auth`
- Logout button
- Remove-account button with confirm dialog
- Newsletter checkbox toggle
- Switch between login/register forms
- Open dropdown from `#login` anchor links (member-only page CTA)

Self-gates: exits immediately if no `.user-menu-wrapper` elements exist.
Called from `init()` in the same file.

---

## 9. Public CSS (`assets/css/styles.css`)

"User Auth Menu" section (~208 lines). Styles for:
`.user-menu-wrapper`, `.user-btn`, `.user-icon`, `.user-logged-in-dot`,
`.auth-dropdown`, `.auth-form-row`, `.auth-error`, `.auth-submit-btn`,
`.auth-switch`, `.auth-switch-btn`, `.auth-dropdown-logged-in`,
`.auth-user-email`, `.auth-newsletter-label`, `.auth-newsletter-checkbox`,
`.auth-logout-btn`, `.auth-remove-btn`.

Includes dark-mode variants (`body.theme-dark` prefix).

Note: "Member Lock Icon" CSS (`.member-lock-icon`) stays in core — it is
rendered by `MenuRenderer`, not by the auth system.

---

## 10. `.htaccess` Rewrite Rules

```
RewriteRule ^auth/?$ auth.php [L,QSA]
RewriteRule ^admin/members/?$ admin/members-editor.php [L,QSA]
```

In the plugin version, `/auth` is handled by `Plugin::addRoute('/auth', ...)`
which is dispatched in `index.php` before htaccess matters. The admin members
page becomes a plugin admin page.

---

## 11. Session Mechanics

- Auth state stored as `$_SESSION['user_id']` (integer)
- `session_regenerate_id(true)` called on login and register (prevents fixation)
- Logout clears `$_SESSION`, expires cookie, calls `session_destroy()`
- Admin sessions are separate (isolated save path in `admin/.sessions/`)
