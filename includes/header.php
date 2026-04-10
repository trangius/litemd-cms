<?php
declare(strict_types=1);

use LiteMD\Config;
use LiteMD\MenuRenderer;

// Guard against undefined variables when this partial is included outside
// the normal front controller flow; provide safe defaults
$mainMenu = $mainMenu ?? [];
$siteName = $siteName ?? Config::get('site_name', 'LiteMD');
?>
<!-- Header Navigation -->
<header class="site-header">
    <div class="header-container">

        <!-- Site logo / home link -->
        <div class="logo">
            <h1><a href="<?= htmlspecialchars($basePath . '/', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?></a></h1>
        </div>

        <div class="header-actions">

            <!-- Desktop main navigation rendered from the menu data structure -->
            <nav class="main-nav" aria-label="Main navigation">
                <?= MenuRenderer::renderHeaderMenu($mainMenu) ?>
            </nav>

            <!-- User account button: shows login/register form or logged-in status -->
            <div class="user-menu-wrapper">
                <button class="user-btn" type="button" aria-expanded="false" aria-label="<?= ($isLoggedIn ?? false) ? 'Account menu' : 'Log in' ?>" title="<?= ($isLoggedIn ?? false) ? 'Account' : 'Log in' ?>">
                    <svg class="user-icon" width="22" height="22" viewBox="0 0 24 24" aria-hidden="true">
                        <circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="2"/>
                        <path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    </svg>
<?php if ($isLoggedIn ?? false): ?>
                    <span class="user-logged-in-dot" aria-hidden="true"></span>
<?php endif; ?>
                </button>

                <!-- Auth dropdown panel -->
                <div class="auth-dropdown" aria-hidden="true">
<?php if ($isLoggedIn ?? false): ?>
                    <div class="auth-dropdown-logged-in">
                        <p class="auth-user-email"><?= htmlspecialchars($currentUser['email'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                        <label class="auth-newsletter-label">
                            <input type="checkbox" class="auth-newsletter-checkbox"<?= !empty($currentUser['newsletter']) ? ' checked' : '' ?>>
                            Subscribe to newsletter
                        </label>
                        <button type="button" class="auth-logout-btn">Log out</button>
                        <button type="button" class="auth-remove-btn">Remove account</button>
                    </div>
<?php else: ?>
                    <!-- Login form -->
                    <form class="auth-form" data-auth-form="login" novalidate>
                        <h3>Log in</h3>
                        <div class="auth-form-row">
                            <label class="visually-hidden" for="login-email">Email</label>
                            <input type="email" name="email" id="login-email" placeholder="Email" required autocomplete="email">
                        </div>
                        <div class="auth-form-row">
                            <label class="visually-hidden" for="login-password">Password</label>
                            <input type="password" name="password" id="login-password" placeholder="Password" required autocomplete="current-password">
                        </div>
                        <p class="auth-error" aria-live="polite"></p>
                        <button type="submit" class="auth-submit-btn">Log in</button>
                        <p class="auth-switch">No account? <button type="button" class="auth-switch-btn" data-show="register">Create one</button></p>
                    </form>

                    <!-- Register form -->
                    <form class="auth-form" data-auth-form="register" hidden novalidate>
                        <h3>Create account</h3>
                        <div class="auth-form-row">
                            <label class="visually-hidden" for="register-email">Email</label>
                            <input type="email" name="email" id="register-email" placeholder="Email" required autocomplete="email">
                        </div>
                        <div class="auth-form-row">
                            <label class="visually-hidden" for="register-password">Password</label>
                            <input type="password" name="password" id="register-password" placeholder="Password (min 8 chars)" required autocomplete="new-password" minlength="8">
                        </div>
                        <p class="auth-error" aria-live="polite"></p>
                        <button type="submit" class="auth-submit-btn">Create account</button>
                        <p class="auth-switch">Already have an account? <button type="button" class="auth-switch-btn" data-show="login">Log in</button></p>
                    </form>
<?php endif; ?>
                </div>
            </div>

            <!-- Theme toggle button: switches between light (sun) and dark (moon) mode -->
            <button class="theme-toggle" type="button" aria-pressed="false" aria-label="Switch to dark mode" title="Switch to dark mode">
                <svg class="theme-toggle-icon theme-toggle-icon--moon" viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M21 12.79A9 9 0 0 1 11.21 3 7 7 0 1 0 21 12.79z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <svg class="theme-toggle-icon theme-toggle-icon--sun" viewBox="0 0 24 24" aria-hidden="true">
                    <circle cx="12" cy="12" r="5" fill="none" stroke="currentColor" stroke-width="2"/>
                    <line x1="12" y1="1" x2="12" y2="3" stroke="currentColor" stroke-width="2"/>
                    <line x1="12" y1="21" x2="12" y2="23" stroke="currentColor" stroke-width="2"/>
                    <line x1="4.22" y1="4.22" x2="5.64" y2="5.64" stroke="currentColor" stroke-width="2"/>
                    <line x1="18.36" y1="18.36" x2="19.78" y2="19.78" stroke="currentColor" stroke-width="2"/>
                    <line x1="1" y1="12" x2="3" y2="12" stroke="currentColor" stroke-width="2"/>
                    <line x1="21" y1="12" x2="23" y2="12" stroke="currentColor" stroke-width="2"/>
                    <line x1="4.22" y1="19.78" x2="5.64" y2="18.36" stroke="currentColor" stroke-width="2"/>
                    <line x1="18.36" y1="5.64" x2="19.78" y2="4.22" stroke="currentColor" stroke-width="2"/>
                </svg>
                <span class="visually-hidden">Toggle site theme</span>
            </button>

            <!-- Hamburger button: opens the mobile menu panel on small screens -->
            <button class="hamburger-btn" type="button" aria-label="Toggle menu" aria-expanded="false">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
    </div>
</header>
