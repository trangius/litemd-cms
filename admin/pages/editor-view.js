// Wrap CodeMirror document and selection operations.
window.PageEditor = window.PageEditor || {};
window.PageEditor.createView = function (options) {
    "use strict";
    const {
        config, textarea, onChange, onSave,
    } = options;

    // Shared Markdown extensions: highlighting, custom tags, front matter, and wrapping.
    function markdownBaseExtensions() {
        const CM = window.CM;
        return [
            CM.basicSetup,
            CM.markdown({ base: { parser: CM.mdParserNoHTML }, completeHTMLTags: false }),
            CM.syntaxHighlighting(CM.mdHighlight),
            CM.createCustomTagPlugin(config.customTagNames || []),
            CM.frontMatterPlugin,
            CM.EditorView.lineWrapping,
        ];
    }
    // Create per-tab editor state with shared Markdown extensions, change listeners, and
    // Mod-s saving.
    function makeEditorState(doc) {
        const CM = window.CM;
        return CM.EditorState.create({
            doc: doc || "",
            extensions: markdownBaseExtensions().concat([
                CM.EditorView.updateListener.of(function (update) {
                    if (update.docChanged) onChange();
                }),
                CM.keymap.of([{
                    key: "Mod-s",
                    run: function () {
                        onSave();
                        return true;
                    }
                }]),
            ]),
        });
    }

    const container = textarea.parentNode;
    const CM = window.CM;

    const cmView = new CM.EditorView({
        state: makeEditorState(""),
        parent: container,
    });

    // Hide the original textarea
    textarea.style.display = "none";

    // Create a wrapper that mimics textarea API for existing code
    const adapter = {
        captureState: () => cmView.state,
        setState: state => cmView.setState(state),
        stateText: state => state.doc.toString(),
        makeState: makeEditorState,
        get value() { return cmView.state.doc.toString(); },
        set value(text) {
            cmView.dispatch({
                changes: { from: 0, to: cmView.state.doc.length, insert: text || "" }
            });
        },
        get selectionStart() { return cmView.state.selection.main.from; },
        get selectionEnd() { return cmView.state.selection.main.to; },
        set selectionStart(pos) {
            cmView.dispatch({ selection: { anchor: pos, head: cmView.state.selection.main.to } });
        },
        set selectionEnd(pos) {
            cmView.dispatch({ selection: { anchor: cmView.state.selection.main.from, head: pos } });
        },
        focus: function () { cmView.focus(); },
        setRangeText: function (text, start, end, mode) {
            cmView.dispatch({ changes: { from: start, to: end, insert: text } });
            if (mode === "end") {
                const newPos = start + text.length;
                cmView.dispatch({ selection: { anchor: newPos } });
            } else if (mode === "select") {
                cmView.dispatch({ selection: { anchor: start, head: start + text.length } });
            }
        },
    };

    return adapter;
};
