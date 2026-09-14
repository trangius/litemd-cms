const fs = require('fs');
const path = require('path');
const { loadScripts } = require('./setup');

// Exercise the real editor IIFE, replacing only startup with access to its
// operations. CodeMirror's document adapter is mocked; save/draft logic is not.
function startEditor() {
    document.body.innerHTML = '<div class="editor-panes"><textarea id="editor-text"></textarea></div>'
        + '<span id="current-file"></span><span id="dirty-indicator"></span>'
        + '<button id="save-btn"></button><button id="history-btn"></button>'
        + '<button id="toggle-preview-btn"><span class="toggle-label"></span></button>'
        + '<iframe id="preview-frame"></iframe>';
    window.EDITOR_CONFIG = { storagePrefix: 'test', csrfToken: 'csrf' };
    loadScripts('editor-utils.js');
    const apiPost = jest.fn(action => Promise.resolve(action === 'save'
        ? { contentHash: 'saved-hash', unchanged: true } : { html: '', meta: {} }));
    window.EditorUtils.apiPost = apiPost;
    window.EditorUtils.apiGet = jest.fn(() => Promise.resolve({ files: [] }));
    window.loadLogTail = jest.fn();
    window.FileBrowser = function () {
        this.render = this.setActivePath = this.setSelectedPaths = this.setData = jest.fn();
    };
    function editorState(options) {
        const text = options.doc;
        return { doc: { toString: () => text, length: text.length },
            selection: { main: { from: 0, to: 0 } }, extensions: options.extensions };
    }
    class View {
        constructor(options) { this.state = options.state; }
        setState(state) { this.state = state; }
        dispatch(transaction) {
            if (!transaction.changes) return;
            this.state = editorState({ doc: transaction.changes.insert, extensions: this.state.extensions });
            for (const extension of this.state.extensions) {
                if (extension && extension.listener) extension.listener({ docChanged: true });
            }
        }
    }
    View.updateListener = { of: listener => ({ listener }) };
    window.CM = { EditorView: View, EditorState: { create: editorState },
        markdown: () => [], syntaxHighlighting: () => [], createCustomTagPlugin: () => [],
        keymap: { of: () => [] } };
    const source = fs.readFileSync(path.resolve(__dirname, '../../../admin/pages-editor.js'), 'utf8');
    (0, eval)(source.replace('    init();', '    window.pageTest = { state, elements, buildTab, activateTab, saveCurrent, writeDraft, loadDraft, handleSaveConflict, resolveConflictSave, getConflict: () => conflict };'));
    return { ...window.pageTest, apiPost };
}

let editor;
beforeEach(() => {
    jest.useFakeTimers();
    localStorage.clear();
    editor = startEditor();
});
afterEach(() => { jest.clearAllTimers(); jest.useRealTimers(); });

function addTab(name, content = 'original', hash = 'original-hash') {
    const tab = editor.buildTab(name, content, hash);
    editor.state.tabs.push(tab);
    editor.activateTab(name);
    return tab;
}
function pendingSave() {
    let resolve, reject;
    editor.apiPost.mockImplementation(action => action === 'save'
        ? new Promise((yes, no) => { resolve = yes; reject = no; })
        : Promise.resolve({ html: '', meta: {} }));
    const promise = editor.saveCurrent();
    return { promise, resolve: response => resolve(response || { contentHash: 'saved-hash', unchanged: true }), reject: err => reject(err) };
}

test('restored drafts keep their original ancestor after another editor saves', () => {
    addTab('a.md');
    editor.elements.editorText.value = 'my draft';
    editor.writeDraft('a.md', 'my draft');
    const restored = editor.buildTab('a.md', 'another editor changed this', 'new-server-hash');
    expect(restored.baseline).toBe('original');
    expect(restored.baseHash).toBe('original-hash');
    expect(restored.cmState.doc.toString()).toBe('my draft');
});

test('legacy drafts require an explicit merge instead of assuming a current baseline', async () => {
    localStorage.setItem('test.editor.draft.a.md', JSON.stringify({ content: 'old draft' }));
    const tab = addTab('a.md', 'new server content', 'current-hash');
    expect(tab.baseHash).not.toBe('current-hash');
    expect(tab.baseline).toBeNull();
    const save = pendingSave();
    save.reject({ status: 409, payload: { conflict: true, serverContent: 'new server content', serverHash: 'current-hash' } });
    await save.promise;
    expect(editor.getConflict().clashes[0]).toMatchObject({ mine: ['old draft'], server: ['new server content'] });
    expect(editor.apiPost.mock.calls.filter(c => c[0] === 'save')).toHaveLength(1);
});

test('saving A while switching to B leaves B dirty and saveable', async () => {
    const a = addTab('a.md');
    editor.elements.editorText.value = 'saved A';
    const save = pendingSave();
    const b = addTab('b.md');
    editor.elements.editorText.value = 'unsaved B';
    save.resolve();
    await save.promise;
    expect(a.dirty).toBe(false);
    expect(b.dirty).toBe(true);
    expect(editor.elements.saveButton.disabled).toBe(false);
    expect(editor.elements.editorText.value).toBe('unsaved B');
});

test('typing during a save preserves newer content and its updated draft baseline', async () => {
    const tab = addTab('a.md');
    editor.elements.editorText.value = 'sent content';
    const save = pendingSave();
    editor.elements.editorText.value = 'newer unsaved content';
    save.resolve();
    await save.promise;
    expect(tab.dirty).toBe(true);
    expect(editor.loadDraft('a.md')).toMatchObject({ content: 'newer unsaved content', baseline: 'sent content', baseHash: 'saved-hash' });
    expect(editor.elements.saveButton.disabled).toBe(false);
});

test('duplicate save requests are suppressed and a failure leaves the tab editable', async () => {
    const tab = addTab('a.md');
    editor.elements.editorText.value = 'unsaved';
    const save = pendingSave();
    await editor.saveCurrent();
    expect(editor.apiPost.mock.calls.filter(c => c[0] === 'save')).toHaveLength(1);
    save.reject(new Error('offline'));
    await expect(save.promise).rejects.toThrow('offline');
    expect(tab.dirty).toBe(true);
    expect(tab.saving).toBe(false);
    expect(editor.elements.saveButton.disabled).toBe(false);
});

test('a replaced tab does not inherit an older tab save response', async () => {
    addTab('a.md');
    editor.elements.editorText.value = 'old tab edits';
    const save = pendingSave();
    editor.state.tabs = [];
    editor.state.activeTab = null;
    const replacement = addTab('a.md', 'replacement', 'replacement-hash');
    editor.elements.editorText.value = 'replacement edits';
    save.resolve();
    await save.promise;
    expect(replacement.baseHash).toBe('replacement-hash');
    expect(replacement.dirty).toBe(true);
});

test('conflict handling includes edits made while awaiting the response', async () => {
    addTab('a.md');
    editor.elements.editorText.value = 'sent content';
    const save = pendingSave();
    editor.elements.editorText.value = 'latest content';
    save.reject({ status: 409, payload: { conflict: true, serverContent: 'server change', serverHash: 'new-hash' } });
    await save.promise;
    expect(editor.getConflict().clashes[0].mine).toEqual(['latest content']);
    expect(editor.getConflict().serverContent).toBe('server change');
});

test('a resolved conflict adopts the server ancestor before retrying', async () => {
    const tab = addTab('a.md');
    editor.elements.editorText.value = 'my version';
    const save = pendingSave();
    save.reject({ status: 409, payload: { conflict: true, serverContent: 'server version', serverHash: 'server-hash' } });
    await save.promise;
    editor.apiPost.mockImplementation(() => Promise.resolve({ contentHash: 'merged-hash', unchanged: true }));
    editor.resolveConflictSave();
    expect(tab.baseline).toBe('server version');
    expect(editor.loadDraft('a.md')).toMatchObject({ baseline: 'server version', baseHash: 'server-hash' });
    expect(editor.apiPost).toHaveBeenLastCalledWith('save', expect.objectContaining({ baseHash: 'server-hash', content: 'my version' }));
    await Promise.resolve();
    expect(tab.baseHash).toBe('merged-hash');
});
