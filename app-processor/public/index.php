<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

header('Content-Type: application/json');

$response = [
    'application' => 'Smart Asset Management Platform',
    'service' => 'app-processor',
    'status' => 'running',
    'php_version' => PHP_VERSION,
    'postgresql_driver' => extension_loaded('pdo_pgsql'),
    'aws_sdk' => class_exists(\Aws\S3\S3Client::class)
];

echo json_encode($response, JSON_PRETTY_PRINT);
