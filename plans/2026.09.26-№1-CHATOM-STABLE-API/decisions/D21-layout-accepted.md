---
id: D21
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P03.1, P03.2, P04.1]
supersedes: [D06]
superseded_by: null
---
# D21 — layout (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Feature modules во всех пакетах: `Chatom\<Module>\` с публичными `Contracts/`, `Data/`, `Enums/`, `Events/`, `Exceptions/` на верхнем уровне модуля и реализацией в `Chatom\<Module>\Internal\…`. Bridge-классы Reactions pilot удаляются.

## Почему

Локальность изменений, явная граница public/internal по пути (гейт P04, Roave baseline `\Internal\`).

## Consequences

P03.1–P03.2, P04.1, P12.5.
