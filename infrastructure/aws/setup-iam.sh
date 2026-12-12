
#!/usr/bin/env bash

set -euo pipefail

export AWS_REGION=us-east-1
export AWS_DEFAULT_REGION="$AWS_REGION"
export AWS_PAGER=""

PROJECT_NAME=smart-asset-platform

ACCOUNT_ID=$(aws sts get-caller-identity \
    --query Account --output text)

BUCKET="${PROJECT_NAME}-${ACCOUNT_ID}"

QUEUE_ARN="arn:aws:sqs:${AWS_REGION}:${ACCOUNT_ID}:${PROJECT_NAME}-jobs"

APP_ROLE="${PROJECT_NAME}-app-role"
WORKER_ROLE="${PROJECT_NAME}-worker-role"
EXECUTION_ROLE="${PROJECT_NAME}-execution-role"

TMP_DIR=$(mktemp -d)
trap 'rm -rf "$TMP_DIR"' EXIT

cat > "$TMP_DIR/trust.json" <<EOF
{
    "Version": "2012-10-17",
    "Statement": [
        {
            "Effect": "Allow",
            "Principal": {
                "Service": "ecs-tasks.amazonaws.com"
            },
            "Action": "sts:AssumeRole",
            "Condition": {
                "StringEquals": {
                    "aws:SourceAccount": "$ACCOUNT_ID"
                },
                "ArnLike": {
                    "aws:SourceArn": "arn:aws:ecs:$AWS_REGION:$ACCOUNT_ID:*"
                }
            }
        }
    ]
}
EOF

create_role() {
    local ROLE_NAME="$1"

    if ! aws iam get-role \
        --role-name "$ROLE_NAME" \
        >/dev/null 2>&1; then

        aws iam create-role \
            --role-name "$ROLE_NAME" \
            --assume-role-policy-document \
            "file://$TMP_DIR/trust.json" \
            >/dev/null
    fi

    echo "Role ready: $ROLE_NAME"
}

create_role "$APP_ROLE"
create_role "$WORKER_ROLE"
create_role "$EXECUTION_ROLE"

echo "Configuring App Processor permissions..."

cat > "$TMP_DIR/app-policy.json" <<EOF
{
    "Version": "2012-10-17",
    "Statement": [
        {
            "Effect": "Allow",
            "Action": [
                "s3:PutObject"
            ],
            "Resource": "arn:aws:s3:::$BUCKET/uploads/*"
        },
        {
            "Effect": "Allow",
            "Action": "bedrock:InvokeModel",
            "Resource": [
                "arn:aws:bedrock:$AWS_REGION::foundation-model/amazon.titan-embed-text-v2:0",
                "arn:aws:bedrock:$AWS_REGION::foundation-model/amazon.titan-embed-image-v1"
            ]
        }
    ]
}
EOF

aws iam put-role-policy \
    --role-name "$APP_ROLE" \
    --policy-name SmartAssetAppPolicy \
    --policy-document "file://$TMP_DIR/app-policy.json"

echo "Configuring AI Worker permissions..."

cat > "$TMP_DIR/worker-policy.json" <<EOF
{
    "Version": "2012-10-17",
    "Statement": [
        {
            "Effect": "Allow",
            "Action": [
                "s3:GetObject"
            ],
            "Resource": "arn:aws:s3:::$BUCKET/uploads/*"
        },
        {
            "Effect": "Allow",
            "Action": [
                "s3:GetObject",
                "s3:PutObject"
            ],
            "Resource": "arn:aws:s3:::$BUCKET/transcriptions/*"
        },
        {
            "Effect": "Allow",
            "Action": [
                "sqs:ReceiveMessage",
                "sqs:DeleteMessage",
                "sqs:ChangeMessageVisibility",
                "sqs:GetQueueAttributes"
            ],
            "Resource": "$QUEUE_ARN"
        },
        {
            "Effect": "Allow",
            "Action": "bedrock:InvokeModel",
            "Resource": [
                "arn:aws:bedrock:$AWS_REGION::foundation-model/amazon.nova-lite-v1:0",
                "arn:aws:bedrock:$AWS_REGION::foundation-model/amazon.titan-embed-text-v2:0",
                "arn:aws:bedrock:$AWS_REGION::foundation-model/amazon.titan-embed-image-v1"
            ]
        },
        {
            "Effect": "Allow",
            "Action": [
                "transcribe:StartTranscriptionJob",
                "transcribe:GetTranscriptionJob"
            ],
            "Resource": "arn:aws:transcribe:$AWS_REGION:$ACCOUNT_ID:transcription-job/smartasset-*"
        }
    ]
}
EOF

aws iam put-role-policy \
    --role-name "$WORKER_ROLE" \
    --policy-name SmartAssetWorkerPolicy \
    --policy-document "file://$TMP_DIR/worker-policy.json"

echo "Configuring ECS execution permissions..."

aws iam attach-role-policy \
    --role-name "$EXECUTION_ROLE" \
    --policy-arn \
    arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy

echo ""
echo "========================================"
echo "IAM TASK ROLES READY"
echo "========================================"

echo "APP_ROLE_ARN=arn:aws:iam::$ACCOUNT_ID:role/$APP_ROLE"
echo "WORKER_ROLE_ARN=arn:aws:iam::$ACCOUNT_ID:role/$WORKER_ROLE"
echo "EXECUTION_ROLE_ARN=arn:aws:iam::$ACCOUNT_ID:role/$EXECUTION_ROLE"
