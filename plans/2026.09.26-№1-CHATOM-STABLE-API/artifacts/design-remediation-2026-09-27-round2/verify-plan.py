"""Author pass verification, not independent audit; never records audit-green."""
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
from collections import Counter
from dataclasses import asdict

runtime = Path('/home/vostrikov/projects/packages/swissknifeman/packages/task')
sys.path[:0] = [str(runtime/'lib'), str(runtime.parent.parent)]
from task import task_contract, plan_readiness, plan_work, plan_layout, plan_item_state, plan_bundle, journal, plan_lifecycle

e = Path(__file__).resolve().parent
p = e.parent.parent
def save(name, data):
    (e/name).write_text(json.dumps(data, ensure_ascii=False, indent=2)+'\n')

snapshot = plan_readiness.design_snapshot(p)

events = journal.read_authoritative_entries(p)
finish = [x for x in events if x['command'] == 'plan-design' and x['item_id'] == 'finish'][-1]
assert finish['fingerprint'] == snapshot['fingerprint']
save('design-gate-before.json', plan_readiness.design_gate(p))
save('finish-event.json', finish)
compiled = task_contract.compile_batch_routing(p)
save('compiled-routing.json', compiled)
sheet = plan_work._execution_sheet(p, compiled, strict=True)
counts = Counter(i for row in sheet['rows'] for i in row['items'])
specs = [f for phase in plan_layout.phase_paths(p) for f in plan_layout.item_spec_paths(p, phase)]
assert set(counts) == {f.stem for f in specs}
assert len(counts) == 47 and set(counts.values()) == {1}
sheet_text = (p/'roadmap.md').read_text().split('<!-- execution-sheet/v1 -->', 1)[1]
sheet_lines = [x for x in sheet_text.splitlines() if x.startswith('|') and '`task:plan-' in x]
assert len(sheet_lines) == len(sheet['rows']) == 32
contracts, states, inputs, bundles = {}, {}, {}, {}
for spec in specs:
    item = spec.stem
    contracts[item] = task_contract.build(p, item)
    states[item] = plan_item_state.state_model(p, item)[0]['state']['position']
    assert states[item]['status'] == '⬜ Not started' and states[item]['attempt'] == 0
    fields = plan_bundle._fields(p, item)
    inputs[item] = {k: fields.get(k,'') for k in ['Inputs','Required Reads','Dependencies','Deliverables']}
    try:
        model = plan_bundle.model(p,item)
        bundles[item] = {'dry_model': 'ok'}
    except Exception as ex:
        bundles[item] = {'dry_model': 'blocked-by-future-input', 'detail': str(ex)}
    if item in ['P07.3','P07.4']:
        peer = 'P07.4' if item == 'P07.3' else 'P07.3'
        assert peer+'.state.md' not in fields['Inputs']
        assert peer+'.md' in fields['Inputs'] and 'P07.2.state.md' in fields['Inputs']
for row in sheet['rows']:
    entries = [compiled['items'][i] for i in row['items']]
    assert row['route']['model_class'] == max((i['route']['model_class'] for i in entries), key=task_contract.MODEL_CLASS_ORDER.index)
    assert row['route']['effort'] == max((i['route']['effort'] for i in entries), key=task_contract.EFFORT_ORDER.index)
    assert row['review'] == max((i['review'] for i in entries), key=task_contract._REVIEW_ORDER.index)
admission = {','.join(request): task_contract.admit_batch(p,request) for request in [['P07.3'],['P07.4'],['P07.3','P07.4']]}
assert admission['P07.3']['verdict'] == admission['P07.4']['verdict'] == 'BATCH_REQUIRED'
assert admission['P07.3,P07.4']['verdict'] == 'ALLOW'
assert compiled['batches']['B07-C']['recommended'] is False
save('contracts.json', contracts)
save('inputs-and-dependencies.json', inputs)
save('dry-bundles.json', bundles)
save('execution-states.json', states)
save('routing-verification.json', {'snapshot':snapshot,'sheet':sheet,'all_47_items_once':True,'exactly_32_rows':True,'max_route_review_verified':True,'B07-C_admissions':admission,'note':'ALLOW here checks required batch membership; global design gate and future producer readiness remain closed.'})

cmd = ['python3',str(runtime/'scripts/plan-lint.py'),str(p)]
r = subprocess.run(cmd,text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'plan-lint.log').write_text(r.stdout)
save('plan-lint-result.json', {'command':cmd,'exit_code':r.returncode})
assert r.returncode == 0, r.stdout
print(json.dumps({'fingerprint':snapshot['fingerprint'],'items':len(counts),'admissions':len(sheet['rows']),'not_started':len(states),'plan_lint_exit':r.returncode,'B07-C_solos':'BATCH_REQUIRED','B07-C_complete':'ALLOW'},ensure_ascii=False))

old=json.loads((e/'historical-sha256.json').read_text())
assert all(hashlib.sha256((p/rel).read_bytes()).hexdigest()==digest for rel,digest in old.items())
manifest=json.loads((e/'authored-code-sha256.json').read_text())
assert all(hashlib.sha256((p/rel).read_bytes()).hexdigest()==digest for rel,digest in manifest.items())
before=[json.loads(line) for line in (e/'before-journal.jsonl').read_text().splitlines() if line.strip()]
assert events[:len(before)] == before
new_events=events[len(before):]
assert all(event['command']=='plan-design' and event['result']=='no-op' for event in new_events)
ids=(e/'all-owned-container-ids.txt').read_text().splitlines()
for resource in ids:
    check=subprocess.run(['docker','inspect',resource],capture_output=True,text=True)
    assert check.returncode != 0,resource+' still exists'
network=(e/'owned-resource-ids.txt').read_text().splitlines()[0]
assert subprocess.run(['docker','network','inspect',network],capture_output=True).returncode != 0
save('final-checks.json',{'fingerprint':snapshot['fingerprint'],'finish_event':finish,'historical_files_byte_identical':len(old),'current_manifest_hashes_verified':len(manifest),'admissions':32,'items_once':47,'all_not_started':True,'execution_starts_added':0,'new_design_events':len(new_events),'required_B07_C':['P07.3','P07.4'],'plan_lint_exit':r.returncode,'all_owned_containers_removed':len(ids),'own_network_removed':True,'independent_audit':'not run; root next'})
previous=json.loads((e/'before-files-sha256.json').read_text())
changed=[rel for rel,digest in previous.items() if (p/rel).is_file() and hashlib.sha256((p/rel).read_bytes()).hexdigest()!=digest]
added=[str(f.relative_to(p)) for f in p.rglob('*') if f.is_file() and str(f.relative_to(p)) not in previous and e not in f.parents]
save('changed-files-by-da.json',{'DA05':[r for r in changed+added if 'P01' in r or r=='research/P06-design.md'],'DA03':[r for r in changed+added if 'P07' in r],'shared_refs_and_generated':[r for r in changed+added if 'P01' not in r and 'P07' not in r and r!='research/P06-design.md'],'new_evidence_tree':str(e.relative_to(p))})
