<?php

declare(strict_types=1);

use LiteMD\MenuLoader;
use LiteMD\MarkdownRenderer;

// Publish the staging tree to the public site as a whole-site snapshot,
// recording a manifest with the admin-supplied message
function editor_action_publish(array $payload, string $contentDir): void
{
    $message = trim((string) ($payload['message'] ?? ''));
    $user = editor_current_user();
    $author = $user['username'] ?? 'unknown';

    $result = publish_run($message, $author);
    if (!$result['ok']) {
        editor_error_response($result['error'] ?? 'Publish failed.', 500, 'publishing');
        return;
    }

    if ($result['noChanges']) {
        editor_log('Publish: no changes (public site verified in sync)');
    } else {
        $c = $result['changes'];
        editor_log('Published ' . $result['id'] . ': '
            . count($c['added']) . ' added, '
            . count($c['modified']) . ' modified, '
            . count($c['deleted']) . ' deleted'
            . ($message !== '' ? ' — ' . $message : ''));
    }
    editor_json_response($result);
}

// Restore a published state into staging (public stays untouched). The
// admin reviews the result in the staging preview and publishes when happy.
function editor_action_publish_rollback(array $payload, string $contentDir): void
{
    $manifest = publish_get_manifest((string) ($payload['id'] ?? ''));
    if ($manifest === null) {
        editor_error_response('Publish not found.', 404, 'rolling back');
        return;
    }

    $result = publish_rollback($manifest);
    if (!$result['ok']) {
        editor_error_response('Some files could not be restored: ' . implode(', ', array_slice($result['failed'], 0, 5)), 500, 'rolling back to ' . $manifest['id']);
        return;
    }

    editor_log('Restored staging to publish ' . $manifest['id']
        . ' (' . $result['restored'] . ' restored, ' . $result['deleted'] . ' deleted)');
    editor_json_response($result);
}

// List all publishes, newest first, with per-publish change counts.
// Used by the publish history page.
function editor_action_publish_list(array $payload, string $contentDir): void
{
    $list = [];
    foreach (array_reverse(publish_list_manifests()) as $m) {
        $c = $m['changes'] ?? [];
        $list[] = [
            'id'      => $m['id'] ?? '',
            'ts'      => $m['ts'] ?? 0,
            'date'    => date('Y-m-d H:i:s', (int) ($m['ts'] ?? 0)),
            'author'  => $m['author'] ?? '',
            'message' => $m['message'] ?? '',
            'total'   => count($m['files'] ?? []),
            'counts'  => [
                'added'    => count($c['added'] ?? []),
                'modified' => count($c['modified'] ?? []),
                'deleted'  => count($c['deleted'] ?? []),
            ],
        ];
    }
    editor_json_response(['ok' => true, 'publishes' => $list]);
}

// Return one publish's full change lists (added/modified/deleted paths).
// Used when a history row is expanded.
function editor_action_publish_get(array $payload, string $contentDir): void
{
    $manifest = publish_get_manifest((string) ($_GET['id'] ?? ''));
    if ($manifest === null) {
        editor_error_response('Publish not found.', 404, 'getting publish');
        return;
    }
    editor_json_response([
        'ok'      => true,
        'id'      => $manifest['id'],
        'changes' => $manifest['changes'] ?? ['added' => [], 'modified' => [], 'deleted' => []],
    ]);
}

// Diff one file between a publish and its predecessor. Only text formats
// are diffed; everything else is reported as binary.
function editor_action_publish_diff(array $payload, string $contentDir): void
{
    $manifest = publish_get_manifest((string) ($_GET['id'] ?? ''));
    if ($manifest === null) {
        editor_error_response('Publish not found.', 404, 'diffing publish');
        return;
    }
    $path = (string) ($_GET['path'] ?? '');
    $previous = publish_previous_manifest($manifest['id']);

    $newHash = $manifest['files'][$path] ?? null;
    $oldHash = $previous['files'][$path] ?? null;
    if ($newHash === null && $oldHash === null) {
        editor_error_response('File not part of this publish.', 404, 'diffing publish');
        return;
    }

    // Only diff known text formats — images and other media are binary
    $textExtensions = ['md', 'menu', 'txt', 'json', 'css', 'js', 'svg', 'html'];
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($ext, $textExtensions, true)) {
        editor_json_response(['ok' => true, 'path' => $path, 'binary' => true]);
    }

    $rows = publish_text_diff(
        $oldHash !== null ? history_get_blob($oldHash) : null,
        $newHash !== null ? history_get_blob($newHash) : null
    );
    editor_json_response(['ok' => true, 'path' => $path, 'binary' => false, 'rows' => $rows]);
}

// Report what would be published: changed files since the last publish
// and the last publish's summary. Used by the publish confirmation UI.
function editor_action_publish_status(array $payload, string $contentDir): void
{
    $last = publish_last_manifest();
    $changes = publish_changes(publish_scan_staging(), $last);

    // For each changed markdown page, list the menu(s) it appears in (an
    // empty array means it is in no menu). The publish dialog shows this so
    // the editor can see where each page is reachable before going live.
    // Only .md files can be referenced by menus, so others are skipped.
    $membership = editor_build_menu_membership($contentDir);
    $menus = [];
    foreach (['added', 'modified', 'deleted'] as $kind) {
        foreach ($changes[$kind] as $path) {
            if (substr(strtolower($path), -3) !== '.md') {
                continue;
            }
            $menus[$path] = $membership[strtolower(editor_normalize_menu_item_path($path))] ?? [];
        }
    }

    editor_json_response([
        'ok' => true,
        'changes' => $changes,
        'menus' => $menus,
        'lastPublish' => $last === null ? null : [
            'id'      => $last['id'] ?? '',
            'ts'      => $last['ts'] ?? 0,
            'date'    => date('Y-m-d H:i:s', (int) ($last['ts'] ?? 0)),
            'author'  => $last['author'] ?? '',
            'message' => $last['message'] ?? '',
        ],
    ]);
}

return [
    'POST publish' => ['handler' => 'editor_action_publish', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST publish-rollback' => ['handler' => 'editor_action_publish_rollback', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET publish-list' => ['handler' => 'editor_action_publish_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET publish-get' => ['handler' => 'editor_action_publish_get', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET publish-diff' => ['handler' => 'editor_action_publish_diff', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET publish-status' => ['handler' => 'editor_action_publish_status', 'roles' => ['editor', 'admin', 'superadmin']],
];
