---
id: D11
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P10.1, P10.2, P10.3]
supersedes: []
superseded_by: D26
---
# D11 — Стандарты wire (Q-WIRE)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Events: CloudEvents 1.0 structured JSON + `chatom*` extensions (R-08). Webhooks: Standard Webhooks v1 (R-07). Errors: RFC 9457 problem+json с `code`.

## Почему

Альтернативы: Оставить собственные форматы — дешевле сейчас, хуже интероперабельность и нет reference-верификаторов.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D11]`.

## Consequences

P10 целиком, P09.2 (ротация подписи), TS-клиенты.
