<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Users;

use LiteMD\Plugin as PluginRegistry;
use LiteMD\BasePath;
use LiteMD\LoginThrottle;

require_once dirname(__DIR__, 2) . '/core/LoginThrottle.php';

// Users auth service.
// Handles login, registration, password reset, and current-user lookup.
final class Auth
{
    public const MIN_PASSWORD_LENGTH = 8;

    private static ?array $user = null;
    private static ?int $loadedUserId = null;

    // Hash a password with bcrypt.
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT);
    }

    // Start the session if it is not active yet.
    public static function start(): void
    {
        require_once dirname(__DIR__, 2) . '/core/Session.php';
        \LiteMD\Session::start();
    }

    // Check whether someone is logged in.
    public static function isLoggedIn(): bool
    {
        return self::currentUser() !== null;
    }

    // Fingerprint the stored password hash; the session keeps it so a password change
    // (reset, change-password, or admin set-password) ends every other session.
    private static function passwordStamp(string $hash): string
    {
        return hash('sha256', $hash);
    }

    // Store the member id and password stamp in the session after login or registration.
    private static function storeSessionUser(int $id, string $hash): void
    {
        self::$loadedUserId = null;
        self::$user = null;
        $_SESSION['user_id'] = $id;
        $_SESSION['user_pw'] = self::passwordStamp($hash);
    }

    // ----------------------------------------------------------------------------
    // Return the current user record without the password hash. A session whose stored
    // password stamp no longer matches the database is logged out; sessions from before
    // stamps existed adopt the current one.
    // ----------------------------------------------------------------------------
    public static function currentUser(): ?array
    {
        $id = $_SESSION['user_id'] ?? null;
        if (!is_int($id) || $id <= 0) return null;
        if (self::$loadedUserId === $id) return self::$user;

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) return null;
        $stmt = $pdo->prepare('SELECT id, email, created_at, password FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        self::$loadedUserId = $id;

        // Compare the session's password stamp before trusting the record.
        if (is_array($user) && isset($user['password'])) {
            $stamp = self::passwordStamp((string) $user['password']);
            unset($user['password']);
            if (!isset($_SESSION['user_pw'])) {
                $_SESSION['user_pw'] = $stamp;
            } elseif (!hash_equals($stamp, (string) $_SESSION['user_pw'])) {
                $user = false;
            }
        }

        self::$user = is_array($user) ? $user : null;
        if (self::$user === null) unset($_SESSION['user_id'], $_SESSION['user_pw']);
        return self::$user;
    }

    // Check email and password, then store the user id in the session.
    public static function login(string $email, string $password): array
    {
        $email = trim($email);

        if ($email === '' || $password === '') {
            return ['ok' => false, 'error' => 'Email and password are required.'];
        }

        // Refuse to check passwords while this IP is locked out after repeated failures.
        $lockedFor = LoginThrottle::secondsLocked('users');
        if ($lockedFor > 0) {
            return ['ok' => false, 'error' => 'Too many failed logins. Try again in ' . (int) ceil($lockedFor / 60) . ' minutes.'];
        }

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            return ['ok' => false, 'error' => 'Database not available.'];
        }

        $stmt = $pdo->prepare('SELECT id, password FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Stop when the credentials do not match, and count the failure toward the lockout.
        if (!is_array($user) || !password_verify($password, $user['password'])) {
            LoginThrottle::recordFailure('users');
            return ['ok' => false, 'error' => 'Invalid email or password.'];
        }
        LoginThrottle::clear('users');

        // Refresh the session id after login.
        session_regenerate_id(true);
        self::storeSessionUser((int) $user['id'], (string) $user['password']);

        return ['ok' => true];
    }

    // Create a new user and log them in.
    public static function register(string $email, string $password): array
    {
        $email = trim($email);

        if ($email === '' || $password === '') {
            return ['ok' => false, 'error' => 'Email and password are required.'];
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Please enter a valid email address.'];
        }

        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            return ['ok' => false, 'error' => 'Password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.'];
        }

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            return ['ok' => false, 'error' => 'Database not available.'];
        }

        // Refuse while this IP is locked out for probing which emails have accounts.
        $lockedFor = LoginThrottle::secondsLocked('users-register');
        if ($lockedFor > 0) {
            return ['ok' => false, 'error' => 'Too many attempts. Try again in ' . (int) ceil($lockedFor / 60) . ' minutes.'];
        }

        // Stop when the email is already in use. Count the hit so one IP cannot test many
        // addresses, and keep the message vague.
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            LoginThrottle::recordFailure('users-register');
            return ['ok' => false, 'error' => 'Could not create an account with this email. If you already have one, log in or reset your password.'];
        }

        // Save the new user.
        $hash = self::hashPassword($password);
        $stmt = $pdo->prepare('INSERT INTO users (email, password) VALUES (?, ?)');
        $stmt->execute([$email, $hash]);

        // Log the user in right away.
        $userId = (int) $pdo->lastInsertId();
        session_regenerate_id(true);
        self::storeSessionUser($userId, $hash);

        // Let other plugins react to the new user.
        PluginRegistry::dispatchEvent('user-registered', ['user_id' => $userId, 'email' => $email]);

        return ['ok' => true];
    }

    // Change the current user's password.
    public static function changePassword(string $currentPassword, string $newPassword): array
    {
        if (!self::isLoggedIn()) {
            return ['ok' => false, 'error' => 'Not logged in.'];
        }

        if ($currentPassword === '' || $newPassword === '') {
            return ['ok' => false, 'error' => 'Both current and new password are required.'];
        }

        if (strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            return ['ok' => false, 'error' => 'New password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.'];
        }

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            return ['ok' => false, 'error' => 'Database not available.'];
        }

        // Check the current password first.
        $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();

        if (!is_array($user) || !password_verify($currentPassword, $user['password'])) {
            return ['ok' => false, 'error' => 'Current password is incorrect.'];
        }

        // Save the new password.
        $hash = self::hashPassword($newPassword);
        $stmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
        $stmt->execute([$hash, $_SESSION['user_id']]);

        return ['ok' => true];
    }

    // Add the password-reset columns when they are missing.
    public static function ensureResetColumns(): void
    {
        $pdo = PluginRegistry::getService('database');
        if (!$pdo) throw new \RuntimeException('Database service not available.');
        foreach (['reset_token' => 'VARCHAR(64)', 'reset_token_expires_at' => 'DATETIME'] as $column => $type) {
            $cols = $pdo->query("SHOW COLUMNS FROM users LIKE '$column'")->fetchAll();
            if ($cols === []) $pdo->exec("ALTER TABLE users ADD COLUMN $column $type DEFAULT NULL");
        }
    }

    // Create a reset token and send the reset email.
    // Always return ok:true so the response does not reveal whether the email exists.
    public static function forgotPassword(string $email): array
    {
        $email = trim($email);
        if ($email === '') {
            return ['ok' => true];
        }

        // Limit reset requests per IP so one client cannot flood addresses with mail or probe
        // timing. Locked-out requests still answer ok:true.
        if (LoginThrottle::secondsLocked('users-forgot') > 0) {
            return ['ok' => true];
        }
        LoginThrottle::recordFailure('users-forgot');

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            return ['ok' => true];
        }

        $stmt = $pdo->prepare('SELECT id, reset_token_expires_at FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!is_array($user)) {
            // Wait a moment so the timing stays close to a real send.
            usleep(random_int(100000, 300000));
            return ['ok' => true];
        }

        // Skip when a fresh token was already created in the last two minutes.
        if (!empty($user['reset_token_expires_at'])) {
            $expiresAt = strtotime($user['reset_token_expires_at']);
            if ($expiresAt && $expiresAt > time() + 58 * 60) {
                return ['ok' => true];
            }
        }

        // Store the hash in the database and send the raw token by email.
        $rawToken = bin2hex(random_bytes(32));
        $hashedToken = hash('sha256', $rawToken);

        $stmt = $pdo->prepare('UPDATE users SET reset_token = ?, reset_token_expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ?');
        $stmt->execute([$hashedToken, $user['id']]);

        // Build the reset URL from the configured origin, never from a forged Host header.
        $basePath = BasePath::detect();
        $resetUrl = \LiteMD\Http::origin() . $basePath . '/reset-password?token=' . urlencode($rawToken);

        $siteName = \LiteMD\ConfigLoader::get('site_name', 'LiteMD');

        // Send the email without exposing delivery errors.
        try {
            require_once __DIR__ . '/Mailer.php';
            // Add the optional footer from settings.
            $usersConfig = \LiteMD\ConfigLoader::getPluginConfig('users', []);
            $emailFooter = trim((string) (($usersConfig['smtp'] ?? [])['email_footer'] ?? ''));

            $body = '<p>You requested a password reset for your account at ' . htmlspecialchars($siteName) . '.</p>'
                . '<p><a href="' . htmlspecialchars($resetUrl) . '">Click here to reset your password</a></p>'
                . '<p>This link expires in 1 hour. If you did not request this, you can ignore this email.</p>';
            if ($emailFooter !== '') {
                $body .= '<p>' . nl2br(htmlspecialchars($emailFooter)) . '</p>';
            }

            Mailer::send($email, 'Reset your password', $body);
        } catch (\Throwable $e) {
            // Keep send errors private.
        }

        return ['ok' => true];
    }

    // Validate the reset token and save the new password.
    public static function resetPassword(string $rawToken, string $newPassword): array
    {
        if ($rawToken === '') {
            return ['ok' => false, 'error' => 'Invalid reset link.'];
        }

        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            return ['ok' => false, 'error' => 'Database not available.'];
        }

        // Look up the token and make sure it is still valid.
        $hashedToken = hash('sha256', $rawToken);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE reset_token = ? AND reset_token_expires_at > NOW()');
        $stmt->execute([$hashedToken]);
        $user = $stmt->fetch();

        if (!is_array($user)) {
            return ['ok' => false, 'error' => 'Invalid or expired reset link.'];
        }

        // Save the new password and clear the token.
        $hash = self::hashPassword($newPassword);
        $stmt = $pdo->prepare('UPDATE users SET password = ?, reset_token = NULL, reset_token_expires_at = NULL WHERE id = ?');
        $stmt->execute([$hash, $user['id']]);

        return ['ok' => true];
    }

    // Delete the current user's account after confirming their password, so a hijacked
    // session or forged request alone cannot remove it.
    public static function deleteCurrentUser(string $password): array
    {
        if (!self::isLoggedIn()) {
            return ['ok' => false, 'error' => 'Not logged in.'];
        }

        $pdo = PluginRegistry::getService('database');
        if (!$pdo) {
            return ['ok' => false, 'error' => 'Database not available.'];
        }

        // Check the password before deleting anything.
        $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!is_array($user) || !password_verify($password, $user['password'])) {
            return ['ok' => false, 'error' => 'Password is incorrect.'];
        }

        $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        self::logout();
        return ['ok' => true];
    }

    // Clear member authentication (id and password stamp) while preserving the admin login
    // and CSRF token.
    public static function logout(): void
    {
        unset($_SESSION['user_id'], $_SESSION['user_pw']);
        self::$loadedUserId = null;
        self::$user = null;
    }
}
