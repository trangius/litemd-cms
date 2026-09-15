// Toggle tooltips on touch and keep them inside the viewport.

(function () {
    "use strict";

    // Shift the tooltip horizontally into the viewport; hidden elements remain measurable.
    function clampTip(term) {
        var tip = term.querySelector(".glossary-tip");
        if (!tip) return;

        tip.style.transform = "translateX(-50%)";
        var rect = tip.getBoundingClientRect();
        var shift = 0;
        if (rect.left < 8) {
            shift = 8 - rect.left;
        } else if (rect.right > window.innerWidth - 8) {
            shift = (window.innerWidth - 8) - rect.right;
        }
        if (shift !== 0) {
            tip.style.transform = "translateX(calc(-50% + " + shift + "px))";
        }
    }

    // Reposition on hover/focus, just before CSS makes the tooltip visible
    document.addEventListener("mouseover", function (e) {
        var term = e.target.closest(".glossary-term");
        if (term) clampTip(term);
    });
    document.addEventListener("focusin", function (e) {
        var term = e.target.closest(".glossary-term");
        if (term) clampTip(term);
    });

    // Tap toggles the tooltip; tapping anywhere else closes any open one.
    // Harmless on desktop (hover already shows it).
    document.addEventListener("click", function (e) {
        var term = e.target.closest(".glossary-term");

        document.querySelectorAll(".glossary-term.is-open").forEach(function (open) {
            if (open !== term) open.classList.remove("is-open");
        });

        if (term) {
            clampTip(term);
            term.classList.toggle("is-open");
        }
    });
})();
