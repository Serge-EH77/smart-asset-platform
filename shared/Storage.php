<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Aws\S3\S3Client;

final class Storage
{
    private string $driver;
    private string $uploadDir;
    private string $bucket;
    private ?S3Client $s3 = null;

    public function __construct()
    {
        $this->driver = getenv('STORAGE_DRIVER') ?: 'local';

        $this->uploadDir = getenv('UPLOAD_DIR')
            ?: '/var/www/uploads';

        $this->bucket = getenv('AWS_S3_BUCKET') ?: '';

        if (!in_array($this->driver, ['local', 's3'], true)) {
            throw new RuntimeException('Invalid storage driver');
        }

        if ($this->driver === 's3') {
            if ($this->bucket === '') {
                throw new RuntimeException(
                    'AWS_S3_BUCKET is not configured'
                );
            }

            $this->s3 = new S3Client([
                'version' => 'latest',
                'region' => getenv('AWS_REGION') ?: 'us-east-1'
            ]);
        }
    }

    public function createPath(string $extension): string
    {
        if (!preg_match('/^[a-z0-9]+$/D', $extension)) {
            throw new InvalidArgumentException('Invalid extension');
        }

        $filename = bin2hex(random_bytes(16))
            . '.' . $extension;

        if ($this->driver === 's3') {
            return 'uploads/' . $filename;
        }

        return rtrim($this->uploadDir, '/')
            . '/' . $filename;
    }

    public function store(
        string $source,
        string $path,
        string $mimeType
    ): void {
        if (!is_file($source) || !is_readable($source)) {
            throw new RuntimeException('Invalid source file');
        }

        if ($this->driver === 's3') {
            $this->s3->putObject([
                'Bucket' => $this->bucket,
                'Key' => $path,
                'SourceFile' => $source,
                'ContentType' => $mimeType
            ]);

            return;
        }

        if (!move_uploaded_file($source, $path)) {
            throw new RuntimeException(
                'Unable to store uploaded file'
            );
        }
    }

    public function download(string $path): string
    {
        if ($this->driver === 'local') {
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException(
                    'Asset file is unavailable'
                );
            }

            return $path;
        }

        $temporaryFile = tempnam(
            sys_get_temp_dir(),
            'smartasset_'
        );

        if ($temporaryFile === false) {
            throw new RuntimeException(
                'Unable to create temporary file'
            );
        }

        try {
            $this->s3->getObject([
                'Bucket' => $this->bucket,
                'Key' => $path,
                'SaveAs' => $temporaryFile
            ]);

            return $temporaryFile;

        } catch (Throwable $exception) {
            @unlink($temporaryFile);
            throw $exception;
        }
    }

    public function cleanup(string $path): void
    {
        if ($this->driver === 's3' && is_file($path)) {
            unlink($path);
        }
    }

    public function isCloud(): bool
    {
        return $this->driver === 's3';
    }
}
