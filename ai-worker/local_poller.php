<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$response = [
    'application' => 'Smart Asset Management Platform',
    'service' => 'ai-worker',
    'status' => 'running',
    'mode' => 'local',
    'php_version' => PHP_VERSION,
    'postgresql_driver' => extension_loaded('pdo_pgsql'),
    'aws_s3_sdk' => class_exists(\Aws\S3\S3Client::class),
    'aws_sqs_sdk' => class_exists(\Aws\Sqs\SqsClient::class),
    'aws_bedrock_sdk' => class_exists(
        \Aws\BedrockRuntime\BedrockRuntimeClient::class
    )
];

echo json_encode($response, JSON_PRETTY_PRINT) . PHP_EOL;

$interval = max(
    1,
    (int) (getenv('WORKER_POLL_INTERVAL') ?: 5)
);

while (true) {
    echo '[' . date('Y-m-d H:i:s') . '] '
        . "Worker heartbeat: waiting for jobs"
        . PHP_EOL;

    sleep($interval);
}
