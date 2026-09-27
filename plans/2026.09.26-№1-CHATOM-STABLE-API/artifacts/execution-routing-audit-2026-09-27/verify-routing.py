"""Bounded read-only routing audit; writes only this audit's evidence."""
from collections import Counter
from pathlib import Path
import difflib
import hashlib
import json
import re
import subprocess
import sys

runtime = Path('/home/vostrikov/projects/packages/swissknifeman/packages/task')
sys.path[:0] = [str(runtime / 'lib'), str(runtime.parent.parent)]
from task import journal, plan_bundle, plan_item_state, plan_layout, plan_readiness, plan_work, task_contract

e = Path(__file__).resolve().parent
p = e.parent.parent
root = p.parent.parent
previous = p / 'artifacts/design-reaudit-2026-09-27-round2'
expected = 'd2eb446a896d922b4f0f796be0799607b0065042325de2d133c6492e68e59182'
def sha(f): return hashlib.sha256(f.read_bytes()).hexdigest()
def save(n, d): (e / n).write_text(json.dumps(d, ensure_ascii=False, indent=2) + '\n')
def changes(a, b, path=''):
    if type(a) is not type(b): return [(path, a, b)]
    if isinstance(a, dict):
        return [(path + '.' + k, a.get(k), b.get(k)) for k in a.keys() ^ b.keys()] + [v for k in a.keys() & b.keys() for v in changes(a[k], b[k], path + '.' + k)]
    if isinstance(a, list):
        return [(path, a, b)] if len(a) != len(b) else [v for i, (x, y) in enumerate(zip(a, b)) for v in changes(x, y, path + f'[{i}]')]
    return [] if a == b else [(path, a, b)]

assert plan_readiness.design_snapshot(p)['fingerprint'] == expected
compiled = task_contract.compile_batch_routing(p)
sheet = plan_work._execution_sheet(p, compiled, strict=True)
save('compiled-routing.json', compiled)
save('execution-sheet.json', sheet)
old_compiled = json.loads((previous / 'compiled-routing.json').read_text())
compiled_delta = changes(old_compiled, compiled)
save('compiler-delta.json', compiled_delta)
counts = Counter(i for row in sheet['rows'] for i in row['items'])
specs = [f for phase in plan_layout.phase_paths(p) for f in plan_layout.item_spec_paths(p, phase)]
assert len(sheet['rows']) == 32 and len(counts) == 47 and set(counts.values()) == {1}
assert set(counts) == {f.stem for f in specs}
old_rows = json.loads((previous / 'routing-verification.json').read_text())['sheet']['rows']
for old, row in zip(old_rows, sheet['rows']):
    for key in ['batch_id', 'items', 'command', 'review', 'recommended']: assert old[key] == row[key], (row, key)
    if row['items'] != ['P02.6']: assert old['route'] == row['route']
    members = [compiled['items'][i] for i in row['items']]
    assert row['route']['model_class'] == max((v['route']['model_class'] for v in members), key=task_contract.MODEL_CLASS_ORDER.index)
    assert row['route']['effort'] == max((v['route']['effort'] for v in members), key=task_contract.EFFORT_ORDER.index)
    assert row['review'] == max((v['review'] for v in members), key=task_contract._REVIEW_ORDER.index)

old_contracts = json.loads((previous / 'contracts.json').read_text())
old_inputs = json.loads((previous / 'inputs-and-dependencies.json').read_text())
contracts, inputs, states, semantic_delta, review_delta = {}, {}, {}, {}, {}
for spec in specs:
    item = spec.stem
    contracts[item] = task_contract.build(p, item)
    fields = plan_bundle._fields(p, item)
    inputs[item] = {k: fields.get(k, '') for k in ['Inputs', 'Required Reads', 'Dependencies', 'Deliverables']}
    assert inputs[item] == old_inputs[item], item
    states[item] = plan_item_state.state_model(p, item)[0]['state']['position']
    assert states[item]['status'] == '⬜ Not started' and states[item]['attempt'] == 0
    delta = changes(old_contracts[item], contracts[item])
    semantic_delta[item] = delta
    for key, before, after in delta:
        if key == '.version.content_hash': continue
        if key == '.route.required.model_class':
            assert item == 'P02.6' and (before, after) == ('economy', 'implementation')
            continue
        assert key == '.done.public_acceptance[0].check' or re.fullmatch(r'\.evidence\[\d+\]\.path', key), (item, key)
        # Only the independent review routing clause may change; retain technical checks verbatim.
        lines = list(difflib.ndiff(before.splitlines(), after.splitlines()))
        added_removed = [line[2:] for line in lines if line.startswith(('- ', '+ '))]
        assert added_removed and before.split('- Independent review', 1)[0] == after.split('- Independent review', 1)[0], item
        assert all(line.startswith(('- Independent review', '  ')) for line in added_removed), (item, added_removed)
        assert 'roadmap.md' in after and 'execution-sheet/v1' in after and 'review: <provider>/<model>' in after
        review_delta[item] = added_removed
assert len(review_delta) == 27
assert 'P06.5.state.md' in inputs['P06.6']['Inputs'] and 'P07.5.state.md' in inputs['P07.6']['Inputs']
for item, peer in [('P07.3', 'P07.4'), ('P07.4', 'P07.3')]:
    assert peer + '.state.md' not in inputs[item]['Inputs']
    assert peer + '.md' in inputs[item]['Inputs'] and 'P07.2.state.md' in inputs[item]['Inputs']
admissions = {','.join(req): task_contract.admit_batch(p, req) for req in [['P07.3'], ['P07.4'], ['P07.3', 'P07.4']]}
assert admissions['P07.3']['verdict'] == admissions['P07.4']['verdict'] == 'BATCH_REQUIRED'
assert admissions['P07.3,P07.4']['verdict'] == 'ALLOW' and compiled['batches']['B07-C']['recommended'] is False
save('contracts.json', contracts)
save('inputs-and-dependencies.json', inputs)
save('execution-states.json', states)
save('contract-delta.json', semantic_delta)
save('review-clause-delta.json', review_delta)
save('atomic-admission.json', admissions)

roadmap = (p / 'roadmap.md').read_text()
rows = [[v.strip() for v in line.strip('|').split('|')] for line in roadmap.splitlines() if line.startswith('|') and '`task:plan-' in line]
assert len(rows) == 32 and all(len(r) == 9 for r in rows)
config = json.loads((runtime / 'configs/command-routing.json').read_text())
assert subprocess.check_output(['git', 'show', 'HEAD:packages/task/configs/command-routing.json'], cwd=runtime) == (runtime / 'configs/command-routing.json').read_bytes()
inventory = {(provider, entry['id']): set(entry['roles']) for provider, mapping in config['mappings'].items() for entry in mapping.get('model_inventory', {}).get('entries', [])}
pool = {('codex', 'gpt-6-sol'), ('codex', 'gpt-5.6-sol'), ('codex', 'gpt-6-astra'), ('cursor', 'grok-4.6'), ('cursor', 'grok-4.7')}
def route(cell):
    match = re.search(r'`(codex|cursor)/([^/`]+)/([^/`]+)`', cell)
    assert match, cell
    value = match.groups()
    assert value[:2] in pool
    return value
actual_rows = []
for row, compiled_row in zip(rows, sheet['rows']):
    executor = route(row[4]); fixer = route(row[6])
    assert executor == fixer and '≤2 rounds' in row[6]
    assert compiled_row['route']['model_class'] in inventory[executor[:2]]
    assert executor[2] == compiled_row['route']['effort']
    if compiled_row['route']['model_class'] == 'implementation': assert executor[:2] == ('codex', 'gpt-6-sol')
    if compiled_row['review'] == 'full':
        reviewer = route(row[5])
        assert reviewer[1] != executor[1] and 'frontier' in inventory[reviewer[:2]] and 'fresh' in row[5]
    else:
        assert 'self-check' in row[5]
    actual_rows.append({'admission': row[0], 'items': compiled_row['items'], 'executor': executor, 'review': row[5], 'fixer': row[6], 'checkpoint': row[7]})
assert [r['checkpoint'] for r in actual_rows if r['checkpoint'] != '—'] == ['A01','A02','A04','A06','A07']
checkpoint_rows = [line for line in roadmap.splitlines() if re.match(r'^\| A\d+ \|', line)]
assert len(checkpoint_rows) == 5
assert route(rows[27][5]) == ('codex','gpt-6-astra','high')
assert route(rows[31][5]) == ('codex','gpt-6-astra','xhigh')
assert route(rows[25][5]) == route(rows[30][5]) == ('codex','gpt-6-astra','high')
order = [i for row in sheet['rows'] for i in (['P01.5','P01.4'] if row['batch_id'] == 'B01-C' else row['items'])]
edges = [(producer, consumer) for consumer, values in inputs.items() for producer in re.findall(r'(P\d+\.\d+)\.state\.md', values['Inputs'])]
assert all(order.index(a) < order.index(b) for a, b in edges)
assert [i for i in order if i.startswith('P04.')] == ['P04.1','P04.3','P04.2','P04.6','P04.4','P04.5']
save('routing-verification.json', {'admissions':32, 'items_once':47, 'max_route_review':True, 'rows':actual_rows, 'checkpoints':checkpoint_rows, 'state_edges':edges, 'actual_order':order, 'committed_inventory_sha256':sha(runtime/'configs/command-routing.json'), 'account_availability':'not tested; must be attested at actual launch'})

# Previous GREEN manifests protect unchanged technical sources and historical captures.
old_manifest = json.loads((previous / 'before-sha256.json').read_text())
changed = [f for f,h in old_manifest.items() if not Path(f).is_file() or sha(Path(f)) != h]
assert all(Path(f).is_relative_to(p) for f in changed)
allowed_other = {'plan.md','roadmap.md','session-routing.md','decisions/_archive.md','decisions/_current.md','decisions/_index.md','open-questions.md','phases/P02/P02.md'}
assert all(Path(f).relative_to(p).as_posix() in allowed_other or (Path(f).stem in review_delta) or (Path(f).name.endswith('.state.md') and Path(f).name[:-9] in review_delta) for f in changed), changed
verified_manifests = []
for manifest, base in [(p/'artifacts/design-remediation-2026-09-27-round2/authored-code-sha256.json',p), (p/'artifacts/design-remediation-2026-09-27-round2/historical-sha256.json',p), (previous/'evidence-sha256.json',previous)]:
    values=json.loads(manifest.read_text()); assert all((base/f).is_file() and sha(base/f)==h for f,h in values.items()), manifest
    verified_manifests.append({'path':str(manifest.relative_to(p)), 'sha256':sha(manifest), 'entries':len(values), 'mismatches':0})
captures = sorted(f for d in (p/'artifacts').iterdir() if d.name=='research-rag' or d.name.endswith('-design-rag') or d.name.startswith(('design-audit-','design-reaudit-','design-remediation-')) for f in d.rglob('*') if f.is_file())
capture_manifest={str(f.relative_to(root)):sha(f) for f in captures}
save('historical-capture-sha256.json',capture_manifest)
old_verified={str(Path(f).resolve()):h for f,h in old_manifest.items() if f not in changed}
old_verified.update({str((previous/f).resolve()):h for f,h in json.loads((previous/'evidence-sha256.json').read_text()).items()})
coverage = {str(f.relative_to(p)):('prior-file-manifest' if str(f.resolve()) in old_verified else 'manifest-self-or-new') for f in captures}
save('historical-coverage.json',coverage)
findings=sorted(f for f in (p/'findings').iterdir() if f.name[:2] in ['03','04','05','06','07'])
findings_records=''.join(sha(f)+'  '+str(f.relative_to(root))+'\n' for f in findings)
assert hashlib.sha256(findings_records.encode()).hexdigest() == 'c4f5f90158d3f806f0b0407927ead9df5adc242dff516ccd99884e6515deef01'
save('preservation-verification.json', {'previous_snapshot_entries':len(old_manifest), 'unchanged':len(old_manifest)-len(changed), 'routing_or_generated_delta':[str(Path(f).relative_to(p)) for f in changed], 'technical_source_changes':0, 'product_changes':0, 'verified_manifests':verified_manifests, 'findings03_07':'5/5 exact aggregate match', 'historical_capture_files':len(captures), 'coverage_counts':dict(Counter(coverage.values()))})
assert all(sha(root/f)==h for f,h in json.loads((e/'before-sha256.json').read_text()).items())
print(json.dumps({'fingerprint':expected,'admissions':32,'items_once':47,'review_clause_only':len(review_delta),'state_edges':len(edges),'unchanged_prior_snapshot':len(old_manifest)-len(changed),'manifests':verified_manifests,'historical_capture_coverage':dict(Counter(coverage.values()))},ensure_ascii=False))
