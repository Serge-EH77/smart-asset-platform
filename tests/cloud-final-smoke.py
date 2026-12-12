#!/usr/bin/env python3
"""End-to-end cloud acceptance test using synthetic sample assets only."""
import argparse, json, sys, time, uuid
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, urlopen
from urllib.error import HTTPError, URLError

parser=argparse.ArgumentParser(description=__doc__)
parser.add_argument('--base-url',required=True,help='Cloud dashboard URL, e.g. http://ALB-DNS')
parser.add_argument('--state',default='/tmp/smartasset-final-results.json',help='Checkpoint/report path; existing file resumes uploaded IDs')
parser.add_argument('--timeout',type=int,default=600,help='Maximum seconds to await the worker')
parser.add_argument('--skip-status',action='store_true',help='After confirming all four assets COMPLETED in the dashboard, resume directly at search')
args=parser.parse_args()
base=args.base_url.rstrip('/')
u=urlsplit(base)
if u.scheme not in ('http','https') or not u.hostname or u.username or u.password or u.query or u.fragment:
    raise SystemExit('Provide a dashboard http(s) URL, with no credentials or query.')
fixtures=Path(__file__).parent/'final-fixtures'
state=Path(args.state)
kinds={
    'solar-rooftop.png':'image/png',
    'solar-energy-notes.pdf':'application/pdf',
    'server-cooling-notes.pdf':'application/pdf',
    'solar-voice.wav':'audio/wav'
}
if state.exists():
    report=json.loads(state.read_text())
    if report.get('base_url')!=base: raise SystemExit('Checkpoint belongs to another dashboard. Use a different --state path.')
else:
    report={'base_url':base,'started_utc':datetime.now(timezone.utc).isoformat(),'tests':{},'assets':{},'search':{}}
if args.skip_status and set(report['assets'])!=set(kinds):
    raise SystemExit('--skip-status requires the complete upload checkpoint; run the regular test first.')
def save():
    state.parent.mkdir(parents=True,exist_ok=True)
    tmp=state.with_suffix(state.suffix+'.tmp')
    tmp.write_text(json.dumps(report,indent=2)+'\n')
    tmp.replace(state)
def result(name,passed,detail):
    report['tests'][name]={'pass':passed,'detail':detail}
    save()
    print(f"{'PASS' if passed else 'FAIL'} {name}: {detail}",flush=True)
def request(path, fields=None, files=None):
    headers={'Accept':'application/json'}
    data=None
    if fields is not None or files is not None:
        boundary='smartasset-'+uuid.uuid4().hex
        chunks=[]
        for k,v in (fields or {}).items():
            chunks += [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()]
        for k,(filename,mime) in (files or {}).items():
            b=(fixtures/filename).read_bytes()
            chunks += [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"; filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n'.encode(),b,b'\r\n']
        chunks += [f'--{boundary}--\r\n'.encode()]
        data=b''.join(chunks)
        headers['Content-Type']='multipart/form-data; boundary='+boundary
    req=Request(base+'/'+path,data=data,headers=headers)
    try:
        with urlopen(req,timeout=60) as r:
            status,body=r.status,r.read()
    except HTTPError as e:
        status,body=e.code,e.read()
    try: j=json.loads(body)
    except (ValueError,UnicodeError): j={}
    return status,j
def assert_test(name,ok,detail):
    result(name,ok,detail)
    if not ok: raise RuntimeError(f'{name} failed')
def locate(obj,asset_id):
    if isinstance(obj,dict):
        if str(obj.get('id',obj.get('asset_id','')))==asset_id and 'status' in obj:
            return obj
        # Some versions return the single requested asset without echoing its id.
        if 'id' not in obj and 'asset_id' not in obj and 'status' in obj and obj['status'] in ('PENDING','PROCESSING','COMPLETED','FAILED'):
            return obj
        for value in obj.values():
            found=locate(value,asset_id)
            if found is not None: return found
    elif isinstance(obj,list):
        for value in obj:
            found=locate(value,asset_id)
            if found is not None: return found
    return None
try:
    code,body=request('health.php')
    assert_test('ALB health',code==200 and body.get('status')=='healthy',f'HTTP {code}; database-backed health endpoint')
    code,_=request('upload.php',files={'file':('unsupported.txt','text/plain')})
    assert_test('Unsupported file rejected',code==415,f'HTTP {code} (expected 415)')
    code,_=request('search.php',fields={'mode':'text','q':''})
    assert_test('Empty query rejected',code==400,f'HTTP {code} (expected 400)')
    for filename,mime in kinds.items():
        if filename in report['assets']:
            print(f"Resuming {filename}: {report['assets'][filename]['id']}",flush=True)
            continue
        start=time.monotonic()
        code,body=request('upload.php',files={'file':(filename,mime)})
        asset=body.get('asset',{}) if isinstance(body,dict) else {}
        if code==202 and asset.get('id'):
            report['assets'][filename]={'id':str(asset['id']),'accepted_status':asset.get('status'),'upload_seconds':round(time.monotonic()-start,3)}
        assert_test('Upload '+filename,code==202 and bool(asset.get('id')) and asset.get('status')=='PENDING',f'HTTP {code}; returned PENDING')
    if args.skip_status:
        if len(report['assets'])!=len(kinds):
            raise RuntimeError('No complete checkpoint to resume')
        report['manual_status_confirmation']=True
        save()
        print('Status check manually confirmed by operator; exact statuses not independently verified.')
    else:
        deadline=time.monotonic()+args.timeout
        pending=set(kinds)
        query_key=None
        while pending:
            for name in sorted(pending):
                aid=report['assets'][name]['id']
                found=None
                for key in ([query_key] if query_key else ['id','asset_id']):
                    code,body=request('status.php?'+urlencode({key:aid}))
                    if code==200:
                        found=locate(body,aid)
                        if found is not None:
                            query_key=key
                            break
                if found is None:
                    save()
                    print('Could not recognize this version of status.php. Open the dashboard, verify every uploaded sample is COMPLETED, then repeat the same command with --skip-status (no re-upload).',file=sys.stderr)
                    raise SystemExit(2)
                status=found['status']
                report['assets'][name]['status']=status
                if found.get('summary'): report['assets'][name]['summary_present']=True
                if found.get('transcription'): report['assets'][name]['transcription_present']=True
                save()
                print(f'{name}: {status}',flush=True)
                if status=='FAILED':
                    assert_test('Processing '+name,False,str(found.get('error_message') or 'Worker reported FAILED'))
                if status=='COMPLETED':
                    pending.remove(name)
                    result('Processing '+name,True,'COMPLETED')
            if pending:
                if time.monotonic()>=deadline:
                    raise RuntimeError('Timed out waiting for processing; resume with the same --state file after checking worker logs')
                time.sleep(10)
    solar={report['assets'][n]['id'] for n in kinds if n.startswith('solar-')}
    solar_pdf=report['assets']['solar-energy-notes.pdf']['id']
    control=report['assets']['server-cooling-notes.pdf']['id']
    cases=[('text',{'mode':'text','q':'rooftop photovoltaic solar power panels and renewable electricity'},None),
           ('cross',{'mode':'cross','q':'rooftop solar photovoltaic panels'},None),
           ('image',{'mode':'image'},{'image':('solar-query.png','image/png')})]
    for name,fields,files in cases:
        code,body=request('search.php',fields=fields,files=files)
        assets=body.get('assets',[]) if isinstance(body,dict) else []
        ranked=[{'id':str(a.get('id','')),'filename':a.get('original_filename'),'similarity':a.get('similarity')} for a in assets if isinstance(a,dict)]
        ranking=[a['id'] for a in ranked]
        scores=[a['similarity'] for a in ranked]
        sorted_scores=all(isinstance(v,(float,int)) for v in scores) and all(x>=y-1e-7 for x,y in zip(scores,scores[1:]))
        related=[i+1 for i,v in enumerate(ranking) if v in solar]
        # The image-query-to-PDF match explicitly tests shared multimodal embeddings.
        ok=code==200 and bool(related) and sorted_scores and (name!='image' or solar_pdf in ranking)
        report['search'][name]={'http':code,'ranked':ranked,'solar_ranks':related,'solar_pdf_rank':ranking.index(solar_pdf)+1 if solar_pdf in ranking else None,'control_rank':ranking.index(control)+1 if control in ranking else None}
        result('Search '+name,ok,f'HTTP {code}; related ranks {related}; solar PDF rank {report["search"][name]["solar_pdf_rank"]}; control rank {report["search"][name]["control_rank"]}')
    report['finished_utc']=datetime.now(timezone.utc).isoformat()
    report['all_automated_checks_passed']=all(x['pass'] for x in report['tests'].values())
    save()
    print('Evidence saved:',state)
    print('Review the actual summaries/transcription and relevance in the dashboard; ranking and AI quality are not guaranteed.')
    raise SystemExit(0 if report['all_automated_checks_passed'] else 1)
except (RuntimeError,URLError,TimeoutError) as e:
    report['last_error']=str(e)
    save()
    print('STOP:',e,'Checkpoint:',state,file=sys.stderr)
    raise SystemExit(1)
