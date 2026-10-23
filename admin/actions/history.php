<?php

declare(strict_types=1);

// Record the current file, then restore the selected version.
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

    // Record the current version before overwriting.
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
        // Return the restored content's hash as the next save baseline.
        'contentHash' => sha1($oldContent),
    ]);
}

// Restore the last deleted version to its original path; refuse to overwrite an existing
// file. The path and hash must match the journal's newest entry for that path, and that
// entry must be a delete, so clients cannot write arbitrary blobs to arbitrary names.
function editor_action_deleted_restore(array $payload, string $contentDir): void
{
    $path = editor_normalize_restore_path((string) ($payload['path'] ?? ''));
    $hash = (string) ($payload['hash'] ?? '');

    // Reject paths that could escape staging, hide as dotfiles, or touch plugin data.
    if ($path === null) {
        editor_error_response('Invalid file path.', 400, 'restoring deleted file');
        return;
    }
    $absolute = rtrim($contentDir, '/') . '/' . $path;
    if (is_file($absolute)) {
        editor_error_response('A file already exists at that path.', 400, 'restoring deleted ' . $path);
        return;
    }
    $latest = history_latest_entry($path);
    if ($latest === null || ($latest['event'] ?? '') !== 'delete' || $latest['hash'] !== $hash) {
        editor_error_response('That file is not in the trash.', 400, 'restoring deleted ' . $path);
        return;
    }
    if (!history_is_valid_hash($hash) || !is_file(history_blob_path($hash))) {
        editor_error_response('Version not found.', 404, 'restoring deleted ' . $path);
        return;
    }

    // Restore the blob atomically and journal the restoration.
    if (!publish_install_file(history_blob_path($hash), $absolute)) {
        editor_error_response('Could not restore file.', 500, 'restoring deleted ' . $path);
        return;
    }
    history_record($absolute, $path, 'restore');

    editor_log('Restored deleted file ' . $path);
    editor_json_response(['ok' => true, 'path' => $path]);
}

// List a page's current, saved, and published versions, newest first.
function editor_action_history_list(array $payload, string $contentDir): void
{
    $requestedPath = (string) ($_GET['path'] ?? '');
    $resolved = editor_resolve_existing_md_path($requestedPath, $contentDir);
    if ($resolved === null) {
        editor_error_response('Invalid markdown path.', 400, 'listing history for ' . $requestedPath);
        return;
    }

    // Combine pre-change versions with publish checkpoints in one timeline.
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

    // Include the current staging version, merging it with the newest stored version if
    // equal. Mark whether it matches the latest publish.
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

// List missing staging files whose latest journal entry is a delete.
function editor_action_deleted_list(array $payload, string $contentDir): void
{
    // Walk the journal oldest-first so the last entry per path wins
    $latest = [];
    foreach (history_journal_entries() as $entry) {
        $latest[$entry['path']] = $entry;
    }

    $deleted = [];
    foreach ($latest as $path => $entry) {
        // Only list what deleted-restore would accept (no dotfiles or plugin data).
        if (($entry['event'] ?? '') !== 'delete' || editor_normalize_restore_path((string) $path) === null) {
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
