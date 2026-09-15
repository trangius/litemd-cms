// Resolve concurrent edits and return the chosen content to the document owner.
window.PageEditor = window.PageEditor || {};
window.PageEditor.createMerge = function (options) {
    "use strict";
    const {
        onResolved,
    } = options;
    const { escapeHtml } = EditorUtils;
    let conflictOverlay = null;
    let conflict = null;
    // ----------------------------------------------------------------------------
    // Build the 3-pane merge editor once (reused across conflicts). Top: your
    // version and the server's, each clash line group carrying a checkbox to send
    // it into the result. Bottom: the assembled Result, with per-clash
    // yours/server/both buttons and editable slots. Listeners are delegated.
    // ----------------------------------------------------------------------------
    function ensureMergeModal() {
        if (conflictOverlay) {
            return;
        }
        conflictOverlay = EditorUtils.createModalOverlay({
            modalClass: "conflict-modal",
            title: "This page was changed while you were editing",
            onClose: closeConflict,
            bodyHtml:
                '<p class="conflict-intro">Someone else saved changes to this page. '
                + 'Their changes to lines you didn’t touch are kept by default — untick any you don’t want. '
                + 'Where you both edited the same lines, pick which to keep (or both). '
                + 'Everything flows into the Result below, which you can also edit. Then Save.</p>'
                + '<div class="merge3-top">'
                + '<div class="merge3-col"><div class="merge3-label">Your version</div>'
                + '<div class="merge3-pane" id="merge3-yours"></div></div>'
                + '<div class="merge3-col"><div class="merge3-label">Server’s version</div>'
                + '<div class="merge3-pane" id="merge3-server"></div></div>'
                + '</div>'
                + '<div class="merge3-label">Result (editable)</div>'
                + '<div class="merge3-pane merge3-result" id="merge3-result"></div>'
                + '<div class="create-modal-actions">'
                + '<button type="button" class="create-modal-btn" data-action="cancel">Cancel</button>'
                + '<button type="button" class="create-modal-btn create-modal-btn-primary" data-action="save">Save</button>'
                + '</div>',
        });

        // Footer Cancel / Save.
        conflictOverlay.querySelector(".create-modal-actions").addEventListener("click", function (e) {
            const btn = e.target.closest("button[data-action]");
            if (!btn) return;
            if (btn.getAttribute("data-action") === "save") resolveConflictSave();
            else closeConflict();
        });

        // A clash checkbox in a top pane toggles whether that side feeds the result.
        function onSideToggle(e) {
            const cb = e.target.closest(".merge3-check");
            if (!cb || !conflict) return;
            const c = conflict.clashes[parseInt(cb.getAttribute("data-clash"), 10)];
            c.edited = null;
            if (cb.getAttribute("data-side") === "mine") c.takeMine = cb.checked;
            else c.takeServer = cb.checked;
            renderResultPane();
        }
        conflictOverlay.querySelector("#merge3-yours").addEventListener("change", onSideToggle);
        conflictOverlay.querySelector("#merge3-server").addEventListener("change", onSideToggle);

        // Result pane: per-clash yours/server/both buttons, and editable slots.
        const resultEl = conflictOverlay.querySelector("#merge3-result");
        resultEl.addEventListener("click", function (e) {
            const btn = e.target.closest(".merge3-take");
            if (!btn || !conflict) return;
            const c = conflict.clashes[parseInt(btn.getAttribute("data-clash"), 10)];
            const which = btn.getAttribute("data-take");
            c.edited = null;
            c.takeMine = which === "mine" || which === "both";
            c.takeServer = which === "server" || which === "both";
            renderResultPane();
            syncSideChecks();
        });
        resultEl.addEventListener("input", function (e) {
            const slot = e.target.closest(".merge3-slot[contenteditable]");
            if (!slot || !conflict) return;
            // innerText preserves line breaks; null stays null only until edited.
            conflict.clashes[parseInt(slot.getAttribute("data-clash"), 10)].edited = slot.innerText;
        });

        // Mirror vertical scrolling between the two top panes (parallel views).
        const yoursEl = conflictOverlay.querySelector("#merge3-yours");
        const serverEl = conflictOverlay.querySelector("#merge3-server");
        let syncing = false;
        function mirror(from, to) {
            return function () {
                if (syncing) return;
                syncing = true;
                to.scrollTop = from.scrollTop;
                syncing = false;
            };
        }
        yoursEl.addEventListener("scroll", mirror(yoursEl, serverEl));
        serverEl.addEventListener("scroll", mirror(serverEl, yoursEl));
    }

    // ----------------------------------------------------------------------------
    // Open the 3-pane editor for a tab: build per-clash state from the merge
    // regions (default to your version), render all three panes, and show it.
    // ----------------------------------------------------------------------------
    function openMergeEditor(tab, serverHash, regions, serverContent) {
        ensureMergeModal();
        const clashes = [];
        for (let i = 0; i < regions.length; i++) {
            if (regions[i].clash) {
                // Incoming = only the server changed these lines (you didn't), so
                // default to keeping it (matches the old silent auto-merge); a real
                // clash defaults to keeping yours so their version is opt-in.
                const incoming = regions[i].incoming === true;
                clashes.push({
                    mine: regions[i].clash.mine,
                    server: regions[i].clash.server,
                    takeMine: !incoming,
                    takeServer: incoming,
                    incoming: incoming,
                    edited: null,
                });
            }
        }
        conflict = { tab: tab, serverHash: serverHash, serverContent: serverContent, regions: regions, clashes: clashes };
        renderSidePane("mine");
        renderSidePane("server");
        renderResultPane();
        conflictOverlay.hidden = false;
    }

    // The resolved lines for clash k: the manual edit if any, else the checked
    // sides joined (yours then server).
    function clashResolvedLines(k) {
        const c = conflict.clashes[k];
        if (c.edited !== null) return c.edited === "" ? [] : c.edited.split("\n");
        const out = [];
        if (c.takeMine) for (let i = 0; i < c.mine.length; i++) out.push(c.mine[i]);
        if (c.takeServer) for (let i = 0; i < c.server.length; i++) out.push(c.server[i]);
        return out;
    }

    function ctxLineHtml(line) {
        return '<div class="merge3-line merge3-line--ctx">' + escapeHtml(line) + '</div>';
    }

    // ----------------------------------------------------------------------------
    // Render one top pane (side = "mine" | "server"): the full content for that
    // side — agreed lines as context, each clash's lines as a highlighted group
    // with a checkbox that sends them into the result.
    // ----------------------------------------------------------------------------
    function renderSidePane(side) {
        const el = conflictOverlay.querySelector(side === "mine" ? "#merge3-yours" : "#merge3-server");
        let html = "", k = -1;
        for (let r = 0; r < conflict.regions.length; r++) {
            const region = conflict.regions[r];
            if (region.ok) {
                // Show this side's actual lines (server/mine can differ from the
                // merged result where only one side changed those lines).
                const okLines = side === "mine" ? region.mine : region.server;
                for (let i = 0; i < okLines.length; i++) html += ctxLineHtml(okLines[i]);
                continue;
            }
            k++;
            const c = conflict.clashes[k];
            const lines = side === "mine" ? c.mine : c.server;
            const checked = side === "mine" ? c.takeMine : c.takeServer;
            html += '<div class="merge3-clash">'
                + '<label class="merge3-clash-head"><input type="checkbox" class="merge3-check" data-clash="'
                + k + '" data-side="' + side + '"' + (checked ? " checked" : "") + '> use these lines</label>';
            for (let i = 0; i < lines.length; i++) {
                html += '<div class="merge3-line merge3-line--clash">' + escapeHtml(lines[i]) + '</div>';
            }
            html += '</div>';
        }
        el.innerHTML = html;
    }

    // ----------------------------------------------------------------------------
    // Render the Result pane: agreed lines as context, each clash as an editable
    // slot (filled from the checked sides) with yours/server/both buttons.
    // ----------------------------------------------------------------------------
    function renderResultPane() {
        const el = conflictOverlay.querySelector("#merge3-result");
        let html = "", k = -1;
        for (let r = 0; r < conflict.regions.length; r++) {
            const region = conflict.regions[r];
            if (region.ok) {
                for (let i = 0; i < region.ok.length; i++) html += ctxLineHtml(region.ok[i]);
                continue;
            }
            k++;
            const c = conflict.clashes[k];
            const auto = c.edited === null;
            const onMine = auto && c.takeMine && !c.takeServer ? " is-on" : "";
            const onServer = auto && c.takeServer && !c.takeMine ? " is-on" : "";
            const onBoth = auto && c.takeMine && c.takeServer ? " is-on" : "";
            html += '<div class="merge3-slot-wrap">'
                + '<div class="merge3-region-label merge3-region-label--' + (c.incoming ? 'incoming' : 'clash') + '">'
                + (c.incoming ? 'Incoming change — someone else edited these lines' : 'You both edited these lines')
                + '</div>'
                + '<div class="merge3-take-bar">take: '
                + '<button type="button" class="merge3-take' + onMine + '" data-clash="' + k + '" data-take="mine">yours</button>'
                + '<button type="button" class="merge3-take' + onServer + '" data-clash="' + k + '" data-take="server">server</button>'
                + '<button type="button" class="merge3-take' + onBoth + '" data-clash="' + k + '" data-take="both">both</button>'
                + '</div>'
                + '<div class="merge3-slot" contenteditable="true" data-clash="' + k + '">'
                + escapeHtml(clashResolvedLines(k).join("\n")) + '</div>'
                + '</div>';
        }
        el.innerHTML = html;
    }

    // Reflect the current take state onto the top-pane checkboxes without a full
    // re-render (keeps their scroll position).
    function syncSideChecks() {
        if (!conflict) return;
        const checks = conflictOverlay.querySelectorAll(".merge3-check");
        for (let i = 0; i < checks.length; i++) {
            const cb = checks[i];
            const c = conflict.clashes[parseInt(cb.getAttribute("data-clash"), 10)];
            cb.checked = cb.getAttribute("data-side") === "mine" ? c.takeMine : c.takeServer;
        }
    }

    // ----------------------------------------------------------------------------
    // Longest-common-subsequence of two line arrays, returned as matched [i,j]
    // index pairs (the unchanged anchor lines). A common prefix/suffix is trimmed
    // first and a guard caps the DP table so very large files degrade gracefully.
    // ----------------------------------------------------------------------------
    function lcsPairs(A, B) {
        const n = A.length, m = B.length;
        const pairs = [];
        let s = 0;
        const maxS = Math.min(n, m);
        while (s < maxS && A[s] === B[s]) { pairs.push([s, s]); s++; }
        let ea = n, eb = m;
        const suffix = [];
        while (ea > s && eb > s && A[ea - 1] === B[eb - 1]) { ea--; eb--; suffix.push([ea, eb]); }
        const midN = ea - s, midM = eb - s;
        if (midN > 0 && midM > 0 && midN * midM <= 1000000) {
            const dp = [];
            for (let i = 0; i <= midN; i++) dp.push(new Uint32Array(midM + 1));
            for (let i = midN - 1; i >= 0; i--) {
                for (let j = midM - 1; j >= 0; j--) {
                    dp[i][j] = A[s + i] === B[s + j]
                        ? dp[i + 1][j + 1] + 1
                        : Math.max(dp[i + 1][j], dp[i][j + 1]);
                }
            }
            let i = 0, j = 0;
            while (i < midN && j < midM) {
                if (A[s + i] === B[s + j]) { pairs.push([s + i, s + j]); i++; j++; }
                else if (dp[i + 1][j] >= dp[i][j + 1]) i++;
                else j++;
            }
        }
        suffix.reverse();
        for (let k = 0; k < suffix.length; k++) pairs.push(suffix[k]);
        return pairs;
    }

    // ----------------------------------------------------------------------------
    // Shallow array equality (line arrays).
    // ----------------------------------------------------------------------------
    function arraysEqual(x, y) {
        if (x.length !== y.length) return false;
        for (let i = 0; i < x.length; i++) {
            if (x[i] !== y[i]) return false;
        }
        return true;
    }

    // ----------------------------------------------------------------------------
    // Three-way line merge of base (the version you started from), server (current
    // on disk), and mine (your edits). Lines unchanged in both base→server and
    // base→mine are stable anchors; between anchors, if only one side changed we
    // take that side, and if both changed differently it is a clash. A segment
    // only the server changed (you left those lines as the base) is also returned
    // as a clash, flagged `incoming: true` (with mine === the base lines), so it
    // can be reviewed rather than merged in silently. Returns an array of regions:
    // { ok: [lines] } or { clash: { server: [lines], mine: [lines] }, incoming? }.
    // ----------------------------------------------------------------------------
    function diff3(baseText, serverText, mineText) {
        const O = baseText.split("\n");
        const A = serverText.split("\n");
        const B = mineText.split("\n");
        const oToA = {}, oToB = {};
        lcsPairs(O, A).forEach(function (p) { oToA[p[0]] = p[1]; });
        lcsPairs(O, B).forEach(function (p) { oToB[p[0]] = p[1]; });

        const regions = [];
        // An ok region carries the agreed result plus what each side actually has
        // there. They differ when only one side changed those lines: e.g. a
        // line only you changed has result = your line but server = the base
        // line — so the side panes must render server/mine, not ok, to show each
        // version truthfully.
        function pushOk(resultLines, serverLines, mineLines) {
            if (resultLines.length === 0 && serverLines.length === 0 && mineLines.length === 0) return;
            const last = regions[regions.length - 1];
            if (last && last.ok) {
                for (let i = 0; i < resultLines.length; i++) last.ok.push(resultLines[i]);
                for (let i = 0; i < serverLines.length; i++) last.server.push(serverLines[i]);
                for (let i = 0; i < mineLines.length; i++) last.mine.push(mineLines[i]);
            } else {
                regions.push({ ok: resultLines.slice(), server: serverLines.slice(), mine: mineLines.slice() });
            }
        }
        let prevO = -1, prevA = -1, prevB = -1;
        function emitSegment(nextO, nextA, nextB) {
            const oSeg = O.slice(prevO + 1, nextO);
            const aSeg = A.slice(prevA + 1, nextA);
            const bSeg = B.slice(prevB + 1, nextB);
            if (aSeg.length === 0 && bSeg.length === 0) return;
            if (arraysEqual(aSeg, oSeg)) pushOk(bSeg, aSeg, bSeg);   // only you changed → result=yours; server still has aSeg (= base)
            else if (arraysEqual(bSeg, oSeg)) regions.push({ clash: { server: aSeg, mine: bSeg }, incoming: true }); // only the server changed these lines — surface it for review (mine === base)
            else if (arraysEqual(aSeg, bSeg)) pushOk(aSeg, aSeg, bSeg);  // same change both sides
            else regions.push({ clash: { server: aSeg, mine: bSeg } });
        }
        // Stable anchors: base lines unchanged in BOTH server and mine.
        for (let oi = 0; oi < O.length; oi++) {
            if (Object.prototype.hasOwnProperty.call(oToA, oi)
                && Object.prototype.hasOwnProperty.call(oToB, oi)) {
                emitSegment(oi, oToA[oi], oToB[oi]);
                pushOk([O[oi]], [O[oi]], [O[oi]]);   // an anchor line is identical on all sides
                prevO = oi; prevA = oToA[oi]; prevB = oToB[oi];
            }
        }
        emitSegment(O.length, A.length, B.length);
        return regions;
    }

    // ----------------------------------------------------------------------------
    // True if the merge has any clash region needing manual resolution.
    // ----------------------------------------------------------------------------
    function regionsHaveClash(regions) {
        for (let i = 0; i < regions.length; i++) {
            if (regions[i].clash) return true;
        }
        return false;
    }

    // ----------------------------------------------------------------------------
    // Handle a save conflict (the server's 409 payload). Three-way merge base +
    // server + yours: if nothing overlaps, apply and save silently; otherwise open
    // the 3-pane resolver.
    // ----------------------------------------------------------------------------
    function handleSaveConflict(tab, payload, mine) {
        if (!tab) return;
        // Legacy drafts lack a trustworthy ancestor; require an explicit choice.
        const regions = typeof tab.baseline !== "string"
            ? [{ clash: { mine: mine.split("\n"), server: (payload.serverContent || "").split("\n") } }]
            : diff3(tab.baseline, payload.serverContent || "", mine || "");
        if (!regionsHaveClash(regions)) {
            // Non-overlapping — merge the server's changes in and save quietly.
            const out = [];
            for (let i = 0; i < regions.length; i++) {
                for (let j = 0; j < regions[i].ok.length; j++) out.push(regions[i].ok[j]);
            }
            onResolved(tab, out.join("\n"), payload.serverHash, payload.serverContent);
            return;
        }
        openMergeEditor(tab, payload.serverHash, regions, payload.serverContent);
    }

    function closeConflict() {
        if (conflictOverlay) {
            conflictOverlay.hidden = true;
        }
        conflict = null;
    }

    // ----------------------------------------------------------------------------
    // Assemble the final text from the regions and each clash's resolution, then
    // save it against the server's version.
    // ----------------------------------------------------------------------------
    function resolveConflictSave() {
        if (!conflict) {
            closeConflict();
            return;
        }
        const out = [];
        let k = -1;
        for (let r = 0; r < conflict.regions.length; r++) {
            const region = conflict.regions[r];
            if (region.ok) {
                for (let i = 0; i < region.ok.length; i++) out.push(region.ok[i]);
            } else {
                k++;
                const lines = clashResolvedLines(k);
                for (let i = 0; i < lines.length; i++) out.push(lines[i]);
            }
        }
        const tab = conflict.tab;
        const serverHash = conflict.serverHash;
        const serverContent = conflict.serverContent;
        closeConflict();
        onResolved(tab, out.join("\n"), serverHash, serverContent);
    }

    return {
        handleSaveConflict, closeConflict, resolveConflictSave
    };
};
