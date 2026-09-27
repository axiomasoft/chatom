---
id: D30
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P08.6]
supersedes: [D15]
superseded_by: null
---
# D30 — react-scope (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

React-адаптер обязателен для core UI kit (`@axiomasoft/chatom/react`); для плагинов Vue обязателен, React-подпуть объявляется только при реализации.

## Почему

Честная поверхность exports; нет пустых подпутей.

## Consequences

P02.7, P08.6, P10.5.
