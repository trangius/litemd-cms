<?php

declare(strict_types=1);

// Restore an old version: record the current file in the version store
// first, then overwrite it with the old version's content.
function editor_action_history_restore(array $payload, string $contentDir): void
{
    $path = (string) ($payload['path'] ?? '');
    $hash = (string) ($payload['hash'] ?? '');

    // Validate the current file
    $resolved = editor_resolve_existing_md_path($path, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400, 'restoring ' . $path);
        return;
    }

    // Read the old version's content from the blob store
    $oldContent = history_get_blob($hash);
    if ($oldContent === null) {
        editor_error_response('Version not found.', 404, 'restoring ' . $resolved['relative']);
        return;
    }

    // Record the current version before overwriting, so nothing is lost
    if (history_record($resolved['absolute'], $resolved['relative']) === null) {
        editor_error_response('Could not record current version before restoring.', 500, 'restoring ' . $resolved['relative']);
        return;
    }

    // Overwrite current file with the old version
    if (!write_atomic($resolved['absolute'], $oldContent)) {
        editor_error_response('Could not restore file.', 500, 'restoring ' . $resolved['relative']);
        return;
    }

    editor_log('Restored ' . $resolved['relative'] . ' from version ' . substr($hash, 0, 8));
    editor_json_response([
        'ok' => true,
        'path' => $resolved['relative'],
        'content' => $oldContent,
        // The staging file is now this content — hand back its hash so the
        // editor can update its conflict baseline (avoids a false conflict
        // on the next save).
        'contentHash' => sha1($oldContent),
    ]);
}

// Restore a deleted file from the trash: write its last journaled content
// back to its original path. Non-destructive — refuses if the path exists.
function editor_action_deleted_restore(array $payload, string $contentDir): void
{
    $path = (string) ($payload['path'] ?? '');
    $hash = (string) ($payload['hash'] ?? '');

    // Conservative path validation (same character rules as uploads/moves);
    // the charset plus the .. check keeps the target inside staging
    if ($path === '' || $path[0] === '/' || strpos($path, '..') !== false || preg_match('#[^a-zA-Z0-9._/-]#', $path)) {
        editor_error_response('Invalid file path.', 400, 'restoring deleted file');
        return;
    }
    $absolute = rtrim($contentDir, '/') . '/' . $path;
    if (is_file($absolute)) {
        editor_error_response('A file already exists at that path.', 400, 'restoring deleted ' . $path);
        return;
    }
    if (!history_is_valid_hash($hash) || !is_file(history_blob_path($hash))) {
        editor_error_response('Version not found.', 404, 'restoring deleted ' . $path);
        return;
    }

    // Copy the blob back into place (binary-safe, tmp + rename), then
    // journal the restoration so the page's timeline shows it came back
    if (!publish_install_file(history_blob_path($hash), $absolute)) {
        editor_error_response('Could not restore file.', 500, 'restoring deleted ' . $path);
        return;
    }
    history_record($absolute, $path, 'restore');

    editor_log('Restored deleted file ' . $path);
    editor_json_response(['ok' => true, 'path' => $path]);
}

// List all stored versions for a specific .md file, newest first
function editor_action_history_list(array $payload, string $contentDir): void
{
    $requestedPath = (string) ($_GET['path'] ?? '');
    $resolved = editor_resolve_existing_md_path($requestedPath, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400, 'listing history for ' . $requestedPath);
        return;
    }

    // One timeline per page: journal entries (saves/deletes/rollbacks)
    // merged with publish checkpoints — the file's content at each publish,
    // which the journal alone wouldn't hold (it records pre-change
    // versions, so the version that went live may never appear in it).
    $versions = [];
    foreach (history_journal_entries($resolved['relative']) as $entry) {
        $versions[] = [
            'hash'  => $entry['hash'],
            'ts'    => (int) ($entry['ts'] ?? 0),
            'date'  => date('Y-m-d H:i:s', (int) ($entry['ts'] ?? 0)),
            'size'  => (int) ($entry['size'] ?? 0),
            'event' => (string) ($entry['event'] ?? 'save'),
        ];
    }
    foreach (publish_list_manifests() as $manifest) {
        $hash = $manifest['files'][$resolved['relative']] ?? null;
        if ($hash === null) {
            continue;
        }
        $blobPath = history_blob_path($hash);
        $versions[] = [
            'hash'    => $hash,
            'ts'      => (int) ($manifest['ts'] ?? 0),
            'date'    => date('Y-m-d H:i:s', (int) ($manifest['ts'] ?? 0)),
            'size'    => is_file($blobPath) ? (int) filesize($blobPath) : 0,
            'event'   => 'publish',
            'message' => (string) ($manifest['message'] ?? ''),
        ];
    }

    // Newest first across both sources
    usort($versions, function ($a, $b) {
        return $b['ts'] - $a['ts'];
    });

    // Mark the file's current state. The journal only records pre-change
    // snapshots, so the newest (possibly unpublished) version would
    // otherwise never appear in the timeline. When the newest stored
    // version already holds the current content (common right after a
    // publish or a restore), it is tagged instead of duplicated.
    // 'published' tells the client whether this exact content is what
    // the last publish put live.
    $currentRaw = file_get_contents($resolved['absolute']);
    if ($currentRaw !== false) {
        $currentHash = sha1($currentRaw);
        $lastManifest = publish_last_manifest();
        $isPublished = ($lastManifest['files'][$resolved['relative']] ?? null) === $currentHash;
        if (!empty($versions) && $versions[0]['hash'] === $currentHash) {
            $versions[0]['current'] = true;
            $versions[0]['published'] = $isPublished;
        } else {
            $currentTs = (int) (filemtime($resolved['absolute']) ?: time());
            array_unshift($versions, [
                'hash'      => $currentHash,
                'ts'        => $currentTs,
                'date'      => date('Y-m-d H:i:s', $currentTs),
                'size'      => strlen($currentRaw),
                'event'     => 'current',
                'current'   => true,
                'published' => $isPublished,
            ]);
        }
    }

    editor_json_response([
        'ok' => true,
        'path' => $resolved['relative'],
        'versions' => $versions,
    ]);
}

// List deleted files that can be restored: paths whose latest journal
// entry is a delete and which no longer exist in staging. Powers the
// "Deleted files" trash modal.
function editor_action_deleted_list(array $payload, string $contentDir): void
{
    // Walk the journal oldest-first so the last entry per path wins
    $latest = [];
    foreach (history_journal_entries() as $entry) {
        $latest[$entry['path']] = $entry;
    }

    $deleted = [];
    foreach ($latest as $path => $entry) {
        if (($entry['event'] ?? '') !== 'delete') {
            continue;
        }
        // Deleted but later recreated — its past lives in normal history
        if (is_file(rtrim($contentDir, '/') . '/' . $path)) {
            continue;
        }
        $deleted[] = [
            'path' => $path,
            'hash' => $entry['hash'],
            'ts'   => (int) ($entry['ts'] ?? 0),
            'date' => date('Y-m-d H:i:s', (int) ($entry['ts'] ?? 0)),
            'size' => (int) ($entry['size'] ?? 0),
        ];
    }
    usort($deleted, function ($a, $b) {
        return $b['ts'] - $a['ts'];
    });

    editor_json_response(['ok' => true, 'deleted' => $deleted]);
}

// Get the content of a specific stored version by blob hash (read-only)
function editor_action_history_get(array $payload, string $contentDir): void
{
    $hash = (string) ($_GET['hash'] ?? '');
    $content = history_get_blob($hash);
    if ($content === null) {
        editor_error_response('Version not found.', 404, 'getting version');
        return;
    }
    editor_json_response([
        'ok' => true,
        'hash' => $hash,
        'content' => $content,
    ]);
}

return [
    'POST history-restore' => ['handler' => 'editor_action_history_restore', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST deleted-restore' => ['handler' => 'editor_action_deleted_restore', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET history-list' => ['handler' => 'editor_action_history_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET deleted-list' => ['handler' => 'editor_action_deleted_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET history-get' => ['handler' => 'editor_action_history_get', 'roles' => ['editor', 'admin', 'superadmin']],
];
