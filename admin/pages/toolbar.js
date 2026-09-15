// Connect formatting buttons and media pickers to the editor view.
window.PageEditor = window.PageEditor || {};
window.PageEditor.createToolbar = function (options) {
    "use strict";
    const {
        config, view, getCurrentPath,
    } = options;

    // ----------------------------------------------------------------------------
    // Insert text at the cursor position, wrapping any selected text.
    // If there's a selection, it replaces it with before + selection + after.
    // If no selection, inserts before + placeholder + after and selects placeholder.
    // ----------------------------------------------------------------------------
    function insertAtCursor(before, after, placeholder) {
        const ta = view;
        const start = ta.selectionStart;
        const end = ta.selectionEnd;
        const selected = ta.value.substring(start, end);
        const text = selected || placeholder || "";
        const insert = before + text + after;

        ta.focus();
        ta.setRangeText(insert, start, end, "select");

        // Select just the placeholder/text part so user can type over it
        ta.selectionStart = start + before.length;
        ta.selectionEnd = start + before.length + text.length;

    }

    // ----------------------------------------------------------------------------
    // Insert a prefix at the beginning of the current line (for headings, lists).
    // ----------------------------------------------------------------------------
    function insertLinePrefix(prefix) {
        const ta = view;
        const start = ta.selectionStart;
        const lineStart = ta.value.lastIndexOf("\n", start - 1) + 1;

        ta.focus();
        ta.setRangeText(prefix, lineStart, lineStart, "end");
    }

    // ----------------------------------------------------------------------------
    // Insert a block of text at the cursor position.
    // ----------------------------------------------------------------------------
    function insertBlock(text) {
        const ta = view;
        const start = ta.selectionStart;

        // Ensure we're on a new line
        if (start > 0 && ta.value[start - 1] !== "\n") {
            text = "\n" + text;
        }

        ta.focus();
        ta.setRangeText(text, start, ta.selectionEnd, "end");
    }

    // ----------------------------------------------------------------------------
    // Handle formatting toolbar button clicks via delegation.
    // ----------------------------------------------------------------------------
    function bindFormatToolbar() {
        const toolbar = document.getElementById("format-toolbar");
        if (!toolbar) return;

        toolbar.addEventListener("click", function (e) {
            const btn = e.target.closest("button[data-action]");
            if (!btn || !getCurrentPath()) return;

            const action = btn.getAttribute("data-action");
            switch (action) {
                case "bold":
                    insertAtCursor("**", "**", "bold text");
                    break;
                case "italic":
                    insertAtCursor("*", "*", "italic text");
                    break;
                case "link":
                    insertAtCursor("[", "](https://)", "link text");
                    break;
                case "image":
                    openMediaPicker({
                        title: "Insert Image",
                        rootLabel: "images",
                        listAction: "images-list",
                        listKey: "images",
                        baseUrl: config.imagesBaseUrl,
                        showThumbnails: true,
                        showWidth: true,
                        defaultWidth: "250px",
                        moveAction: "image-move",
                        moveFolderAction: "image-move-folder",
                        createFolderAction: "image-create-folder",
                        deleteFolderAction: "image-delete-folder",
                        buttons: [
                            {
                                label: "Image",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><rect x="2" y="4" width="16" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="7" cy="9" r="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 14l4-4 3 3 4-5 5 6" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>',
                                callback: function (path, desc, width) {
                                    // With width: append as colon suffix — ![alt](src:300px)
                                    // ParsedownExtended strips it from src and applies style="width:...".
                                    var suffix = width ? ":" + width : "";
                                    insertBlock("![" + (desc || "image") + "](images/" + path + suffix + ")\n");
                                }
                            },
                            {
                                label: "Center",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><line x1="1" y1="3" x2="19" y2="3" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><rect x="6" y="6" width="8" height="9" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><line x1="1" y1="18" x2="19" y2="18" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>',
                                callback: function (path, desc, width) {
                                    // Center variant has no side text — desc is ignored
                                    insertBlock('\n<centerimage src="images/' + path + '" width="' + (width || "250px") + '"></centerimage>\n');
                                }
                            },
                            {
                                label: "Left",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><rect x="1" y="4" width="8" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/><line x1="12" y1="6" x2="19" y2="6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="12" y1="9" x2="19" y2="9" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="12" y1="12" x2="17" y2="12" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>',
                                callback: function (path, desc, width) {
                                    insertBlock('\n<leftimage src="images/' + path + '" width="' + (width || "250px") + '">\n' + (desc || "Description") + '\n</leftimage>\n');
                                }
                            },
                            {
                                label: "Right",
                                icon: '<svg class="toolbar-icon" viewBox="0 0 20 20" width="16" height="16"><line x1="1" y1="6" x2="8" y2="6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="1" y1="9" x2="8" y2="9" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><line x1="1" y1="12" x2="6" y2="12" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><rect x="11" y="4" width="8" height="12" rx="1" fill="none" stroke="currentColor" stroke-width="1.3"/></svg>',
                                callback: function (path, desc, width) {
                                    insertBlock('\n<rightimage src="images/' + path + '" width="' + (width || "250px") + '">\n' + (desc || "Description") + '\n</rightimage>\n');
                                }
                            },
                        ],
                    });
                    break;
                case "file":
                    openMediaPicker({
                        title: "Insert File Link",
                        rootLabel: "files",
                        listAction: "files-list",
                        listKey: "files",
                        baseUrl: config.filesBaseUrl,
                        showThumbnails: false,
                        moveAction: "file-move",
                        moveFolderAction: "file-move-folder",
                        createFolderAction: "file-create-folder",
                        deleteFolderAction: "file-delete-folder",
                        buttons: [
                            {
                                label: "Insert",
                                icon: '',
                                callback: function (path, desc) {
                                    insertAtCursor("[" + (desc || "Download") + "](files/" + path + ")", "", "");
                                }
                            },
                        ],
                    });
                    break;
                case "heading":
                    insertLinePrefix("## ");
                    break;
                case "list":
                    insertLinePrefix("- ");
                    break;
                case "hr":
                    insertBlock("\n---\n");
                    break;
                case "hero":
                    insertBlock("\n<hero>\n# Title\nSubtitle text\n</hero>\n");
                    break;
                case "cards":
                    insertBlock("\n<cards>\n\n<card>\n### Card Title\nCard description.\n</card>\n\n<card>\n### Card Title\nCard description.\n</card>\n\n</cards>\n");
                    break;
                case "btn":
                    insertAtCursor('<btn href="/">', "</btn>", "Button Text");
                    break;
            }
        });
    }

    return {
        bindFormatToolbar
    };
};
