// Own tabs, draft baselines, and save responses for the page editor.
window.PageEditor = window.PageEditor || {};
window.PageEditor.createDocuments = function (options) {
    "use strict";
    const {
        config, view, currentFile, dirtyIndicator,
        saveButton, getFiles, preferredDefaultFile, onActivate,
        onEmpty, onChange, onSaved, onConflict,
        onTabsRendered,
    } = options;
    const state = { tabs: [], activeTab: null, draftDebounceTimer: null };
    const { apiGet, apiPost, escapeHtml, handleError } = EditorUtils;
    // ----------------------------------------------------------------------------
    // Mark or clear the editor's "dirty" flag and update the UI to reflect
    // whether there are unsaved changes.
    // ----------------------------------------------------------------------------
    function setDirty(isDirty) {
        // Re-render the tab strip only when the dirty state actually flips (so we don't rebuild it on every
        // keystroke while it stays dirty).
        const tab = getActiveTab();
        const changed = tab && tab.dirty !== isDirty;
        if (tab) {
            tab.dirty = isDirty;
        }
        dirtyIndicator.textContent = isDirty ? "Unsaved changes" : "";
        saveButton.disabled = !getCurrentPath() || !isDirty;
        if (changed) {
            renderTabs();
        }
    }

    // ----------------------------------------------------------------------------
    // Close any open tabs whose underlying file has disappeared from the file
    // list (e.g. deleted elsewhere). Drafts are left untouched here — explicit
    // deletes clear their own drafts.
    // ----------------------------------------------------------------------------
    function reconcileTabs() {
        const gone = state.tabs
            .filter(function (t) { return getFiles().indexOf(t.path) === -1; })
            .map(function (t) { return t.path; });
        gone.forEach(function (p) { removeTab(p); });
    }

    // ----------------------------------------------------------------------------
    // Find an open tab by path, or its index, or the active tab. Path is the
    // unique key for a tab (a file can only be open once).
    // ----------------------------------------------------------------------------
    function findTab(path) {
        for (let i = 0; i < state.tabs.length; i++) {
            if (state.tabs[i].path === path) {
                return state.tabs[i];
            }
        }
        return null;
    }

    function indexOfTab(path) {
        for (let i = 0; i < state.tabs.length; i++) {
            if (state.tabs[i].path === path) {
                return i;
            }
        }
        return -1;
    }

    function getActiveTab() {
        return findTab(state.activeTab);
    }

    // ----------------------------------------------------------------------------
    // Build a tab object for a path. `serverContent` is kept as the baseline (the
    // published/saved version, for later diffing). If a local draft exists and
    // differs from it, the draft is silently restored into the tab's editor state
    // and the tab starts dirty — so a restored tab shows its unsaved dot right
    // away, without waiting to be clicked. A stale draft equal to the server is
    // cleaned up.
    // ----------------------------------------------------------------------------
    function buildTab(path, serverContent, serverHash) {
        let content = serverContent;
        let dirty = false;
        const draft = loadDraft(path);
        if (draft && draft.content !== serverContent) {
            content = draft.content;
            dirty = true;
        } else if (draft) {
            clearDraft(path);
        }
        return {
            path: path,
            baseline: dirty ? (typeof draft.baseline === "string" ? draft.baseline : null) : serverContent,
            // sha1 of the server version this tab is based on; sent back on save
            // so the server can detect a conflict (see saveCurrent).
            baseHash: dirty ? (draft.baseHash || "unknown-draft-base") : (serverHash || ""),
            cmState: view.makeState(content),
            dirty: dirty,
        };
    }

    // ----------------------------------------------------------------------------
    // Open a file in a tab: if it is already open just activate that tab.
    // Otherwise fetch the file, create a new tab, and activate it. Switching
    // between already-open tabs never discards anything.
    // ----------------------------------------------------------------------------
    async function openFile(path) {
        if (!path) {
            return;
        }
        const existing = findTab(path);
        if (existing) {
            activateTab(existing.path);
            return;
        }

        // Loading file silently — no status message needed
        const response = await apiGet({ action: "get", path: path });
        const tab = addDocument(response.path, response.content || "", response.contentHash);
        activateTab(tab.path);
    }

    // ----------------------------------------------------------------------------
    // Make a tab the active one: stash the outgoing tab's live editor state,
    // swap the shared view to the target's state, update the UI
    // (toolbar path, dirty indicator, sidebar highlight), render the strip, and
    // refresh the preview. Drafts are restored when a tab is built.
    // ----------------------------------------------------------------------------
    function activateTab(path) {
        // Re-activating the current tab is a no-op. Crucially, it must NOT run
        // the setState below, which would replace the live editor with the tab's
        // last-stashed state and discard unsaved edits made since.
        if (state.activeTab === path) {
            return;
        }
        const target = findTab(path);
        if (!target) {
            return;
        }

        // Save the live state back into the tab we are leaving (if it still
        // exists — a closed/removed active tab clears state.activeTab first) and
        // flush its draft so edits within the debounce window are not lost.
        const outgoing = getActiveTab();
        if (outgoing && outgoing.path !== path) {
            outgoing.cmState = view.captureState();
            flushDraft(outgoing, view.value);
        }

        state.activeTab = path;
        view.setState(target.cmState);
        currentFile.textContent = path;
        dirtyIndicator.textContent = target.dirty ? "Unsaved changes" : "";
        onActivate(path);
        onChange();
        renderTabs();
        scrollActiveTabIntoView();
        saveOpenTabs();
    }

    // ----------------------------------------------------------------------------
    // Close a tab. If it has unsaved changes, confirm first. Closing a tab is a
    // deliberate action, so we throw the local draft away — drafts are only a
    // safety net for accidental loss (browser/tab killed), not deliberate closes.
    // ----------------------------------------------------------------------------
    function closeTab(path) {
        const tab = findTab(path);
        if (!tab) {
            return;
        }
        if (tab.dirty && !window.confirm("Discard unsaved changes to \"" + path + "\"?")) {
            return;
        }
        clearDraft(path);
        removeTab(path);
    }

    // ----------------------------------------------------------------------------
    // Remove a tab without prompting (used by closeTab after confirmation, and
    // when the underlying file is deleted/renamed away). Activates the left
    // neighbour if the active tab was removed, or shows the empty editor when no
    // tabs remain.
    // ----------------------------------------------------------------------------
    function removeTab(path) {
        const idx = indexOfTab(path);
        if (idx === -1) {
            return;
        }
        const wasActive = state.activeTab === path;
        state.tabs.splice(idx, 1);
        if (wasActive) {
            // Clear activeTab so activateTab does not try to stash into the
            // tab we just removed.
            state.activeTab = null;
            if (state.tabs.length) {
                activateTab(state.tabs[Math.max(0, idx - 1)].path);
            } else {
                showEmptyEditor();
            }
        } else {
            renderTabs();
            saveOpenTabs();
        }
    }

    // ----------------------------------------------------------------------------
    // Reset the editor to the "nothing open" state (no tabs left).
    // ----------------------------------------------------------------------------
    function showEmptyEditor() {
        state.activeTab = null;
        view.setState(view.makeState(""));
        currentFile.textContent = "No file selected";
        dirtyIndicator.textContent = "";
        onEmpty();
        onChange();
        renderTabs();
        saveOpenTabs();
    }

    // ----------------------------------------------------------------------------
    // Re-point an open tab (and its stored draft) at a new path after a rename
    // or move, preserving the active document.
    // ----------------------------------------------------------------------------
    function rekeyTab(fromPath, toPath) {
        const tab = findTab(fromPath);
        if (!tab) {
            return;
        }
        tab.path = toPath;
        // Carry any unsaved draft over to the new path.
        const draft = loadDraft(fromPath);
        if (draft) {
            try {
                localStorage.setItem(draftKey(toPath), JSON.stringify(draft));
            } catch (e) {}
            clearDraft(fromPath);
        }
        if (state.activeTab === fromPath) {
            state.activeTab = toPath;
            currentFile.textContent = toPath;
            onActivate(toPath);
        }
        renderTabs();
        saveOpenTabs();
    }

    // ----------------------------------------------------------------------------
    // Render the tab strip from state.tabs, marking the active and dirty tabs.
    // ----------------------------------------------------------------------------
    function renderTabs() {
        const strip = document.getElementById("tab-strip");
        if (!strip) {
            return;
        }
        let html = "";
        for (let i = 0; i < state.tabs.length; i++) {
            const t = state.tabs[i];
            const name = t.path.split("/").pop();
            let cls = "editor-tab";
            if (t.path === state.activeTab) cls += " active";
            if (t.dirty) cls += " dirty";
            html += '<div class="' + cls + '" data-path="' + escapeHtml(t.path) + '" title="' + escapeHtml(t.path) + '">'
                + '<span class="tab-dirty-dot" aria-hidden="true"></span>'
                + '<span class="tab-name">' + escapeHtml(name) + '</span>'
                + '<button type="button" class="tab-close" aria-label="Close ' + escapeHtml(name) + '">&times;</button>'
                + '</div>';
        }
        strip.innerHTML = html;
        // Re-evaluate the shared scroll arrows now the tab set changed.
        onTabsRendered();
    }

    // ----------------------------------------------------------------------------
    // Scroll the active tab into view within the strip (e.g. after switching to
    // a tab that is currently scrolled off-screen).
    // ----------------------------------------------------------------------------
    function scrollActiveTabIntoView() {
        const strip = document.getElementById("tab-strip");
        if (!strip) {
            return;
        }
        const el = strip.querySelector(".editor-tab.active");
        if (el && el.scrollIntoView) {
            el.scrollIntoView({ inline: "nearest", block: "nearest" });
        }
    }

    // ----------------------------------------------------------------------------
    // Create a tab for a path by fetching its server content, WITHOUT activating
    // it. Used when restoring the saved set of open tabs on load.
    // ----------------------------------------------------------------------------
    async function createTabFromServer(path) {
        if (findTab(path)) {
            return;
        }
        const response = await apiGet({ action: "get", path: path });
        addDocument(response.path, response.content || "", response.contentHash);
        renderTabs();
    }

    // ----------------------------------------------------------------------------
    // Save the current file's content to the server via the API. The server
    // records the previous version in the version store before overwriting.
    // Sends the tab's baseHash so the server can detect a mid-air collision; on a
    // 409 conflict we hand off to the resolution dialog instead of clobbering.
    // ----------------------------------------------------------------------------
    function tabContent(tab) {
        return getActiveTab() === tab ? view.value : view.stateText(tab.cmState);
    }

    async function saveCurrent() {
        const savedTab = getActiveTab();
        if (!savedTab || savedTab.saving) return;
        const savedPath = savedTab.path;
        const savedContent = tabContent(savedTab);
        savedTab.saving = true;
        onChange();
        let response, error;
        try {
            response = await apiPost("save", {
                path: savedPath,
                content: savedContent,
                baseHash: savedTab.baseHash,
                csrf: config.csrfToken || "",
            });
        } catch (err) {
            error = err;
        } finally {
            savedTab.saving = false;
            onChange();
        }
        // A closed, moved, or replaced tab no longer owns this response.
        if (findTab(savedPath) !== savedTab) return;
        const latestContent = tabContent(savedTab);
        if (error) {
            if (error.status === 409 && error.payload && error.payload.conflict) {
                onConflict(savedTab, error.payload, latestContent);
                return;
            }
            throw error;
        }
        savedTab.baseline = savedContent;
        savedTab.baseHash = response.contentHash || savedTab.baseHash;
        savedTab.dirty = latestContent !== savedContent;
        if (savedTab.dirty) {
            writeDraft(savedPath, latestContent);
        } else {
            clearDraft(savedPath);
        }
        if (getActiveTab() === savedTab) {
            setDirty(savedTab.dirty);
            onChange();
        }
        renderTabs();
        if (response.unchanged) return;
        onSaved();
    }

    // ----------------------------------------------------------------------------
    // Save the given content for a tab against the server's current version: adopt
    // the server hash as the new base so the save passes the conflict check, then
    // save (the server records its prior version in history first).
    // ----------------------------------------------------------------------------
    function saveResolved(tab, content, serverHash, serverContent) {
        activateTab(tab.path);
        view.value = content;
        tab.baseHash = serverHash;
        tab.baseline = serverContent;
        writeDraft(tab.path, content);
        saveCurrent().catch(handleError);
    }

    // ----------------------------------------------------------------------------
    // Persist the set of open tab paths and the active tab to localStorage so the
    // whole working set is reopened on the next visit (surviving tab close and
    // logout/login). The per-file draft store keeps the unsaved content itself.
    // ----------------------------------------------------------------------------
    function saveOpenTabs() {
        try {
            const paths = state.tabs.map(function (t) { return t.path; });
            localStorage.setItem(config.storagePrefix + ".editor.openTabs", JSON.stringify(paths));
            if (state.activeTab) {
                localStorage.setItem(config.storagePrefix + ".editor.activeTab", state.activeTab);
            } else {
                localStorage.removeItem(config.storagePrefix + ".editor.activeTab");
            }
        } catch (e) {}
    }

    // ----------------------------------------------------------------------------
    // Read the saved open-tab paths and active path from localStorage.
    // ----------------------------------------------------------------------------
    function readSavedTabs() {
        try {
            const raw = localStorage.getItem(config.storagePrefix + ".editor.openTabs");
            let paths = raw ? JSON.parse(raw) : [];
            if (!Array.isArray(paths)) {
                paths = [];
            }
            const active = localStorage.getItem(config.storagePrefix + ".editor.activeTab") || null;
            return { paths: paths, active: active };
        } catch (e) {
            return { paths: [], active: null };
        }
    }

    // ----------------------------------------------------------------------------
    // Reopen the saved set of tabs (filtered to files that still exist), then
    // activate the saved active tab. A `?file=` URL param forces that file open
    // and active. Falls back to a sensible default file when nothing is saved.
    // ----------------------------------------------------------------------------
    async function restoreOpenTabs(urlFile) {
        const saved = readSavedTabs();
        let paths = saved.paths.filter(function (p) { return getFiles().indexOf(p) !== -1; });
        if (urlFile && getFiles().indexOf(urlFile) !== -1 && paths.indexOf(urlFile) === -1) {
            paths.push(urlFile);
        }

        // Nothing remembered (or none of it still exists): open a default file.
        if (paths.length === 0) {
            const def = (urlFile && getFiles().indexOf(urlFile) !== -1) ? urlFile : preferredDefaultFile(getFiles());
            if (def) {
                paths = [def];
                saved.active = def;
            }
        }
        if (paths.length === 0) {
            currentFile.textContent = "No markdown files found";
            showEmptyEditor();
            return;
        }

        // Build a tab per path without activating, then activate one of them.
        for (let i = 0; i < paths.length; i++) {
            await createTabFromServer(paths[i]);
        }
        let activePath = (urlFile && findTab(urlFile)) ? urlFile
            : (saved.active && findTab(saved.active)) ? saved.active
            : state.tabs[0].path;
        state.activeTab = null;
        activateTab(activePath);
    }

    // ----------------------------------------------------------------------------
    // localStorage key for a per-file unsaved draft. Drafts are kept in the
    // browser only (never sent to the server) so accidentally closing the tab
    // does not lose edits; they are offered back when the file is reopened.
    // ----------------------------------------------------------------------------
    function draftKey(path) {
        return config.storagePrefix + ".editor.draft." + path;
    }

    // ----------------------------------------------------------------------------
    // Write a draft for a path immediately. The timestamp lets the restore prompt
    // tell the user how recent the recovered draft is.
    // ----------------------------------------------------------------------------
    function writeDraft(path, content) {
        const tab = findTab(path);
        try {
            localStorage.setItem(draftKey(path), JSON.stringify({
                content: content,
                baseline: tab ? tab.baseline : null,
                baseHash: tab ? tab.baseHash : "unknown-draft-base",
                savedAt: Date.now(),
            }));
        } catch (e) {}
    }

    // ----------------------------------------------------------------------------
    // Persist the active tab's content as a local draft, debounced so we are not
    // hitting localStorage on every keystroke. Only writes while there are
    // genuine unsaved changes.
    // ----------------------------------------------------------------------------
    function scheduleDraftSave() {
        if (state.draftDebounceTimer) {
            clearTimeout(state.draftDebounceTimer);
        }
        state.draftDebounceTimer = setTimeout(function () {
            state.draftDebounceTimer = null;
            if (!getCurrentPath() || !isDirty()) {
                return;
            }
            writeDraft(getCurrentPath(), view.value);
        }, 500);
    }

    // ----------------------------------------------------------------------------
    // Immediately flush a dirty tab's current content to its draft, bypassing the
    // debounce. Used when switching away from a tab or before the page unloads so
    // the last few hundred ms of edits cannot be lost.
    // ----------------------------------------------------------------------------
    function flushDraft(tab, content) {
        if (tab && tab.dirty) {
            writeDraft(tab.path, content);
        }
    }

    // ----------------------------------------------------------------------------
    // Read a stored draft for the given path, or null if none/invalid.
    // ----------------------------------------------------------------------------
    function loadDraft(path) {
        try {
            const raw = localStorage.getItem(draftKey(path));
            if (!raw) return null;
            const draft = JSON.parse(raw);
            return (draft && typeof draft.content === "string") ? draft : null;
        } catch (e) {
            return null;
        }
    }

    // ----------------------------------------------------------------------------
    // Remove the stored draft for the given path (called once it is saved to
    // the server or the user chooses to discard it).
    // ----------------------------------------------------------------------------
    function clearDraft(path) {
        try {
            localStorage.removeItem(draftKey(path));
        } catch (e) {}
    }

    function getCurrentPath() { return state.activeTab; }
    function isDirty() { const tab = getActiveTab(); return !!(tab && tab.dirty); }
    function listTabs() { return state.tabs.slice(); }
    function addDocument(path, content, hash) {
        const existing = findTab(path);
        if (existing) return existing;
        const tab = buildTab(path, content, hash);
        state.tabs.push(tab);
        return tab;
    }
    function applyRestoredContent(response) {
        view.value = response.content || "";
        setDirty(false);
        onChange();
        const tab = getActiveTab();
        if (tab) {
            tab.baseline = response.content || "";
            if (response.contentHash) tab.baseHash = response.contentHash;
            clearDraft(tab.path);
        }
    }

    return {
        getCurrentPath, isDirty, listTabs, findTab, getActiveTab, addDocument, openFile, activateTab, closeTab, removeTab, rekeyTab, reconcileTabs, showEmptyEditor, setDirty, saveCurrent, saveResolved, restoreOpenTabs, scheduleDraftSave, flushDraft, loadDraft, writeDraft, clearDraft, applyRestoredContent
    };
};
