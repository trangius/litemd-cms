// Help page: sub-tab switching, reusing the shared tab helpers from
// editor-utils (same structure as the Advanced page).

(function () {
    "use strict";

    const Utils = window.EditorUtils;
    const config = window.EDITOR_CONFIG || {};

    Utils.initScrollableNav(document.querySelector(".advanced-tabs"));
    const restoreTab = Utils.initTabSwitcher({
        btnSelector: ".advanced-tab",
        panelSelector: ".advanced-panel",
        tabAttr: "data-tab",
        panelPrefix: "panel-",
        storageKey: config.storagePrefix + ".help.activeTab",
    });

    // Reopen the tab the user was last reading
    restoreTab();
})();
