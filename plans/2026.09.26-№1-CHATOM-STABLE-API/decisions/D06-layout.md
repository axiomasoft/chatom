---
id: D06
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P03.1, P03.2, P04.1]
supersedes: []
superseded_by: D21
---
# D06 — Организация кода внутри пакета (Q-LAYOUT)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Feature modules (`Chatom\Messages\…`) с публичным верхом модуля (Contracts/Data/Enums/Events/Exceptions) и `Internal\` под ним; ADR-0003 pilot становится нормой, bridge-классы удаляются.

## Почему

Альтернативы: Слойная (`Models/`, `Services/`…) + общий `Chatom\Internal\` (аудит) — проще перенос, хуже локальность и классификация.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D06]`.

## Consequences

P03.1–P03.2, P04 (классификация по `\Internal\`), P12 (Roave baseline regex).
