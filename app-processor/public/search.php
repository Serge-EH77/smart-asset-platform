<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/Database.php';
require_once __DIR__ . '/../shared/BedrockAI.php';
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
if (getenv('AI_MODE') !== 'bedrock') {
    respond(503, ['error' => 'AI search is disabled in local mock mode']);
}
$mode = $_POST['mode'] ?? 'text';
if (!is_string($mode) || !in_array($mode, ['text', 'cross', 'image'], true)) {
    respond(400, ['error' => 'Invalid search mode']);
}
try {
    $column = $mode === 'text' ? 'text_embedding' : 'multimodal_embedding';
    $ai = new BedrockAI();
    if ($mode === 'image') {
        $file = $_FILES['image'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            respond(400, ['error' => 'Upload a valid query image']);
        }
        $size = filesize($file['tmp_name']);
        if (!$size || $size > 20 * 1024 * 1024) respond(413, ['error' => 'Query image exceeds size limit']);
        $embedding = $ai->multimodalEmbedding(null, BedrockAI::imageBytes($file['tmp_name']));
    } else {
        $q = $_POST['q'] ?? '';
        if (!is_string($q) || trim($q) === '' || strlen($q) > ($mode === 'cross' ? 500 : 2000) || !preg_match('//u', $q)) {
            respond(400, ['error' => 'Enter a nonempty query within the displayed limit']);
        }
        $embedding = $mode === 'text' ? $ai->textEmbedding($q) : $ai->multimodalEmbedding($q);
    }
    $vector = BedrockAI::vectorLiteral($embedding);
    $pdo = Database::getConnection();
    // The column comes only from the fixed allowlist above; vectors are bound.
    // Keep the ORDER BY in cosine-distance form so pgvector can use HNSW.
    $models = $ai->modelIds();
    $modeKey = $mode === 'text' ? 'text' : 'multimodal';
    $s = $pdo->prepare("
        SELECT id, original_filename, mime_type, summary, metadata,
               1 - ($column <=> CAST(:score_vector AS vector)) AS similarity
        FROM assets
        WHERE user_id = :user_id AND status = 'COMPLETED' AND $column IS NOT NULL
          AND metadata -> 'models' ->> '$modeKey' = :model
        ORDER BY $column <=> CAST(:order_vector AS vector)
        LIMIT 20
    ");
    $s->execute([
        'score_vector' => $vector, 'order_vector' => $vector,
        'model' => $mode === 'text' ? $models['text'] : $models['multimodal'],
        'user_id' => $user['user_id']
    ]);
    $results = $s->fetchAll();
    foreach ($results as &$asset) {
        $asset['similarity'] = (float) $asset['similarity'];
        $asset['metadata'] = json_decode($asset['metadata'], true, 512, JSON_THROW_ON_ERROR);
    }
    unset($asset);
    respond(200, ['mode' => $mode, 'assets' => $results]);
} catch (InvalidArgumentException $e) {
    respond(400, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Semantic search failed: ' . get_class($e));
    respond(503, ['error' => 'AI search unavailable; retry shortly']);
}
