"""Finalize this bounded design audit; never start the recommended execution."""
from pathlib import Path
from dataclasses import asdict
import hashlib, json, re, subprocess, sys

runtime = Path('/home/vostrikov/projects/packages/swissknifeman/packages/task')
sys.path[:0] = [str(runtime/'lib'), str(runtime.parent.parent)]
from task import journal, plan_readiness, plan_status, plan_delivery, plan_continuity, plan_item_state, plan_lifecycle, task_contract

e = Path(__file__).resolve().parent
p = e.parent.parent
expected = 'de75f7ad4cd21ae85bdb0af28b29904372a457cb707d9bd60641c7bc1ae7d7db'
def save(name, value):
    (e/name).write_text(json.dumps(value, ensure_ascii=False, indent=2)+'\n')
def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()
before = json.loads((e/'before-sha256.json').read_text())
assert all(sha(Path(f)) == h for f,h in before.items()), 'Protected candidate changed'
route = json.loads((e/'route-evidence.json').read_text())
assert (route['model'], route['effort'], route['source'], route['thread_id']) == (
    'gpt-6-astra','xhigh','provider-thread-state','01a0e230-0ac8-77d1-8b94-61ff22e25aaa')
snapshot = plan_readiness.design_snapshot(p)
assert snapshot['fingerprint'] == expected
save('candidate-snapshot.json', snapshot)
checks = json.loads((e/'check-results.json').read_text())
assert all(checks[name] == 0 for name in ['run-proofs.sh','run-pg18.sh','run-metadata.sh'])
compiled = task_contract.compile_batch_routing(p)
assert task_contract.admit_batch(p,['P00.1','P00.2'])['verdict'] == 'ALLOW'
assert compiled['batches']['B00-A']['route'] == {'model_class':'implementation','effort':'high'}
lifecycle = asdict(plan_lifecycle.select(plan_lifecycle.LifecycleInput(audit=True, audit_product_finding=False)))
save('lifecycle-advice.json', lifecycle)
save('verification.json', {'verdict':'GREEN','fingerprint':expected,'scope':snapshot,
    'report':'findings/07-design-audit.md','route':route,'checks':checks,
    'manifests':json.loads((e/'manifest-verification.json').read_text()),
    'fresh':'Exact DB wrapper/preflight and real FK/metadata probes on PG17.11/MySQL8.4.9; PG18.6 bounded enforcement refusal.',
    'reuse':'DA01/DA04 and unchanged protections; no Node/npm repeat.',
    'product_execution_started':False})

events = journal.read_authoritative_entries(p)
assert not any(x.get('session_id') == route['thread_id'] and x.get('command') == 'plan-audit' for x in events)
entry = journal.new_entry(plan_id=p.name,item_id='design',command='plan-audit',actor='gpt-6-astra/xhigh',
    result='audit-green',session_id=route['thread_id'],fingerprint=expected,
    note='GREEN round2: DA05 exact preflight/entrypoint and DA03 FK/version proof verified. All 47 items Not started. findings/07-design-audit.md; no execution.',
    decision={'signal_class':'design-audit','scope_class':'P00-P07/design','action':'design-audit-green',
        'recovered':False,'terminal':False,'reason_code':'DESIGN_ROUND2_CHANGED_RISK_VERIFIED',
        'evidence_ids':['findings/07-design-audit.md','artifacts/design-reaudit-2026-09-27-round2/verification.json'],
        'actual_route_evidence':'artifacts/design-reaudit-2026-09-27-round2/route-evidence.json',
        'candidate_snapshot':'artifacts/design-reaudit-2026-09-27-round2/candidate-snapshot.json'})
journal.append(p, entry)
save('audit-event.json', entry)
gate = plan_readiness.design_gate(p)
assert gate['allowed'] is True and gate['code'] == 'PLAN_DESIGN_AUDIT_GREEN' and gate['fingerprint'] == expected

checkpoint = 'findings/07-design-audit.md#sha256:'+sha(p/'findings/07-design-audit.md')
continuity = plan_continuity.ContinuityDecision(outcome='continue-root',reason='authorized-scope-complete',
    evidence=('lifecycle:scope-complete','checkpoint:'+checkpoint),runnable=True)
plan_continuity.validate_decision(continuity)
save('continuation.json',continuity.as_dict())
next_exact = 'run-items: task:plan-run '+p.name+' P00.1-P00.2'
header = '''# HANDOFF — 2026-09-27 — after P07

**Next:** {next_exact}

| Параметр | Значение |
|:--|:--|
| Batch | B00-A |
| Model | implementation |
| Thinking | high |
| Context | continue-root |

```session-continuity-decision/v1
{continuity}
```

Рекомендация root. Scope аудита завершён; execution здесь не запускался. Новая owner session не требуется.

**Done:** Independent round2 design audit GREEN; exact fingerprint `{fingerprint}`.
DA05/R1 и DA03/FK закрыты; fresh own PG17/MySQL/PG18 и metadata refusal evidence.
Отчёт [findings/07-design-audit.md](findings/07-design-audit.md), evidence `artifacts/design-reaudit-2026-09-27-round2/`.
Официальный audit-green; design-gate allowed. 47 items Not started/attempt0, 32 admissions, plan-lint OK.
Продукт, authored design и historical captures сохранены. Ниже история предшествующих проходов.

'''.format(next_exact=next_exact,continuity=json.dumps(continuity.as_dict(),ensure_ascii=False,separators=(',',':')),fingerprint=expected)
old = (p/'handoff.md').read_text()
body = old.split('**Done:**',1)[1]
body = re.sub(r'\*\*Remaining:\*\*.*?(?=\n\*\*Sources of truth:\*\*)',
    '**Remaining:** root получает GREEN и рекомендацию B00-A из execution-sheet; данный design audit завершён, successor не запущен.\n', body, flags=re.S)
body = re.sub(r'\*\*Open risks:\*\*.*?(?=\n\*\*Workarounds/Deferred/Open questions:\*\*)',
    '**Open risks:** Material design RED не осталось. PHP8.5/MySQL9.7, полные PG18/product suites, CI и FreshMigrationOrderTest — execution obligations. PG18 constraints пока conservative unverified; defaults/comments вне repair proof. D32/PLAN3 deferred decisions сохраняются.\n', body, flags=re.S)
(p/'handoff.md').write_text(header+body)
plan_status.build_status(p)
after_snapshot = plan_readiness.design_snapshot(p)
assert after_snapshot == snapshot
save('audit-finalization-scope.json', {'subject':'design','before_candidate':snapshot,'after_candidate':after_snapshot,
    'applicable_gate':gate,'lifecycle_selection':lifecycle,
    'phase_close_gate':'not applicable: no execution phase closes; canonical journal design write-site uses design_snapshot + matching finish',
    'audit_owned_carriers':['journal.jsonl','status.md','handoff.md']})
receipt = plan_delivery.build_handoff_receipt(p,'design')
assert receipt['next_exact'] == next_exact
plan_delivery.write_receipt(e/'handoff-receipt.json',receipt)
assert plan_delivery.verify_receipt(p,receipt)
(e/'required-final-message.md').write_text(receipt['recommendation']+'\n')

assert all(sha(Path(f)) == h for f,h in before.items())
historical = json.loads((p/'artifacts/design-remediation-2026-09-27-round2/historical-sha256.json').read_text())
assert all(sha(p/f) == h for f,h in historical.items())
states = json.loads((e/'execution-states.json').read_text())
assert all(plan_item_state.state_model(p,i)[0]['state']['position'] == state for i,state in states.items())
assert (p/'journal.jsonl').read_bytes().startswith((e/'before-journal.jsonl').read_bytes())
assert len(journal.read_authoritative_entries(p)) == len(events)+1
lint = subprocess.run(['python3',str(runtime/'scripts/plan-lint.py'),str(p)],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'plan-lint-final.log').write_text(lint.stdout)
assert lint.returncode == 0, lint.stdout
diff = subprocess.run(['git','diff','--check'],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'git-diff-check.log').write_text(diff.stdout)
assert diff.returncode == 0, diff.stdout
save('final-checks.json', {'verdict':'GREEN','fingerprint':expected,'design_gate':plan_readiness.design_gate(p),
    'journal_events_added':1,'prior_journal_byte_prefix_preserved':True,'protected_files_unchanged':len(before),
    'historical_files_byte_identical':len(historical),'all_execution_states_not_started_attempt0':len(states),
    'product_changed':False,'authored_design_changed':False,'execution_started':False,'plan_lint_exit':lint.returncode,
    'git_diff_check_exit':diff.returncode,'receipt_verified':True,'next_exact':next_exact,'continuity':continuity.as_dict()})
manifest = {f.relative_to(e).as_posix():sha(f) for f in sorted(e.rglob('*')) if f.is_file() and f.name != 'evidence-sha256.json'}
manifest['../../findings/07-design-audit.md'] = sha(p/'findings/07-design-audit.md')
save('evidence-sha256.json', manifest)
print(json.dumps({'verdict':'GREEN','fingerprint':expected,'gate':gate,'receipt_verified':True,
    'protected_files':len(before),'historical_files':len(historical),'execution_started':False},ensure_ascii=False))
