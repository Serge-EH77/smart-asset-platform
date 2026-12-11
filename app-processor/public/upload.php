<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/Database.php';

header('Content-Type: application/json');

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');

    respond(405, [
        'error' => 'Method not allowed'
    ]);
}

// Verify that a file was submitted.
if (!isset($_FILES['file'])) {
    respond(400, [
        'error' => 'No file was uploaded'
    ]);
}

$file = $_FILES['file'];

// Reject malformed or multiple-file submissions.
if (!isset($file['error'], $file['tmp_name'], $file['name'])
    || !is_int($file['error'])
    || !is_string($file['tmp_name'])
    || !is_string($file['name'])) {

    respond(400, [
        'error' => 'Invalid upload'
    ]);
}

// Check PHP upload errors.
if ($file['error'] !== UPLOAD_ERR_OK) {
    $status = match ($file['error']) {
        UPLOAD_ERR_INI_SIZE,
        UPLOAD_ERR_FORM_SIZE => 413,

        UPLOAD_ERR_NO_TMP_DIR,
        UPLOAD_ERR_CANT_WRITE,
        UPLOAD_ERR_EXTENSION => 500,

        default => 400
    };

    respond($status, [
        'error' => 'File upload failed'
    ]);
}

// Verify that PHP received the uploaded file.
if (!is_uploaded_file($file['tmp_name'])) {
    respond(400, [
        'error' => 'Invalid uploaded file'
    ]);
}

// Validate file size.
$maxSizeMB = (int) (
    getenv('MAX_UPLOAD_SIZE_MB') ?: 20
);

$maxSizeBytes = $maxSizeMB * 1024 * 1024;
$fileSize = filesize($file['tmp_name']);

if ($fileSize === false || $fileSize <= 0) {
    respond(400, [
        'error' => 'Empty or invalid file'
    ]);
}

if ($fileSize > $maxSizeBytes) {
    respond(413, [
        'error' => 'File exceeds maximum allowed size'
    ]);
}

// Detect the actual MIME type.
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($file['tmp_name']);

$allowedTypes = [
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
    'image/webp'      => 'webp',
    'application/pdf' => 'pdf',
    'audio/mpeg'      => 'mp3',
    'audio/wav'       => 'wav',
    'audio/x-wav'     => 'wav'
];

if ($mimeType === false
    || !isset($allowedTypes[$mimeType])) {

    respond(415, [
        'error' => 'Unsupported file type'
    ]);
}

// Preserve the original filename for display.
$originalFilename = basename(
    str_replace('\\', '/', $file['name'])
);

if ($originalFilename === ''
    || strlen($originalFilename) > 255
    || preg_match('/[\x00-\x1F\x7F]/', $originalFilename)
    || !preg_match('//u', $originalFilename)) {

    respond(400, [
        'error' => 'Invalid filename'
    ]);
}

$uploadDir = getenv('UPLOAD_DIR')
    ?: '/var/www/uploads';

$storagePath = null;
$fileMoved = false;

try {
    // Verify storage availability.
    if (!is_dir($uploadDir)
        || !is_writable($uploadDir)) {

        throw new RuntimeException(
            'Upload directory is unavailable'
        );
    }

    // Generate a unique storage filename.
    $storageFilename = bin2hex(random_bytes(16))
        . '.'
        . $allowedTypes[$mimeType];

    $storagePath = rtrim($uploadDir, '/')
        . '/'
        . $storageFilename;

    $pdo = Database::getConnection();

    // Store the file before publishing the pending job.
    if (!move_uploaded_file(
        $file['tmp_name'],
        $storagePath
    )) {
        throw new RuntimeException(
            'Unable to store uploaded file'
        );
    }

    $fileMoved = true;

    // Register the asset in PostgreSQL.
    $statement = $pdo->prepare(
        "INSERT INTO assets (
            original_filename,
            storage_path,
            mime_type,
            file_size,
            status
        )
        VALUES (
            :filename,
            :storage_path,
            :mime_type,
            :file_size,
            'PENDING'
        )
        RETURNING id, status, created_at"
    );

    $statement->execute([
        'filename' => $originalFilename,
        'storage_path' => $storagePath,
        'mime_type' => $mimeType,
        'file_size' => $fileSize
    ]);

    $asset = $statement->fetch();

} catch (Throwable $exception) {

    // Log internal errors without exposing them.
    error_log($exception->getMessage());

    // Preserve the file if the database outcome
    // is uncertain; reconcile orphaned files later.

    respond(500, [
        'error' => 'Unable to register uploaded asset'
    ]);
}

// Return immediately without waiting for AI.
respond(202, [
    'message' => 'Asset accepted for processing',
    'asset' => [
        'id' => $asset['id'],
        'filename' => $originalFilename,
        'mime_type' => $mimeType,
        'file_size' => $fileSize,
        'status' => $asset['status'],
        'created_at' => $asset['created_at']
    ]
]);
