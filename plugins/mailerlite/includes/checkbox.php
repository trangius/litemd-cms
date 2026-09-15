<?php
// Auth-dropdown newsletter checkbox. The slot supplies isSubscribed and currentUser.
?>
                        <label class="auth-newsletter-label">
                            <input type="checkbox" class="auth-newsletter-checkbox" data-user-id="<?= (int) $currentUser['id'] ?>"<?= $isSubscribed ? ' checked' : '' ?>>
                            Subscribe to newsletter
                        </label>
                        <p class="auth-newsletter-error" hidden></p>
