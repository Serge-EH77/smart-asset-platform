#!/usr/bin/env bash
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
for svc in smart-asset-app smart-asset-worker; do
    aws ecs update-service --cluster smart-asset-platform --service "$svc" --desired-count 0 >/dev/null
done
echo 'ECS tasks scaling to zero. ALB, RDS, ECR, S3 and related resources remain and may incur charges.'
echo 'Resume by setting desired count to 1 for each service. Keep local smoke worker stopped.'
