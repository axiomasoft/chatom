from pathlib import Path
import json,sys
runtime=Path('/home/vostrikov/projects/packages/swissknifeman/packages/task');sys.path[:0]=[str(runtime/'lib'),str(runtime.parent.parent)]
from task import plan_work
p=Path('plans/2026.09.26-№1-CHATOM-STABLE-API');e=p/'artifacts/design-remediation-2026-09-27-round2'
route=json.loads((e/'actual-route.json').read_text())
for phase in ['P01','P04','P06','P07']:
 result=plan_work.finalize_design(p,phase,actor='author-round2',session_id=route['thread_id'])
 (e/f'finalize-{phase}.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
 print('finalize',phase,'OK',flush=True)
(e/'design-context-finish.json').write_text(json.dumps(plan_work.design_context(p,finish=True,actual_route=route),ensure_ascii=False,indent=2)+'\n')
result=plan_work.finalize_design(p,finish=True,actor='author-round2',session_id=route['thread_id'])
(e/'finalize-finish.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
print('finish',result.get('fingerprint'),flush=True)
