<?php
declare(strict_types=1);

if ((getenv('STORAGE_DRIVER') ?: 'local') === 's3') {
    require __DIR__ . '/worker.php';
} else {
    require __DIR__ . '/local_poller.php';
}
