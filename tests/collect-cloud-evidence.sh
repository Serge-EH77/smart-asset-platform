#!/usr/bin/env bash
# Collect selected, non-secret infrastructure fields, and do not change resources.
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
out="${1:-/tmp/smartasset-evidence}"
mkdir -p "$out"
cd "$(dirname "$0")/.."
git rev-parse HEAD > "$out/git-commit.txt"
git status --short > "$out/git-status.txt"
aws ecs describe-services --cluster smart-asset-platform --services smart-asset-app smart-asset-worker --query 'services[].{Service:serviceName,Status:status,Desired:desiredCount,Running:runningCount,Pending:pendingCount,Revision:taskDefinition,Rollout:deployments[0].rolloutState}' --output json > "$out/ecs-services.json"
aws rds describe-db-instances --db-instance-identifier smart-asset-platform-db --query 'DBInstances[0].{Engine:Engine,Version:EngineVersion,Status:DBInstanceStatus,PubliclyAccessible:PubliclyAccessible}' --output json > "$out/rds.json"
account=$(aws sts get-caller-identity --query Account --output text)
aws s3api get-public-access-block --bucket "smart-asset-platform-$account" --query PublicAccessBlockConfiguration --output json > "$out/s3-public-access.json"
queue=$(aws sqs get-queue-url --queue-name smart-asset-platform-jobs --query QueueUrl --output text)
aws sqs get-queue-attributes --queue-url "$queue" --attribute-names ApproximateNumberOfMessages ApproximateNumberOfMessagesNotVisible ApproximateNumberOfMessagesDelayed --query Attributes --output json > "$out/sqs-counts.json"
aws elbv2 describe-target-groups --names smartasset-app-tg --query 'TargetGroups[0].TargetGroupArn' --output text > "$out/target-group.txt"
aws elbv2 describe-target-health --target-group-arn "$(cat "$out/target-group.txt")" --query 'TargetHealthDescriptions[].TargetHealth.{State:State,Reason:Reason}' --output json > "$out/alb-health.json"
# GitHub runner result is still independently verified from the Actions page.
echo "Evidence written to $out"
cat "$out/ecs-services.json"
