#!/usr/bin/env bash
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
account=$(aws sts get-caller-identity --query Account --output text)
bucket="smart-asset-platform-$account"
worker="smart-asset-platform-worker-role"
aws s3api head-bucket --bucket "$bucket"
aws iam get-role --role-name "$worker" --query 'Role.RoleName' --output text
# Extra bucket-level reads for Transcribe. Existing object-level rights stay intact.
policy=$(python3 - "$bucket" <<'PY'
import json,sys
print(json.dumps({"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["s3:GetBucketLocation","s3:ListBucket"],"Resource":"arn:aws:s3:::"+sys.argv[1]}]}, separators=(',',':')))
PY
)
aws iam put-role-policy --role-name "$worker" --policy-name SmartAssetTranscribeBucketAccess --policy-document "$policy"
echo "Added scoped Transcribe bucket access to $worker."
