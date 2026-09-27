---
id: D15
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P08.6]
supersedes: []
superseded_by: D30
---
# D15 — React-адаптеры в 1.0 (Q-REACT)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Да для core UI kit (`@chatom/core/react`); для плагинов — Vue обязательно, React-подпуть объявляется только если реализован.

## Почему

Альтернативы: Только Vue в 1.0.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D15]`.

## Consequences

P02.7, P08.6, P10.5.
