// Navigation IIFE — handles mobile menu toggling, view switching, focus
// trapping, theme persistence, tree expand/collapse, and desktop dropdowns.
(function() {
    'use strict';

    // ===================================
    // State Management
    // ===================================

    // Centralised mutable state for navigation behaviour
    const state = {
        mobileMenuOpen: false,
        currentView: 'main',
        defaultView: 'main',
        focusableElements: [],
        lastFocusedElement: null
    };

    // ===================================
    // DOM Elements
    // ===================================

    // Cached references to frequently-accessed DOM elements. Sidebar views
    // are discovered dynamically from [data-menu-view] attributes.
    const elements = {
        hamburgerBtn: document.querySelector('.hamburger-btn'),
        mobileOverlay: document.querySelector('.mobile-overlay'),
        mobilePanel: document.querySelector('.mobile-menu-panel'),
        backBtn: document.querySelector('.back-btn'),
        mainMenuContent: document.querySelector('[data-menu-view="main"]'),
        sidebarViews: {},
        sidebarTriggers: Array.from(document.querySelectorAll('.sidebar-trigger')),
        themeToggles: Array.from(document.querySelectorAll('.theme-toggle')),
        body: document.body
    };

    // Build a map of sidebar menu views keyed by their data-menu-view value
    document.querySelectorAll('[data-menu-view]').forEach(function(el) {
        var key = el.getAttribute('data-menu-view');
        if (key !== 'main') {
            elements.sidebarViews[key] = el;
        }
    });

    // ===================================
    // Mobile Menu Toggle
    // ===================================
    // ----------------------------------------------------------------------------
    // Open the mobile menu panel: update ARIA states, add the body class, and
    // trap keyboard focus inside the panel.
    // ----------------------------------------------------------------------------
    function openMobileMenu() {
        state.mobileMenuOpen = true;
        state.lastFocusedElement = document.activeElement;

        elements.hamburgerBtn.setAttribute('aria-expanded', 'true');
        elements.mobileOverlay.setAttribute('aria-hidden', 'false');
        elements.mobilePanel.setAttribute('aria-hidden', 'false');
        elements.body.classList.add('menu-open');

        updateFocusableElements();
        trapFocus();
    }

    // ----------------------------------------------------------------------------
    // Close the mobile menu panel: restore ARIA states, remove the body class,
    // return focus to the element that opened the menu, and reset the view
    // after the close animation.
    // ----------------------------------------------------------------------------
    function closeMobileMenu() {
        state.mobileMenuOpen = false;

        elements.hamburgerBtn.setAttribute('aria-expanded', 'false');
        elements.mobileOverlay.setAttribute('aria-hidden', 'true');
        elements.mobilePanel.setAttribute('aria-hidden', 'true');
        elements.body.classList.remove('menu-open');

        // Return focus to hamburger button
        if (state.lastFocusedElement) {
            state.lastFocusedElement.focus();
        }

        // Reset to the proper default view when closing
        setTimeout(() => {
            if (!state.mobileMenuOpen) {
                switchView(state.defaultView);
            }
        }, 300);
    }

    // ----------------------------------------------------------------------------
    // Toggle the mobile menu between open and closed states.
    // ----------------------------------------------------------------------------
    function toggleMobileMenu() {
        if (state.mobileMenuOpen) {
            closeMobileMenu();
        } else {
            openMobileMenu();
        }
    }

    // ===================================
    // View Switching (Main Menu ↔ Sidebar Views)
    // ===================================
    // ----------------------------------------------------------------------------
    // Switch the mobile panel between the "main" navigation view and any
    // sidebar view by toggling ARIA hidden attributes.
    // ----------------------------------------------------------------------------
    function switchView(view) {
        state.currentView = view;

        // Hide all views first
        if (elements.mainMenuContent) {
            elements.mainMenuContent.setAttribute('aria-hidden', view !== 'main' ? 'true' : 'false');
        }
        Object.keys(elements.sidebarViews).forEach(function(key) {
            elements.sidebarViews[key].setAttribute('aria-hidden', key === view ? 'false' : 'true');
        });

        if (elements.mobilePanel) {
            elements.mobilePanel.setAttribute('data-active-view', view);
        }

        updateFocusableElements();
    }

    // ===================================
    // Focus Management
    // ===================================
    // ----------------------------------------------------------------------------
    // Refresh the list of focusable elements within the mobile panel,
    // filtering out elements hidden by aria-hidden containers.
    // ----------------------------------------------------------------------------
    function updateFocusableElements() {
        const focusableSelectors = 'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])';
        state.focusableElements = Array.from(
            elements.mobilePanel.querySelectorAll(focusableSelectors)
        ).filter(el => {
            // Only include elements that are visible
            const isHidden = el.closest('[aria-hidden="true"]');
            return !isHidden && el.offsetParent !== null;
        });
    }

    // ----------------------------------------------------------------------------
    // Keydown handler that wraps Tab focus around the first and last focusable
    // elements inside the mobile panel (focus trap).
    // ----------------------------------------------------------------------------
    function handleFocusTrap(e) {
        if (!state.mobileMenuOpen) {
            document.removeEventListener('keydown', handleFocusTrap);
            return;
        }

        if (e.key !== 'Tab') {
            return;
        }

        const firstFocusable = state.focusableElements[0];
        const lastFocusable = state.focusableElements[state.focusableElements.length - 1];

        if (e.shiftKey) {
            if (document.activeElement === firstFocusable) {
                e.preventDefault();
                lastFocusable.focus();
            }
        } else {
            if (document.activeElement === lastFocusable) {
                e.preventDefault();
                firstFocusable.focus();
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Activate the focus trap: move focus to the first focusable element and
    // attach the keydown listener (removing any previous one to avoid stacking).
    // ----------------------------------------------------------------------------
    function trapFocus() {
        if (!state.mobileMenuOpen || state.focusableElements.length === 0) return;

        // Focus first element
        state.focusableElements[0].focus();

        // Add listener only once — remove previous first to avoid stacking
        document.removeEventListener('keydown', handleFocusTrap);
        document.addEventListener('keydown', handleFocusTrap);
    }

    // ===================================
    // Theme Toggle
    // ===================================
    // Read storage prefix from <meta> tag, fall back to 'litemd'
    const STORAGE_PREFIX = (document.querySelector('meta[name="storage-prefix"]') || {}).content || 'litemd';
    const THEME_STORAGE_KEY = STORAGE_PREFIX + '-theme';

    // ----------------------------------------------------------------------------
    // Read the theme cookie and return "light", "dark", or null.
    // ----------------------------------------------------------------------------
    function readThemeCookie() {
        const match = document.cookie.match(new RegExp('(?:^|;\\s*)' + THEME_STORAGE_KEY + '=(light|dark)(?:;|$)'));
        return match ? match[1] : null;
    }

    // ----------------------------------------------------------------------------
    // Write the chosen theme into a cookie that lasts one year, so the server
    // can apply it on first paint.
    // ----------------------------------------------------------------------------
    function writeThemeCookie(theme) {
        const maxAge = 60 * 60 * 24 * 365; // 1 year
        document.cookie = `${THEME_STORAGE_KEY}=${theme}; path=/; max-age=${maxAge}`;
    }

    // ----------------------------------------------------------------------------
    // Retrieve the persisted theme preference from localStorage first, falling
    // back to the cookie. Returns "light", "dark", or null.
    // ----------------------------------------------------------------------------
    function getStoredTheme() {
        try {
            const stored = localStorage.getItem(THEME_STORAGE_KEY);
            if (stored === 'light' || stored === 'dark') {
                return stored;
            }
        } catch (error) {
            // ignore and fall back to cookie
        }

        const cookieTheme = readThemeCookie();
        if (cookieTheme === 'light' || cookieTheme === 'dark') {
            return cookieTheme;
        }

        return null;
    }

    // ----------------------------------------------------------------------------
    // Save the theme to both localStorage and a cookie for cross-request
    // persistence.
    // ----------------------------------------------------------------------------
    function persistTheme(theme) {
        try {
            localStorage.setItem(THEME_STORAGE_KEY, theme);
        } catch (error) {
            // Ignore storage errors (e.g., private browsing)
        }

        writeThemeCookie(theme);
    }

    // ----------------------------------------------------------------------------
    // Apply the given theme by toggling the "theme-dark" body class and
    // updating all theme-toggle button ARIA labels.
    // ----------------------------------------------------------------------------
    function applyTheme(theme) {
        const isDark = theme === 'dark';
        elements.body.classList.toggle('theme-dark', isDark);

        elements.themeToggles.forEach(toggle => {
            toggle.setAttribute('aria-pressed', String(isDark));
            const label = isDark ? 'Switch to light mode' : 'Switch to dark mode';
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
        });
    }

    const themeMediaQuery = window.matchMedia('(prefers-color-scheme: dark)');

    // ----------------------------------------------------------------------------
    // Determine the theme to use: stored preference wins, otherwise fall back
    // to the OS-level prefers-color-scheme media query.
    // ----------------------------------------------------------------------------
    function getPreferredTheme() {
        const stored = getStoredTheme();
        if (stored) {
            return stored;
        }
        return themeMediaQuery.matches ? 'dark' : 'light';
    }

    // ----------------------------------------------------------------------------
    // Initialise the theme system: apply the preferred theme, wire up toggle
    // click handlers, and listen for OS-level colour-scheme changes.
    // ----------------------------------------------------------------------------
    function initTheme() {
        applyTheme(getPreferredTheme());

        elements.themeToggles.forEach(toggle => {
            toggle.addEventListener('click', function() {
                const isDark = elements.body.classList.contains('theme-dark');
                const nextTheme = isDark ? 'light' : 'dark';
                persistTheme(nextTheme);
                applyTheme(nextTheme);
            });
        });

        const handleMediaChange = function(event) {
            if (!getStoredTheme()) {
                applyTheme(event.matches ? 'dark' : 'light');
            }
        };

        if (typeof themeMediaQuery.addEventListener === 'function') {
            themeMediaQuery.addEventListener('change', handleMediaChange);
        } else if (typeof themeMediaQuery.addListener === 'function') {
            themeMediaQuery.addListener(handleMediaChange);
        }
    }

    // ===================================
    // Tree Navigation (Expand/Collapse)
    // ===================================
    // ----------------------------------------------------------------------------
    // Set up expand/collapse behaviour for tree navigation toggles in both the
    // mobile panel and the desktop sidebar.
    // ----------------------------------------------------------------------------
    function initTreeNavigation() {
        // Handle tree toggles in both mobile panel and desktop sidebar
        const allTreeToggles = document.querySelectorAll('.tree-toggle, .tree-toggle-btn');

        allTreeToggles.forEach(toggle => {
            toggle.addEventListener('click', function(e) {
                e.preventDefault();
                toggleTreeItem(this);
            });
        });

        // In the mobile panel, clicking a parent item's link text expands
        // the submenu AND navigates to the page
        if (elements.mobilePanel) {
            const mobileParentLinks = elements.mobilePanel.querySelectorAll('.tree-parent > .tree-link-wrapper > .tree-link');
            mobileParentLinks.forEach(link => {
                link.addEventListener('click', function() {
                    // Expand the submenu — the default link navigation still fires
                    const toggleBtn = this.closest('.tree-link-wrapper').querySelector('.tree-toggle-btn');
                    if (toggleBtn && toggleBtn.getAttribute('aria-expanded') !== 'true') {
                        toggleTreeItem(toggleBtn);
                    }
                });
            });
        }
    }

    // ----------------------------------------------------------------------------
    // Toggle a tree item's expanded/collapsed state via its toggle button.
    // ----------------------------------------------------------------------------
    function toggleTreeItem(toggleBtn) {
        const treeItem = toggleBtn.closest('.tree-item');
        const isExpanded = toggleBtn.getAttribute('aria-expanded') === 'true';

        if (isExpanded) {
            toggleBtn.setAttribute('aria-expanded', 'false');
            treeItem.classList.remove('expanded');
        } else {
            toggleBtn.setAttribute('aria-expanded', 'true');
            treeItem.classList.add('expanded');
        }

        // Update focusable elements if in mobile menu
        if (state.mobileMenuOpen) {
            updateFocusableElements();
        }
    }

    // ===================================
    // Desktop Dropdown Menus
    // ===================================
    // ----------------------------------------------------------------------------
    // Initialise desktop dropdown menus: toggle on click, close when clicking
    // outside, and close all on Escape.
    // ----------------------------------------------------------------------------
    function initDesktopDropdowns() {
        const dropdownToggles = document.querySelectorAll('.main-nav .dropdown-toggle');

        dropdownToggles.forEach(toggle => {
            toggle.addEventListener('click', function(e) {
                e.preventDefault();
                const isExpanded = this.getAttribute('aria-expanded') === 'true';

                // Close all other dropdowns
                dropdownToggles.forEach(other => {
                    if (other !== this) {
                        other.setAttribute('aria-expanded', 'false');
                    }
                });

                // Toggle current dropdown
                this.setAttribute('aria-expanded', !isExpanded);
            });
        });

        // Close dropdowns when clicking outside (single listener, not per-toggle)
        document.addEventListener('click', function(e) {
            dropdownToggles.forEach(toggle => {
                const wrapper = toggle.closest('.has-dropdown');
                if (wrapper && !wrapper.contains(e.target)) {
                    toggle.setAttribute('aria-expanded', 'false');
                }
            });
        });

        // Close dropdowns on Escape
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                dropdownToggles.forEach(toggle => {
                    toggle.setAttribute('aria-expanded', 'false');
                });
            }
        });
    }

    // ===================================
    // Event Listeners
    // ===================================
    // ----------------------------------------------------------------------------
    // Bind global event listeners: hamburger button, overlay click, back
    // button, course triggers, Escape key, window resize, and touch-move
    // prevention while the menu is open.
    // ----------------------------------------------------------------------------
    function initEventListeners() {
        // Hamburger button
        if (elements.hamburgerBtn) {
            elements.hamburgerBtn.addEventListener('click', toggleMobileMenu);
        }

        // Overlay click
        if (elements.mobileOverlay) {
            elements.mobileOverlay.addEventListener('click', closeMobileMenu);
        }

        // Back button
        if (elements.backBtn) {
            elements.backBtn.addEventListener('click', function() {
                switchView('main');
            });
        }

        // Sidebar trigger buttons — each has a data-sidebar-key indicating which
        // sidebar view to slide in, and a data-sidebar-url for navigation fallback.
        // If the user is already on a page within this sidebar, show the submenu.
        // Otherwise, navigate to the sidebar's URL first.
        if (elements.sidebarTriggers.length > 0) {
            elements.sidebarTriggers.forEach(trigger => {
                trigger.addEventListener('click', function(e) {
                    const sidebarKey = this.getAttribute('data-sidebar-key');
                    const targetUrl = this.getAttribute('data-sidebar-url') || this.getAttribute('href') || '/';
                    const activeSidebar = elements.body.getAttribute('data-active-sidebar');
                    const isOnSidebarPage = activeSidebar === sidebarKey;

                    if (!isOnSidebarPage) {
                        e.preventDefault();
                        closeMobileMenu();
                        window.location.href = targetUrl;
                        return;
                    }

                    e.preventDefault();
                    switchView(sidebarKey);
                });
            });
        }

        // Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && state.mobileMenuOpen) {
                closeMobileMenu();
            }
        });

        // Handle window resize
        let resizeTimer;
        window.addEventListener('resize', function() {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function() {
                // Close mobile menu if window is resized to desktop
                if (window.innerWidth >= 1025 && state.mobileMenuOpen) {
                    closeMobileMenu();
                }
            }, 250);
        });

        // Prevent body scroll when menu is open (additional safeguard)
        document.addEventListener('touchmove', function(e) {
            if (state.mobileMenuOpen && !elements.mobilePanel.contains(e.target)) {
                e.preventDefault();
            }
        }, { passive: false });
    }

    // ===================================
    // Auto-expand Parent Menus
    // ===================================
    // ----------------------------------------------------------------------------
    // Automatically expand all parent tree items that contain an active
    // (current-page) link, so the user can see where they are in the tree.
    // ----------------------------------------------------------------------------
    function autoExpandActiveParents() {
        // Find all active links in tree navigation
        const activeLinks = document.querySelectorAll('.tree-link.active');

        activeLinks.forEach(activeLink => {
            // Traverse up to find all parent tree items
            let currentElement = activeLink.closest('.tree-item');

            while (currentElement) {
                // Check if this tree-item has a parent tree-item
                const parentTreeList = currentElement.parentElement;
                if (parentTreeList && parentTreeList.classList.contains('tree-children')) {
                    // Found a parent, expand it
                    const parentItem = parentTreeList.closest('.tree-item');
                    if (parentItem && parentItem.classList.contains('tree-parent')) {
                        parentItem.classList.add('expanded');

                        // Update aria-expanded on the toggle button
                        const toggleBtn = parentItem.querySelector('.tree-toggle, .tree-toggle-btn');
                        if (toggleBtn) {
                            toggleBtn.setAttribute('aria-expanded', 'true');
                        }
                    }
                }

                // Move up to the next parent
                currentElement = currentElement.parentElement?.closest('.tree-item');
            }
        });
    }

    // ===================================
    // Auth Dropdown
    // ===================================
    // ----------------------------------------------------------------------------
    // Initialise the user authentication dropdown: toggle on button click,
    // close on outside click or Escape, handle login/register form submissions,
    // logout, and form switching.
    // ----------------------------------------------------------------------------
    function initAuthDropdown() {
        const wrappers = document.querySelectorAll('.user-menu-wrapper');
        if (wrappers.length === 0) return;

        const authUrl = (document.querySelector('base') || {}).href || '';
        const apiBase = authUrl ? authUrl.replace(/\/$/, '') + '/auth' : 'auth';

        // Helper: POST a JSON body to the auth endpoint
        function authRequest(action, extra) {
            return fetch(apiBase, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(Object.assign({ action: action }, extra || {}))
            });
        }

        // Helper: position a fixed-position dropdown next to its trigger button.
        // If the dropdown uses position:fixed (e.g. console theme sidebar), place
        // it to the right of the button; otherwise leave CSS positioning alone.
        function positionDropdown(triggerBtn, dropdown) {
            var style = window.getComputedStyle(dropdown);
            if (style.position !== 'fixed') return;
            var rect = triggerBtn.getBoundingClientRect();
            dropdown.style.top = rect.top + 'px';
            dropdown.style.left = (rect.right + 8) + 'px';
        }

        // Helper: close every auth dropdown on the page
        function closeAll() {
            wrappers.forEach(function (w) {
                w.querySelector('.auth-dropdown').setAttribute('aria-hidden', 'true');
                w.querySelector('.user-btn').setAttribute('aria-expanded', 'false');
            });
        }

        // Bind per-wrapper handlers (themes may emit multiple copies of
        // the user menu — e.g. one in the core header for mobile, another
        // in the console sidebar for desktop)
        wrappers.forEach(function (wrapper) {
            var btn = wrapper.querySelector('.user-btn');
            var dd = wrapper.querySelector('.auth-dropdown');
            if (!btn || !dd) return;

            // Toggle dropdown visibility on button click
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                var isOpen = dd.getAttribute('aria-hidden') !== 'true';
                closeAll();
                if (!isOpen) {
                    dd.setAttribute('aria-hidden', 'false');
                    btn.setAttribute('aria-expanded', 'true');
                    positionDropdown(btn, dd);
                }
            });

            // Handle login and register form submissions
            dd.querySelectorAll('.auth-form').forEach(function (form) {
                form.addEventListener('submit', function (e) {
                    e.preventDefault();
                    var action = form.getAttribute('data-auth-form');
                    var email = form.querySelector('[name="email"]').value.trim();
                    var password = form.querySelector('[name="password"]').value;
                    var errorEl = form.querySelector('.auth-error');
                    var submitBtn = form.querySelector('.auth-submit-btn');

                    errorEl.textContent = '';
                    submitBtn.disabled = true;

                    authRequest(action, { email: email, password: password })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data.ok) {
                            window.location.reload();
                        } else {
                            errorEl.textContent = data.error || 'Something went wrong.';
                            submitBtn.disabled = false;
                        }
                    })
                    .catch(function () {
                        errorEl.textContent = 'Network error. Please try again.';
                        submitBtn.disabled = false;
                    });
                });
            });

            // Handle logout button
            var logoutBtn = dd.querySelector('.auth-logout-btn');
            if (logoutBtn) {
                logoutBtn.addEventListener('click', function () {
                    authRequest('logout')
                    .then(function () { window.location.reload(); })
                    .catch(function () { window.location.reload(); });
                });
            }

            // Handle remove account button
            var removeBtn = dd.querySelector('.auth-remove-btn');
            if (removeBtn) {
                removeBtn.addEventListener('click', function () {
                    if (!window.confirm('Are you sure you want to delete your account? This cannot be undone.')) return;
                    authRequest('delete-account')
                    .then(function () { window.location.reload(); })
                    .catch(function () { window.location.reload(); });
                });
            }

            // Handle newsletter checkbox toggle
            var newsletterBox = dd.querySelector('.auth-newsletter-checkbox');
            if (newsletterBox) {
                newsletterBox.addEventListener('change', function () {
                    authRequest('newsletter', { subscribe: newsletterBox.checked })
                    .then(function (r) {
                        if (!r.ok) newsletterBox.checked = !newsletterBox.checked;
                    })
                    .catch(function () {
                        newsletterBox.checked = !newsletterBox.checked;
                    });
                });
            }

            // Handle switching between login and register forms
            dd.querySelectorAll('.auth-switch-btn').forEach(function (switchBtn) {
                switchBtn.addEventListener('click', function () {
                    var target = switchBtn.getAttribute('data-show');
                    dd.querySelectorAll('.auth-form').forEach(function (f) {
                        var isTarget = f.getAttribute('data-auth-form') === target;
                        f.hidden = !isTarget;
                        if (isTarget) {
                            f.querySelector('.auth-error').textContent = '';
                        }
                    });
                });
            });
        });

        // Close all dropdowns when clicking outside any wrapper
        document.addEventListener('click', function (e) {
            var insideAny = false;
            wrappers.forEach(function (w) {
                if (w.contains(e.target)) insideAny = true;
            });
            if (!insideAny) closeAll();
        });

        // Close all dropdowns on Escape key
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeAll();
        });

        // Open the auth dropdown when any #login link is clicked (e.g. from
        // the members-only page). Opens the first visible dropdown.
        document.addEventListener('click', function (e) {
            var link = e.target.closest('a[href$="#login"]');
            if (!link) return;
            e.preventDefault();
            for (var i = 0; i < wrappers.length; i++) {
                var btn = wrappers[i].querySelector('.user-btn');
                if (btn && btn.offsetParent !== null) {
                    var dd = wrappers[i].querySelector('.auth-dropdown');
                    dd.setAttribute('aria-hidden', 'false');
                    btn.setAttribute('aria-expanded', 'true');
                    var firstInput = dd.querySelector('input');
                    if (firstInput) firstInput.focus();
                    break;
                }
            }
        });
    }

    // ===================================
    // Initialization
    // ===================================
    // ----------------------------------------------------------------------------
    // Main initialisation: set up theme, event listeners, tree toggles,
    // dropdowns, auth dropdown, initial ARIA states, default view, and
    // auto-expand active parents.
    // ----------------------------------------------------------------------------
    function init() {
        initTheme();
        initEventListeners();
        initTreeNavigation();
        initDesktopDropdowns();
        initAuthDropdown();

        // Set initial ARIA states
        if (elements.hamburgerBtn) {
            elements.hamburgerBtn.setAttribute('aria-expanded', 'false');
        }
        if (elements.mobileOverlay) {
            elements.mobileOverlay.setAttribute('aria-hidden', 'true');
        }
        if (elements.mobilePanel) {
            elements.mobilePanel.setAttribute('aria-hidden', 'true');
        }

        // Set initial view state — if a sidebar is active, show that view
        const activeSidebar = document.body.getAttribute('data-active-sidebar');
        state.defaultView = activeSidebar && elements.sidebarViews[activeSidebar] ? activeSidebar : 'main';
        switchView(state.defaultView);

        // Auto-expand parent menus containing active items
        autoExpandActiveParents();
    }

    // Run initialization when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();
