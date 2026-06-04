<style>
/* Glossary admin layout — a single editable word/description list */
.glossary-area {
    flex: 1;
    overflow-y: auto;
    padding: 1.25rem;
    max-width: 800px;
}
.glossary-hint {
    font-size: 0.82rem;
    color: var(--text-muted);
    margin-bottom: 1rem;
}
.glossary-hint code {
    background: var(--bg-surface);
    border: 1px solid var(--border);
    border-radius: 3px;
    padding: 0.05rem 0.3rem;
}

/* One row per term: word input + description input + remove button */
.glossary-rows {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin-bottom: 1rem;
}
.glossary-row {
    display: flex;
    align-items: flex-start;
    gap: 0.5rem;
}
.glossary-row input,
.glossary-row textarea {
    padding: 0.4rem 0.6rem;
    font-size: 0.85rem;
    border: 1px solid var(--border-input);
    border-radius: 4px;
    background: var(--bg-body);
    color: var(--text-strong);
    font-family: inherit;
}
.glossary-row .glossary-word {
    width: 180px;
    flex-shrink: 0;
}
.glossary-row .glossary-desc {
    flex: 1;
    resize: vertical;
    min-height: 2.1rem;
}
.glossary-row-remove {
    background: none;
    border: none;
    color: var(--text-faint);
    cursor: pointer;
    font-size: 1.1rem;
    padding: 0.3rem;
    flex-shrink: 0;
}
.glossary-row-remove:hover {
    color: var(--danger-accent);
}
.glossary-empty {
    color: var(--text-muted);
    font-size: 0.82rem;
    padding: 0.5rem 0;
}

/* Action buttons under the list */
.glossary-actions {
    display: flex;
    gap: 0.5rem;
}
</style>

<div class="glossary-area">
    <p class="glossary-hint">
        Write <code>^word^</code> in a page to show its description as a hover tooltip.
        Use <code>^word|Display text^</code> to show different text (e.g. capitalized or plural)
        while looking up the same word.
    </p>

    <div class="glossary-rows" id="glossary-rows"></div>

    <div class="glossary-actions">
        <button class="advanced-btn advanced-btn-small" id="glossary-add-btn">+ Add Word</button>
        <button class="advanced-btn advanced-btn-primary advanced-btn-small" id="glossary-save-btn">Save</button>
    </div>
</div>
