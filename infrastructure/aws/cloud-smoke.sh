#!/usr/bin/env bash
# Run from repository root. Use only with your dedicated demo bucket/queue.
# The test uses the local database and scoped STS credentials, never the admin
# access keys inside a container. ECS production uses task roles instead.
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
if [[ ! -f .env || ! -f docker-compose.yml ]]; then
    echo "Run from the project root." >&2; exit 1
fi
caller=$(aws sts get-caller-identity --query Arn --output text)
case "$caller" in
    arn:aws:iam::*:user/*) ;;
    *) echo "This test requires an authorized IAM user with long-term CLI credentials (not root or an assumed role)." >&2; exit 1 ;;
esac
account=$(aws sts get-caller-identity --query Account --output text)
export AWS_S3_BUCKET="smart-asset-platform-$account"
export AWS_SQS_QUEUE_URL=$(aws sqs get-queue-url --queue-name smart-asset-platform-jobs --query QueueUrl --output text)
aws s3api head-bucket --bucket "$AWS_S3_BUCKET"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"; unset AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN' EXIT
echo "Testing the documented 1024-dimensional multimodal request..."
aws bedrock-runtime invoke-model --model-id amazon.titan-embed-image-v1 \
    --content-type application/json --accept application/json \
    --cli-binary-format raw-in-base64-out \
    --body '{"inputText":"server rack","embeddingConfig":{"outputEmbeddingLength":1024}}' \
    "$tmp/embedding.json" >/dev/null
python3 - "$tmp/embedding.json" <<'PY'
import json, sys
v = json.load(open(sys.argv[1])).get('embedding', [])
if len(v) != 1024:
    raise SystemExit(f"Expected 1024 dimensions; received {len(v)}. Database unchanged.")
print("Multimodal embedding verified: 1024 dimensions.")
PY

echo "Applying a non-destructive migration to the LOCAL Compose database..."
docker compose stop ai-worker
docker compose up -d postgres-db
docker compose exec -T postgres-db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < migrations/003_aws_multimodal_1024.sql
docker compose build app-processor ai-worker
for service in app-processor ai-worker; do
    docker compose run --rm --no-deps --entrypoint sh "$service" -c 'find /var/www/shared -name "*.php" -exec php -l {} \;'
done
docker compose run --rm --no-deps --entrypoint sh app-processor -c 'php -l /var/www/html/upload.php && php -l /var/www/html/search.php && php -l /var/www/html/index.php && php -r "exit(extension_loaded(\"gd\")?0:1);"'
docker compose run --rm --no-deps --entrypoint sh ai-worker -c 'php -l /var/www/worker/AssetProcessor.php && php -l /var/www/worker/worker.php && php -l /var/www/worker/entrypoint.php && php -r "exit(extension_loaded(\"gd\")?0:1);"'

echo "Requesting one hour of restricted test credentials..."
policy=$(python3 - "$account" "$AWS_REGION" "$AWS_S3_BUCKET" <<'PY'
import sys,json
a,r,b=sys.argv[1:]
model=lambda m: f"arn:aws:bedrock:{r}::foundation-model/{m}"
rules=[
{"Effect":"Allow","Action":["s3:GetObject","s3:PutObject"],"Resource":[f"arn:aws:s3:::{b}/uploads/*",f"arn:aws:s3:::{b}/transcriptions/*"]},
{"Effect":"Allow","Action":["s3:ListBucket","s3:GetBucketLocation"],"Resource":f"arn:aws:s3:::{b}"},
{"Effect":"Allow","Action":["sqs:ReceiveMessage","sqs:DeleteMessage","sqs:ChangeMessageVisibility","sqs:GetQueueAttributes"],"Resource":f"arn:aws:sqs:{r}:{a}:smart-asset-platform-jobs"},
{"Effect":"Allow","Action":"bedrock:InvokeModel","Resource":[model("amazon.nova-lite-v1:0"),model("amazon.titan-embed-text-v2:0"),model("amazon.titan-embed-image-v1")]},
{"Effect":"Allow","Action":["transcribe:StartTranscriptionJob","transcribe:GetTranscriptionJob"],"Resource":f"arn:aws:transcribe:{r}:{a}:transcription-job/smartasset-*"}]
p=json.dumps({"Version":"2012-10-17","Statement":rules},separators=(',',':'))
assert len(p)<=2048
print(p)
PY
)
# Do not echo the response or store credentials in a file.
credentials=$(aws sts get-federation-token --name smartasset-smoke --duration-seconds 3600 --policy "$policy" \
    --query 'Credentials.[AccessKeyId,SecretAccessKey,SessionToken]' --output text)
read -r AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN <<< "$credentials"
unset credentials
export AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN
if [[ -z "$AWS_ACCESS_KEY_ID" || -z "$AWS_SECRET_ACCESS_KEY" || -z "$AWS_SESSION_TOKEN" ]]; then
    echo "Failed to acquire temporary credentials." >&2; exit 1
fi

docker compose -f docker-compose.yml -f infrastructure/aws/compose.cloud-smoke.yml up -d --force-recreate app-processor ai-worker
unset AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN
echo ""
echo "AWS integration mode started: local PostgreSQL + S3 + SQS + Bedrock + Transcribe."
echo "Use the dashboard over your existing SSH tunnel, port 8081."
echo "Temporary credentials expire in one hour; Docker administrators can inspect container environment."
echo "Do not expose the demo dashboard to the public internet."
echo "Watch progress: docker compose logs -f ai-worker"
echo "Restore mock/local mode: bash infrastructure/aws/restore-local.sh"
