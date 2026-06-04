// Glossary admin page — edit the word/description list used by ^word^ tooltips.

(function () {
    "use strict";

    var Utils = window.EditorUtils;
    var config = window.EDITOR_CONFIG || {};

    // -----------------------------------------------------------------------
    // Load all terms and render one row per word, sorted alphabetically.
    // -----------------------------------------------------------------------
    function loadTerms() {
        Utils.apiGet({ action: "glossary-get" })
            .then(function (data) {
                var terms = data.terms || {};
                var container = document.getElementById("glossary-rows");
                container.innerHTML = "";

                var words = Object.keys(terms).sort();
                if (words.length === 0) {
                    addRow("", "");
                    return;
                }
                words.forEach(function (word) {
                    addRow(word, terms[word]);
                });
            });
    }

    // -----------------------------------------------------------------------
    // Add one editable row. The word input is normalized to the characters
    // the ^word^ pattern matches (letters, numbers, hyphen, underscore).
    // -----------------------------------------------------------------------
    function addRow(word, desc) {
        var container = document.getElementById("glossary-rows");

        var row = document.createElement("div");
        row.className = "glossary-row";

        var wordInput = document.createElement("input");
        wordInput.type = "text";
        wordInput.className = "glossary-word";
        wordInput.placeholder = "word";
        wordInput.value = word;
        wordInput.addEventListener("input", function () {
            wordInput.value = wordInput.value.toLowerCase().replace(/[^\p{L}\p{N}_-]/gu, "");
        });
        row.appendChild(wordInput);

        var descInput = document.createElement("textarea");
        descInput.className = "glossary-desc";
        descInput.placeholder = "Description";
        descInput.rows = 1;
        descInput.value = desc;
        row.appendChild(descInput);

        var removeBtn = document.createElement("button");
        removeBtn.className = "glossary-row-remove";
        removeBtn.innerHTML = "&times;";
        removeBtn.title = "Remove word";
        removeBtn.addEventListener("click", function () {
            row.remove();
        });
        row.appendChild(removeBtn);

        container.appendChild(row);
        return row;
    }

    // -----------------------------------------------------------------------
    // Gather the rows into a { word: description } map, skipping incomplete
    // rows, and save the whole list.
    // -----------------------------------------------------------------------
    function saveTerms() {
        var terms = {};
        document.querySelectorAll("#glossary-rows .glossary-row").forEach(function (row) {
            var word = row.querySelector(".glossary-word").value.trim();
            var desc = row.querySelector(".glossary-desc").value.trim();
            if (word && desc) terms[word] = desc;
        });

        Utils.apiPost("glossary-save", {
            terms: terms,
            csrf: config.csrfToken,
        }).then(function () {
            loadTerms();
        });
    }

    // -----------------------------------------------------------------------
    // Wire up event listeners on DOM ready.
    // -----------------------------------------------------------------------
    function init() {
        loadTerms();

        document.getElementById("glossary-add-btn").addEventListener("click", function () {
            var row = addRow("", "");
            row.querySelector(".glossary-word").focus();
        });
        document.getElementById("glossary-save-btn").addEventListener("click", saveTerms);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
