#!/usr/bin/env python3
"""Retain the completed upload IDs; prepare a checkpoint to upload audio once more."""
import argparse,json,shutil
from datetime import datetime,timezone
from pathlib import Path
p=argparse.ArgumentParser(description=__doc__)
p.add_argument('--state',default='/tmp/smartasset-final-results.json')
p.add_argument('--failed-id',required=True,help='Confirmed failed asset ID from the worker log')
a=p.parse_args()
path=Path(a.state)
d=json.loads(path.read_text())
audio=d.get('assets',{}).get('solar-voice.wav')
if not audio:
    raise SystemExit('No old audio entry; run the acceptance test normally.')
if audio.get('id')!=a.failed_id:
    raise SystemExit('Failed ID does not match this checkpoint. Nothing changed.')
if audio.get('status')=='COMPLETED':
    raise SystemExit('Audio is already completed; will not replace it.')
backup=path.with_name(path.name+'.backup-'+datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ'))
shutil.copy2(path,backup)
d.setdefault('previous_failed_audio',[]).append(audio)
del d['assets']['solar-voice.wav']
for key in ['Upload solar-voice.wav','Processing solar-voice.wav','Search text','Search cross','Search image']:
    d.get('tests',{}).pop(key,None)
d['search']={}
for key in ['finished_utc','all_automated_checks_passed','last_error','manual_status_confirmation']:
    d.pop(key,None)
temp=path.with_suffix(path.suffix+'.tmp')
temp.write_text(json.dumps(d,indent=2)+'\n'); temp.replace(path)
print('Checkpoint backed up:',backup)
print('Ready for ONE new audio upload. Existing image and PDF IDs are preserved.')
print('The failed cloud asset was not deleted; it remains evidence of terminal error handling.')
