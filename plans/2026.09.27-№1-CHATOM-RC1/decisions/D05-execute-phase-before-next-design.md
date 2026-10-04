---
id: D05
date: 2026-10-02
status: accepted
item: P08
items: [P08, P09, P10, P11, P12, P13, P14]
supersedes: [D01]
superseded_by: null
---
# D05 — Катящийся дизайн внутри PLAN3: фаза исполняется до детализации следующей

**Actor:** owner (2026-10-02, «выполняем 8 сначала», `artifacts/P08-design-owner/owner-message.md`) по рекомендации дизайнера (claude-opus-5-5/high).
**Evidence:** RAG:— Task 0.26.2 `lib/task/plan_readiness.py::gate_mode` (без `**Design Audit:** required` режим `phase-scoped`), `::phase_ready`
(«Other declared phases may stay skeletons … detail-one, execute, detail-next is a valid order»); `runtime/plan-protocol/references/design-mode.md`
(«By default plan-run is gated per phase»). Зависимости P09/P10 от P08 — `research/P08-design.md` §6. `PLAN2.D54`: `gpt-6-astra` недоступна.

## Solution

1. Порядок PLAN3: design Pn → исполнение Pn (строки execution-sheet) → `plan-close Pn` → design Pn+1 по фактическому коду; P09 ∥ P10 после P08 сохраняется.
2. Whole-plan `design-finish` и `audit-design` до исполнения не требуются (`**Design Audit:** required` не объявляется). Независимая проверка —
   review `full` items (P08.1–P08.5, P08.8, P08.9) моделью другой линии, чем исполнитель.
3. Execution-sheet `roadmap.md` заполняется по мере дизайна фаз (строки P08 — сейчас); `finish` по всем фазам — перед P14.
4. Исполнение P08 по-прежнему ждёт закрытия `PLAN2.P07` и архивации PLAN2 (D02, preflight §4.0 досье P08).
5. Reviewer по умолчанию для `full` при исполнителе claude-code — `codex/gpt-6.1-sol/xhigh` (`gpt-6-astra` недоступна, `PLAN2.D54`); владелец может заменить модель в пуле.

## Why

P09 и P10 строятся на результатах P08 (egress как вклад плагина webhooks, матрица авторизации по Authorize-стадиям plugin operations,
event families, манифесты узлов). Дизайн поверх непостроенного кода превращается в проекции, которые `D-P08-X` отклонения ломают. Предпосылка
D01 («Task допускает исполнение только после finish всех фаз») в Task 0.26.2 неверна для плана без `Design Audit: required`.

## Consequences

`plan.md` §0 Execution Mode, §2 «Катящийся дизайн» и «Эстафета» п.5; `roadmap.md` §«Жизненный цикл» и execution-sheet (строки P08);
`handoff.md` (Next = исполнение P08.1 после закрытия PLAN2); D01 `superseded_by: D05`.
