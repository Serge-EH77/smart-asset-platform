#!/usr/bin/env bash
# Deploy only the application images. Reuse live ECS configuration and secrets.
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_DEFAULT_OUTPUT=json AWS_PAGER=""
export AWS_RETRY_MODE=standard AWS_MAX_ATTEMPTS=5
cd "$(dirname "$0")/../.."
[[ "${GITHUB_REF:-}" == refs/heads/main ]] || { echo "Deployment requires main." >&2; exit 1; }
: "${GITHUB_SHA:?}" "${GITHUB_RUN_ID:?}" "${GITHUB_RUN_ATTEMPT:?}"
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ && "$GITHUB_RUN_ID" =~ ^[0-9]+$ && "$GITHUB_RUN_ATTEMPT" =~ ^[0-9]+$ ]] || exit 1
cluster=smart-asset-platform
app=smart-asset-app
worker=smart-asset-worker
account=$(aws sts get-caller-identity --query Account --output text)
registry="$account.dkr.ecr.$AWS_REGION.amazonaws.com"
tag="$GITHUB_SHA-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"
app_image="$registry/$cluster/app-processor:$tag"
worker_image="$registry/$cluster/ai-worker:$tag"
tmp=$(mktemp -d)
chmod 700 "$tmp"
trap 'rm -rf "$tmp"; docker logout "$registry" >/dev/null 2>&1 || true' EXIT

echo 'Checking current services before deployment. Paused or unstable services are not automatically resumed.'
aws ecs describe-services --cluster "$cluster" --services "$app" "$worker" > "$tmp/services.json"
read -r old_app old_worker < <(python3 - "$tmp/services.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d.get("failures"): raise SystemExit("A required ECS service was not found.")
services={s["serviceName"]:s for s in d["services"]}
names=["smart-asset-app","smart-asset-worker"]
for n in names:
    s=services[n]
    if s["status"]!="ACTIVE" or s["desiredCount"]<1 or s["runningCount"]!=s["desiredCount"] or s["pendingCount"] or len(s["deployments"])!=1 or s["deploymentController"]["type"]!="ECS":
        raise SystemExit("Service must already be healthy and stable: "+n)
print(*(services[n]["taskDefinition"] for n in names))
PY
)
aws ecs describe-task-definition --task-definition "$old_app" --query taskDefinition > "$tmp/old-app.json"
aws ecs describe-task-definition --task-definition "$old_worker" --query taskDefinition > "$tmp/old-worker.json"

python3 infrastructure/aws/ci-task-revision.py "$tmp/old-app.json" "$tmp/new-app.json" smart-asset-app app "$app_image"
python3 infrastructure/aws/ci-task-revision.py "$tmp/old-worker.json" "$tmp/new-worker.json" smart-asset-worker worker "$worker_image"

echo 'Pushing new project images...'
aws ecr get-login-password | docker login --username AWS --password-stdin "$registry"
docker tag smartasset-ci-app:local "$app_image"
docker tag smartasset-ci-worker:local "$worker_image"
docker push "$app_image"
docker push "$worker_image"
docker logout "$registry" >/dev/null
new_app=$(aws ecs register-task-definition --cli-input-json "file://$tmp/new-app.json" --query taskDefinition.taskDefinitionArn --output text)
new_worker=$(aws ecs register-task-definition --cli-input-json "file://$tmp/new-worker.json" --query taskDefinition.taskDefinitionArn --output text)
verify_once() {
    aws ecs describe-services --cluster "$cluster" --services "$app" "$worker" > "$tmp/live.json" || return 1
    python3 - "$tmp/live.json" "$1" "$2" <<'PY'
import json, sys
data = json.load(open(sys.argv[1]))
expected = {"smart-asset-app": sys.argv[2], "smart-asset-worker": sys.argv[3]}
services = {s["serviceName"]: s for s in data.get("services", [])}
if data.get("failures") or set(services) != set(expected):
    raise SystemExit(1)

ready, failed = True, False
for name, s in services.items():
    deployments = s.get("deployments", [])
    primary = next((d for d in deployments if d["status"] == "PRIMARY"), {})
    state = primary.get("rolloutState", "UNKNOWN")
    revision = s["taskDefinition"]

    print(f"{name}: {revision.rsplit('/', 1)[-1]} rollout={state} running={s['runningCount']}/{s['desiredCount']} pending={s['pendingCount']}")

    if state == "FAILED":
        failed = True

    if not (s["status"] == "ACTIVE"
            and revision == expected[name]
            and primary.get("taskDefinition") == expected[name]
            and len(deployments) == 1
            and state == "COMPLETED"
            and s["desiredCount"] > 0
            and s["runningCount"] == s["desiredCount"]
            and s["pendingCount"] == 0):
        ready = False

raise SystemExit(2 if failed else 0 if ready else 1)
PY
}

verify() {
    local attempt result
    for ((attempt=1; attempt<=20; attempt++)); do
        if verify_once "$@"; then
            return 0
        else
            result=$?
        fi

        if ((result == 2)); then
            echo "ECS reported a FAILED rollout." >&2
            return 1
        fi

        if ((attempt < 20)); then
            echo "Waiting for rollout completion ($attempt/20)..."
            sleep 15
        fi
    done

    echo "Timed out waiting for both expected revisions." >&2
    return 1
}
update() {
    # Do not modify network, role, secret, desired count or other service settings.
    aws ecs update-service --cluster "$cluster" --service "$1" --task-definition "$2" >/dev/null
}
echo 'Deploying revisions (ECS circuit breakers remain enabled)...'
if update "$worker" "$new_worker" && update "$app" "$new_app" &&
   aws ecs wait services-stable --cluster "$cluster" --services "$app" "$worker" &&
   verify "$new_app" "$new_worker"; then
    echo 'Deployment verified successfully.'
    if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then
        {
            echo '### ECS deployment successful'
            echo ''
            echo "- App: `$new_app`"
            echo "- Worker: `$new_worker`"
            echo "- Source revision: `$GITHUB_SHA`"
        } >> "$GITHUB_STEP_SUMMARY"
    fi
    exit 0
fi
echo 'Deployment did not stabilize on the requested revisions. Attempting to restore both prior revisions.' >&2
aws ecs describe-services --cluster "$cluster" --services "$app" "$worker" --query 'services[].{name:serviceName,events:events[:3]}' || true
rollback_failed=0
update "$worker" "$old_worker" || rollback_failed=1
update "$app" "$old_app" || rollback_failed=1
aws ecs wait services-stable --cluster "$cluster" --services "$app" "$worker" || rollback_failed=1
verify "$old_app" "$old_worker" || rollback_failed=1
if [[ "$rollback_failed" == 0 ]]; then
    echo 'Restored and verified both prior task revisions.' >&2
else
    echo 'Rollback could not be verified. Inspect both ECS services immediately.' >&2
fi
exit 1
