#!/usr/bin/env bash
# Run from project root after the Batch 4 overlay. Creates billable AWS resources.
set -euo pipefail
export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_DEFAULT_OUTPUT=json AWS_PAGER=""
export AWS_RETRY_MODE=standard AWS_MAX_ATTEMPTS=5
cd "$(dirname "$0")/../.."
for cmd in aws docker python3 git; do command -v "$cmd" >/dev/null || { echo "Missing $cmd" >&2; exit 1; }; done
: "${DEMO_CIDR:?Set DEMO_CIDR to your trusted public IPv4 address /32 (not 0.0.0.0/0)}"
python3 - "$DEMO_CIDR" <<'PY'
import ipaddress,sys
n=ipaddress.ip_network(sys.argv[1])
if n.version!=4 or n.prefixlen!=32 or not n.network_address.is_global:
    raise SystemExit("DEMO_CIDR must be a single public IPv4 address /32.")
PY
tmp=$(mktemp -d)
chmod 700 "$tmp"
trap 'rm -rf "$tmp"' EXIT
account=$(aws sts get-caller-identity --query Account --output text)
caller=$(aws sts get-caller-identity --query Arn --output text)
[[ "$caller" != *:root ]] || { echo 'Use your IAM deployment administrator, not root.' >&2; exit 1; }
cluster=smart-asset-platform
app=smart-asset-app
worker=smart-asset-worker
bucket="smart-asset-platform-$account"
queue=$(aws sqs get-queue-url --queue-name smart-asset-platform-jobs --query QueueUrl --output text)
aws s3api head-bucket --bucket "$bucket"
echo 'Checking RDS and roles...'
aws rds describe-db-instances --db-instance-identifier smart-asset-platform-db --query 'DBInstances[0]' > "$tmp/db.json"
read -r dbhost dbname dbuser vpc master_secret < <(python3 - "$tmp/db.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d['DBInstanceStatus']!='available' or d['PubliclyAccessible'] or not d.get('MasterUserSecret',{}).get('SecretArn'):
    raise SystemExit('RDS must be available, private, and have a managed master secret.')
if d['DBName']!='smart_assets': raise SystemExit('Unexpected RDS database name.')
print(d['Endpoint']['Address'],d['DBName'],d['MasterUsername'],d['DBSubnetGroup']['VpcId'],d['MasterUserSecret']['SecretArn'])
PY
)
sg() {
    aws ec2 describe-security-groups --filters "Name=vpc-id,Values=$vpc" "Name=group-name,Values=smart-asset-platform-$1" --query 'SecurityGroups[0].GroupId' --output text
}
appsg=$(sg app); workersg=$(sg worker); albsg=$(sg alb); dbsg=$(sg database)
for id in "$appsg" "$workersg" "$albsg" "$dbsg"; do [[ "$id" == sg-* ]] || { echo 'Missing required project security group.' >&2; exit 1; }; done
python3 - "$tmp/db.json" "$dbsg" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if [s['VpcSecurityGroupId'] for s in d['VpcSecurityGroups']] != [sys.argv[2]]:
    raise SystemExit('RDS not attached to expected database security group.')
PY
aws ec2 describe-security-groups --group-ids "$appsg" "$workersg" "$dbsg" --query SecurityGroups > "$tmp/groups.json"
python3 - "$tmp/groups.json" "$appsg" "$workersg" "$dbsg" "$albsg" <<'PYSG'
import json,sys
groups={g['GroupId']:g for g in json.load(open(sys.argv[1]))}
app,worker,db,alb=sys.argv[2:]
expect={app:(8080,{alb}),worker:(None,set()),db:(5432,{app,worker})}
for sid,(port,allowed) in expect.items():
    found=set()
    for p in groups[sid]['IpPermissions']:
        if port is None or p['IpProtocol']!='tcp' or p.get('FromPort')!=port or p.get('ToPort')!=port or p.get('IpRanges') or p.get('Ipv6Ranges') or p.get('PrefixListIds'):
            raise SystemExit('Unexpected inbound rules for '+sid)
        found.update(x['GroupId'] for x in p['UserIdGroupPairs'])
    if found!=allowed: raise SystemExit('Unexpected ingress sources for '+sid)
PYSG
app_role=$(aws iam get-role --role-name smart-asset-platform-app-role --query Role.Arn --output text)
worker_role=$(aws iam get-role --role-name smart-asset-platform-worker-role --query Role.Arn --output text)
exec_role_name=smart-asset-platform-execution-role
exec_role=$(aws iam get-role --role-name "$exec_role_name" --query Role.Arn --output text)
aws ec2 describe-subnets --filters "Name=vpc-id,Values=$vpc" "Name=default-for-az,Values=true" --query 'Subnets[?State==`available`].[SubnetId,AvailabilityZone]' --output json > "$tmp/subnets.json"
read -r subnet1 subnet2 < <(python3 - "$tmp/subnets.json" <<'PY'
import json,sys
byzone={az:s for s,az in json.load(open(sys.argv[1]))}
if len(byzone)<2: raise SystemExit('Need at least two available default-VPC subnets in different AZs.')
print(*list(byzone.values())[:2])
PY
)
# Ensure the public-facing ALB is not already broadly exposed, even on a rerun.
aws ec2 describe-security-groups --group-ids "$albsg" --query 'SecurityGroups[0].IpPermissions' > "$tmp/ingress.json"
python3 - "$tmp/ingress.json" "$DEMO_CIDR" <<'PY'
import sys,json
for p in json.load(open(sys.argv[1])):
    if p['IpProtocol']!='tcp' or p.get('FromPort')!=80 or p.get('ToPort')!=80 or p.get('Ipv6Ranges') or p.get('PrefixListIds') or p.get('UserIdGroupPairs') or any(r['CidrIp']!=sys.argv[2] for r in p['IpRanges']):
        raise SystemExit('ALB has unexpected inbound permissions. Review its rules in EC2 before proceeding; only the selected /32 on TCP 80 is permitted.')
PY
if ! aws ec2 authorize-security-group-ingress --group-id "$albsg" --protocol tcp --port 80 --cidr "$DEMO_CIDR" > "$tmp/ingress-result" 2>"$tmp/error"; then
    grep -q InvalidPermission.Duplicate "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
fi
# Stop the local producers/consumers, not PostgreSQL and not its data.
# S3 and SQS are shared by the smoke test and cloud deployment.
echo 'Stopping local app and worker (local PostgreSQL and its data are preserved)...'
docker compose stop app-processor ai-worker
# A first deployment must not claim jobs tied to the old local database.
existing_worker=$(aws ecs describe-services --cluster "$cluster" --services "$worker" --query 'services[?status==`ACTIVE`].serviceName | [0]' --output text 2>"$tmp/cluster-error") || {
    grep -q ClusterNotFoundException "$tmp/cluster-error" || { cat "$tmp/cluster-error" >&2; exit 1; }
    existing_worker=""
}
if [[ "$existing_worker" != "$worker" ]]; then
    aws sqs get-queue-attributes --queue-url "$queue" --attribute-names ApproximateNumberOfMessages ApproximateNumberOfMessagesNotVisible ApproximateNumberOfMessagesDelayed --query Attributes > "$tmp/queue.json"
    python3 - "$tmp/queue.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if any(int(v) for v in d.values()):
    raise SystemExit('Existing SQS jobs are still present. Restore the smoke test and finish them before deploying; never purge the queue.')
PY
fi

echo 'Creating ECR repositories and building immutable image tags...'
registry="$account.dkr.ecr.$AWS_REGION.amazonaws.com"
app_repo="$cluster/app-processor"; worker_repo="$cluster/ai-worker"
for repo in "$app_repo" "$worker_repo"; do
    if ! aws ecr describe-repositories --repository-names "$repo" >/dev/null 2>"$tmp/error"; then
        grep -q RepositoryNotFoundException "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
        aws ecr create-repository --repository-name "$repo" --image-tag-mutability IMMUTABLE --image-scanning-configuration scanOnPush=true >/dev/null
    fi
done
# Unique tags even when redeploying the same commit.
tag="$(git rev-parse --short HEAD)-$(date -u +%Y%m%d%H%M%S)"
app_image="$registry/$app_repo:$tag"
worker_image="$registry/$worker_repo:$tag"
aws ecr get-login-password | docker login --username AWS --password-stdin "$registry"
docker build --platform linux/amd64 -f app-processor/Dockerfile -t "$app_image" .
docker build --platform linux/amd64 -f ai-worker/Dockerfile -t "$worker_image" .
docker run --rm --entrypoint php "$app_image" -l /var/www/bootstrap/bootstrap.php
docker run --rm --entrypoint php "$app_image" -l /var/www/html/health.php
docker push "$app_image"
docker push "$worker_image"
docker logout "$registry" >/dev/null

echo 'Preparing separate application database credentials...'
secret_name="$cluster/db-app"
if ! app_secret=$(aws secretsmanager describe-secret --secret-id "$secret_name" --query ARN --output text 2>"$tmp/error"); then
    grep -q ResourceNotFoundException "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
    # No password on the command line, in Git, or in terminal output.
    aws secretsmanager get-random-password --password-length 40 --exclude-punctuation --query RandomPassword --output text | python3 -c 'import json,sys; print(json.dumps({"password":sys.stdin.read().strip()}))' > "$tmp/app-password.json"
    app_secret=$(aws secretsmanager create-secret --name "$secret_name" --description 'SmartAsset restricted PostgreSQL login' --secret-string "file://$tmp/app-password.json" --query ARN --output text)
    rm -f "$tmp/app-password.json"
fi
bootstrap_name="$cluster-bootstrap-role"
cat > "$tmp/trust.json" <<EOF
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":{"Service":"ecs-tasks.amazonaws.com"},"Action":"sts:AssumeRole","Condition":{"StringEquals":{"aws:SourceAccount":"$account"},"ArnLike":{"aws:SourceArn":"arn:aws:ecs:$AWS_REGION:$account:*"}}}]}
EOF
if ! bootstrap_role=$(aws iam get-role --role-name "$bootstrap_name" --query Role.Arn --output text 2>"$tmp/error"); then
    grep -q NoSuchEntity "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
    bootstrap_role=$(aws iam create-role --role-name "$bootstrap_name" --assume-role-policy-document "file://$tmp/trust.json" --query Role.Arn --output text)
fi
aws iam attach-role-policy --role-name "$bootstrap_name" --policy-arn arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy
python3 - "$tmp" "$app_secret" "$master_secret" <<'PY'
import json,sys,pathlib
p=pathlib.Path(sys.argv[1])
for name,arns in [('app-secret',[sys.argv[2]]),('bootstrap-secret',sys.argv[2:])]:
    (p/(name+'.json')).write_text(json.dumps({"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":"secretsmanager:GetSecretValue","Resource":arns}]}))
PY
aws iam put-role-policy --role-name "$exec_role_name" --policy-name SmartAssetReadAppSecret --policy-document "file://$tmp/app-secret.json"
aws iam put-role-policy --role-name "$bootstrap_name" --policy-name SmartAssetBootstrapSecrets --policy-document "file://$tmp/bootstrap-secret.json"
for group in app worker bootstrap; do
    name="/ecs/$cluster/$group"
    if ! aws logs create-log-group --log-group-name "$name" >/dev/null 2>"$tmp/error"; then
        grep -q ResourceAlreadyExistsException "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
    fi
    aws logs put-retention-policy --log-group-name "$name" --retention-in-days 7
done
if [[ $(aws ecs describe-clusters --clusters "$cluster" --query 'clusters[0].status' --output text) != ACTIVE ]]; then
    aws ecs create-cluster --cluster-name "$cluster" >/dev/null
fi

echo 'Registering Fargate task definitions...'
python3 infrastructure/aws/task-definitions.py "$tmp" "$AWS_REGION" "$cluster" "$dbhost" "$dbname" "$dbuser" "$bucket" "$queue" "$app_image" "$worker_image" "$app_role" "$worker_role" "$exec_role" "$bootstrap_role" "$app_secret" "$master_secret" "$subnet1" "$subnet2" "$appsg" "$workersg"
app_arn=$(aws ecs register-task-definition --cli-input-json "file://$tmp/app.json" --query taskDefinition.taskDefinitionArn --output text)
worker_arn=$(aws ecs register-task-definition --cli-input-json "file://$tmp/worker.json" --query taskDefinition.taskDefinitionArn --output text)
boot_arn=$(aws ecs register-task-definition --cli-input-json "file://$tmp/bootstrap.json" --query taskDefinition.taskDefinitionArn --output text)
# Wait briefly for new IAM role/policy propagation.
sleep 15
echo 'Initializing RDS from a private one-off ECS task (no public DB access)...'
aws ecs run-task --cluster "$cluster" --task-definition "$boot_arn" --launch-type FARGATE --platform-version 1.4.0 --network-configuration "file://$tmp/worker-network.json" > "$tmp/run.json"
boot_task=$(python3 - "$tmp/run.json" <<'PY'
import json,sys
r=json.load(open(sys.argv[1]))
if r.get('failures') or not r.get('tasks'): raise SystemExit('Bootstrap task launch failed: '+str(r.get('failures')))
print(r['tasks'][0]['taskArn'])
PY
)
aws ecs wait tasks-stopped --cluster "$cluster" --tasks "$boot_task"
if [[ $(aws ecs describe-tasks --cluster "$cluster" --tasks "$boot_task" --query 'tasks[0].containers[0].exitCode' --output text) != 0 ]]; then
    aws ecs describe-tasks --cluster "$cluster" --tasks "$boot_task" --query 'tasks[0].{reason:stoppedReason,containers:containers[].reason}' 
    aws logs tail "/ecs/$cluster/bootstrap" --since 20m || true
    echo 'RDS bootstrap failed; services have not been launched/updated.' >&2
    exit 1
fi
echo 'RDS bootstrap successful.'

echo 'Creating or reusing restricted internet-facing ALB...'
alb=smartasset-alb; tg=smartasset-app-tg
if ! alb_arn=$(aws elbv2 describe-load-balancers --names "$alb" --query 'LoadBalancers[0].LoadBalancerArn' --output text 2>"$tmp/error"); then
    grep -q LoadBalancerNotFound "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
    alb_arn=$(aws elbv2 create-load-balancer --name "$alb" --type application --scheme internet-facing --ip-address-type ipv4 --subnets "$subnet1" "$subnet2" --security-groups "$albsg" --query 'LoadBalancers[0].LoadBalancerArn' --output text)
fi
aws elbv2 describe-load-balancers --load-balancer-arns "$alb_arn" --query 'LoadBalancers[0]' > "$tmp/alb.json"
python3 - "$tmp/alb.json" "$vpc" "$albsg" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d['VpcId']!=sys.argv[2] or d['SecurityGroups']!=[sys.argv[3]] or d['Scheme']!='internet-facing':
    raise SystemExit('Existing ALB does not match expected VPC/security configuration.')
PY
aws elbv2 wait load-balancer-available --load-balancer-arns "$alb_arn"
if ! tg_arn=$(aws elbv2 describe-target-groups --names "$tg" --query 'TargetGroups[0].TargetGroupArn' --output text 2>"$tmp/error"); then
    grep -q TargetGroupNotFound "$tmp/error" || { cat "$tmp/error" >&2; exit 1; }
    tg_arn=$(aws elbv2 create-target-group --name "$tg" --protocol HTTP --port 8080 --vpc-id "$vpc" --target-type ip --health-check-path /health.php --health-check-interval-seconds 30 --health-check-timeout-seconds 5 --healthy-threshold-count 2 --unhealthy-threshold-count 3 --matcher HttpCode=200 --query 'TargetGroups[0].TargetGroupArn' --output text)
fi
aws elbv2 modify-target-group --target-group-arn "$tg_arn" --health-check-path /health.php --matcher HttpCode=200 >/dev/null
listener=$(aws elbv2 describe-listeners --load-balancer-arn "$alb_arn" --query 'Listeners[?Port==`80`].ListenerArn | [0]' --output text)
if [[ "$listener" == None || -z "$listener" ]]; then
    aws elbv2 create-listener --load-balancer-arn "$alb_arn" --protocol HTTP --port 80 --default-actions "Type=forward,TargetGroupArn=$tg_arn" >/dev/null
else
    aws elbv2 describe-listeners --listener-arns "$listener" --query 'Listeners[0].DefaultActions[0].TargetGroupArn' --output text | grep -Fxq "$tg_arn" || { echo 'Existing listener points to another target group.' >&2; exit 1; }
fi
deploy_service() {
    local service="$1" definition="$2" network="$3"
    shift 3
    local active
    active=$(aws ecs describe-services --cluster "$cluster" --services "$service" --query 'services[?status==`ACTIVE`].serviceName | [0]' --output text)
    if [[ "$active" == "$service" ]]; then
        aws ecs update-service --cluster "$cluster" --service "$service" --task-definition "$definition" --desired-count 1 --deployment-configuration 'deploymentCircuitBreaker={enable=true,rollback=true},minimumHealthyPercent=0,maximumPercent=200' >/dev/null
    else
        aws ecs create-service --cluster "$cluster" --service-name "$service" --task-definition "$definition" --desired-count 1 --launch-type FARGATE --platform-version 1.4.0 --network-configuration "file://$network" --deployment-configuration 'deploymentCircuitBreaker={enable=true,rollback=true},minimumHealthyPercent=0,maximumPercent=200' "$@" >/dev/null
    fi
    echo "Waiting for $service..."
    if ! aws ecs wait services-stable --cluster "$cluster" --services "$service"; then
        aws ecs describe-services --cluster "$cluster" --services "$service" --query 'services[0].events[:5]'
        exit 1
    fi
    actual=$(aws ecs describe-services --cluster "$cluster" --services "$service" --query 'services[0].taskDefinition' --output text)
    [[ "$actual" == "$definition" ]] || { echo "$service rolled back; inspect ECS events and CloudWatch logs." >&2; exit 1; }
}
deploy_service "$app" "$app_arn" "$tmp/app-network.json" --load-balancers "targetGroupArn=$tg_arn,containerName=app,containerPort=8080" --health-check-grace-period-seconds 90
deploy_service "$worker" "$worker_arn" "$tmp/worker-network.json"
dns=$(aws elbv2 describe-load-balancers --load-balancer-arns "$alb_arn" --query 'LoadBalancers[0].DNSName' --output text)
echo
echo "Deployment finished. Restricted HTTP demo: http://$dns"
echo "From the homelab, check: curl -fsS http://$dns/health.php"
echo "From your Mac, SSH tunnel: ssh -N -L 8082:$dns:80 manultk@manuforge1"
echo "Then open http://localhost:8082. Do not upload sensitive files; demo HTTP is not TLS."
echo "Logs: aws logs tail /ecs/$cluster/worker --follow --region $AWS_REGION"
echo "Keep local cloud-smoke containers stopped while the deployed worker uses the same queue."
