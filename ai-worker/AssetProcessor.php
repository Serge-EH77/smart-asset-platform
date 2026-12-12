<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/Database.php';
require_once __DIR__ . '/../shared/Storage.php';
require_once __DIR__ . '/../shared/BedrockAI.php';
require_once __DIR__ . '/WhisperTranscriber.php';

final class AssetProcessor
{
    private int $maxRetries;
    private int $retryDelay;
    private int $jobTimeout;

    public function __construct(private PDO $pdo)
    {
        $v = getenv('WORKER_MAX_RETRIES');
        $this->maxRetries = max(0, $v === false || $v === '' ? 3 : (int) $v);
        $this->retryDelay = max(1, (int) (getenv('WORKER_RETRY_DELAY') ?: 10));
        $this->jobTimeout = max(300, (int) (getenv('WORKER_JOB_TIMEOUT') ?: 300));
    }

    public function claimNextAsset(): ?array
    {
        // Local polling never claims S3 jobs; SQS is their sole normal trigger.
        $statement = $this->pdo->query("
            WITH next_asset AS (
                SELECT id FROM assets
                WHERE status = 'PENDING' AND next_attempt_at <= NOW()
                  AND storage_path NOT LIKE 'uploads/%'
                ORDER BY created_at, id LIMIT 1 FOR UPDATE SKIP LOCKED
            )
            UPDATE assets AS a SET status = 'PROCESSING',
                claim_token = gen_random_uuid(), error_message = NULL
            FROM next_asset WHERE a.id = next_asset.id RETURNING a.*
        ");
        return $statement->fetch() ?: null;
    }

    public function getCloudAsset(string $key): ?array
    {
        $s = $this->pdo->prepare("SELECT id, status, error_message FROM assets WHERE storage_path = :key");
        $s->execute(['key' => $key]);
        return $s->fetch() ?: null;
    }

    public function claimCloudAsset(string $key): ?array
    {
        // Redelivery after a crash can reclaim expired jobs, but not a live claim.
        $this->recoverStaleJobs($key);
        $statement = $this->pdo->prepare("
            UPDATE assets SET status = 'PROCESSING', claim_token = gen_random_uuid(),
                error_message = NULL
            WHERE storage_path = :key AND next_attempt_at <= NOW()
              AND (status = 'PENDING' OR
                (status = 'FAILED' AND error_message = 'Upload could not be confirmed'))
            RETURNING *
        ");
        $statement->execute(['key' => $key]);
        return $statement->fetch() ?: null;
    }

    public function heartbeat(array $asset): void
    {
        $s = $this->pdo->prepare("UPDATE assets SET updated_at = NOW()
            WHERE id = :id AND status = 'PROCESSING' AND claim_token = :token");
        $s->execute(['id' => $asset['id'], 'token' => $asset['claim_token']]);
        if ($s->rowCount() !== 1) throw new RuntimeException('Job ownership lost');
    }

    public function process(array $asset, ?callable $extendVisibility = null): void
    {
        $storage = new Storage();
        $localPath = $storage->download($asset['storage_path']);
        $heartbeat = function () use ($asset, $extendVisibility): void {
            $this->heartbeat($asset);
            if ($extendVisibility !== null) $extendVisibility();
        };
        try {
            $size = filesize($localPath);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($localPath);
            if ($size === false || $size <= 0 || $mime !== $asset['mime_type']) {
                throw new InvalidArgumentException('Missing, empty or mismatched asset contents');
            }
            $hash = hash_file('sha256', $localPath);
            if (!$hash) throw new RuntimeException('Checksum calculation failed');
            $metadata = [
                'filename' => $asset['original_filename'],
                'mime_type' => $mime,
                'file_size' => $size,
                'sha256' => $hash,
                'processed_at' => gmdate('c')
            ];
            $isImage = str_starts_with($mime, 'image/');
            $isAudio = str_starts_with($mime, 'audio/');
            if ($isImage) {
                $dimensions = @getimagesize($localPath);
                if (!$dimensions) throw new InvalidArgumentException('Invalid image');
                $metadata['category'] = 'image';
                $metadata['width'] = $dimensions[0];
                $metadata['height'] = $dimensions[1];
            } elseif ($mime === 'application/pdf') {
                $metadata['category'] = 'document';
            } elseif ($isAudio) {
                $metadata['category'] = 'audio';
            } else {
                throw new InvalidArgumentException('Unsupported MIME type');
            }
            $summary = '';
            $transcription = null;
            $textVector = $mmVector = null;
            $mode = getenv('AI_MODE') ?: 'mock';
            if ($mode === 'mock') {
                $metadata['processing_mode'] = 'mock';
                if ($isImage) $summary = sprintf('[Mock] Image with dimensions %d x %d pixels.', $metadata['width'], $metadata['height']);
                elseif ($isAudio) {
                    $summary = '[Mock] Audio file accepted.';
                    $transcription = '[Mock] Actual speech recognition is not enabled.';
                } else $summary = '[Mock] PDF document accepted.';
                $delay = getenv('MOCK_PROCESSING_SECONDS');
                sleep(min(30, max(0, $delay === false || $delay === '' ? 3 : (int) $delay)));
            } elseif ($mode === 'bedrock') {
                $ai = new BedrockAI();
                $metadata['processing_mode'] = 'bedrock';
                $metadata['models'] = $ai->modelIds();
                $jpeg = null;
                $heartbeat();
                if ($isImage) {
                    $jpeg = BedrockAI::imageBytes($localPath);
                    $analysis = $ai->analyze([['image' => ['format' => 'jpeg', 'source' => ['bytes' => $jpeg]]]], 'image');
                } elseif ($mime === 'application/pdf') {
                    if ($size > 4 * 1024 * 1024) throw new InvalidArgumentException('PDF exceeds 4 MiB AI demo limit');
                    $doc = file_get_contents($localPath);
                    if ($doc === false) throw new RuntimeException('Unable to read PDF');
                    // Neutral document name; the uploaded filename is not a prompt.
                    $analysis = $ai->analyze([['document' => ['format' => 'pdf', 'name' => 'Asset', 'source' => ['bytes' => $doc]]]], 'PDF document');
                } else {
                    $driver = getenv('AUDIO_TRANSCRIPTION_DRIVER') ?: 'transcribe';
                    if ($driver === 'whisper') {
                        $transcription = WhisperTranscriber::transcribe($localPath, $mime, $heartbeat);
                        $metadata['transcription_engine'] = 'whisper.cpp-tiny';
                    } elseif ($driver === 'transcribe') {
                        $transcription = $ai->transcribe($asset, $heartbeat);
                        $metadata['transcription_engine'] = 'amazon-transcribe';
                    } else {
                        throw new RuntimeException('Unsupported audio transcription driver');
                    }
                    $analysis = $ai->analyze([['text' => "Transcript:\n" . substr($transcription, 0, 24000)]], 'audio transcript');
                }
                $summary = $analysis['summary'];
                $metadata['tags'] = $analysis['tags'];
                $description = $summary . "\nTags: " . implode(', ', $analysis['tags']);
                $heartbeat();
                $textVector = BedrockAI::vectorLiteral($ai->textEmbedding($description . "\n" . ($transcription ?? '')));
                $heartbeat();
                // All asset types share a multimodal space; images use actual pixels,
                // documents and audio use their content summaries rather than file names.
                $mmVector = BedrockAI::vectorLiteral(
                    $isImage ? $ai->multimodalEmbedding(null, $jpeg) : $ai->multimodalEmbedding($description)
                );
            } else throw new RuntimeException('Unsupported AI_MODE');
            $heartbeat();
            $s = $this->pdo->prepare("
                UPDATE assets SET status = 'COMPLETED', summary = :summary,
                    transcription = :transcription, metadata = CAST(:metadata AS jsonb),
                    text_embedding = CAST(:text_vector AS vector),
                    multimodal_embedding = CAST(:mm_vector AS vector),
                    processed_at = NOW(), error_message = NULL, claim_token = NULL
                WHERE id = :id AND status = 'PROCESSING' AND claim_token = :token
            ");
            $s->execute([
                'summary' => $summary, 'transcription' => $transcription,
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'text_vector' => $textVector, 'mm_vector' => $mmVector,
                'id' => $asset['id'], 'token' => $asset['claim_token']
            ]);
            if ($s->rowCount() !== 1) throw new RuntimeException('Job ownership lost');
        } finally {
            $storage->cleanup($localPath);
        }
    }

    public function handleFailure(array $asset, Throwable $exception): string
    {
        $retry = (int) $asset['retry_count'];
        $shouldRetry = !($exception instanceof InvalidArgumentException) && $retry < $this->maxRetries;
        $status = $shouldRetry ? 'PENDING' : 'FAILED';
        $message = $exception instanceof \Aws\Exception\AwsException
            ? 'AWS request failed: ' . ($exception->getAwsErrorCode() ?: 'unknown')
            : $exception->getMessage();
        $s = $this->pdo->prepare("
            UPDATE assets SET status = :status, retry_count = :retry,
                error_message = :error, next_attempt_at = NOW() + CAST(:delay AS integer) * INTERVAL '1 second',
                claim_token = NULL
            WHERE id = :id AND status = 'PROCESSING' AND claim_token = :token
        ");
        $s->execute([
            'status' => $status, 'retry' => $retry + ($shouldRetry ? 1 : 0),
            'error' => substr($message, 0, 1000), 'delay' => $this->retryDelay,
            'id' => $asset['id'], 'token' => $asset['claim_token']
        ]);
        return $status;
    }

    public function recoverStaleJobs(?string $cloudKey = null): int
    {
        $scope = $cloudKey === null ? "storage_path NOT LIKE 'uploads/%'" : "storage_path = :key";
        $s = $this->pdo->prepare("
            UPDATE assets SET
                status = CASE WHEN retry_count < :max1 THEN 'PENDING' ELSE 'FAILED' END,
                retry_count = CASE WHEN retry_count < :max2 THEN retry_count + 1 ELSE retry_count END,
                error_message = 'Worker processing timeout',
                next_attempt_at = NOW(),
                claim_token = NULL
            WHERE status = 'PROCESSING' AND $scope
              AND updated_at < NOW() - CAST(:timeout AS integer) * INTERVAL '1 second'
        ");
        $params = ['max1' => $this->maxRetries, 'max2' => $this->maxRetries, 'timeout' => $this->jobTimeout];
        if ($cloudKey !== null) $params['key'] = $cloudKey;
        $s->execute($params);
        return $s->rowCount();
    }
}
