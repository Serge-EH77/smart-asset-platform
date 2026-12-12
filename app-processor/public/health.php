<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/Database.php';
header('Content-Type: application/json');
try {
    Database::getConnection()->query('SELECT 1 FROM public.assets LIMIT 1');
    echo '{"status":"healthy"}';
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"status":"unhealthy"}';
}
