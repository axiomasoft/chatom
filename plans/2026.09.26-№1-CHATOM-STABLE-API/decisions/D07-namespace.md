---
id: D07
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P02.2, P03.1]
supersedes: []
superseded_by: D22
---
# D07 — Корень namespace core (Q-NAMESPACE)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** `Chatom\` + закрытый список модулей; companion `X` владеет `Chatom\X\`; сегменты companions зарезервированы и запрещены в core (ownership gate).

## Почему

Альтернативы: `Chatom\Core\` для core — однозначнее, но длиннее для всех публичных типов.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D07]`.

## Consequences

P02.2, P03.1, P01.3 (ownership gate).
