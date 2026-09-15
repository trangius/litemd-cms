// Public navigation: mobile views, focus trap, themes, tree toggles, and dropdowns.
(function() {
    'use strict';

    // State Management

    // Centralised mutable state for navigation behaviour
    const state = {
        mobileMenuOpen: false,
        currentView: 'main',
        defaultView: 'main',
        focusableElements: [],
        lastFocusedElement: null
    };

    // DOM Elements

    // Cache navigation elements and discover sidebar views by data-menu-view.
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

    // Open the mobile panel, update ARIA state, and trap focus.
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

    // Close the panel, restore focus and ARIA state, then reset the view after animation.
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

    // Toggle the mobile menu between open and closed states.
    function toggleMobileMenu() {
        if (state.mobileMenuOpen) {
            closeMobileMenu();
        } else {
            openMobileMenu();
        }
    }

    // Switch between main and sidebar views using aria-hidden.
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

    // Refresh focus targets, excluding aria-hidden containers.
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

    // Wrap Tab focus between the panel's first and last targets.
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

    // Focus the first target and attach one keydown listener.
    function trapFocus() {
        if (!state.mobileMenuOpen || state.focusableElements.length === 0) return;

        // Focus first element
        state.focusableElements[0].focus();

        // Add listener only once — remove previous first to avoid stacking
        document.removeEventListener('keydown', handleFocusTrap);
        document.addEventListener('keydown', handleFocusTrap);
    }

    // Read the storage prefix from metadata; default to litemd.
    const STORAGE_PREFIX = (document.querySelector('meta[name="storage-prefix"]') || {}).content || 'litemd';
    const THEME_STORAGE_KEY = STORAGE_PREFIX + '-theme';

    // Read the theme cookie and return "light", "dark", or null.
    function readThemeCookie() {
        const match = document.cookie.match(new RegExp('(?:^|;\\s*)' + THEME_STORAGE_KEY + '=(light|dark)(?:;|$)'));
        return match ? match[1] : null;
    }

    // Persist the theme in a one-year cookie for server-side rendering.
    function writeThemeCookie(theme) {
        const maxAge = 60 * 60 * 24 * 365; // 1 year
        document.cookie = `${THEME_STORAGE_KEY}=${theme}; path=/; max-age=${maxAge}`;
    }

    // Read the theme from localStorage, falling back to the cookie.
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

    // Save the theme in localStorage and a cookie.
    function persistTheme(theme) {
        try {
            localStorage.setItem(THEME_STORAGE_KEY, theme);
        } catch (error) {
            // Ignore storage errors (e.g., private browsing)
        }

        writeThemeCookie(theme);
    }

    // Toggle theme-dark and update theme-button labels.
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

    // Prefer the stored theme, then the OS color scheme.
    function getPreferredTheme() {
        const stored = getStoredTheme();
        if (stored) {
            return stored;
        }
        return themeMediaQuery.matches ? 'dark' : 'light';
    }

    // Apply the preferred theme and listen for toggle clicks and OS changes.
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

    // Bind tree toggles in the mobile panel and desktop sidebar.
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

    // Toggle a tree item's expanded/collapsed state via its toggle button.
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

    // Toggle desktop dropdowns; close them on outside click or Escape.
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

    // Bind menu controls, sidebar triggers, keyboard handling, resize, and touch scrolling.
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

        // Open the sidebar view when already in its section; otherwise follow its URL.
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

    // Expand ancestors of the active page.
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

    // Initialize theme, menu events, tree toggles, dropdowns, ARIA state, and the active
    // view.
    function init() {
        initTheme();
        initEventListeners();
        initTreeNavigation();
        initDesktopDropdowns();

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
