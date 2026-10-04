"""Audit-owned RED journal/projection/delivery; never executes the successor."""
from pathlib import Path
import hashlib
import json
import re
import subprocess
import sys

runtime=Path('/home/vostrikov/projects/packages/swissknifeman/packages/task')
sys.path[:0]=[str(runtime/'lib'),str(runtime.parent.parent)]
from task import journal, plan_readiness, plan_status, plan_delivery, plan_continuity, plan_item_state

e=Path(__file__).resolve().parent
p=e.parent.parent
def save(name,data): (e/name).write_text(json.dumps(data,ensure_ascii=False,indent=2)+'\n')
def sha(path): return hashlib.sha256(path.read_bytes()).hexdigest()
before=json.loads((e/'before-sha256.json').read_text())
assert all(Path(f).is_file() and sha(Path(f))==v for f,v in before.items()), 'Product/authored design changed'
snapshot=plan_readiness.design_snapshot(p)
expected=json.loads((e/'verification.json').read_text())['fingerprint']
assert snapshot['fingerprint']==expected
route=json.loads((e/'route-evidence.json').read_text())
assert route['model']=='gpt-6-astra' and route['effort']=='xhigh' and route['source']=='provider-thread-state'
assert route['thread_id']=='01a0e209-7181-7cc1-91e6-4e93db5841fc'

continuation='design-phase: task:plan-design '+p.name+' P01'
try:
    plan_delivery._validate_design_continuation(p,continuation)
except plan_delivery.DeliveryError as ex:
    save('delivery-design-guard.json',{'code':ex.code,'message':str(ex),'automatic_continuation':continuation,'owner_revision_already_authorized':True,'action':'persist manual root-to-author recommendation; no new permission request; no execution'})
else:
    raise RuntimeError('Reassess manual delivery: design guard changed')

entry=journal.new_entry(plan_id=p.name,item_id='design',command='plan-audit',actor='gpt-6-astra/xhigh',result='audit-red',session_id=route['thread_id'],fingerprint=expected,
    note='RED: DA-05/R1 remains (P01.4 DB wrapper/preflight). DA-01–04 resolved. See findings/05-design-audit.md. No execution.',
    decision={'signal_class':'design-defect','scope_class':'P01.4','action':'return-owning-continuation','recovered':False,'terminal':False,'reason_code':'DESIGN_DB_WRAPPER_PREFLIGHT_UNEXECUTABLE','evidence_ids':['DA-05/R1','artifacts/design-reaudit-2026-09-27/da05-docker.log','artifacts/design-reaudit-2026-09-27/da05-source-evidence.log'],'continuation':continuation,'report':'findings/05-design-audit.md','actual_route_evidence':'artifacts/design-reaudit-2026-09-27/route-evidence.json'})
assert not any(x.get('session_id')==route['thread_id'] and x.get('command')=='plan-audit' for x in journal.read_authoritative_entries(p)), 'This bounded run already finalized'
journal.append(p,entry)
save('audit-event.json',entry)

checkpoint='findings/05-design-audit.md#sha256:'+sha(p/'findings/05-design-audit.md')
decision=plan_continuity.ContinuityDecision(outcome='continue-root',reason='authorized-scope-complete',evidence=('lifecycle:scope-complete','checkpoint:'+checkpoint,'owner:one-bounded-independent-audit;root-continues-authorized-repair-cycle'),runnable=True)
plan_continuity.validate_decision(decision)
save('continuation.json',decision.as_dict())
next_exact='manual: root → author: исправить только DA-05/R1 в дизайне P01.4 и согласованных носителях окружения P01; авторизация владельца уже дана.'
header='''# HANDOFF — 2026-09-27 — after P07

**Next:** {next_exact}

| Параметр | Значение |
|:--|:--|
| Batch | solo, bounded design repair |
| Model | frontier |
| Thinking | high |
| Context | continue-root |

```session-continuity-decision/v1
{decision}
```

Рекомендация root, не исполнение: отдельная author session ремонтирует DA-05/R1 по findings/05-design-audit.md.
Точная целевая команда: `$ task:plan-design {plan_id} P01` (payload: только DA-05/R1, owner P01.4).
Затем новый finish fingerprint и независимая проверка в рамках исходного разрешения владельца.
Автоматический design-phase Next отклонён runtime как PLAN_DESIGN_NOT_NEEDED; manual carrier не запрашивает нового согласия.
Прежний owner-requested-new-session был bookkeeping drift: владелец разрешил независимую проверку и цикл ремонта, не новый root.
Текущий bounded audit закончен; successor не запускался, execution остаётся закрытым.

**Done:**
- **Independent design re-audit RED** (2026-09-27, native gpt-6-astra/xhigh): fingerprint `{fingerprint}`;
  DA-01–04 resolved, одна Major DA-05/R1 — неисполняемый DB wrapper и prose-only preflight, owner P01.4.
  Отчёт: [findings/05-design-audit.md](findings/05-design-audit.md); evidence: [verification.json](artifacts/design-reaudit-2026-09-27/verification.json).
  Plan-lint 0 ошибок/предупреждений; 47 items/32 admissions проверены; все execution states Not started.
  Продукт, authored design и исходный audit сохранены. Дальше — история предшествующих шагов.
'''.format(next_exact=next_exact,decision=json.dumps(decision.as_dict(),ensure_ascii=False,indent=2),plan_id=p.name,fingerprint=expected)
old=(p/'handoff.md').read_text()
body=old.split('**Done:**',1)[1]
body=re.sub(r'\*\*Remaining:\*\*.*?(?=\n\*\*Sources of truth:\*\*)','**Remaining:** root поручает автору точечный ремонт DA-05/R1 (P01.4 / окружение P01), затем finish и новый независимый design audit. Исполнение заблокировано до GREEN нового fingerprint. Разрешение владельца на цикл уже действует.\n',body,flags=re.S)
body=re.sub(r'\*\*Open risks:\*\*.*?(?=\n\*\*Workarounds/Deferred/Open questions:\*\*)','**Open risks:** DA-05/R1 остаётся RED. PHP8.5/PG18/MySQL9.7, future product suites/CI и FreshMigrationOrderTest — execution obligations. DA-03 conservative refusal для недоказуемой SQL/schema equivalence принят; defaults вне repair-контракта. Остальные D32/PLAN3 deferred decisions сохраняются.\n',body,flags=re.S)
(p/'handoff.md').write_text(header+body)
plan_status.build_status(p)
receipt=plan_delivery.build_handoff_receipt(p,'design')
assert receipt['next_exact']==next_exact
plan_delivery.write_receipt(e/'handoff-receipt.json',receipt)
assert plan_delivery.verify_receipt(p,receipt)
(e/'required-final-message.md').write_text(receipt['recommendation']+'\n')

after=plan_readiness.design_gate(p)
assert after['fingerprint']==expected and after['code']=='PLAN_DESIGN_AUDIT_NOT_GREEN'
assert all(sha(Path(f))==v for f,v in before.items())
original=json.loads((p/'artifacts/design-remediation-2026-09-27/original-sha256.json').read_text())
assert all(sha(p/f)==v for f,v in original.items())
all_states=json.loads((e/'execution-states.json').read_text())
assert all(plan_item_state.state_model(p,i)[0]['state']['position']==v for i,v in all_states.items())
old_journal=(e/'before-journal.jsonl').read_bytes(); assert (p/'journal.jsonl').read_bytes().startswith(old_journal)
lint=subprocess.run(['python3',str(runtime/'scripts/plan-lint.py'),str(p)],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'plan-lint-final.log').write_text(lint.stdout)
assert lint.returncode==0,lint.stdout
diff=subprocess.run(['git','diff','--check'],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
(e/'git-diff-check.log').write_text(diff.stdout); assert diff.returncode==0,diff.stdout
save('final-checks.json',{'verdict':'RED','fingerprint':expected,'design_gate':after,'journal_events_added':1,'prior_journal_byte_prefix_preserved':True,'protected_files_unchanged':len(before),'original_audit_files_byte_identical':len(original),'all_execution_states_not_started':len(all_states),'authored_design_changed':False,'product_changed':False,'audit_owned_carriers':['journal.jsonl','status.md','handoff.md'],'receipt_verified':True,'next_exact':next_exact,'continuity':decision.as_dict(),'plan_lint_exit':lint.returncode,'git_diff_check_exit':diff.returncode})
print(json.dumps({'verdict':'RED','fingerprint':expected,'design_gate':after['code'],'protected_files_unchanged':len(before),'original_files_unchanged':len(original),'states_not_started':len(all_states),'receipt_verified':True,'plan_lint_exit':lint.returncode,'next_exact':next_exact},ensure_ascii=False))
