
<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/Database.php';

final class AssetProcessor
{
    private PDO $pdo;
    private int $maxRetries;
    private int $retryDelay;
    private int $jobTimeout;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;

        $this->maxRetries = max(
            0,
            (int) (getenv('WORKER_MAX_RETRIES') ?: 3)
        );

        $this->retryDelay = max(
            1,
            (int) (getenv('WORKER_RETRY_DELAY') ?: 10)
        );

        $this->jobTimeout = max(
            60,
            (int) (getenv('WORKER_JOB_TIMEOUT') ?: 300)
        );
    }

    public function claimNextAsset(): ?array
    {
        $sql = "
            WITH next_asset AS (
                SELECT id
                FROM assets
                WHERE status = 'PENDING'
                AND next_attempt_at <= NOW()
                ORDER BY created_at, id
                LIMIT 1
                FOR UPDATE SKIP LOCKED
            )
            UPDATE assets AS a
            SET status = 'PROCESSING',
                claim_token = gen_random_uuid(),
                error_message = NULL
            FROM next_asset
            WHERE a.id = next_asset.id
            RETURNING a.*
        ";

        $statement = $this->pdo->query($sql);
        $asset = $statement->fetch();

        return $asset === false ? null : $asset;
    }

    public function process(array $asset): void
    {
        $path = $asset['storage_path'];

        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(
                'Asset file is missing or unreadable'
            );
        }

        $fileSize = filesize($path);

        if ($fileSize === false || $fileSize <= 0) {
            throw new RuntimeException(
                'Asset file is empty or invalid'
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);

        if ($mimeType !== $asset['mime_type']) {
            throw new RuntimeException(
                'Asset MIME type mismatch'
            );
        }

        $checksum = hash_file('sha256', $path);

        if ($checksum === false) {
            throw new RuntimeException(
                'Unable to calculate file checksum'
            );
        }

        $metadata = [
            'filename' => $asset['original_filename'],
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'sha256' => $checksum,
            'processing_mode' => 'mock',
            'processed_at' => gmdate('c')
        ];

        $summary = null;
        $transcription = null;

        switch ($mimeType) {
            case 'image/jpeg':
            case 'image/png':
            case 'image/webp':

                $dimensions = @getimagesize($path);

                if ($dimensions === false) {
                    throw new RuntimeException(
                        'Invalid image'
                    );
                }

                $metadata['category'] = 'image';
                $metadata['width'] = $dimensions[0];
                $metadata['height'] = $dimensions[1];

                $summary = sprintf(
                    '[Mock] Image with dimensions %d x %d pixels.',
                    $dimensions[0],
                    $dimensions[1]
                );

                break;

            case 'application/pdf':

                $metadata['category'] = 'document';

                $summary =
                    '[Mock] PDF document accepted. '
                    . 'AI document analysis is not enabled yet.';

                break;

            case 'audio/mpeg':
            case 'audio/wav':
            case 'audio/x-wav':

                $metadata['category'] = 'audio';

                $summary =
                    '[Mock] Audio file accepted for analysis.';

                $transcription =
                    '[Mock] Placeholder transcription. '
                    . 'Actual speech recognition is not enabled.';

                break;

            default:
                throw new RuntimeException(
                    'Unsupported asset type'
                );
        }

        $delay = max(
            0,
            (int) (getenv('MOCK_PROCESSING_SECONDS') ?: 3)
        );

        sleep($delay);

        $statement = $this->pdo->prepare("
            UPDATE assets
            SET status = 'COMPLETED',
                summary = :summary,
                transcription = :transcription,
                metadata = CAST(:metadata AS jsonb),
                processed_at = NOW(),
                error_message = NULL,
                claim_token = NULL
            WHERE id = :id
            AND status = 'PROCESSING'
            AND claim_token = :claim_token
        ");

        $statement->execute([
            'summary' => $summary,
            'transcription' => $transcription,
            'metadata' => json_encode(
                $metadata,
                JSON_THROW_ON_ERROR
            ),
            'id' => $asset['id'],
            'claim_token' => $asset['claim_token']
        ]);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException(
                'Job ownership was lost'
            );
        }
    }

    public function handleFailure(
        array $asset,
        Throwable $exception
    ): void {
        $retryCount = (int) $asset['retry_count'];

        $shouldRetry = $retryCount < $this->maxRetries;

        $status = $shouldRetry
            ? 'PENDING'
            : 'FAILED';

        $statement = $this->pdo->prepare("
            UPDATE assets
            SET status = :status,
                retry_count = :retry_count,
                error_message = :error_message,
                next_attempt_at = NOW()
                    + CAST(:delay AS integer)
                    * INTERVAL '1 second',
                claim_token = NULL
            WHERE id = :id
            AND status = 'PROCESSING'
            AND claim_token = :claim_token
        ");

        $statement->execute([
            'status' => $status,
            'retry_count' => $shouldRetry
                ? $retryCount + 1
                : $retryCount,
            'error_message' => $exception->getMessage(),
            'delay' => $this->retryDelay,
            'id' => $asset['id'],
            'claim_token' => $asset['claim_token']
        ]);
    }

    public function recoverStaleJobs(): int
    {
        $statement = $this->pdo->prepare("
            UPDATE assets
            SET status = CASE
                    WHEN retry_count < :max1
                    THEN 'PENDING'
                    ELSE 'FAILED'
                END,
                retry_count = CASE
                    WHEN retry_count < :max2
                    THEN retry_count + 1
                    ELSE retry_count
                END,
                error_message = 'Worker processing timeout',
                next_attempt_at = NOW()
                    + CAST(:delay AS integer)
                    * INTERVAL '1 second',
                claim_token = NULL
            WHERE status = 'PROCESSING'
            AND updated_at < NOW()
                - CAST(:timeout AS integer)
                * INTERVAL '1 second'
        ");

        $statement->execute([
            'max1' => $this->maxRetries,
            'max2' => $this->maxRetries,
            'delay' => $this->retryDelay,
            'timeout' => $this->jobTimeout
        ]);

        return $statement->rowCount();
    }
}
