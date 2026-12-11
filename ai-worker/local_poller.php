<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../shared/Database.php';
require_once __DIR__ . '/AssetProcessor.php';

function workerLog(string $message): void
{
    echo '[' . gmdate('Y-m-d H:i:s') . '] '
        . $message
        . PHP_EOL;
}

$interval = max(
    1,
    (int) (getenv('WORKER_POLL_INTERVAL') ?: 5)
);

workerLog('AI Worker started in local mode');

while (true) {
    try {
        $pdo = Database::getConnection();
        $processor = new AssetProcessor($pdo);

        $recovered = $processor->recoverStaleJobs();

        if ($recovered > 0) {
            workerLog(
                "Recovered {$recovered} stale jobs"
            );
        }

        $asset = $processor->claimNextAsset();

        if ($asset === null) {
            sleep($interval);
            continue;
        }

        workerLog(
            'Processing asset: ' . $asset['id']
        );

        try {
            $processor->process($asset);

            workerLog(
                'Completed asset: ' . $asset['id']
            );

        } catch (Throwable $exception) {
            workerLog(
                'Processing failed: '
                . $asset['id']
                . ' - '
                . $exception->getMessage()
            );

            $processor->handleFailure(
                $asset,
                $exception
            );
        }

    } catch (Throwable $exception) {
        workerLog(
            'Worker error: '
            . $exception->getMessage()
        );

        unset($processor, $pdo);

        Database::disconnect();

        sleep($interval);
    }
}
