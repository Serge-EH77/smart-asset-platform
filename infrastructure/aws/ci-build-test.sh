#!/usr/bin/env bash
# No cloud credentials or live data are needed to build and validate images.
set -euo pipefail
cd "$(dirname "$0")/../.."
docker build --platform linux/amd64 -f app-processor/Dockerfile -t smartasset-ci-app:local .
docker build --platform linux/amd64 -f ai-worker/Dockerfile -t smartasset-ci-worker:local .
for service in app worker; do
    case "$service" in
        app) dir=/var/www/html ;;
        worker) dir=/var/www/worker ;;
    esac
    docker run --rm --entrypoint sh "smartasset-ci-$service:local" -ec "
        find '$dir' /var/www/shared -type f -name '*.php' -exec php -l {} +
        php -r 'require \"/var/www/vendor/autoload.php\"; foreach ([\"pdo_pgsql\",\"gd\"] as \$ext) { if (!extension_loaded(\$ext)) exit(1); } if (!class_exists(\"Aws\\\\S3\\\\S3Client\")) exit(1);'
        test -s /var/www/rds-ca-bundle.pem
        echo 'PHP extensions, AWS SDK and RDS trust bundle present.'
    "
done
docker run --rm --entrypoint php smartasset-ci-app:local -l /var/www/bootstrap/bootstrap.php
# Exercise actual speech recognition, without AWS credentials or any real user media.
docker run --rm --entrypoint php \
    --mount "type=bind,source=$PWD/tests/final-fixtures/solar-voice.wav,target=/tmp/smartasset-ci.wav,readonly" \
    smartasset-ci-worker:local -r '
    require "/var/www/worker/WhisperTranscriber.php";
    $text = WhisperTranscriber::transcribe("/tmp/smartasset-ci.wav", "audio/wav", static function (): void {});
    if (!preg_match("~solar|sunlight|photovoltaic|energy~i", $text)) {
        fwrite(STDERR, "Audio smoke test did not recognize the synthetic solar speech.\n");
        exit(1);
    }
    echo "Whisper speech recognition smoke test passed: ", $text, PHP_EOL;
'
echo "Both images built and passed static PHP/runtime dependency checks."
