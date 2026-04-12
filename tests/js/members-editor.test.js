// ----------------------------------------------------------------------------
// Unit tests for admin/members-editor.js — the IIFE that loads and displays
// registered members in a sortable, searchable table with inline newsletter
// toggling and member deletion.
// ----------------------------------------------------------------------------

const { loadScripts, setupEditorConfig, createEl } = require("./setup");

// ----------------------------------------------------------------------------
// Build all DOM elements that the members-editor IIFE queries at init time:
// status bar, count span, table with sortable headers, tbody, and search input.
// ----------------------------------------------------------------------------
function createMembersEditorDOM() {
    createEl("div", "status-message");
    createEl("span", "members-count");

    const search = document.createElement("input");
    search.type = "text";
    search.id = "members-search";
    document.body.appendChild(search);

    // Build a table with sortable headers matching what the editor expects
    const table = document.createElement("table");
    table.id = "members-table";
    table.innerHTML = `
        <thead>
            <tr>
                <th class="sortable" data-sort="email">Email<span class="sort-arrow"></span></th>
                <th class="sortable" data-sort="newsletter">Newsletter<span class="sort-arrow"></span></th>
                <th class="sortable" data-sort="created_at">Created<span class="sort-arrow"></span></th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody id="members-body"></tbody>
    `;
    document.body.appendChild(table);
}

// ----------------------------------------------------------------------------
// Build a mock fetch that responds to members-list API calls with the given
// member data, and succeeds for all POST actions (newsletter toggle, delete).
// ----------------------------------------------------------------------------
function setupMembersFetch(members) {
    const memberList = members || [
        { id: 1, email: "alice@example.com", newsletter: 1, created_at: "2024-01-15T10:30:00" },
        { id: 2, email: "bob@example.com", newsletter: 0, created_at: "2024-02-20T14:00:00" },
        { id: 3, email: "charlie@example.com", newsletter: 1, created_at: "2024-03-10T09:15:00" },
    ];

    global.fetch = jest.fn().mockImplementation((url) => {
        if (url.includes("action=members-list")) {
            return Promise.resolve({
                ok: true, status: 200,
                json: () => Promise.resolve({ ok: true, members: memberList }),
            });
        }
        // Default: POST actions (member-newsletter, member-delete) succeed
        return Promise.resolve({
            ok: true, status: 200,
            json: () => Promise.resolve({ ok: true }),
        });
    });
}

// Helper: wait for the IIFE's init() to finish async API calls
function waitForInit() {
    return new Promise((resolve) => setTimeout(resolve, 50));
}

beforeEach(() => {
    document.body.innerHTML = "";
    delete window.EditorUtils;
    delete window.EDITOR_CONFIG;
    jest.restoreAllMocks();
});

// ============================================================================
// Member table rendering
// ============================================================================
describe("Members editor: table rendering", () => {
    test("renders all members in the table body", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const rows = document.querySelectorAll("#members-body tr");
        expect(rows.length).toBe(3);
    });

    test("displays member email in first column", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const firstRow = document.querySelector("#members-body tr");
        const emailCell = firstRow.querySelector("td");
        expect(emailCell.textContent).toContain("@example.com");
    });

    test("shows correct member count", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const countEl = document.getElementById("members-count");
        expect(countEl.textContent).toContain("3");
        expect(countEl.textContent).toContain("members");
    });

    test("shows singular 'member' for count of 1", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch([
            { id: 1, email: "only@example.com", newsletter: 0, created_at: "2024-01-01T00:00:00" },
        ]);
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const countEl = document.getElementById("members-count");
        expect(countEl.textContent).toBe("1 member");
    });

    test("shows empty state when no members exist", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch([]);
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const body = document.getElementById("members-body");
        expect(body.innerHTML).toContain("No members found");
    });

    test("newsletter checkbox reflects member's subscription status", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch([
            { id: 1, email: "subscribed@test.com", newsletter: 1, created_at: "2024-01-01" },
            { id: 2, email: "unsubscribed@test.com", newsletter: 0, created_at: "2024-01-01" },
        ]);
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const checkboxes = document.querySelectorAll("#members-body input[type='checkbox']");
        expect(checkboxes.length).toBe(2);
        expect(checkboxes[0].checked).toBe(true);
        expect(checkboxes[1].checked).toBe(false);
    });
});

// ============================================================================
// Member filtering/search
// ============================================================================
describe("Members editor: search/filter", () => {
    test("typing in search box filters members by email", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const searchInput = document.getElementById("members-search");

        // Type "alice" — should show only alice
        searchInput.value = "alice";
        searchInput.dispatchEvent(new Event("input"));

        const rows = document.querySelectorAll("#members-body tr");
        expect(rows.length).toBe(1);
        expect(rows[0].textContent).toContain("alice@example.com");
    });

    test("search is case-insensitive", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const searchInput = document.getElementById("members-search");
        searchInput.value = "BOB";
        searchInput.dispatchEvent(new Event("input"));

        const rows = document.querySelectorAll("#members-body tr");
        expect(rows.length).toBe(1);
        expect(rows[0].textContent).toContain("bob@example.com");
    });

    test("empty search shows all members", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const searchInput = document.getElementById("members-search");

        // Filter, then clear
        searchInput.value = "alice";
        searchInput.dispatchEvent(new Event("input"));
        searchInput.value = "";
        searchInput.dispatchEvent(new Event("input"));

        const rows = document.querySelectorAll("#members-body tr");
        expect(rows.length).toBe(3);
    });

    test("search with no matches shows empty state", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const searchInput = document.getElementById("members-search");
        searchInput.value = "nonexistent";
        searchInput.dispatchEvent(new Event("input"));

        const body = document.getElementById("members-body");
        expect(body.innerHTML).toContain("No members found");
    });

    test("filtered count shows 'X of Y members'", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        const searchInput = document.getElementById("members-search");
        searchInput.value = "alice";
        searchInput.dispatchEvent(new Event("input"));

        const countEl = document.getElementById("members-count");
        expect(countEl.textContent).toContain("1 of 3");
    });
});

// ============================================================================
// Sort logic
// ============================================================================
describe("Members editor: sorting", () => {
    test("clicking email header sorts by email ascending (default)", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Default sort is email ascending
        const rows = document.querySelectorAll("#members-body tr");
        const emails = Array.from(rows).map(r => r.querySelector("td").textContent.trim());
        expect(emails[0]).toBe("alice@example.com");
        expect(emails[1]).toBe("bob@example.com");
        expect(emails[2]).toBe("charlie@example.com");
    });

    test("clicking email header twice reverses sort to descending", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Click email header to toggle to desc
        const emailHeader = document.querySelector('th[data-sort="email"]');
        emailHeader.click();

        const rows = document.querySelectorAll("#members-body tr");
        const emails = Array.from(rows).map(r => r.querySelector("td").textContent.trim());
        expect(emails[0]).toBe("charlie@example.com");
        expect(emails[1]).toBe("bob@example.com");
        expect(emails[2]).toBe("alice@example.com");
    });

    test("clicking newsletter header sorts by newsletter status", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Click newsletter header
        const nlHeader = document.querySelector('th[data-sort="newsletter"]');
        nlHeader.click();

        // First should be non-subscriber (0 = asc first)
        const rows = document.querySelectorAll("#members-body tr");
        const firstEmail = rows[0].querySelector("td").textContent.trim();
        expect(firstEmail).toBe("bob@example.com"); // newsletter=0
    });

    test("clicking created_at header sorts by date", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Click created header
        const dateHeader = document.querySelector('th[data-sort="created_at"]');
        dateHeader.click();

        // Ascending by date: alice (Jan), bob (Feb), charlie (Mar)
        const rows = document.querySelectorAll("#members-body tr");
        const emails = Array.from(rows).map(r => r.querySelector("td").textContent.trim());
        expect(emails[0]).toBe("alice@example.com");
        expect(emails[2]).toBe("charlie@example.com");
    });

    test("sort arrow indicator appears on active column", async () => {
        setupEditorConfig();
        createMembersEditorDOM();
        setupMembersFetch();
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Default sort is email asc — email header should have arrow
        const emailHeader = document.querySelector('th[data-sort="email"]');
        const arrow = emailHeader.querySelector(".sort-arrow");
        // Ascending arrow is ▲
        expect(arrow.textContent).toContain("▲");
        expect(emailHeader.classList.contains("sorted")).toBe(true);

        // Other headers should not have arrow
        const nlHeader = document.querySelector('th[data-sort="newsletter"]');
        const nlArrow = nlHeader.querySelector(".sort-arrow");
        expect(nlArrow.textContent).toBe("");
    });
});

// ============================================================================
// Newsletter toggle
// ============================================================================
describe("Members editor: newsletter toggle", () => {
    test("toggling newsletter checkbox calls API with correct data", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createMembersEditorDOM();
        setupMembersFetch([
            { id: 42, email: "test@test.com", newsletter: 0, created_at: "2024-01-01" },
        ]);
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Find the checkbox and toggle it
        const checkbox = document.querySelector('#members-body input[type="checkbox"]');
        expect(checkbox.checked).toBe(false);

        checkbox.checked = true;
        checkbox.dispatchEvent(new Event("change", { bubbles: true }));
        await waitForInit();

        // Should have called the API with member-newsletter action
        const postCalls = global.fetch.mock.calls.filter(
            ([url]) => url.includes("action=member-newsletter")
        );
        expect(postCalls.length).toBe(1);

        const body = JSON.parse(postCalls[0][1].body);
        expect(body.id).toBe(42);
        expect(body.newsletter).toBe(true);
    });

    test("newsletter badge updates after toggle", async () => {
        setupEditorConfig({ apiUrl: "/api", csrfToken: "tok" });
        createMembersEditorDOM();
        setupMembersFetch([
            { id: 1, email: "test@test.com", newsletter: 0, created_at: "2024-01-01" },
        ]);
        loadScripts("editor-utils.js", "members-editor.js");
        await waitForInit();

        // Initially shows "No"
        let badge = document.querySelector(".newsletter-badge");
        expect(badge.textContent).toBe("No");
        expect(badge.classList.contains("badge-no")).toBe(true);

        // Toggle newsletter on
        const checkbox = document.querySelector('#members-body input[type="checkbox"]');
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event("change", { bubbles: true }));
        await waitForInit();

        // After re-render, should show "Yes"
        badge = document.querySelector(".newsletter-badge");
        expect(badge.textContent).toBe("Yes");
        expect(badge.classList.contains("badge-yes")).toBe(true);
    });
});
