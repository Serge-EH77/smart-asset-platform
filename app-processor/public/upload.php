<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/Database.php';
require_once __DIR__ . '/../shared/Storage.php';
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
$user = Auth::requireUser(true);

header('Content-Type: application/json');
header('Cache-Control: no-store');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Method not allowed']);
}
Auth::checkCsrf();
if (!isset($_FILES['file'])) {
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 25 * 1024 * 1024) {
        respond(413, ['error' => 'Request exceeds upload limit']);
    }
    respond(400, ['error' => 'No file was uploaded']);
}
$file = $_FILES['file'];
if (!isset($file['error'], $file['tmp_name'], $file['name'])
    || !is_int($file['error']) || !is_string($file['tmp_name']) || !is_string($file['name'])) {
    respond(400, ['error' => 'Invalid upload']);
}
if ($file['error'] !== UPLOAD_ERR_OK) {
    $status = match ($file['error']) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 413,
        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 500,
        default => 400
    };
    respond($status, ['error' => 'File upload failed']);
}
if (!is_uploaded_file($file['tmp_name'])) respond(400, ['error' => 'Invalid uploaded file']);
$size = filesize($file['tmp_name']);
$limit = min(20, max(1, (int) (getenv('MAX_UPLOAD_SIZE_MB') ?: 20))) * 1024 * 1024;
if ($size === false || $size <= 0) respond(400, ['error' => 'Empty or invalid file']);
if ($size > $limit) respond(413, ['error' => 'File exceeds maximum size']);

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
$allowed = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
    'application/pdf' => 'pdf', 'audio/mpeg' => 'mp3',
    'audio/wav' => 'wav', 'audio/x-wav' => 'wav'
];
if (!isset($allowed[$mime])) respond(415, ['error' => 'Unsupported file type']);
if (getenv('AI_MODE') === 'bedrock' && $mime === 'application/pdf' && $size > 4 * 1024 * 1024) {
    respond(413, ['error' => 'AI-enabled PDF uploads are limited to 4 MiB']);
}
if (str_starts_with($mime, 'image/')) {
    $info = @getimagesize($file['tmp_name']);
    if (!$info || $info[0] * $info[1] > 24000000) respond(400, ['error' => 'Invalid image or image exceeds 24 megapixels']);
}
$name = basename(str_replace('\\', '/', $file['name']));
if ($name === '' || strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name) || !preg_match('//u', $name)) {
    respond(400, ['error' => 'Invalid filename']);
}
$asset = null;
$storage = null;
$pdo = null;
try {
    $storage = new Storage();
    $pdo = Database::getConnection();
    $path = $storage->createPath($allowed[$mime]);
    $statement = $pdo->prepare("
        INSERT INTO assets (user_id, original_filename, storage_path, mime_type, file_size, status)
        VALUES (:user_id, :filename, :path, :mime, :size, 'PENDING') RETURNING id, status, created_at
    ");
    $insert = function () use ($statement, $name, $path, $mime, $size, $user): array {
        $statement->execute(['user_id' => $user['user_id'], 'filename' => $name, 'path' => $path, 'mime' => $mime, 'size' => $size]);
        $row = $statement->fetch();
        $statement->closeCursor();
        if (!$row) throw new RuntimeException('Could not register asset');
        return $row;
    };
    if ($storage->isCloud()) {
        // Commit the row before S3 emits the event. A worker can always see it.
        $asset = $insert();
        $storage->store($file['tmp_name'], $path, $mime);
    } else {
        // Local DB polling begins only after the file has been stored.
        $storage->store($file['tmp_name'], $path, $mime);
        $asset = $insert();
    }
} catch (Throwable $e) {
    if ($asset && $pdo && $storage && $storage->isCloud()) {
        try {
            $s = $pdo->prepare("UPDATE assets SET status = 'FAILED',
                error_message = 'Upload could not be confirmed'
                WHERE id = :id AND status = 'PENDING'");
            $s->execute(['id' => $asset['id']]);
        } catch (Throwable $ignored) {
            error_log('Unable to record upload error');
        }
    }
    // If S3 accepted the upload despite a lost response, the real S3 event can
    // reclaim this specific failed status. Never delete a possibly registered asset.
    error_log('Upload failed: ' . get_class($e));
    respond(500, ['error' => 'Unable to confirm asset upload']);
}
respond(202, [
    'message' => 'Asset accepted for processing',
    'asset' => [
        'id' => $asset['id'], 'filename' => $name,
        'mime_type' => $mime, 'file_size' => $size,
        'status' => 'PENDING', 'created_at' => $asset['created_at']
    ]
]);
