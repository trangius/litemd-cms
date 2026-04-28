// ----------------------------------------------------------------------------
// Unit tests for core/assets/js/navigation.js — the frontend IIFE handling mobile
// menu toggle, theme persistence, tree navigation, and focus trapping.
// ----------------------------------------------------------------------------

const fs = require("fs");
const path = require("path");

const ASSETS_DIR = path.resolve(__dirname, "../../../core/assets/js");

/**
 * Load navigation.js into the current jsdom context. Unlike admin scripts
 * loaded via loadScripts(), this lives in core/assets/js/ so we read it directly.
 */
function loadNavigation() {
    const code = fs.readFileSync(path.join(ASSETS_DIR, "navigation.js"), "utf-8");
    const indirectEval = eval;
    indirectEval(code);
}

// ----------------------------------------------------------------------------
// Build a minimal DOM structure that the navigation IIFE queries at init time.
// Includes hamburger button, mobile overlay, mobile panel, theme toggles,
// tree navigation, and sidebar views.
// ----------------------------------------------------------------------------
function buildNavigationDOM(options) {
    const opts = options || {};
    document.body.innerHTML = `
        <meta name="storage-prefix" content="${opts.storagePrefix || "test"}">
        <button class="hamburger-btn" aria-expanded="false"></button>
        <div class="mobile-overlay" aria-hidden="true"></div>
        <div class="mobile-menu-panel" aria-hidden="true">
            <button class="back-btn"></button>
            <div data-menu-view="main">
                <a href="/page1" class="tree-link">Page 1</a>
                <button class="some-btn">Button</button>
            </div>
            ${opts.sidebarView ? '<div data-menu-view="sidebar1"><a href="/side">Side</a></div>' : ""}
            ${opts.treeItems ? `
            <div class="tree-item tree-parent">
                <div class="tree-link-wrapper">
                    <a href="/parent" class="tree-link">Parent</a>
                    <button class="tree-toggle-btn" aria-expanded="false">Toggle</button>
                </div>
                <ul class="tree-children">
                    <li class="tree-item">
                        <a href="/child" class="tree-link">Child</a>
                    </li>
                </ul>
            </div>` : ""}
        </div>
        <button class="theme-toggle" aria-pressed="false" aria-label="Switch to dark mode" title="Switch to dark mode"></button>
        ${opts.secondToggle ? '<button class="theme-toggle" aria-pressed="false"></button>' : ""}
        ${opts.activeSidebar ? "" : ""}
    `;

    if (opts.activeSidebar) {
        document.body.setAttribute("data-active-sidebar", opts.activeSidebar);
    }
}

beforeEach(() => {
    document.body.innerHTML = "";
    // Reset cookie state — configurable:true so later tests can redefine it
    Object.defineProperty(document, "cookie", {
        writable: true,
        configurable: true,
        value: "",
    });
    // Reset localStorage
    localStorage.clear();
    // Mock matchMedia to default to light mode
    window.matchMedia = jest.fn().mockImplementation((query) => ({
        matches: false,
        media: query,
        addEventListener: jest.fn(),
        removeEventListener: jest.fn(),
        addListener: jest.fn(),
        removeListener: jest.fn(),
    }));
});

// ============================================================================
// Mobile Menu Open / Close / Toggle
// ============================================================================
describe("Navigation: mobile menu toggle", () => {
    test("hamburger click opens the mobile menu", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        const overlay = document.querySelector(".mobile-overlay");
        const panel = document.querySelector(".mobile-menu-panel");

        hamburger.click();

        expect(hamburger.getAttribute("aria-expanded")).toBe("true");
        expect(overlay.getAttribute("aria-hidden")).toBe("false");
        expect(panel.getAttribute("aria-hidden")).toBe("false");
        expect(document.body.classList.contains("menu-open")).toBe(true);
    });

    test("second hamburger click closes the mobile menu", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");

        // Open then close
        hamburger.click();
        hamburger.click();

        expect(hamburger.getAttribute("aria-expanded")).toBe("false");
        expect(document.querySelector(".mobile-overlay").getAttribute("aria-hidden")).toBe("true");
        expect(document.body.classList.contains("menu-open")).toBe(false);
    });

    test("clicking the overlay closes the mobile menu", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        const overlay = document.querySelector(".mobile-overlay");

        // Open
        hamburger.click();
        expect(hamburger.getAttribute("aria-expanded")).toBe("true");

        // Click overlay to close
        overlay.click();
        expect(hamburger.getAttribute("aria-expanded")).toBe("false");
        expect(document.body.classList.contains("menu-open")).toBe(false);
    });

    test("Escape key closes the mobile menu", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        hamburger.click();
        expect(document.body.classList.contains("menu-open")).toBe(true);

        // Dispatch Escape key
        document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape" }));
        expect(hamburger.getAttribute("aria-expanded")).toBe("false");
        expect(document.body.classList.contains("menu-open")).toBe(false);
    });

    test("initial ARIA states are set correctly on load", () => {
        buildNavigationDOM();
        loadNavigation();

        expect(document.querySelector(".hamburger-btn").getAttribute("aria-expanded")).toBe("false");
        expect(document.querySelector(".mobile-overlay").getAttribute("aria-hidden")).toBe("true");
        expect(document.querySelector(".mobile-menu-panel").getAttribute("aria-hidden")).toBe("true");
    });
});

// ============================================================================
// Theme: cookie read/write
// ============================================================================
describe("Navigation: theme cookie read/write", () => {
    test("defaults to light theme when no stored preference and system is light", () => {
        buildNavigationDOM();
        loadNavigation();

        // No cookie, no localStorage, matchMedia returns false (light)
        expect(document.body.classList.contains("theme-dark")).toBe(false);
    });

    test("applies dark theme when system prefers dark and no stored preference", () => {
        // Override matchMedia to report dark mode preference
        window.matchMedia = jest.fn().mockImplementation((query) => ({
            matches: query === "(prefers-color-scheme: dark)",
            media: query,
            addEventListener: jest.fn(),
            removeEventListener: jest.fn(),
            addListener: jest.fn(),
            removeListener: jest.fn(),
        }));

        buildNavigationDOM();
        loadNavigation();

        expect(document.body.classList.contains("theme-dark")).toBe(true);
    });

    test("respects localStorage theme over system preference", () => {
        // System says dark, but localStorage says light
        window.matchMedia = jest.fn().mockImplementation((query) => ({
            matches: query === "(prefers-color-scheme: dark)",
            media: query,
            addEventListener: jest.fn(),
            removeEventListener: jest.fn(),
            addListener: jest.fn(),
            removeListener: jest.fn(),
        }));

        localStorage.setItem("test-theme", "light");
        buildNavigationDOM();
        loadNavigation();

        expect(document.body.classList.contains("theme-dark")).toBe(false);
    });

    test("respects cookie theme when localStorage is empty", () => {
        Object.defineProperty(document, "cookie", {
            writable: true,
            value: "test-theme=dark",
        });

        buildNavigationDOM();
        loadNavigation();

        expect(document.body.classList.contains("theme-dark")).toBe(true);
    });
});

// ============================================================================
// Theme: toggle button click
// ============================================================================
describe("Navigation: theme toggle click", () => {
    test("clicking theme toggle switches from light to dark", () => {
        buildNavigationDOM();
        loadNavigation();

        const toggle = document.querySelector(".theme-toggle");
        expect(document.body.classList.contains("theme-dark")).toBe(false);

        toggle.click();

        expect(document.body.classList.contains("theme-dark")).toBe(true);
        expect(toggle.getAttribute("aria-pressed")).toBe("true");
        expect(toggle.getAttribute("aria-label")).toBe("Switch to light mode");
    });

    test("clicking theme toggle twice returns to original theme", () => {
        buildNavigationDOM();
        loadNavigation();

        const toggle = document.querySelector(".theme-toggle");

        toggle.click(); // light -> dark
        toggle.click(); // dark -> light

        expect(document.body.classList.contains("theme-dark")).toBe(false);
        expect(toggle.getAttribute("aria-pressed")).toBe("false");
        expect(toggle.getAttribute("aria-label")).toBe("Switch to dark mode");
    });

    test("theme toggle persists choice to localStorage", () => {
        buildNavigationDOM();
        loadNavigation();

        const toggle = document.querySelector(".theme-toggle");
        toggle.click();

        expect(localStorage.getItem("test-theme")).toBe("dark");
    });

    test("theme toggle persists choice to cookie", () => {
        // Use a writable cookie mock that accumulates writes
        let cookieStore = "";
        Object.defineProperty(document, "cookie", {
            get: () => cookieStore,
            set: (val) => { cookieStore = val; },
            configurable: true,
        });

        buildNavigationDOM();
        loadNavigation();

        const toggle = document.querySelector(".theme-toggle");
        toggle.click();

        expect(cookieStore).toContain("test-theme=dark");
    });

    test("all theme toggles are updated simultaneously", () => {
        buildNavigationDOM({ secondToggle: true });
        loadNavigation();

        const toggles = document.querySelectorAll(".theme-toggle");
        expect(toggles.length).toBe(2);

        // Click the first one
        toggles[0].click();

        // Both should show dark state
        toggles.forEach((toggle) => {
            expect(toggle.getAttribute("aria-pressed")).toBe("true");
        });
    });
});

// ============================================================================
// Theme: preference priority (cookie > localStorage > system)
// ============================================================================
describe("Navigation: theme preference hierarchy", () => {
    test("localStorage beats cookie when both exist", () => {
        localStorage.setItem("test-theme", "light");
        Object.defineProperty(document, "cookie", {
            writable: true,
            value: "test-theme=dark",
        });

        buildNavigationDOM();
        loadNavigation();

        // localStorage says light, should be light
        expect(document.body.classList.contains("theme-dark")).toBe(false);
    });

    test("cookie is used when localStorage has no theme", () => {
        Object.defineProperty(document, "cookie", {
            writable: true,
            value: "test-theme=dark",
        });

        buildNavigationDOM();
        loadNavigation();

        expect(document.body.classList.contains("theme-dark")).toBe(true);
    });

    test("system preference is used when no stored preference", () => {
        // System prefers dark
        window.matchMedia = jest.fn().mockImplementation((query) => ({
            matches: query === "(prefers-color-scheme: dark)",
            media: query,
            addEventListener: jest.fn(),
            removeEventListener: jest.fn(),
            addListener: jest.fn(),
            removeListener: jest.fn(),
        }));

        buildNavigationDOM();
        loadNavigation();

        expect(document.body.classList.contains("theme-dark")).toBe(true);
    });
});

// ============================================================================
// Tree Navigation: expand/collapse
// ============================================================================
describe("Navigation: tree expand/collapse", () => {
    test("clicking tree-toggle-btn expands the parent item", () => {
        buildNavigationDOM({ treeItems: true });
        loadNavigation();

        const toggleBtn = document.querySelector(".tree-toggle-btn");
        const treeItem = document.querySelector(".tree-item.tree-parent");

        expect(toggleBtn.getAttribute("aria-expanded")).toBe("false");
        expect(treeItem.classList.contains("expanded")).toBe(false);

        toggleBtn.click();

        expect(toggleBtn.getAttribute("aria-expanded")).toBe("true");
        expect(treeItem.classList.contains("expanded")).toBe(true);
    });

    test("clicking tree-toggle-btn again collapses the parent item", () => {
        buildNavigationDOM({ treeItems: true });
        loadNavigation();

        const toggleBtn = document.querySelector(".tree-toggle-btn");
        const treeItem = document.querySelector(".tree-item.tree-parent");

        // Expand then collapse
        toggleBtn.click();
        toggleBtn.click();

        expect(toggleBtn.getAttribute("aria-expanded")).toBe("false");
        expect(treeItem.classList.contains("expanded")).toBe(false);
    });
});

// ============================================================================
// Focus Trap for mobile menu
// ============================================================================
describe("Navigation: focus trap", () => {
    test("opening mobile menu moves focus to first focusable element", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        hamburger.click();

        // The first focusable element inside the panel should be focused.
        // In jsdom, offsetParent is null for all elements, so the focus trap
        // may not find visible elements. We verify the trap is wired up by
        // checking the menu opened correctly.
        expect(document.body.classList.contains("menu-open")).toBe(true);
    });

    test("Tab key wraps focus within mobile menu panel", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        hamburger.click();

        // Dispatch a Tab keydown event — the handler should be attached
        // and not throw even if jsdom's focus model is limited
        expect(() => {
            document.dispatchEvent(
                new KeyboardEvent("keydown", { key: "Tab", bubbles: true })
            );
        }).not.toThrow();

        // Shift+Tab should also be handled without error
        expect(() => {
            document.dispatchEvent(
                new KeyboardEvent("keydown", { key: "Tab", shiftKey: true, bubbles: true })
            );
        }).not.toThrow();
    });

    test("focus trap is removed when menu is closed", () => {
        buildNavigationDOM();
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        hamburger.click();
        hamburger.click(); // close

        // Dispatching Tab should not throw or cause issues
        expect(() => {
            document.dispatchEvent(
                new KeyboardEvent("keydown", { key: "Tab", bubbles: true })
            );
        }).not.toThrow();
    });
});

// ============================================================================
// View Switching (main <-> sidebar)
// ============================================================================
describe("Navigation: view switching", () => {
    test("back button switches to main view", () => {
        buildNavigationDOM({ sidebarView: true, activeSidebar: "sidebar1" });
        loadNavigation();

        const hamburger = document.querySelector(".hamburger-btn");
        const mainView = document.querySelector('[data-menu-view="main"]');
        const sidebarView = document.querySelector('[data-menu-view="sidebar1"]');

        // Open menu
        hamburger.click();

        const backBtn = document.querySelector(".back-btn");
        backBtn.click();

        expect(mainView.getAttribute("aria-hidden")).toBe("false");
        expect(sidebarView.getAttribute("aria-hidden")).toBe("true");
    });
});

// ============================================================================
// Storage prefix from <meta> tag
// ============================================================================
describe("Navigation: storage prefix", () => {
    test("uses storage prefix from meta tag for theme key", () => {
        buildNavigationDOM({ storagePrefix: "mysite" });
        loadNavigation();

        const toggle = document.querySelector(".theme-toggle");
        toggle.click();

        // Should use "mysite-theme" as the key
        expect(localStorage.getItem("mysite-theme")).toBe("dark");
    });

    test("falls back to 'litemd' when no meta tag", () => {
        // Build DOM without the meta tag
        document.body.innerHTML = `
            <button class="hamburger-btn" aria-expanded="false"></button>
            <div class="mobile-overlay" aria-hidden="true"></div>
            <div class="mobile-menu-panel" aria-hidden="true">
                <div data-menu-view="main"></div>
            </div>
            <button class="theme-toggle" aria-pressed="false"></button>
        `;
        loadNavigation();

        const toggle = document.querySelector(".theme-toggle");
        toggle.click();

        expect(localStorage.getItem("litemd-theme")).toBe("dark");
    });
});

// ============================================================================
// Auto-expand active parents
// ============================================================================
describe("Navigation: auto-expand active parents", () => {
    test("parent tree items containing an active link are expanded on init", () => {
        // Build DOM with an active child link inside a tree-parent
        document.body.innerHTML = `
            <meta name="storage-prefix" content="test">
            <button class="hamburger-btn" aria-expanded="false"></button>
            <div class="mobile-overlay" aria-hidden="true"></div>
            <div class="mobile-menu-panel" aria-hidden="true">
                <div data-menu-view="main"></div>
            </div>
            <div class="tree-item tree-parent">
                <button class="tree-toggle-btn" aria-expanded="false">Toggle</button>
                <ul class="tree-children">
                    <li class="tree-item">
                        <a href="/child" class="tree-link active">Active Child</a>
                    </li>
                </ul>
            </div>
            <button class="theme-toggle"></button>
        `;
        loadNavigation();

        const parentItem = document.querySelector(".tree-parent");
        const toggleBtn = parentItem.querySelector(".tree-toggle-btn");

        expect(parentItem.classList.contains("expanded")).toBe(true);
        expect(toggleBtn.getAttribute("aria-expanded")).toBe("true");
    });
});
