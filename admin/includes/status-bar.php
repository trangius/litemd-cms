<!-- Shared admin status/log bar -->
<footer class="admin-status-bar" id="admin-status-bar">
    <button type="button" class="status-bar-toggle" id="status-bar-toggle">
        <svg class="status-bar-chevron" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">
            <path d="M2 4l4 4 4-4" stroke="currentColor" stroke-width="2" fill="none"/>
        </svg>
        Log
    </button>
    <div id="status-message"></div>
</footer>
<script>
// Global function to fetch and render the last 20 log entries into the status bar.
function loadLogTail() {
    const el = document.getElementById("status-message");
    if (!el) return;
    const apiUrl = (window.EDITOR_CONFIG || {}).apiUrl || "api";
    fetch(apiUrl + "?action=log-tail", { credentials: "same-origin", headers: { Accept: "application/json" } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.ok) return;
            // Keep any recent status lines (setStatus adds data-status="1")
            var keep = el.querySelectorAll("[data-status]");
            el.innerHTML = "";
            keep.forEach(function (node) { el.appendChild(node); });
            (data.lines || []).forEach(function (text) {
                var div = document.createElement("div");
                div.textContent = text;
                if (text.indexOf("ERROR:") !== -1) div.className = "status-error";
                else if (text.indexOf("Warning:") !== -1) div.className = "status-warning";
                el.appendChild(div);
            });
            el.scrollTop = 0;
        })
        .catch(function () {});
}

// Toggle collapse/expand and persist preference
(function () {
    const bar = document.getElementById("admin-status-bar");
    const btn = document.getElementById("status-bar-toggle");
    if (!bar || !btn) return;

    const prefix = (window.EDITOR_CONFIG || {}).storagePrefix || "litemd";
    const stored = localStorage.getItem(prefix + ".logBarOpen");
    if (stored === "false") {
        bar.classList.add("collapsed");
    }

    btn.addEventListener("click", function () {
        bar.classList.toggle("collapsed");
        localStorage.setItem(prefix + ".logBarOpen", bar.classList.contains("collapsed") ? "false" : "true");
    });

    loadLogTail();
})();
</script>
