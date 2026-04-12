// Members list IIFE — loads and displays registered members in a sortable,
// searchable table with inline newsletter toggling.
(function () {
    "use strict";

    const config = window.EDITOR_CONFIG || {};

    const state = {
        members: [],
        sortField: "email",
        sortDir: "asc",
        searchQuery: "",
    };

    const elements = {
        statusMessage: document.getElementById("status-message"),
        membersCount: document.getElementById("members-count"),
        membersBody: document.getElementById("members-body"),
        membersTable: document.getElementById("members-table"),
        membersSearch: document.getElementById("members-search"),
    };

    // Shared utilities from editor-utils.js
    const setStatus = EditorUtils.setStatus;
    const escapeHtml = EditorUtils.escapeHtml;
    const apiGet = EditorUtils.apiGet;
    const apiPost = EditorUtils.apiPost;
    const handleError = EditorUtils.handleError;

    // ----------------------------------------------------------------------------
    // Filter members by the current search query against email addresses.
    // ----------------------------------------------------------------------------
    function filteredMembers() {
        const query = state.searchQuery;
        if (query === "") return state.members;
        return state.members.filter(function (m) {
            return m.email.toLowerCase().indexOf(query) !== -1;
        });
    }

    // ----------------------------------------------------------------------------
    // Sort the members array by the current sort field and direction.
    // Newsletter sorts by newsletter value first, then email as sub-sort.
    // ----------------------------------------------------------------------------
    function sortMembers(members) {
        const field = state.sortField;
        const dir = state.sortDir === "asc" ? 1 : -1;

        members.sort(function (a, b) {
            let aVal, bVal;

            if (field === "newsletter") {
                // Sort by newsletter value, then by email as sub-sort
                aVal = a.newsletter ? 1 : 0;
                bVal = b.newsletter ? 1 : 0;
                if (aVal !== bVal) return (aVal - bVal) * dir;
                return a.email.localeCompare(b.email, undefined, { sensitivity: "base" });
            }

            aVal = a[field] || "";
            bVal = b[field] || "";

            if (field === "created_at") {
                return (aVal < bVal ? -1 : aVal > bVal ? 1 : 0) * dir;
            }

            return aVal.localeCompare(bVal, undefined, { sensitivity: "base" }) * dir;
        });

        return members;
    }

    // ----------------------------------------------------------------------------
    // Toggle newsletter subscription for a member by ID and update local state.
    // ----------------------------------------------------------------------------
    async function toggleNewsletter(id, newValue) {
        await apiPost("member-newsletter", { id: id, newsletter: newValue, csrf: config.csrfToken || "" });

        // Update the local member record to match
        for (let i = 0; i < state.members.length; i++) {
            if (state.members[i].id === id) {
                state.members[i].newsletter = newValue ? 1 : 0;
                break;
            }
        }

        renderTable();
    }

    // ----------------------------------------------------------------------------
    // Render the members table body and update the count display.
    // ----------------------------------------------------------------------------
    function renderTable() {
        const visible = sortMembers(filteredMembers());

        // Show count with search context
        const total = state.members.length;
        const shown = visible.length;
        if (state.searchQuery !== "" && shown !== total) {
            elements.membersCount.textContent = shown + " of " + total + " members";
        } else {
            elements.membersCount.textContent = total + " member" + (total !== 1 ? "s" : "");
        }

        // Update sort arrow indicators in the table header
        elements.membersTable.querySelectorAll("th.sortable").forEach(function (th) {
            const arrow = th.querySelector(".sort-arrow");
            if (th.getAttribute("data-sort") === state.sortField) {
                arrow.textContent = state.sortDir === "asc" ? " \u25B2" : " \u25BC";
                th.classList.add("sorted");
            } else {
                arrow.textContent = "";
                th.classList.remove("sorted");
            }
        });

        // Build table rows
        let html = "";
        for (let i = 0; i < visible.length; i++) {
            const m = visible[i];
            const checked = m.newsletter ? " checked" : "";
            const date = m.created_at ? m.created_at.replace("T", " ").replace(/\.\d+$/, "") : "";

            html += "<tr>";
            html += "<td>" + escapeHtml(m.email) + "</td>";
            html += '<td><label class="newsletter-toggle"><input type="checkbox" data-member-id="' + m.id + '"' + checked + '><span class="newsletter-badge ' + (m.newsletter ? "badge-yes" : "badge-no") + '">' + (m.newsletter ? "Yes" : "No") + "</span></label></td>";
            html += "<td>" + escapeHtml(date) + "</td>";
            html += '<td><button type="button" class="member-delete-btn" data-member-id="' + m.id + '" data-member-email="' + escapeHtml(m.email) + '">Delete</button></td>';
            html += "</tr>";
        }

        elements.membersBody.innerHTML = html || '<tr><td colspan="4" class="empty-row">No members found.</td></tr>';
    }

    // ----------------------------------------------------------------------------
    // Load the members list from the API and render the table.
    // ----------------------------------------------------------------------------
    async function loadMembers() {
        // Loading members silently
        const response = await apiGet({ action: "members-list" });
        state.members = Array.isArray(response.members) ? response.members : [];
        renderTable();
        // Members loaded
    }

    // ----------------------------------------------------------------------------
    // Bind event handlers for sorting, searching, and newsletter toggling.
    // ----------------------------------------------------------------------------
    function bindEvents() {
        // Column header sort
        elements.membersTable.querySelectorAll("th.sortable").forEach(function (th) {
            th.addEventListener("click", function () {
                const field = th.getAttribute("data-sort");
                if (state.sortField === field) {
                    state.sortDir = state.sortDir === "asc" ? "desc" : "asc";
                } else {
                    state.sortField = field;
                    state.sortDir = "asc";
                }
                renderTable();
            });
        });

        // Search input
        elements.membersSearch.addEventListener("input", function () {
            state.searchQuery = elements.membersSearch.value.trim().toLowerCase();
            renderTable();
        });

        // Newsletter checkbox toggle (delegated to tbody)
        elements.membersBody.addEventListener("change", function (e) {
            const checkbox = e.target;
            if (checkbox.type !== "checkbox" || !checkbox.dataset.memberId) return;

            const id = parseInt(checkbox.dataset.memberId, 10);
            const newValue = checkbox.checked;

            toggleNewsletter(id, newValue).catch(function (err) {
                // Revert on failure
                checkbox.checked = !newValue;
                handleError(err);
            });
        });

        // Delete member (delegated to tbody)
        elements.membersBody.addEventListener("click", function (e) {
            const btn = e.target.closest(".member-delete-btn");
            if (!btn) return;

            const id = parseInt(btn.dataset.memberId, 10);
            const email = btn.dataset.memberEmail || "";

            if (!window.confirm("Delete member \"" + email + "\"? This cannot be undone.")) return;

            apiPost("member-delete", { id: id, csrf: config.csrfToken || "" }).then(function () {
                state.members = state.members.filter(function (m) { return m.id !== id; });
                renderTable();
            }).catch(function (err) {
                handleError(err);
            });
        });
    }

    // ----------------------------------------------------------------------------
    // handleError provided by EditorUtils

    // ----------------------------------------------------------------------------
    // Initialise: bind events and load the members list.
    // ----------------------------------------------------------------------------
    async function init() {
        bindEvents();
        try {
            await loadMembers();
        } catch (error) {
            handleError(error);
        }
    }

    init();
})();
