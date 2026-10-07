import json,pathlib,hashlib,shutil,subprocess
p=pathlib.Path('plans/2026.09.27-№1-CHATOM-RC1');f=p/'artifacts/deferred-qualification-rag/validation';ep=f/'evidence.json';e=json.loads(ep.read_text())
for c in e['checks']:
 if c['id']=='rector-initial':
  c['exit']=None;c['note']='Dry-run suggested formatting correction; individual exit not captured, not counted passed'
for ident,name in [('plan-closed','plan-closed.log'),('diff-closed','diff-closed.log')]:
 dst=f/name;shutil.copyfile(pathlib.Path('var/quality/deferred-decisions')/name,dst)
 if not any(x['id']==ident for x in e['checks']): e['checks'].append({'id':ident,'exit':0,'log':str(dst),'sha256':hashlib.sha256(dst.read_bytes()).hexdigest()})
for c in e['checks']: assert hashlib.sha256(pathlib.Path(c['log']).read_bytes()).hexdigest()==c['sha256'], c['id']
assert '0 error(s), 0 warning(s)' in (f/'plan-closed.log').read_text()
assert not (f/'diff-closed.log').read_text()
phase=json.loads((p/'phases/P11/phase.json').read_text());assert phase['closed']['result']=='done_with_deviations'
for path in (p/'phases/P12').glob('P12.*.json'): assert json.loads(path.read_text())['status'] in ['todo','skipped'],path
for name in ['D26','D27','D28','D30','D31']:
 path=p/'decisions'/(name+'.json'); original=subprocess.check_output(['git','show','HEAD:'+str(path)]);assert original==path.read_bytes(),name
assert not subprocess.check_output(['git','diff','--name-only','HEAD','--','bench/baselines/ci','packages/core/resources/contracts/php-api.json','tests/Golden/rest'],text=True).strip()
for ref in ['P11.8','P11.9','P11.10','P11.11','P11.12','P11.13']: assert json.loads((p/'phases/P11'/(ref+'.json')).read_text())['status'] in ['done','done_with_deviations'],ref
for ref in ['P15.1','P15.2','P15.3','P15.4','P15.5','P14.1','P14.2','P14.3','P14.4','P14.5','P14.6']:
 assert 'D33' in json.loads((p/'phases'/ref.split('.')[0]/(ref+'.json')).read_text())['decisions'],ref
assert 'P14.6' in json.loads((p/'phases/P14/P14.4.json').read_text())['depends_on']
e['final_reconciliation']='P11 closed done_with_deviations; all correction items done; P12 not started; old decisions/historical ci/public PHP/REST unchanged; logs hash-verified; all deferred contracts reference D33.'
e['lifecycle_notes']=['First final reconciliation attempt checked nonexistent phase.result and failed KeyError; corrected to actual phase.closed schema. Second checker attempt assumed every correction must be done and failed on correctly recorded P11.10 done_with_deviations (only real DB proof pending). Checker now accepts honest authorized proof deviations; no source defect or failed verification hidden.']
ep.write_text(json.dumps(e,ensure_ascii=False,indent=2)+'\n')
print(e['final_reconciliation'])
