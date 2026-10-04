---
id: D01
date: 2026-09-27
status: superseded
item: P08
items: [P08, P09, P10, P11, P12, P13, P14]
supersedes: []
superseded_by: D05
---
# D01 — Волна дизайна PLAN3: P08–P14 проектируются подряд после закрытия PLAN2, затем finish → audit → исполнение

**Actor:** owner delegation + author-choice (claude-opus-5-5/high, Claude Code, 2026-09-27). Владелец
(2026-09-27): последовательность между агентами (claude/codex/cursor) должна быть однозначной — после
каждой команды план знает, что дальше.
**Evidence:** RAG:— Task canon: `swissknifeman:packages/task/lib/task/plan_readiness.py::design_gate`
(исполнение допускается только после `finish` по всем фазам плана и GREEN `plan-audit design` того же
fingerprint; skeleton-фаза блокирует `design_snapshot`); `runtime/plan-protocol/references/design-mode.md`
(«Do not route a ready P1 to execution while another declared phase remains a skeleton»).

## Solution

1. После закрытия `PLAN2.P07` (и архивации PLAN2) фазы P08 → P09 → P10 → P11 → P12 → P13 → P14
   проектируются **подряд**, каждая — на фактическом коде фундамента PLAN2 и на спроектированных
   контрактах предыдущих фаз PLAN3; затем `design-finish` → `audit-design` (другой провайдер) →
   исполнение по execution-sheet.
2. Формулировка «по фактическому коду после закрытия фаз-предшественников» (`plan.md` §0/§2,
   `roadmap.md`) заменяется п.1: катящаяся граница `PLAN2.D33` проходит между планами, не внутри PLAN3.
3. Отклонение исполнения от спроектированного контракта P08 — механизм `D-P08-X*` (как `D-P04-X*`
   в PLAN2); поправка дизайна зависимых фаз — `task:plan-design <ID> <Pn>` до их исполнения
   с повторным `finish` и аудитом.
4. Поэтапный finish/audit по отдельным фазам не используется (канон Task его не поддерживает).

## Why

- Исходная формулировка противоречит гейту Task: P09 нельзя проектировать «после закрытия P08», потому
  что P08 нельзя исполнить, пока P09–P14 — скелеты. Эстафета остановилась бы после дизайна P08.
- Альтернативы отклонены: (a) вынести P09–P14 в PLAN4 — ломает квалифицированные ссылки
  `PLAN3.P09.1`/`PLAN3.P10.1`/`PLAN3.P11`/`PLAN3.P14` в неизменяемых и fingerprint-носителях PLAN2
  (`PLAN2.D33` п.5); (b) один план на фазу — 7 планов, 7 аудитов дизайна, та же проблема ссылок.
- Главная выгода `PLAN2.D33` сохраняется: весь дизайн PLAN3 опирается на фактический код фундамента,
  а не на проекции P04–P07.

## Consequences

- `plan.md` §0 Execution Mode и §2 «Катящийся дизайн», `roadmap.md` §«Жизненный цикл» — по п.1.
- `plan.md` §2 «Эстафета между агентами» п.5 — порядок Next всего плана.
