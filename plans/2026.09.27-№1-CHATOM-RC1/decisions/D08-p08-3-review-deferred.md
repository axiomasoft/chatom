---
id: D08
date: 2026-10-03
status: accepted
item: P08.3
items: [P08.3]
supersedes: []
superseded_by: null
---
# D08 — P08.3: независимое ревью вынесено в отдельную сессию

**Actor:** owner (ответ в сессии `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.3`: «Закрыть без ревью»), executor claude-code/claude-sonnet-5-5/high.
**Evidence:** `roadmap.md` execution-sheet строка 3 (`full`, fresh `codex/gpt-6.1-sol/xhigh`); `CLAUDE.md` проекта («Defer independent review to a separate
owner-requested session»); `artifacts/P08.3-execution/completion.md`.

## Solution

1. Последний carrier `Validation` P08.3 («Independent review …») удалён из `Validation` и перенесён правилом в `Implementation Rules`: независимое ревью —
   отдельная read-only сессия по запросу владельца, а не шаг item. Остальные четыре carriers обязательны и зелёные (`artifacts/P08.3-execution/checks/`).
2. Item закрывается GREEN по остальным carriers; в Completion Notes вместо строки `review: …` — `review: deferred (D08)`.
3. Ревью P08.3 не отменено: findings, если появятся, возвращаются как fix-ветка P08.3 по обычным правилам плана.

## Why

Владелец выбрал закрытие без ревью в сессии; проектное правило откладывает независимое ревью на отдельную сессию, а провайдер ревьюера
(codex) из этой сессии недоступен. Подменять его самопроверкой нельзя, поэтому carrier меняется прозрачно, а не пропускается.

## Consequences

`phases/P08/P08.3.md` — пункт ревью убран из Validation, правило в Implementation Rules; `phases/P08/P08.3.state.md` — Completion Notes.
