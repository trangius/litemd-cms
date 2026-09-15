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
    // Update dirty state and its UI indicators.
    function setDirty(isDirty) {
        // Rebuild tabs only when dirty state changes.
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

    // Close tabs for missing files; leave their local drafts intact.
    function reconcileTabs() {
        const gone = state.tabs
            .filter(function (t) { return getFiles().indexOf(t.path) === -1; })
            .map(function (t) { return t.path; });
        gone.forEach(function (p) { removeTab(p); });
    }

    // Look up tabs by their unique file paths.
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

    // Keep fetched staging content as the save baseline. Restore a differing local draft as
    // dirty; remove a draft equal to the server content.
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
            // Server baseline hash, sent on save for conflict detection.
            baseHash: dirty ? (draft.baseHash || "unknown-draft-base") : (serverHash || ""),
            cmState: view.makeState(content),
            dirty: dirty,
        };
    }

    // Activate an existing tab or fetch the file and create one.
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

    // Store the outgoing tab state, activate the target, and refresh the UI and preview.
    function activateTab(path) {
        // Do not reload the active tab's stashed state: it would discard recent edits.
        if (state.activeTab === path) {
            return;
        }
        const target = findTab(path);
        if (!target) {
            return;
        }

        // Store the outgoing state and flush its pending draft.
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

    // Confirm closing a dirty tab, then discard its local draft.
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

    // Remove a tab without prompting. Activate its left neighbor or show an empty editor.
    function removeTab(path) {
        const idx = indexOfTab(path);
        if (idx === -1) {
            return;
        }
        const wasActive = state.activeTab === path;
        state.tabs.splice(idx, 1);
        if (wasActive) {
            // Clear activeTab before activating a neighbor of the removed tab.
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

    // Reset the editor to the "nothing open" state (no tabs left).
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

    // Rekey the tab and draft after a move or rename, preserving its document.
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

    // Render the tab strip from state.tabs, marking the active and dirty tabs.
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

    // Scroll the active tab into view.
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

    // Fetch and build a tab without activating it.
    async function createTabFromServer(path) {
        if (findTab(path)) {
            return;
        }
        const response = await apiGet({ action: "get", path: path });
        addDocument(response.path, response.content || "", response.contentHash);
        renderTabs();
    }

    // Read the live editor content for the active tab, or the stored content for another
    // tab.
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

    // Adopt the conflict response's baseline and retry saving the resolved content.
    function saveResolved(tab, content, serverHash, serverContent) {
        activateTab(tab.path);
        view.value = content;
        tab.baseHash = serverHash;
        tab.baseline = serverContent;
        writeDraft(tab.path, content);
        saveCurrent().catch(handleError);
    }

    // Persist open and active tab paths; unsaved content lives in per-file drafts.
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

    // Read the saved open-tab paths and active path from localStorage.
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

    // Restore existing tabs and the active tab. ?file= takes priority; use a default if
    // needed.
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

    // Build the localStorage key for a draft, restored automatically when the file reopens.
    function draftKey(path) {
        return config.storagePrefix + ".editor.draft." + path;
    }

    // Write a local draft with its save baseline and timestamp.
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

    // Debounce local draft writes while the active tab is dirty.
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

    // Flush a dirty draft immediately before switching tabs or leaving the page.
    function flushDraft(tab, content) {
        if (tab && tab.dirty) {
            writeDraft(tab.path, content);
        }
    }

    // Read a stored draft for the given path, or null if none/invalid.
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

    // Remove a saved or discarded local draft.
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
