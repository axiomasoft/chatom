"""Independent read-only whole-plan structural review; writes only reviewer artifacts."""
import hashlib
import importlib.util
import json
from pathlib import Path
import re
import subprocess
import sys
from collections import Counter

runtime = Path('/home/vostrikov/projects/packages/swissknifeman/packages/task')
sys.path[:0] = [str(runtime / 'lib'), str(runtime.parent.parent)]
from task import journal, plan_bundle, plan_downstream, plan_item_state, plan_layout, plan_readiness, plan_recovery, plan_work, task_contract

out = Path(__file__).resolve().parent
plan = out.parent.parent
repo = plan.parent.parent
def save(name, value):
    (out / name).write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n')

snapshot = plan_readiness.design_snapshot(plan)
expected = sys.argv[1] if len(sys.argv) > 1 else None
assert expected and snapshot['fingerprint'] == expected, (expected, snapshot)
events = journal.read_authoritative_entries(plan)
finish = [e for e in events if e.get('command') == 'plan-design' and e.get('item_id') == 'finish'][-1]
assert finish['fingerprint'] == expected
save('design-snapshot.json', snapshot)
save('finish-event.json', finish)
save('design-gate-before-verdict.json', plan_readiness.design_gate(plan))

phases = plan_layout.phase_paths(plan)
specs = [spec for phase in phases for spec in plan_layout.item_spec_paths(plan, phase)]
compiled = task_contract.compile_batch_routing(plan)
sheet = plan_work._execution_sheet(plan, compiled, strict=True)
support = plan_work._supporting_artifacts(plan, phases, strict=True)
save('compiled-routing.json', compiled)
save('execution-sheet.json', sheet)
save('supporting-artifacts.json', support)
coverage = Counter(item for row in sheet['rows'] for item in row['items'])
assert set(coverage) == {spec.stem for spec in specs} == set(compiled['items'])
assert len(phases) == 8 and len(coverage) == 47 and set(coverage.values()) == {1}
sheet_text = (plan / 'roadmap.md').read_text().split('<!-- execution-sheet/v1 -->', 1)[1]
actual_rows = [line for line in sheet_text.splitlines() if line.startswith('|') and '`task:plan-' in line]
assert len(actual_rows) == len(sheet['rows']) == 32
for row in sheet['rows']:
    entries = [compiled['items'][item] for item in row['items']]
    assert row['route']['model_class'] == max((i['route']['model_class'] for i in entries), key=task_contract.MODEL_CLASS_ORDER.index)
    assert row['route']['effort'] == max((i['route']['effort'] for i in entries), key=task_contract.EFFORT_ORDER.index)
    assert row['review'] == max((i['review'] for i in entries), key=task_contract._REVIEW_ORDER.index)

items = plan_downstream._all_items(plan)
assert set(items) == set(coverage)
dependencies = {item: sorted(plan_recovery._dependencies(plan, item, items), key=plan_recovery._key) for item in items}
ready = plan_recovery.design_ready_items(plan)  # canonical unknown/cycle validation
save('dependencies.json', dependencies)
positions = {item: plan_item_state.state_model(plan, item)[0]['state']['position'] for item in items}
remaining = {item for item, state in positions.items() if state['status'] == '⬜ Not started'}
assert len(remaining) == 12 and len(items) - len(remaining) == 35
assert ready & remaining == {'P06.1'}
assert all(state['status'] == '🟢 Done' for item, state in positions.items() if item not in remaining), positions
save('positions.json', positions)

contracts = {item: task_contract.build(plan, item) for item in items}
save('contracts.json', contracts)
bundles = {}
for item in sorted(remaining, key=plan_recovery._key):
    model = plan_bundle.model(plan, item)
    plan_bundle.validate(model)
    rendered = plan_bundle.render(plan, item)
    bundles[item] = {'schema': 'valid', 'render_sha256': hashlib.sha256(rendered.encode()).hexdigest(), 'entries': len(model['entries'])}
save('future-dry-bundles.json', bundles)
admissions = {','.join(request): task_contract.admit_batch(plan, request) for request in [['P07.3'], ['P07.4'], ['P07.3', 'P07.4']]}
assert admissions['P07.3']['verdict'] == admissions['P07.4']['verdict'] == 'BATCH_REQUIRED'
assert admissions['P07.3,P07.4']['verdict'] == 'ALLOW'
assert compiled['batches']['B07-C']['recommended'] is False
for item, peer in [('P07.3', 'P07.4'), ('P07.4', 'P07.3')]:
    fields = plan_bundle._fields(plan, item)
    assert peer + '.state.md' not in fields['Inputs'] and peer + '.md' in fields['Inputs']
    assert 'P07.2.state.md' in fields['Inputs']
save('atomic-admission.json', admissions)

metadata_file = plan / 'artifacts/design-finish-2026-09-29/verify-terminal-metadata.py'
spec = importlib.util.spec_from_file_location('review_metadata', metadata_file)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
metadata = module.verify()
assert metadata == json.loads((metadata_file.parent / 'terminal-verification.json').read_text())
save('metadata-verification.json', metadata)

result = subprocess.run(['python3', str(runtime / 'scripts/plan-lint.py'), str(plan)], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
(out / 'plan-lint.log').write_text(result.stdout)
assert result.returncode == 0, result.stdout
summary = {'fingerprint': expected, 'phases': len(phases), 'items': len(items), 'admissions': len(sheet['rows']), 'future_dry_bundles': len(bundles), 'closed_items': 35, 'remaining_items': 12, 'dependency_ready_remaining': sorted(ready & remaining), 'metadata_records_match': len(metadata), 'plan_lint_exit': result.returncode, 'scope': 'Current design structure and metadata only; no product suites or historical write-site gate attestation.'}
save('structural-verification.json', summary)
print(json.dumps(summary, ensure_ascii=False))
