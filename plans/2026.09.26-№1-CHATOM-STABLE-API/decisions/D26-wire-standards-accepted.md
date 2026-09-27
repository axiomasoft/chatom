---
id: D26
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P10.1, P10.2, P10.3]
supersedes: [D11]
superseded_by: null
---
# D26 — wire-standards (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

События — CloudEvents 1.0 structured JSON + extension-атрибуты `chatom*`; вебхуки — Standard Webhooks v1 (тело = envelope); ошибки REST — RFC 9457 problem+json с `code`.

## Почему

Стандартная семантика, reference-верификаторы, интероперабельность (R-07, R-08).

## Consequences

P10, P09.2, клиенты.
