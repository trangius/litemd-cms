<style>
/* Gallery admin layout — sidebar list + editor panel */
.gallery-layout {
    display: flex;
    flex: 1;
    overflow: hidden;
}
.gallery-sidebar {
    width: 240px;
    flex-shrink: 0;
    border-right: 1px solid var(--border);
    overflow-y: auto;
    padding: 0.75rem;
    background: var(--bg-surface);
}
.gallery-editor-area {
    flex: 1;
    overflow-y: auto;
    padding: 1.25rem;
}

/* Gallery list in sidebar */
.gallery-list-item {
    display: block;
    width: 100%;
    text-align: left;
    padding: 0.5rem 0.65rem;
    margin-bottom: 0.25rem;
    background: none;
    border: 1px solid transparent;
    border-radius: 4px;
    cursor: pointer;
    font-size: 0.85rem;
    color: var(--text-strong);
}
.gallery-list-item:hover {
    background: var(--bg-hover, #f0f0f0);
}
.gallery-list-item.is-active {
    background: var(--primary);
    color: #fff;
    border-color: var(--primary);
}
.gallery-list-item .gallery-list-count {
    font-size: 0.75rem;
    opacity: 0.7;
}
.gallery-list-empty {
    color: var(--text-muted);
    font-size: 0.82rem;
    padding: 0.5rem;
}
.gallery-create-btn {
    width: 100%;
    padding: 0.45rem;
    margin-bottom: 0.75rem;
    font-size: 0.82rem;
    background: var(--primary);
    color: #fff;
    border: none;
    border-radius: 4px;
    cursor: pointer;
}
.gallery-create-btn:hover {
    opacity: 0.9;
}

/* Editor header with title and actions */
.gallery-editor-header {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    margin-bottom: 1rem;
}
.gallery-editor-header h3 {
    margin: 0;
    flex: 1;
}
.gallery-editor-slug {
    font-size: 0.8rem;
    color: var(--text-muted);
    margin-bottom: 1rem;
}

/* Image cards in the editor */
.gallery-images {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin-bottom: 1rem;
}
.gallery-image-card {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    padding: 0.5rem;
    background: var(--bg-surface);
    border: 1px solid var(--border);
    border-radius: 4px;
}
.gallery-image-card img {
    width: 80px;
    height: 60px;
    object-fit: cover;
    border-radius: 3px;
    flex-shrink: 0;
}
.gallery-image-card .gallery-card-info {
    flex: 1;
    min-width: 0;
}
.gallery-image-card .gallery-card-path {
    font-size: 0.75rem;
    color: var(--text-muted);
    margin-bottom: 0.25rem;
    word-break: break-all;
}
.gallery-image-card input {
    width: 100%;
    padding: 0.3rem 0.5rem;
    font-size: 0.82rem;
    border: 1px solid var(--border-input);
    border-radius: 3px;
    background: var(--bg-body);
    color: var(--text-strong);
}
.gallery-card-drag {
    cursor: grab;
    color: var(--text-faint);
    font-size: 1.1rem;
    padding: 0 0.25rem;
    flex-shrink: 0;
}
.gallery-card-drag:active {
    cursor: grabbing;
}
.gallery-card-remove {
    background: none;
    border: none;
    color: var(--text-faint);
    cursor: pointer;
    font-size: 1.1rem;
    padding: 0.25rem;
    flex-shrink: 0;
}
.gallery-card-remove:hover {
    color: var(--danger-accent);
}

/* Editor action buttons */
.gallery-editor-actions {
    display: flex;
    gap: 0.5rem;
    margin-top: 0.75rem;
}

/* Image picker modal */
.gallery-picker-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.4);
    z-index: 1000;
    align-items: center;
    justify-content: center;
}
.gallery-picker-overlay.is-open {
    display: flex;
}
.gallery-picker {
    background: var(--bg-surface);
    border-radius: 8px;
    width: 90%;
    max-width: 700px;
    max-height: 80vh;
    display: flex;
    flex-direction: column;
    box-shadow: 0 8px 30px rgba(0,0,0,0.2);
}
.gallery-picker-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0.75rem 1rem;
    border-bottom: 1px solid var(--border);
}
.gallery-picker-header h3 {
    margin: 0;
    font-size: 1rem;
}
.gallery-picker-close {
    background: none;
    border: none;
    font-size: 1.3rem;
    cursor: pointer;
    color: var(--text-muted);
}
.gallery-picker-path {
    padding: 0.4rem 1rem;
    font-size: 0.78rem;
    color: var(--text-muted);
    border-bottom: 1px solid var(--border);
}
.gallery-picker-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
    gap: 0.5rem;
    padding: 1rem;
    overflow-y: auto;
    flex: 1;
}
.gallery-picker-item {
    cursor: pointer;
    border: 2px solid transparent;
    border-radius: 4px;
    overflow: hidden;
    position: relative;
}
.gallery-picker-item img {
    width: 100%;
    height: 90px;
    object-fit: cover;
    display: block;
}
.gallery-picker-item.is-selected {
    border-color: var(--primary);
}
.gallery-picker-item.is-selected::after {
    content: "\2713";
    position: absolute;
    top: 4px;
    right: 4px;
    background: var(--primary);
    color: #fff;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.7rem;
}
.gallery-picker-folder {
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.5rem;
    border: 1px solid var(--border);
    border-radius: 4px;
    font-size: 0.82rem;
    color: var(--text-strong);
    background: var(--bg-body);
}
.gallery-picker-folder:hover {
    background: var(--bg-hover, #f0f0f0);
}
.gallery-picker-footer {
    display: flex;
    justify-content: flex-end;
    gap: 0.5rem;
    padding: 0.75rem 1rem;
    border-top: 1px solid var(--border);
}
</style>

<div class="gallery-layout">
    <!-- Sidebar: gallery list -->
    <aside class="gallery-sidebar">
        <button class="gallery-create-btn" id="gallery-create-btn">+ New Gallery</button>
        <div id="gallery-list"></div>
    </aside>

    <!-- Editor area -->
    <section class="gallery-editor-area">
        <div id="gallery-editor-empty">
            <p class="gallery-list-empty">Select a gallery or create a new one.</p>
        </div>
        <div id="gallery-editor" hidden>
            <div class="gallery-editor-header">
                <h3 id="gallery-editor-title"></h3>
                <button class="advanced-btn advanced-btn-danger advanced-btn-small" id="gallery-delete-btn">Delete</button>
            </div>
            <div class="gallery-editor-slug" id="gallery-editor-slug"></div>
            <div class="gallery-images" id="gallery-images"></div>
            <div class="gallery-editor-actions">
                <button class="advanced-btn advanced-btn-small" id="gallery-add-btn">+ Add Images</button>
                <button class="advanced-btn advanced-btn-primary advanced-btn-small" id="gallery-save-btn">Save</button>
            </div>
        </div>
    </section>
</div>

<!-- Image picker modal -->
<div class="gallery-picker-overlay" id="gallery-picker-overlay">
    <div class="gallery-picker">
        <div class="gallery-picker-header">
            <h3>Pick Images</h3>
            <button class="gallery-picker-close" id="gallery-picker-close">&times;</button>
        </div>
        <div class="gallery-picker-path" id="gallery-picker-path">images/</div>
        <div class="gallery-picker-grid" id="gallery-picker-grid"></div>
        <div class="gallery-picker-footer">
            <button class="advanced-btn advanced-btn-small" id="gallery-picker-cancel">Cancel</button>
            <button class="advanced-btn advanced-btn-primary advanced-btn-small" id="gallery-picker-add">Add Selected</button>
        </div>
    </div>
</div>
