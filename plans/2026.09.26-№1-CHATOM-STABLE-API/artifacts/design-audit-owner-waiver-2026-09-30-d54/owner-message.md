# Owner decision — 2026-09-30 (D54)

Previous context: P07.1 was implemented and validated on claude-code/sonnet-5-5 (D53); its independent review on `codex/gpt-5.6-sol/high` was unavailable in that session, the pool still named `gpt-6-astra` and cursor/grok.

Exact owner message:

> ревью будет в конце фазы, а сейчас поправь, чтобы до конца плана было зафиксировано использование SONnet 5.5, gpt (5.5 или 6.1)-sol ОТ codex (ASTRA модели больше нет)

Agent interpretation, recorded in D54: the remaining pool is claude-code Sonnet 5.5 and codex `gpt-6.1-sol` (the only gpt-sol id of the 5.5/6.1 pair present in the plan journal); independent review of P07.1/P07.2 moves to the end of P07 (A07). The owner's re-binding of the design-audit waiver to the changed fingerprint is implied by the instruction to fix the plan.

Follow-up owner message (same day), after `finalize-design --finish` failed on the read-budget gate (P07.1 weight 108875 > 100000):

> бюджеты надо отключить, они никогда не работают нормально. остальное исправь в ручсном режиме, чтобы до уонка плана не было проблем с запуском

Recorded in D54: the plan-local read-budget threshold is raised to 100000000 (`root/contracts/read-budget-v1.md`); remaining launch blockers are fixed by hand.
