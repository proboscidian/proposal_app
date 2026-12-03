<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
requireAuth();

header('Content-Type: application/json');

// ── Delete action ─────────────────────────────────────────────────────────
$raw = file_get_contents('php://input');
$json = json_decode($raw, true);
if (($json['action'] ?? '') === 'delete') {
    $img = row('SELECT * FROM images WHERE id=?', [(int)$json['id']]);
    if ($img) {
        $path = UPLOADS_DIR . $img['filename'];
        if (file_exists($path)) unlink($path);
        q('DELETE FROM images WHERE id=?', [$img['id']]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

// ── Upload action ─────────────────────────────────────────────────────────
if (empty($_FILES['file'])) {
    echo json_encode(['ok'=>false,'error'=>'No file received']);
    exit;
}

$proposalId = (int)($_POST['proposal_id'] ?? 0);
$file       = $_FILES['file'];
$maxBytes   = 5 * 1024 * 1024;

if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['ok'=>false,'error'=>'Upload error code '.$file['error']]);
    exit;
}
if ($file['size'] > $maxBytes) {
    echo json_encode(['ok'=>false,'error'=>'File too large (max 5 MB)']);
    exit;
}

$allowed = ['image/jpeg','image/png','image/webp','image/gif'];
$type    = mime_content_type($file['tmp_name']);
if (!in_array($type, $allowed)) {
    echo json_encode(['ok'=>false,'error'=>'Unsupported file type']);
    exit;
}

$ext      = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'][$type];
$filename = uniqid('img_', true) . '.' . $ext;
$dest     = UPLOADS_DIR . $filename;

if (!is_dir(UPLOADS_DIR)) mkdir(UPLOADS_DIR, 0755, true);

if (!move_uploaded_file($file['tmp_name'], $dest)) {
    echo json_encode(['ok'=>false,'error'=>'Failed to save file']);
    exit;
}

q('INSERT INTO images (proposal_id,filename,orig_name) VALUES (?,?,?)',
  [$proposalId ?: null, $filename, $file['name']]);
$imgId = insertId();

echo json_encode([
    'ok'  => true,
    'id'  => $imgId,
    'url' => UPLOADS_URL . $filename,
]);
