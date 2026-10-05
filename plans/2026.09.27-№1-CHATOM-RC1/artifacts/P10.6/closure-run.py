import hashlib,json,re,sys
from pathlib import Path
from task import evidence_runner,file_manifest,plan_bundle,plan_evidence,review_packet,route_evidence,task_contract
from task import command_render,journal,plan_continuity,plan_delivery,plan_projection,terminal_policy
plan=Path(__file__).resolve().parents[2]
root=plan.parent.parent
a=plan/'artifacts/P10.6';t=plan/'artifacts/P10.6-validation-tools'
prepare=json.loads((a/'prepare.json').read_text())
if sys.argv[1]=='close':
 result=json.loads((t/'full-final-result-006.json').read_text());dag_path=Path(result['receipt']);dag=json.loads(dag_path.read_text())
 assert dag['complete'] and dag['candidate_fresh']
 assert evidence_runner._digest(dag['candidate'])==dag['candidate_sha256']
 assert review_packet._members(root,[r['path'] for r in dag['candidate']])==dag['candidate'],'VALIDATION_INPUT_STALE'
 paths=json.loads((t/'candidate-paths.json').read_text())
 assert review_packet._members(root,file_manifest.expand(root,paths,base='HEAD',required=True))==dag['candidate'],'VALIDATION_CANDIDATE_STALE'
 docs=json.loads(Path(json.loads((t/'docs-final-result-007.json').read_text())['receipt']).read_text());assert docs['complete'] and docs['candidate_sha256']==dag['candidate_sha256']
 for path,row in json.loads((a/'dependency-witness.json').read_text())['members'].items():assert hashlib.sha256((root/path).read_bytes()).hexdigest()==row['sha256'],path
 route=route_evidence.run_receipt_from_journal(plan,prepare['position']['run_id'])
 route_evidence.verify_run_receipt(route,plan_id=plan.name,item_id='P10.6',attempt=1,session_id=prepare['owner_review']['executor_session'],run_id=prepare['position']['run_id'])
 contract=task_contract.build(plan,'P10.6',actual_route=route['evidence'],capabilities=prepare['route']['capabilities'],admission_route=prepare['route']['required'],carrier=prepare['owner_review']['invocation'])
 context=task_contract.current_validation_context(plan,'P10.6')
 shell=[r for r in contract['evidence'] if r['algorithm']=='shell-command'];assert len(shell)==3
 receipts=[];terminal=[]
 for evidence,group in zip(shell,[('reconciliation',),('docs-claims','golden','contracts-check'),('composer-check','js-tests')]):
  for name in group:assert dag['results'][name]=={'exit_code':0,'status':'green'}
  receipts.append(task_contract.build_validation_receipt(contract,evidence['id'],exit_code=0,context=context))
  terminal.append({'carrier':evidence['path'],'status':'green','evidence_ids':[str(dag_path)+'#'+name for name in group]})
 graph=plan_evidence.compile_graph(plan,'P10.6',bundle=plan_bundle.model(plan,'P10.6'),readiness=plan_bundle.producer_readiness(plan,'P10.6'))
 verdict=task_contract.evaluate(contract,evidence_graph=graph,validation_receipts=receipts,validation_context=context)
 assert verdict['pre_mutation']=='allow' and verdict['pre_final']=='allow',verdict
 waiver=json.loads((a/'review-withdrawal.json').read_text());assert waiver['disposition']=='review-not-required' and review_packet.review_request(plan,'P10.6') is None
 q={'candidate_sha256':dag['candidate_sha256'],'validation_receipts':receipts,'validation_context':context,'terminal_validation':terminal,'admission':verdict,'owner_review':waiver}
 (a/'qualification.json').write_text(json.dumps(q,ensure_ascii=False,indent=2)+'\n')
 completion='''# P10.6 Completion Notes

Wire versioning policy, CE/ActorRef/problem documentation, webhooks/broadcasting and playground mocks reconciled against accepted D19/D24. Full changed product: ../P10.6-validation-tools/product-paths.json (37 files). Three new files: wire-versioning.md, mockWire.ts, mock.test.ts; no deleted files. Generated PHP API/reference and golden fixtures now include accepted senderKind projection. Exception masking follows Laravel host debug policy. Dual-publish is documented as an obligation for the first future v2 and is not implemented here.

Mandatory final candidate: `{candidate}`. Final full receipt: `{receipt}`. All six nodes GREEN, complete=true, candidate_fresh=true. PHP 2305 passed, 37 skipped, 7841 assertions. Golden 84 passed, 1 skipped, 1328 assertions (included in PHP totals). JS 338 passed. Docs claims: 311 fences, 15 claims. Pint, PHPStan, Rector and contract checks passed. Final docs build and scoped diff check passed on the same candidate in docs-final-007. Earlier supporting build/lint/typechecks have byte-verified unchanged inputs in supporting-input-freshness.json. Each attempt retains separate candidate-bound receipts and logs; earlier RED/incomplete attempts are historical, not acceptance evidence. Generation finished before final lint/checks.

Isolated SQLite :memory:, PHP 8.4.26, Node 24.12.0, pnpm 12.6.0. 28 PostgreSQL/MySQL catalogue checks and nine PostgreSQL-specific checks skipped. No server-database coverage claimed. Composer process timeout disabled for the completed full suite.

## Reconciliation

Exact declared command:

```sh
grep -rnE "\\\"event_id\\\"|'event_id'|X-Chatom-|\\\"actor_id\\\"|occurred_at|ChatomErrorBody|application/json\\b.*error" packages docs examples apps tests --include=*.php --include=*.ts --include=*.vue --include=*.tsx --include=*.md --include=*.json | grep -v "UPGRADING.md\\|CHANGELOG.md\\|/vendor/\\|node_modules"
```

Acceptance one-liner: `python3 plans/2026.09.27-№1-CHATOM-RC1/artifacts/P10.6-validation-tools/reconciliation.py` → 262 individually justified matches, 0 unexplained, 0 stale. The complete exact-line/multiplicity exception inventory in ../P10.6-validation-tools/allowlist.json is part of these Completion Notes. Each entry has a factual reason: persisted actor/event/audit fields, custom host authentication, negative compatibility/schema tests, defensive input stripping, or a REST JSON media-type regex false positive. No blanket directory exemption. The scan includes generated dist files.

## Review withdrawal and freshness

Owner instructed «продолжай, заканчивай без ревью» and reiterated «заканчивай без ревью». Original Grok selection preserved in owner-review/request.withdrawn.json. Review started on verified grok-4.7/high/500000 in fresh session 01a10aad-f310-7f23-bad5-09b7d4532d26, then was interrupted; no completed verdict exists. No independent GREEN is claimed or required after explicit owner withdrawal. Evidence: review-withdrawal.json.

qualification.json verifies live candidate/source bytes, dependency hashes, actual admitted run route and all mandatory validation. pre_mutation=allow; pre_final=allow. Closure follows the admitted run/attempt, scoped plan lint and reducer-derived scope-complete continuity.

## Separate findings and runtime

Extension-node/attachment recovery projection limitation is recorded in out-of-scope-findings.md for later work. Public regressions use watch() plus loadFirstPage(); extension hydration is not claimed. P10.7 was not executed.

Canonical Task source 0.28.2 needed an unpublished owning-source file-manifest traversal repair to avoid pnpm symlink cycles. Its 70 focused regression tests passed. runtime-witness.json binds the source fix. No SKM release/cache edit/commit, push or tag. Owner baseline .agents/.claude/.gitignore/CLAUDE edits excluded from the scoped Chatom commit.
'''.format(candidate=dag['candidate_sha256'],receipt=str(dag_path))
 (a/'completion.md').write_text(completion)
 decision=terminal_policy.build_decision(plan,'P10.6',result='closed-green',validation=terminal)
 entry=journal.new_entry(plan_id=plan.name,item_id='P10.6',command='plan-run',actor='codex',result='closed-green',session_id=prepare['owner_review']['executor_session'],run_id=prepare['position']['run_id'],attempt=1,decision=decision,batch_receipt=prepare['batch_receipt'],note='P10.6 checks GREEN; full candidate-bound validation. Owner explicitly withdrew independent review. Completion Notes and exact reconciliation exceptions: artifacts/P10.6/completion.md.')
 (a/'terminal-entry.json').write_text(json.dumps(entry,ensure_ascii=False,indent=2)+'\n')
 print(json.dumps({'pre_mutation':verdict['pre_mutation'],'pre_final':verdict['pre_final'],'candidate':dag['candidate_sha256'],'review':'withdrawn-by-owner'}))
elif sys.argv[1]=='post':
 receipt=plan_delivery.build_terminal_receipt(plan,'P10.6');assert receipt['journal']['run_id']==prepare['position']['run_id'];assert prepare['batch_receipt']['membership']==['P10.6']
 estimate=plan_continuity.WorkEstimate(route_attested=True,capabilities_attested=True,capabilities_sufficient=True,context_attested=True,context_health='sufficient',batch_receipt_valid=True,remaining_batch_digest=hashlib.sha256(json.dumps([],separators=(',',':')).encode()).hexdigest(),loaded_inputs_reusable=True,cold_start_cost=0,lifecycle='scope-complete',checkpoint=f"journal.jsonl:{receipt['journal']['line']}:{receipt['journal']['sha256']}")
 decision=plan_continuity.reduce(estimate);assert decision.outcome=='continue-root' and decision.reason=='authorized-scope-complete',decision
 (a/'post-close-work-estimate.json').write_text(json.dumps(estimate.as_dict(),ensure_ascii=False,indent=2)+'\n')
 h=plan/'handoff.md';text=h.read_text();assert '| Context | continue-root |' in text
 text=re.sub(r'^```session-continuity-decision/v1\n.*?^```\n?','',text,flags=re.MULTILINE|re.DOTALL)
 plan_projection.write_or_check(h,text.rstrip()+'\n\n'+command_render.render_continuity_decision(decision)+'\n',check=False)
 updated=plan_delivery.build_terminal_receipt(plan,'P10.6');assert updated['next_exact']==receipt['next_exact']
 plan_delivery.write_receipt(plan/'.plan-cache/P10.6-terminal-delivery-receipt.json',updated)
 print(json.dumps({'next_exact':updated['next_exact'],'continuity':decision.as_dict()},ensure_ascii=False))
else:raise ValueError(sys.argv[1])
