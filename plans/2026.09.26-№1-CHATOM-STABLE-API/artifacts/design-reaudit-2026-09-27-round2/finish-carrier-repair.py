"""One deterministic audit-owned Batch carrier correction; no candidate or journal write."""
from pathlib import Path
import hashlib, json, subprocess, sys
runtime=Path('/home/vostrikov/projects/packages/swissknifeman/packages/task')
sys.path[:0]=[str(runtime/'lib'),str(runtime.parent.parent)]
from task import journal, plan_readiness, plan_delivery, plan_item_state
e=Path(__file__).resolve().parent
p=e.parent.parent
def sha(f): return hashlib.sha256(f.read_bytes()).hexdigest()
def save(n,d): (e/n).write_text(json.dumps(d,ensure_ascii=False,indent=2)+'\n')
expected='de75f7ad4cd21ae85bdb0af28b29904372a457cb707d9bd60641c7bc1ae7d7db'
snapshot=json.loads((e/'candidate-snapshot.json').read_text())
assert plan_readiness.design_snapshot(p)==snapshot
gate=plan_readiness.design_gate(p)
assert gate['allowed'] and gate['fingerprint']==expected
receipt=plan_delivery.build_handoff_receipt(p,'design')
plan_delivery.write_receipt(e/'handoff-receipt.json',receipt)
assert plan_delivery.verify_receipt(p,receipt)
(e/'required-final-message.md').write_text(receipt['recommendation']+'\n')
before=json.loads((e/'before-sha256.json').read_text())
assert all(sha(Path(f))==h for f,h in before.items())
historical=json.loads((p/'artifacts/design-remediation-2026-09-27-round2/historical-sha256.json').read_text())
assert all(sha(p/f)==h for f,h in historical.items())
states=json.loads((e/'execution-states.json').read_text())
assert all(plan_item_state.state_model(p,i)[0]['state']['position']==s for i,s in states.items())
prior=(e/'before-journal.jsonl').read_bytes()
assert (p/'journal.jsonl').read_bytes().startswith(prior)
added=journal.read_authoritative_entries(p)[len([x for x in prior.splitlines() if x.strip()]):]
assert len(added)==1 and added[0]['result']=='audit-green' and added[0]['fingerprint']==expected
lint=subprocess.run(['python3',str(runtime/'scripts/plan-lint.py'),str(p)],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'plan-lint-final.log').write_text(lint.stdout)
assert lint.returncode==0,lint.stdout
diff=subprocess.run(['git','diff','--check'],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'git-diff-check.log').write_text(diff.stdout)
assert diff.returncode==0,diff.stdout
save('bookkeeping-repair.json',{'kind':'one deterministic audit-owned carrier correction','finding':'Batch must equal exact Routing batch ID B00-A; extra member prose rejected by plan-lint','repair':'Batch=B00-A; semantic Model=implementation; range required by handoff parser, then whole batch blocked by future P00.1 output; manual root recommendation retains exact B00-A target and order','journal_events_added_by_repair':0,'product_changes':False,'plan_lint_exit':0})
save('final-checks.json',{'verdict':'GREEN','fingerprint':expected,'design_gate':gate,'journal_events_added':1,
    'prior_journal_byte_prefix_preserved':True,'protected_files_unchanged':len(before),'historical_files_byte_identical':len(historical),
    'all_execution_states_not_started_attempt0':len(states),'product_changed':False,'authored_design_changed':False,
    'execution_started':False,'plan_lint_exit':0,'git_diff_check_exit':0,'receipt_verified':True,
    'next_exact':receipt['next_exact'],'continuity':receipt['continuity'],'audit_owned_bookkeeping_repairs':1})
manifest={f.relative_to(e).as_posix():sha(f) for f in sorted(e.rglob('*')) if f.is_file() and f.name!='evidence-sha256.json'}
manifest['../../findings/07-design-audit.md']=sha(p/'findings/07-design-audit.md')
save('evidence-sha256.json',manifest)
print(json.dumps({'verdict':'GREEN','fingerprint':expected,'gate':gate,'receipt_verified':True,'protected':len(before),'historical':len(historical),'states':len(states),'plan_lint_exit':0},ensure_ascii=False))
