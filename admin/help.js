// Help tabs use the shared tab-switching helpers.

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
