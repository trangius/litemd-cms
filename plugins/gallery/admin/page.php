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
