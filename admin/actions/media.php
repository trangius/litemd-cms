<?php

declare(strict_types=1);

const EDITOR_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

// ----------------------------------------------------------------------------
// Handle file upload via multipart form data. Validates file type (if
// $allowedExts is provided), sanitizes filename, and saves to
// content/$subdir/. Used by both image and file uploads.
// ----------------------------------------------------------------------------
function handle_media_upload(string $contentDir, string $subdir, ?array $allowedExts): void
{
    $fieldName = $subdir === 'images' ? 'image' : 'file';
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        editor_error_response('No file uploaded or upload error.', 400, 'uploading to ' . $subdir);
        return;
    }

    $file = $_FILES[$fieldName];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if ($allowedExts !== null && !in_array($ext, $allowedExts, true)) {
        editor_error_response('Invalid file type. Allowed: ' . implode(', ', $allowedExts), 400, 'uploading to ' . $subdir);
        return;
    }

    // Sanitize filename
    $baseName = pathinfo($file['name'], PATHINFO_FILENAME);
    $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '-', $baseName);
    $baseName = preg_replace('/-+/', '-', trim($baseName, '-'));
    if ($baseName === '') {
        $baseName = 'file-' . time();
    }
    $finalName = $baseName . ($ext !== '' ? '.' . $ext : '');

    // Determine target directory
    $folder = (string) ($_POST['folder'] ?? '');
    $folder = normalize_slashes(trim($folder, '/'));
    if ($folder !== '' && (strpos($folder, '..') !== false || preg_match('#[^a-zA-Z0-9_/-]#', $folder))) {
        editor_error_response('Invalid folder name.', 400, 'uploading to ' . $subdir);
        return;
    }

    $baseDir = $contentDir . '/' . $subdir;
    $targetDir = $folder !== '' ? $baseDir . '/' . $folder : $baseDir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true)) {
        editor_error_response('Could not create directory.', 500, 'uploading to ' . $subdir);
        return;
    }

    $targetPath = $targetDir . '/' . $finalName;
    $relativePath = $folder !== '' ? $folder . '/' . $finalName : $finalName;

    // Avoid overwriting
    $counter = 1;
    while (is_file($targetPath)) {
        $finalName = $baseName . '-' . $counter . ($ext !== '' ? '.' . $ext : '');
        $targetPath = $targetDir . '/' . $finalName;
        $relativePath = $folder !== '' ? $folder . '/' . $finalName : $finalName;
        $counter++;
    }

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        editor_error_response('Could not save file.', 500, 'uploading ' . $subdir . '/' . $relativePath);
        return;
    }

    $destPath = $targetPath;
    editor_log('Uploaded ' . $subdir . '/' . $relativePath . ' (' . round(filesize($destPath) / 1024, 1) . ' KB)');
    editor_json_response([
        'ok' => true,
        'path' => $relativePath,
    ]);
}

// Check if a media file (image or generic file) can be safely deleted
// by verifying it is not referenced in any .md page
function editor_action_media_delete_check(array $payload, string $contentDir): void
{
    $path = (string) ($payload['path'] ?? '');
    $subdir = (string) ($payload['subdir'] ?? '');
    if ($subdir !== 'images' && $subdir !== 'files') {
        editor_error_response('Invalid subdir.', 400, 'checking media delete');
    }
    if ($path === '' || strpos($path, '..') !== false) {
        editor_error_response('Invalid file path.', 400, 'checking media delete');
        return;
    }
    $refs = editor_check_media_references($contentDir, $subdir, $path);
    if (!empty($refs)) {
        editor_error_response(basename($path) . ' is used in: ' . implode(', ', $refs) . '. Remove references first.', 400, 'checking media delete for ' . $subdir . '/' . $path);
        return;
    }
    editor_json_response(['ok' => true]);
}

// List all image files in content/images/
// List images or files using shared helper
function editor_action_images_list(array $payload, string $contentDir): void
{
    $result = editor_list_media_dir($contentDir, 'images', EDITOR_IMAGE_EXTENSIONS);
    editor_json_response(['ok' => true, 'images' => $result['files'], 'folders' => $result['folders']]);
}

// Handle files list requests.
function editor_action_files_list(array $payload, string $contentDir): void
{
    $result = editor_list_media_dir($contentDir, 'files');
    editor_json_response(['ok' => true, 'files' => $result['files'], 'folders' => $result['folders']]);
}

// Handle media create folder requests.
function editor_action_media_create_folder(array $payload, string $contentDir, string $subdir): void
{
    editor_json_response(editor_create_media_folder($contentDir, $subdir, (string) ($payload['path'] ?? '')));
}

// Handle media folder delete check requests.
function editor_action_media_folder_delete_check(array $payload, string $contentDir, string $subdir): void
{
    editor_json_response(editor_folder_delete_check($contentDir, $subdir, (string) ($payload['path'] ?? ''), ($subdir === 'images' ? EDITOR_IMAGE_EXTENSIONS : null), editor_media_folder_file_blocker($contentDir, $subdir)));
}

// Handle media delete folder requests.
function editor_action_media_delete_folder(array $payload, string $contentDir, string $subdir): void
{
    editor_json_response(editor_delete_folder($contentDir, $subdir, (string) ($payload['path'] ?? ''), ($subdir === 'images' ? EDITOR_IMAGE_EXTENSIONS : null), editor_media_folder_file_blocker($contentDir, $subdir)));
}

// Handle media move requests.
function editor_action_media_move(array $payload, string $contentDir, string $subdir): void
{
    editor_json_response(editor_move_media_file($contentDir, $subdir, (string) ($payload['from'] ?? ''), (string) ($payload['to'] ?? '')));
}

// Handle media delete requests.
function editor_action_media_delete(array $payload, string $contentDir, string $subdir): void
{
    editor_json_response(editor_delete_media_file($contentDir, $subdir, (string) ($payload['path'] ?? '')));
}

// Handle media rename requests.
function editor_action_media_rename(array $payload, string $contentDir, string $subdir): void
{
    editor_json_response(editor_rename_media_file($contentDir, $subdir, (string) ($payload['path'] ?? ''), (string) ($payload['newName'] ?? '')));
}

// Handle media duplicate requests.
function editor_action_media_duplicate(array $payload, string $contentDir, string $subdir): void
{
    $result = editor_duplicate_file($contentDir, $subdir, (string) ($payload['path'] ?? ''));
    editor_log('Duplicated ' . $subdir . '/' . $result['from'] . ' to ' . $subdir . '/' . $result['to']);
    editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to']]);
}

// Handle media move folder requests.
function editor_action_media_move_folder(array $payload, string $contentDir, string $subdir): void
{
    $result = editor_move_folder($contentDir, $subdir, (string) ($payload['from'] ?? ''), (string) ($payload['to'] ?? ''));
    if (!empty($result['unchanged'])) { editor_json_response($result); }
    $updatedPages = editor_update_media_reference_prefix($contentDir, $subdir, $result['from'], $result['to']);

    editor_log('Moved ' . $subdir . ' folder ' . $result['from'] . ' to ' . $result['to']);
    if (!empty($updatedPages)) {
        editor_log('Updated references in: ' . implode(', ', $updatedPages));
    }
    editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedPages' => $updatedPages]);
}

// Handle media rename folder requests.
function editor_action_media_rename_folder(array $payload, string $contentDir, string $subdir): void
{
    $result = editor_rename_folder($contentDir, $subdir, (string) ($payload['from'] ?? ''), (string) ($payload['newName'] ?? ''));
    if (!empty($result['unchanged'])) { editor_json_response($result); }
    $updatedPages = editor_update_media_reference_prefix($contentDir, $subdir, $result['from'], $result['to']);

    editor_log('Renamed ' . $subdir . ' folder ' . $result['from'] . ' to ' . $result['to']);
    if (!empty($updatedPages)) {
        editor_log('Updated references in: ' . implode(', ', $updatedPages));
    }
    editor_json_response(['ok' => true, 'from' => $result['from'], 'to' => $result['to'], 'updatedPages' => $updatedPages]);
}

// Handle media upload requests.
function editor_action_media_upload(array $payload, string $contentDir, string $subdir): void
{
    $extensions = $subdir === 'images' ? EDITOR_IMAGE_EXTENSIONS : \LiteMD\ConfigLoader::allowedFileExtensions();
    handle_media_upload($contentDir, $subdir, $extensions);
}

return [
    'POST media-delete-check' => ['handler' => 'editor_action_media_delete_check', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET images-list' => ['handler' => 'editor_action_images_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'GET files-list' => ['handler' => 'editor_action_files_list', 'roles' => ['editor', 'admin', 'superadmin']],
    'POST image-create-folder' => ['handler' => 'editor_action_media_create_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-create-folder' => ['handler' => 'editor_action_media_create_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-folder-delete-check' => ['handler' => 'editor_action_media_folder_delete_check', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-folder-delete-check' => ['handler' => 'editor_action_media_folder_delete_check', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-delete-folder' => ['handler' => 'editor_action_media_delete_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-delete-folder' => ['handler' => 'editor_action_media_delete_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-move' => ['handler' => 'editor_action_media_move', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-move' => ['handler' => 'editor_action_media_move', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-delete' => ['handler' => 'editor_action_media_delete', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-delete' => ['handler' => 'editor_action_media_delete', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-rename' => ['handler' => 'editor_action_media_rename', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-rename' => ['handler' => 'editor_action_media_rename', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-duplicate' => ['handler' => 'editor_action_media_duplicate', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-duplicate' => ['handler' => 'editor_action_media_duplicate', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-move-folder' => ['handler' => 'editor_action_media_move_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-move-folder' => ['handler' => 'editor_action_media_move_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-rename-folder' => ['handler' => 'editor_action_media_rename_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images']],
    'POST file-rename-folder' => ['handler' => 'editor_action_media_rename_folder', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files']],
    'POST image-upload' => ['handler' => 'editor_action_media_upload', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['images'], 'multipart' => true],
    'POST file-upload' => ['handler' => 'editor_action_media_upload', 'roles' => ['editor', 'admin', 'superadmin'], 'args' => ['files'], 'multipart' => true],
];
