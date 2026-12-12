
#!/usr/bin/env bash

set -euo pipefail

export AWS_REGION=us-east-1
export AWS_DEFAULT_REGION="$AWS_REGION"
export AWS_PAGER=""

PROJECT_NAME=smart-asset-platform

DB_INSTANCE="${PROJECT_NAME}-db"
DB_NAME=smart_assets
DB_USER=asset_admin
DB_CLASS=db.t4g.micro

VPC_ID=$(aws ec2 describe-vpcs \
    --filters Name=isDefault,Values=true \
    --query 'Vpcs[0].VpcId' \
    --output text)

if [[ "$VPC_ID" == "None" || -z "$VPC_ID" ]]; then
    echo "Default VPC not found."
    exit 1
fi

echo "Using VPC: $VPC_ID"

SUBNET_IDS=$(aws ec2 describe-subnets \
    --filters "Name=vpc-id,Values=$VPC_ID" \
    --query 'Subnets[].SubnetId' \
    --output text)

get_security_group() {
    local NAME="$1"

    local GROUP_ID

    GROUP_ID=$(aws ec2 describe-security-groups \
        --filters \
        "Name=group-name,Values=$NAME" \
        "Name=vpc-id,Values=$VPC_ID" \
        --query 'SecurityGroups[0].GroupId' \
        --output text)

    if [[ "$GROUP_ID" == "None" ]]; then
        GROUP_ID=$(aws ec2 create-security-group \
            --group-name "$NAME" \
            --description "$NAME security group" \
            --vpc-id "$VPC_ID" \
            --query GroupId \
            --output text)
    fi

    echo "$GROUP_ID"
}

echo "Creating security groups..."

APP_SG=$(get_security_group "${PROJECT_NAME}-app")
WORKER_SG=$(get_security_group "${PROJECT_NAME}-worker")
DB_SG=$(get_security_group "${PROJECT_NAME}-database")
ALB_SG=$(get_security_group "${PROJECT_NAME}-alb")

authorize_rule() {
    local OUTPUT

    if ! OUTPUT=$(aws ec2 authorize-security-group-ingress \
        "$@" 2>&1); then

        if [[ "$OUTPUT" != *"InvalidPermission.Duplicate"* ]]; then
            echo "$OUTPUT" >&2
            return 1
        fi
    fi
}

echo "Configuring network access..."

authorize_rule \
    --group-id "$DB_SG" \
    --protocol tcp \
    --port 5432 \
    --source-group "$APP_SG"

authorize_rule \
    --group-id "$DB_SG" \
    --protocol tcp \
    --port 5432 \
    --source-group "$WORKER_SG"

authorize_rule \
    --group-id "$APP_SG" \
    --protocol tcp \
    --port 8080 \
    --source-group "$ALB_SG"

echo "Creating database subnet group..."

if ! aws rds describe-db-subnet-groups \
    --db-subnet-group-name "$PROJECT_NAME" \
    >/dev/null 2>&1; then

    aws rds create-db-subnet-group \
        --db-subnet-group-name "$PROJECT_NAME" \
        --db-subnet-group-description \
        "SmartAsset database subnets" \
        --subnet-ids $SUBNET_IDS
fi

echo "Checking PostgreSQL instance availability..."

DB_VERSION=$(aws rds describe-orderable-db-instance-options \
    --engine postgres \
    --db-instance-class "$DB_CLASS" \
    --query 'OrderableDBInstanceOptions[].EngineVersion' \
    --output text |
    tr '\t' '\n' |
    grep '^16\.' |
    sort -V |
    tail -1)

if [[ -z "$DB_VERSION" ]]; then
    echo "PostgreSQL 16 is unavailable for $DB_CLASS"
    exit 1
fi

echo "Selected PostgreSQL version: $DB_VERSION"

if ! aws rds describe-db-instances \
    --db-instance-identifier "$DB_INSTANCE" \
    >/dev/null 2>&1; then

    echo "Creating RDS PostgreSQL instance..."

    aws rds create-db-instance \
        --db-instance-identifier "$DB_INSTANCE" \
        --db-instance-class "$DB_CLASS" \
        --engine postgres \
        --engine-version "$DB_VERSION" \
        --db-name "$DB_NAME" \
        --master-username "$DB_USER" \
        --manage-master-user-password \
        --allocated-storage 20 \
        --storage-type gp3 \
        --storage-encrypted \
        --db-subnet-group-name "$PROJECT_NAME" \
        --vpc-security-group-ids "$DB_SG" \
        --no-publicly-accessible \
        --no-multi-az \
        --backup-retention-period 1 \
        --auto-minor-version-upgrade \
        --tags Key=Project,Value="$PROJECT_NAME" \
        --query 'DBInstance.{Name:DBInstanceIdentifier,Status:DBInstanceStatus}'
fi

echo ""
echo "Waiting for database availability..."

aws rds wait db-instance-available \
    --db-instance-identifier "$DB_INSTANCE"

DB_HOST=$(aws rds describe-db-instances \
    --db-instance-identifier "$DB_INSTANCE" \
    --query 'DBInstances[0].Endpoint.Address' \
    --output text)

SECRET_ARN=$(aws rds describe-db-instances \
    --db-instance-identifier "$DB_INSTANCE" \
    --query 'DBInstances[0].MasterUserSecret.SecretArn' \
    --output text)

echo ""
echo "========================================"
echo "AWS DATABASE INFRASTRUCTURE READY"
echo "========================================"
echo "VPC_ID=$VPC_ID"
echo "SUBNET_IDS=$SUBNET_IDS"
echo "APP_SG=$APP_SG"
echo "WORKER_SG=$WORKER_SG"
echo "DB_SG=$DB_SG"
echo "ALB_SG=$ALB_SG"
echo "DB_HOST=$DB_HOST"
echo "DB_PORT=5432"
echo "DB_NAME=$DB_NAME"
echo "DB_USER=$DB_USER"
echo "DB_SECRET_ARN=$SECRET_ARN"
