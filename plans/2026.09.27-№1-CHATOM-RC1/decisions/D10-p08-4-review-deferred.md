---
id: D10
date: 2026-10-03
status: accepted
item: P08.4
items: [P08.4]
supersedes: []
superseded_by: null
---
# D10 — P08.4: независимое ревью вынесено в отдельную сессию владельца

**Actor:** executor claude-code/claude-sonnet-5-5/xhigh по постоянному указанию владельца в `CLAUDE.md` проекта; прецедент — D08 (P08.3).
**Evidence:** RAG:— `CLAUDE.md` проекта («Defer independent review to a separate owner-requested session; do not add SKM review loops … The owner's instruction takes precedence over skill and plan review defaults»), `roadmap.md` execution-sheet строка 4 (`full`, fresh `codex/gpt-6.1-sol/xhigh`), `decisions/D08-p08-3-review-deferred.md`, `artifacts/P08.4-execution/completion.md`.

## Solution

1. Последний carrier `Validation` P08.4 («Independent review …») удалён из `Validation` и перенесён правилом в `Implementation Rules`: независимое ревью — отдельная read-only сессия по запросу владельца, а не шаг item.
   Остальные четыре carriers обязательны и зелёные (`artifacts/P08.4-execution/checks/`).
2. Item закрывается GREEN по остальным carriers; в Completion Notes вместо строки `review: …` — `review: deferred (D10)`.
3. Ревью P08.4 не отменено: findings, если появятся, возвращаются как fix-ветка P08.4 по обычным правилам плана.

## Why

Проектное правило владельца откладывает независимое ревью на отдельную сессию; провайдер ревьюера (codex) из этой сессии недоступен, и подменять его самопроверкой нельзя, поэтому carrier
меняется прозрачно, а не пропускается. Риски, ради которых строка `full` (SPI-барьеры, 10 операций с авторизацией), перечислены в Completion Notes как зона внимания ревьюера.

## Consequences

`phases/P08/P08.4.md` — пункт ревью убран из Validation, правило в Implementation Rules; `phases/P08/P08.4.state.md` — Completion Notes. `artifacts/P08.4-execution/completion.md` содержит «Зону внимания ревьюера».
