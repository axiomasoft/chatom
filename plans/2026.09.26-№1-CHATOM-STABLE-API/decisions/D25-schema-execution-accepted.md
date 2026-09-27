---
id: D25
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P07.2, P07.5]
supersedes: [D10]
superseded_by: null
---
# D25 — schema-execution (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Laravel `migrations` — единственный журнал; неизменяемые schema steps; детерминированные тонкие миграции на (space × component × step); `chatom:schema:sync|status|doctor|repair`; отпечаток space-решений фиксируется, drift — ошибка doctor.

## Почему

Одна истина о применённых миграциях (R-05); reviewable файлы для операторов.

## Consequences

P07.2, P07.5, P08.1, P14.2.
