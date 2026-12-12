#!/usr/bin/env bash
# Run on the homelab, with the existing authorized deployment IAM identity.
# No need to provide GitHub AWS keys or reveal any passwords.
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_DEFAULT_OUTPUT=json AWS_PAGER=""
cd "$(dirname "$0")/../.."
command -v aws >/dev/null
command -v python3 >/dev/null
remote=$(git remote get-url origin)
repo=$(python3 - "$remote" <<'PY'
import re,sys
remote=sys.argv[1]
m=re.search(r'(?:[:/])([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?$',remote)
if not m: raise SystemExit('Cannot determine GitHub owner/repository from origin.')
print('/'.join(m.groups()))
PY
)
echo "Detected repository: $repo"
if [[ -z "${OIDC_SUBJECT:-}" ]]; then
    echo 'Copy the OIDC subject from the GitHub Actions one-time setup job summary (only the repo:... value).'
    read -r -p 'OIDC subject: ' OIDC_SUBJECT
fi
export OIDC_SUBJECT
python3 - "$repo" <<'PY'
import os,re,sys
subject=os.environ['OIDC_SUBJECT'].strip()
m=re.fullmatch(r'repo:([A-Za-z0-9_.-]+)(?:@[0-9]+)?/([A-Za-z0-9_.-]+)(?:@[0-9]+)?:ref:refs/heads/main',subject)
if not m or '/'.join(m.groups()).casefold()!=sys.argv[1].casefold():
    raise SystemExit("Subject must identify the exact origin repository and main branch (no wildcards).")
if subject!=os.environ['OIDC_SUBJECT']:
    raise SystemExit("Remove surrounding whitespace from the subject.")
PY
caller=$(aws sts get-caller-identity --query Arn --output text)
[[ "$caller" != *:root ]] || { echo 'Use the deployment IAM identity, not root.' >&2; exit 1; }
account=$(aws sts get-caller-identity --query Account --output text)
cluster=smart-asset-platform
role_name=smart-asset-platform-ci-role
provider="arn:aws:iam::$account:oidc-provider/token.actions.githubusercontent.com"
temp=$(mktemp -d); chmod 700 "$temp"
trap 'rm -rf "$temp"' EXIT
echo 'Verifying the two existing ECS services and their execution/task roles...'
aws ecs describe-services --cluster "$cluster" --services smart-asset-app smart-asset-worker > "$temp/services.json"
python3 - "$temp/services.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d.get('failures') or {s['serviceName'] for s in d['services'] if s['status']=='ACTIVE'}!={'smart-asset-app','smart-asset-worker'}:
    raise SystemExit('Batch 4 ECS services are missing; deploy Batch 4 first.')
PY
app_role=$(aws iam get-role --role-name smart-asset-platform-app-role --query Role.Arn --output text)
worker_role=$(aws iam get-role --role-name smart-asset-platform-worker-role --query Role.Arn --output text)
exec_role=$(aws iam get-role --role-name smart-asset-platform-execution-role --query Role.Arn --output text)
if ! aws iam get-open-id-connect-provider --open-id-connect-provider-arn "$provider" > "$temp/provider.json" 2>"$temp/error"; then
    grep -q NoSuchEntity "$temp/error" || { cat "$temp/error" >&2; exit 1; }
    aws iam create-open-id-connect-provider --url https://token.actions.githubusercontent.com --client-id-list sts.amazonaws.com >/dev/null
else
    if ! python3 - "$temp/provider.json" <<'PY'
import sys,json
raise SystemExit(0 if 'sts.amazonaws.com' in json.load(open(sys.argv[1]))['ClientIDList'] else 1)
PY
    then
        aws iam add-client-id-to-open-id-connect-provider --open-id-connect-provider-arn "$provider" --client-id sts.amazonaws.com
    fi
fi
python3 - "$temp" "$account" "$provider" "$app_role" "$worker_role" "$exec_role" <<'PY'
import json,os,pathlib,sys
p=pathlib.Path(sys.argv[1]); a,provider,app,worker,execution=sys.argv[2:]
region='us-east-1'
cluster='smart-asset-platform'
trust={"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":{"Federated":provider},"Action":"sts:AssumeRoleWithWebIdentity","Condition":{"StringEquals":{"token.actions.githubusercontent.com:aud":"sts.amazonaws.com","token.actions.githubusercontent.com:sub":os.environ["OIDC_SUBJECT"]}}}]}
repos=[f"arn:aws:ecr:{region}:{a}:repository/{cluster}/{name}" for name in ('app-processor','ai-worker')]
services=[f"arn:aws:ecs:{region}:{a}:service/{cluster}/{name}" for name in ('smart-asset-app','smart-asset-worker')]
policy={"Version":"2012-10-17","Statement":[
    {"Sid":"EcrAuth","Effect":"Allow","Action":"ecr:GetAuthorizationToken","Resource":"*"},
    {"Sid":"PushProjectImages","Effect":"Allow","Action":["ecr:BatchCheckLayerAvailability","ecr:InitiateLayerUpload","ecr:UploadLayerPart","ecr:CompleteLayerUpload","ecr:PutImage","ecr:BatchGetImage","ecr:GetDownloadUrlForLayer"],"Resource":repos},
    {"Sid":"TaskDefinitionRevisions","Effect":"Allow","Action":["ecs:DescribeTaskDefinition","ecs:RegisterTaskDefinition"],"Resource":"*"},
    {"Sid":"UpdateProjectServices","Effect":"Allow","Action":["ecs:DescribeServices","ecs:UpdateService"],"Resource":services},
    {"Sid":"PassOnlyProjectTaskRoles","Effect":"Allow","Action":"iam:PassRole","Resource":[app,worker,execution],"Condition":{"StringEquals":{"iam:PassedToService":"ecs-tasks.amazonaws.com"}}}
]}
(p/'trust.json').write_text(json.dumps(trust))
(p/'permissions.json').write_text(json.dumps(policy))
PY
if aws iam get-role --role-name "$role_name" > "$temp/role.json" 2>"$temp/error"; then
    # Do not accidentally reuse a role that has broader access from elsewhere.
    aws iam list-attached-role-policies --role-name "$role_name" > "$temp/attached.json"
    aws iam list-role-policies --role-name "$role_name" > "$temp/inline.json"
    python3 - "$temp" <<'PY'
import json,pathlib,sys
p=pathlib.Path(sys.argv[1])
if json.loads((p/'attached.json').read_text())['AttachedPolicies'] or set(json.loads((p/'inline.json').read_text())['PolicyNames'])-{'SmartAssetCICD'}:
    raise SystemExit('Existing CI role has unexpected policies. Review it before proceeding.')
PY
    aws iam update-assume-role-policy --role-name "$role_name" --policy-document "file://$temp/trust.json"
else
    grep -q NoSuchEntity "$temp/error" || { cat "$temp/error" >&2; exit 1; }
    aws iam create-role --role-name "$role_name" --assume-role-policy-document "file://$temp/trust.json" --description 'SmartAsset GitHub main branch deployment only' >/dev/null
fi
aws iam put-role-policy --role-name "$role_name" --policy-name SmartAssetCICD --policy-document "file://$temp/permissions.json"
arn=$(aws iam get-role --role-name "$role_name" --query Role.Arn --output text)
echo
echo 'Add this repository variable in GitHub Settings > Secrets and variables > Actions > Variables:'
echo "AWS_DEPLOY_ROLE_ARN=$arn"
echo 'After saving the variable, open Actions > SmartAsset CI/CD > Run workflow, branch main.'
