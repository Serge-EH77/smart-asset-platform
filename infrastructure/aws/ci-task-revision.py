#!/usr/bin/env python3
"""Copy an active service task definition and replace just its image."""
import json,sys,pathlib
old_file,new_file,family,name,image=sys.argv[1:]
old=json.loads(pathlib.Path(old_file).read_text())
if old.get("family")!=family or old.get("networkMode")!="awsvpc" or "FARGATE" not in old.get("requiresCompatibilities",[]):
    raise SystemExit("Unexpected task definition: "+family)
if len(old["containerDefinitions"])!=1 or old["containerDefinitions"][0]["name"]!=name:
    raise SystemExit("Unexpected container configuration: "+name)
if old["containerDefinitions"][0].get("secrets")==None:
    raise SystemExit("Expected existing ECS secret references.")
# RegisterTaskDefinition input fields, excluding response-only values.
allowed={"family","taskRoleArn","executionRoleArn","networkMode","containerDefinitions","volumes","placementConstraints","requiresCompatibilities","cpu","memory","pidMode","ipcMode","proxyConfiguration","inferenceAccelerators","ephemeralStorage","runtimePlatform","enableFaultInjection"}
new={k:v for k,v in old.items() if k in allowed}
new["containerDefinitions"][0]["image"]=image
pathlib.Path(new_file).write_text(json.dumps(new,indent=2)+"\n")
