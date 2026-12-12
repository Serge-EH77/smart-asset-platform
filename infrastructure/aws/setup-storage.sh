#!/usr/bin/env bash

set -euo pipefail

export AWS_REGION=us-east-1
export AWS_DEFAULT_REGION="$AWS_REGION"
export AWS_PAGER=""

PROJECT_NAME=smart-asset-platform

ACCOUNT_ID=$(aws sts get-caller-identity \
    --query Account --output text)

BUCKET="${PROJECT_NAME}-${ACCOUNT_ID}"
QUEUE_NAME="${PROJECT_NAME}-jobs"
DLQ_NAME="${PROJECT_NAME}-dlq"

TMP_DIR=$(mktemp -d)
trap 'rm -rf "$TMP_DIR"' EXIT

echo "Creating S3 bucket..."

if ! aws s3api head-bucket \
    --bucket "$BUCKET" 2>/dev/null; then

    aws s3api create-bucket \
        --bucket "$BUCKET" \
        --region "$AWS_REGION"
fi

echo "Securing S3 bucket..."

aws s3api put-public-access-block \
    --bucket "$BUCKET" \
    --public-access-block-configuration \
    'BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true'

aws s3api put-bucket-encryption \
    --bucket "$BUCKET" \
    --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"AES256"}}]}'

echo "Creating dead-letter queue..."

DLQ_URL=$(aws sqs create-queue \
    --queue-name "$DLQ_NAME" \
    --attributes \
    MessageRetentionPeriod=1209600,SqsManagedSseEnabled=true \
    --query QueueUrl \
    --output text)

DLQ_ARN=$(aws sqs get-queue-attributes \
    --queue-url "$DLQ_URL" \
    --attribute-names QueueArn \
    --query Attributes.QueueArn \
    --output text)

export DLQ_ARN TMP_DIR

echo "Creating main queue..."

python3 - <<'PY'
import os
import json

attributes = {
    "VisibilityTimeout": "360",
    "ReceiveMessageWaitTimeSeconds": "20",
    "MessageRetentionPeriod": "345600",
    "SqsManagedSseEnabled": "true",
    "RedrivePolicy": json.dumps({
        "deadLetterTargetArn": os.environ["DLQ_ARN"],
        "maxReceiveCount": 4
    })
}

with open(os.environ["TMP_DIR"] + "/queue.json", "w") as f:
    json.dump(attributes, f)
PY

QUEUE_URL=$(aws sqs create-queue \
    --queue-name "$QUEUE_NAME" \
    --attributes "file://$TMP_DIR/queue.json" \
    --query QueueUrl \
    --output text)

QUEUE_ARN=$(aws sqs get-queue-attributes \
    --queue-url "$QUEUE_URL" \
    --attribute-names QueueArn \
    --query Attributes.QueueArn \
    --output text)

export BUCKET ACCOUNT_ID QUEUE_ARN

echo "Configuring S3-to-SQS permissions..."

python3 - <<'PY'
import os
import json

policy = {
    "Version": "2012-10-17",
    "Statement": [{
        "Sid": "AllowS3Notifications",
        "Effect": "Allow",
        "Principal": {
            "Service": "s3.amazonaws.com"
        },
        "Action": "sqs:SendMessage",
        "Resource": os.environ["QUEUE_ARN"],
        "Condition": {
            "ArnEquals": {
                "aws:SourceArn":
                    "arn:aws:s3:::" + os.environ["BUCKET"]
            },
            "StringEquals": {
                "aws:SourceAccount":
                    os.environ["ACCOUNT_ID"]
            }
        }
    }]
}

with open(os.environ["TMP_DIR"] + "/policy.json", "w") as f:
    json.dump({"Policy": json.dumps(policy)}, f)

notification = {
    "QueueConfigurations": [{
        "Id": "AssetCreated",
        "QueueArn": os.environ["QUEUE_ARN"],
        "Events": ["s3:ObjectCreated:*"],
        "Filter": {
            "Key": {
                "FilterRules": [{
                    "Name": "prefix",
                    "Value": "uploads/"
                }]
            }
        }
    }]
}

with open(os.environ["TMP_DIR"] + "/notification.json", "w") as f:
    json.dump(notification, f)
PY

aws sqs set-queue-attributes \
    --queue-url "$QUEUE_URL" \
    --attributes "file://$TMP_DIR/policy.json"

echo "Waiting for queue policy propagation..."

sleep 60

echo "Configuring S3 event notifications..."

aws s3api put-bucket-notification-configuration \
    --bucket "$BUCKET" \
    --notification-configuration \
    "file://$TMP_DIR/notification.json"

echo ""
echo "========================================"
echo "AWS STORAGE INFRASTRUCTURE READY"
echo "========================================"
echo ""
echo "AWS_REGION=$AWS_REGION"
echo "AWS_S3_BUCKET=$BUCKET"
echo "AWS_SQS_QUEUE_URL=$QUEUE_URL"
echo "AWS_SQS_DLQ_URL=$DLQ_URL"
echo ""
