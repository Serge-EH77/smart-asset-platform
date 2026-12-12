<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../shared/Database.php';
require_once __DIR__ . '/AssetProcessor.php';

use Aws\Sqs\SqsClient;
use Aws\Exception\AwsException;

if (getenv('STORAGE_DRIVER') !== 's3' || getenv('AI_MODE') !== 'bedrock') {
    fwrite(STDERR, "Cloud worker requires STORAGE_DRIVER=s3 and AI_MODE=bedrock\n");
    exit(1);
}
$bucket = getenv('AWS_S3_BUCKET');
$queue = getenv('AWS_SQS_QUEUE_URL');
if (!$bucket || !$queue) {
    fwrite(STDERR, "S3 bucket and SQS queue are required\n");
    exit(1);
}
$sqs = new SqsClient([
    'version' => 'latest', 'region' => getenv('AWS_REGION') ?: 'us-east-1',
    'http' => ['connect_timeout' => 5, 'timeout' => 35], 'retries' => 1
]);

function logWorker(string $message): void
{
    echo '[' . gmdate('c') . '] ' . $message . PHP_EOL;
}

logWorker('AWS SQS worker started');

while (true) {
    try {
        $result = $sqs->receiveMessage([
            'QueueUrl' => $queue, 'MaxNumberOfMessages' => 1,
            'WaitTimeSeconds' => 20, 'VisibilityTimeout' => 360
        ]);
        foreach ($result['Messages'] ?? [] as $message) {
            $receipt = $message['ReceiptHandle'];
            $lastExtension = time();
            $extend = function () use ($sqs, $queue, $receipt, &$lastExtension): void {
                if (time() - $lastExtension >= 30) {
                    $sqs->changeMessageVisibility([
                        'QueueUrl' => $queue, 'ReceiptHandle' => $receipt,
                        'VisibilityTimeout' => 360
                    ]);
                    $lastExtension = time();
                }
            };
            $ack = true;
            $body = json_decode($message['Body'], true, 512, JSON_THROW_ON_ERROR);
            // S3 TestEvent has no Records and is safe to acknowledge.
            foreach ($body['Records'] ?? [] as $record) {
                if (!str_starts_with($record['eventName'] ?? '', 'ObjectCreated:')
                    || ($record['s3']['bucket']['name'] ?? '') !== $bucket) continue;
                $key = urldecode($record['s3']['object']['key'] ?? '');
                if (!preg_match('~^uploads/[0-9a-f]{32}\.(jpg|png|webp|pdf|mp3|wav)$~D', $key)) continue;
                $processor = new AssetProcessor(Database::getConnection());
                $asset = $processor->claimCloudAsset($key);
                if ($asset === null) {
                    $existing = $processor->getCloudAsset($key);
                    if ($existing === null || $existing['status'] === 'COMPLETED') continue;
                    // Another worker holds the claim, retry is delayed, or terminal
                    // failure will be redriven to the configured dead-letter queue.
                    $ack = false;
                    continue;
                }
                logWorker('Processing ' . $asset['id']);
                try {
                    $processor->process($asset, $extend);
                    logWorker('Completed ' . $asset['id']);
                } catch (Throwable $e) {
                    $status = $processor->handleFailure($asset, $e);
                    $reason = $e instanceof AwsException ? ($e->getAwsErrorCode() ?: 'AWS request error') : $e->getMessage();
                    logWorker($status . ' ' . $asset['id'] . ': ' . $reason);
                    $ack = false;
                }
            }
            if ($ack) {
                $sqs->deleteMessage(['QueueUrl' => $queue, 'ReceiptHandle' => $receipt]);
            } else {
                $sqs->changeMessageVisibility([
                    'QueueUrl' => $queue, 'ReceiptHandle' => $receipt,
                    'VisibilityTimeout' => max(30, (int) (getenv('WORKER_RETRY_DELAY') ?: 10))
                ]);
            }
        }
    } catch (Throwable $e) {
        // Leave unacknowledged messages available for redelivery.
        $reason = $e instanceof AwsException ? ($e->getAwsErrorCode() ?: 'AWS request error') : $e->getMessage();
        logWorker('Worker error: ' . $reason);
        unset($processor);
        Database::disconnect();
        sleep(5);
    }
}
