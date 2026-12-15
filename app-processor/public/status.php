<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/Database.php';
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
$user = Auth::requireUser(true);

header('Content-Type: application/json');
header('Cache-Control: no-store');

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function formatAsset(array $asset): array
{
    $asset['file_size'] = (int) $asset['file_size'];
    $asset['retry_count'] = (int) $asset['retry_count'];

    $asset['metadata'] = json_decode(
        $asset['metadata'],
        false,
        512,
        JSON_THROW_ON_ERROR
    );

    return $asset;
}

// Only accept GET requests.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    respond(405, [
        'error' => 'Method not allowed'
    ]);
}

// Explicitly select fields that are safe to return.
$columns = "
    id,
    original_filename,
    mime_type,
    file_size,
    status,
    summary,
    transcription,
    metadata,
    retry_count,
    created_at,
    updated_at,
    processed_at
";

try {
    $pdo = Database::getConnection();

    // Retrieve a specific asset.
    if (isset($_GET['id'])) {
        $id = $_GET['id'];

        // Validate UUID format.
        if (!is_string($id)
            || !preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD',
                $id
            )) {

            respond(400, [
                'error' => 'Invalid asset ID'
            ]);
        }

        $statement = $pdo->prepare(
            "SELECT {$columns}
             FROM assets
             WHERE id = :id AND user_id = :user_id"
        );

        $statement->execute([
            'id' => $id,
            'user_id' => $user['user_id']
        ]);

        $asset = $statement->fetch();

        if ($asset === false) {
            respond(404, [
                'error' => 'Asset not found'
            ]);
        }

        respond(200, [
            'asset' => formatAsset($asset)
        ]);
    }

    // Validate pagination parameters.
    $limit = filter_var(
        $_GET['limit'] ?? 20,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 100
            ]
        ]
    );

    $offset = filter_var(
        $_GET['offset'] ?? 0,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 0
            ]
        ]
    );

    if ($limit === false || $offset === false) {
        respond(400, [
            'error' => 'Invalid pagination parameters'
        ]);
    }

    // Optional status filter.
    $status = $_GET['status'] ?? null;

    $allowedStatuses = [
        'PENDING',
        'PROCESSING',
        'COMPLETED',
        'FAILED'
    ];

    if ($status !== null
        && !in_array($status, $allowedStatuses, true)) {

        respond(400, [
            'error' => 'Invalid asset status'
        ]);
    }

    $where = 'WHERE user_id = :user_id';

    if ($status !== null) {
        $where .= ' AND status = :status';
    }

    // Retrieve assets.
    $statement = $pdo->prepare(
        "SELECT {$columns}
         FROM assets
         {$where}
         ORDER BY created_at DESC, id DESC
         LIMIT :limit
         OFFSET :offset"
    );

    $statement->bindValue(':user_id', $user['user_id'], PDO::PARAM_STR);

    if ($status !== null) {
        $statement->bindValue(
            ':status',
            $status,
            PDO::PARAM_STR
        );
    }

    $statement->bindValue(
        ':limit',
        $limit,
        PDO::PARAM_INT
    );

    $statement->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $statement->execute();

    $assets = array_map(
        'formatAsset',
        $statement->fetchAll()
    );

    // Count matching records.
    $countStatement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM assets
         {$where}"
    );

    $countStatement->bindValue(':user_id', $user['user_id'], PDO::PARAM_STR);

    if ($status !== null) {
        $countStatement->bindValue(
            ':status',
            $status,
            PDO::PARAM_STR
        );
    }

    $countStatement->execute();

    $total = (int) $countStatement->fetchColumn();

    respond(200, [
        'assets' => $assets,
        'pagination' => [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset
        ]
    ]);

} catch (Throwable $exception) {
    error_log($exception->getMessage());

    respond(500, [
        'error' => 'Unable to retrieve assets'
    ]);
}
