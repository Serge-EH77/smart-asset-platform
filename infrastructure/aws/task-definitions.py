#!/usr/bin/env python3
"""Generate ECS JSON without storing any password or access key."""
import sys,json,pathlib
(out,r,cluster,host,db,master,bucket,queue,app_image,worker_image,app_role,worker_role,execution,bootstrap_role,app_secret,master_secret,s1,s2,appsg,workersg)=sys.argv[1:]
out=pathlib.Path(out)
def put(name,obj): (out/(name+'.json')).write_text(json.dumps(obj,indent=2)+'\n')
base=dict(APP_ENV='production',APP_DEBUG='false',DB_HOST=host,DB_PORT='5432',DB_NAME=db,DB_USER='smartasset_app',DB_SSLMODE='verify-full',PGSSLROOTCERT='/var/www/rds-ca-bundle.pem',AWS_REGION=r,STORAGE_DRIVER='s3',AI_MODE='bedrock',AWS_S3_BUCKET=bucket,AWS_SQS_QUEUE_URL=queue,AWS_BEDROCK_GENERATION_MODEL_ID='amazon.nova-lite-v1:0',AWS_BEDROCK_TEXT_EMBEDDING_MODEL_ID='amazon.titan-embed-text-v2:0',AWS_BEDROCK_MULTIMODAL_EMBEDDING_MODEL_ID='amazon.titan-embed-image-v1')
def task(name,family,image,cpu,memory,env,secret,execrole,role=None,**extras):
    c=dict(name=name,image=image,essential=True,environment=[dict(name=k,value=v) for k,v in env.items()],secrets=[dict(name=k,valueFrom=v) for k,v in secret.items()],logConfiguration=dict(logDriver='awslogs',options={'awslogs-group':f'/ecs/{cluster}/{name}','awslogs-region':r,'awslogs-stream-prefix':'ecs'}),**extras)
    d=dict(family=family,networkMode='awsvpc',requiresCompatibilities=['FARGATE'],cpu=str(cpu),memory=str(memory),executionRoleArn=execrole,runtimePlatform=dict(cpuArchitecture='X86_64',operatingSystemFamily='LINUX'),containerDefinitions=[c])
    if role: d['taskRoleArn']=role
    return d
put('app',task('app','smart-asset-app',app_image,256,512,base,{'DB_PASSWORD':app_secret+':password::'},execution,app_role,portMappings=[dict(containerPort=8080,protocol='tcp')]))
put('worker',task('worker','smart-asset-worker',worker_image,512,1024,base,{'DB_PASSWORD':app_secret+':password::'},execution,worker_role))
boot_env={k:v for k,v in base.items() if k.startswith('DB_') or k=='PGSSLROOTCERT'}
boot_env['DB_USER']=master
put('bootstrap',task('bootstrap','smart-asset-bootstrap',app_image,256,512,boot_env,{'DB_PASSWORD':master_secret+':password::','APP_DB_PASSWORD':app_secret+':password::'},bootstrap_role,entryPoint=['php'],command=['/var/www/bootstrap/bootstrap.php']))
for name,sg in [('app',appsg),('worker',workersg)]:
    put(name+'-network',dict(awsvpcConfiguration=dict(subnets=[s1,s2],securityGroups=[sg],assignPublicIp='ENABLED')))
