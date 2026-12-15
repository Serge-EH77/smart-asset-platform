#!/usr/bin/env bash
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
CLUSTER=smart-asset-platform
SERVICE=smart-asset-app
SECRET_NAME=smart-asset-platform/auth-encryption-key
TMP=$(mktemp -d); chmod 700 "$TMP"; trap 'rm -rf "$TMP"' EXIT
SECRET_VALUE=$(openssl rand -base64 32)
if aws secretsmanager describe-secret --secret-id "$SECRET_NAME" >/dev/null 2>&1; then
  SECRET_ARN=$(aws secretsmanager describe-secret --secret-id "$SECRET_NAME" --query ARN --output text)
else
  SECRET_ARN=$(aws secretsmanager create-secret --name "$SECRET_NAME" --description "AES-256-GCM key for SmartAsset TOTP secret encryption" --secret-string "$SECRET_VALUE" --query ARN --output text)
fi
unset SECRET_VALUE
aws ecs describe-services --cluster "$CLUSTER" --services "$SERVICE" --query 'services[0].taskDefinition' --output text > "$TMP/task-arn"
TASK_ARN=$(cat "$TMP/task-arn")
aws ecs describe-task-definition --task-definition "$TASK_ARN" --query taskDefinition > "$TMP/task.json"
python3 - "$TMP/task.json" "$TMP/new-task.json" "$SECRET_ARN" <<'PY'
import json,sys
src,dst,arn=sys.argv[1:]
d=json.load(open(src))
for k in ("taskDefinitionArn","revision","status","requiresAttributes","compatibilities","registeredAt","registeredBy"):
    d.pop(k,None)
c=next(x for x in d["containerDefinitions"] if x["name"]=="app")
secrets=c.setdefault("secrets",[])
secrets=[x for x in secrets if x["name"]!="AUTH_ENCRYPTION_KEY"]
secrets.append({"name":"AUTH_ENCRYPTION_KEY","valueFrom":arn})
c["secrets"]=secrets
json.dump(d,open(dst,"w"))
PY
EXEC_ROLE=$(python3 - "$TMP/task.json" <<'PY'
import json,sys
print(json.load(open(sys.argv[1]))["executionRoleArn"])
PY
)
ROLE_NAME="${EXEC_ROLE##*/}"
aws iam put-role-policy --role-name "$ROLE_NAME" --policy-name SmartAssetAuthEncryptionSecretRead --policy-document "$(python3 - "$SECRET_ARN" <<'PY'
import json,sys
print(json.dumps({"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["secretsmanager:GetSecretValue"],"Resource":[sys.argv[1]]}]}))
PY
)"
NEW_TASK=$(aws ecs register-task-definition --cli-input-json "file://$TMP/new-task.json" --query taskDefinition.taskDefinitionArn --output text)
aws ecs update-service --cluster "$CLUSTER" --service "$SERVICE" --task-definition "$NEW_TASK" >/dev/null
echo "AUTH_ENCRYPTION_KEY configured as an ECS Secrets Manager secret."
echo "Wait for ECS service $SERVICE to stabilize before continuing."
echo "Keep this key stable. Rotating it without re-encrypting stored TOTP secrets will lock out enrolled users."
