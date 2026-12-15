#!/usr/bin/env bash
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
CLUSTER=smart-asset-platform
APP_SERVICE=smart-asset-app
BOOTSTRAP_FAMILY=smart-asset-bootstrap
TMP=$(mktemp -d); chmod 700 "$TMP"; trap 'rm -rf "$TMP"' EXIT

APP_TASK=$(aws ecs describe-services --cluster "$CLUSTER" --services "$APP_SERVICE" --query 'services[0].taskDefinition' --output text)
aws ecs describe-task-definition --task-definition "$APP_TASK" --query taskDefinition > "$TMP/app.json"
APP_IMAGE=$(python3 - "$TMP/app.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
print(next(c["image"] for c in d["containerDefinitions"] if c["name"]=="app"))
PY
)

aws ecs describe-task-definition --task-definition "$BOOTSTRAP_FAMILY" --query taskDefinition > "$TMP/bootstrap.json"
python3 - "$TMP/bootstrap.json" "$TMP/new-bootstrap.json" "$APP_IMAGE" <<'PY'
import json,sys
src,dst,image=sys.argv[1:]
d=json.load(open(src))
for k in ("taskDefinitionArn","revision","status","requiresAttributes","compatibilities","registeredAt","registeredBy"):
    d.pop(k,None)
c=next(c for c in d["containerDefinitions"] if c["name"]=="bootstrap")
c["image"]=image
json.dump(d,open(dst,"w"))
PY
BOOT_TASK=$(aws ecs register-task-definition --cli-input-json "file://$TMP/new-bootstrap.json" --query taskDefinition.taskDefinitionArn --output text)
aws ecs describe-services --cluster "$CLUSTER" --services "$APP_SERVICE" --query 'services[0].networkConfiguration.awsvpcConfiguration' > "$TMP/network.json"
python3 - "$TMP/network.json" "$TMP/run-network.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if not d or not d.get("subnets") or not d.get("securityGroups"):
    raise SystemExit("App service network configuration is incomplete.")
json.dump({"awsvpcConfiguration":d},open(sys.argv[2],"w"))
PY
aws ecs run-task --cluster "$CLUSTER" --task-definition "$BOOT_TASK" --launch-type FARGATE --platform-version 1.4.0 --network-configuration "file://$TMP/run-network.json" > "$TMP/run.json"
TASK_ARN=$(python3 - "$TMP/run.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d.get("failures") or not d.get("tasks"): raise SystemExit("Could not start migration task: "+str(d.get("failures")))
print(d["tasks"][0]["taskArn"])
PY
)
echo "Waiting for authentication schema migration task..."
aws ecs wait tasks-stopped --cluster "$CLUSTER" --tasks "$TASK_ARN"
EXIT_CODE=$(aws ecs describe-tasks --cluster "$CLUSTER" --tasks "$TASK_ARN" --query 'tasks[0].containers[0].exitCode' --output text)
if [[ "$EXIT_CODE" != "0" ]]; then
  aws ecs describe-tasks --cluster "$CLUSTER" --tasks "$TASK_ARN" --query 'tasks[0].{reason:stoppedReason,containers:containers[].reason}' || true
  aws logs tail "/ecs/$CLUSTER/bootstrap" --since 20m || true
  echo "Authentication database migration failed." >&2
  exit 1
fi
echo "Authentication schema migration completed successfully."
