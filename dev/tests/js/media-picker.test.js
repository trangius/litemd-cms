const fs = require('fs');
const path = require('path');
const { loadScripts, setupEditorConfig } = require('./setup');

const image = path => ({ path, name: path.split('/').pop(), size: 100 });
const listing = { images: ['first.jpg', 'second.jpg', 'folder/third.jpg'].map(image), folders: ['folder'] };
const flush = async () => { for (let i = 0; i < 12; i++) await Promise.resolve(); };
const query = selector => document.querySelector(selector);
const clickFile = name => query('[data-path="' + name + '"]').click();
const confirm = () => query('.media-picker-actions .create-modal-btn-primary');
let apiGet;

beforeEach(() => {
    document.body.innerHTML = '';
    setupEditorConfig();
    loadScripts('editor-utils.js', 'file-browser.js');
    apiGet = jest.spyOn(window.EditorUtils, 'apiGet').mockResolvedValue(listing);
    jest.spyOn(window.EditorUtils, 'handleError').mockImplementation(() => {});
    loadScripts('media-picker.js');
});

function open(options = {}) {
    const callback = jest.fn();
    window.openMediaPicker(Object.assign({
        listAction: 'images-list', listKey: 'images', rootLabel: 'images',
        baseUrl: '/admin/staging/images/', showThumbnails: true, multiple: true,
        buttons: [{ label: 'Add', callback }],
    }, options));
    return callback;
}

test('multiple selection toggles on click and keeps order across folders and search', async () => {
    const callback = open();
    await flush();
    expect(confirm().disabled).toBe(true);
    clickFile('second.jpg');
    clickFile('first.jpg');
    clickFile('second.jpg');
    clickFile('second.jpg');
    query('.fb-folder-item[data-folder="folder"]').click();
    clickFile('folder/third.jpg');
    query('.breadcrumb-item[data-folder=""]').click();
    const search = query('.fb-search');
    search.click();
    search.value = 'first';
    search.dispatchEvent(new Event('input'));
    expect(query('[data-path="first.jpg"]').classList.contains('selected')).toBe(true);
    expect(query('.media-picker-selected-name').textContent).toBe('3 selected');
    expect(query('.media-picker-form').hidden).toBe(true);
    confirm().click();
    expect(callback).toHaveBeenCalledWith(['first.jpg', 'second.jpg', 'folder/third.jpg'], '', '');
});

test('deselecting everything disables confirmation and reopening clears selection', async () => {
    const callback = open();
    await flush();
    clickFile('first.jpg');
    clickFile('first.jpg');
    expect(confirm().disabled).toBe(true);
    clickFile('second.jpg');
    query('.media-picker-cancel-btn').click();
    expect(callback).not.toHaveBeenCalled();
    open();
    await flush();
    expect(confirm().disabled).toBe(true);
    expect(query('.media-picker-preview-row').hidden).toBe(true);
});

test('single selection still returns a path, description and width, including modifier clicks', async () => {
    const callback = open({ multiple: false, showWidth: true, defaultWidth: '250px' });
    await flush();
    clickFile('first.jpg');
    query('.media-picker-desc').value = 'My description';
    query('[data-path="second.jpg"]').dispatchEvent(new MouseEvent('click', { bubbles: true, ctrlKey: true }));
    query('.media-picker-width-check').click();
    expect(query('.media-picker-form').hidden).toBe(false);
    expect(query('.media-picker-thumb').getAttribute('src')).toBe('/admin/staging/images/second.jpg');
    confirm().click();
    expect(callback).toHaveBeenCalledWith('second.jpg', 'My description', '250px');
});

test('late responses from a closed picker cannot overwrite a newly opened picker', async () => {
    let resolveOld;
    apiGet.mockImplementationOnce(() => new Promise(resolve => { resolveOld = resolve; }));
    open();
    query('.modal-close').click();
    const callback = open();
    await flush();
    clickFile('second.jpg');
    resolveOld({ images: [image('stale.jpg')], folders: [] });
    await flush();
    expect(query('[data-path="stale.jpg"]')).toBeNull();
    confirm().click();
    expect(callback).toHaveBeenCalledWith(['second.jpg'], '', '');
});

test('uploads join the existing selection and refresh removes missing files', async () => {
    const callback = open();
    await flush();
    clickFile('first.jpg');
    clickFile('second.jpg');
    jest.spyOn(window.EditorUtils, 'uploadMedia').mockResolvedValue({ path: 'new.jpg' });
    apiGet.mockResolvedValue({ images: [image('second.jpg'), image('new.jpg')], folders: [] });
    const input = query('.fb-upload-input');
    Object.defineProperty(input, 'files', { value: [new File(['data'], 'new.jpg', { type: 'image/jpeg' })] });
    input.dispatchEvent(new Event('change'));
    await flush();
    confirm().click();
    expect(callback).toHaveBeenCalledWith(['second.jpg', 'new.jpg'], '', '');
});

test('Gallery uses the picker and preserves descriptions and order without adding duplicates', async () => {
    document.body.innerHTML = fs.readFileSync(path.resolve(__dirname, '../../../plugins/gallery/admin/page.php'), 'utf8');
    apiGet.mockImplementation(({ action }) => Promise.resolve(action === 'gallery-list'
        ? { galleries: [{ slug: 'test', imageCount: 1 }] }
        : action === 'gallery-get' ? { gallery: { images: [{ src: 'images/second.jpg', description: 'Original' }] } } : listing));
    const apiPost = jest.spyOn(window.EditorUtils, 'apiPost').mockResolvedValue({ ok: true });
    loadScripts('../plugins/gallery/admin/page.js');
    await flush();
    query('.gallery-list-item').click();
    await flush();
    query('.gallery-card-info input').value = 'Edited';
    query('#gallery-add-btn').click();
    await flush();
    clickFile('first.jpg');
    clickFile('second.jpg');
    query('.fb-folder-item[data-folder="folder"]').click();
    clickFile('folder/third.jpg');
    confirm().click();
    query('#gallery-save-btn').click();
    expect(apiPost).toHaveBeenCalledWith('gallery-save', expect.objectContaining({
        slug: 'test', images: [
            { src: 'images/second.jpg', description: 'Edited' },
            { src: 'images/first.jpg', description: '' },
            { src: 'images/folder/third.jpg', description: '' },
        ],
    }));
    expect(query('.gallery-image-card img').getAttribute('src')).toBe('/admin/staging/images/second.jpg');
});
