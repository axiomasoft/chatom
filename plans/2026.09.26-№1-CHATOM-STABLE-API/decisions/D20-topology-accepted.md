---
id: D20
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P02.3, P02.4, P08.5]
supersedes: [D05]
superseded_by: null
---
# D20 — topology (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Пакеты 1.0: core (включая generic outbox + relay contract, realtime/push/search/storage контракты и null-драйверы), `chatom-attachments` (плагин; core не знает об attachments), `chatom-voice-message`, `chatom-poll`, `chatom-forum`, `chatom-webhooks`, `chatom-broadcasting`, `chatom-presence`, `chatom-search`, `chatom-testkit`, `chatom-full` (metapackage: core+attachments+webhooks+broadcasting+presence). `delivery` и `push` удаляются.

## Почему

Outbox — механизм надёжности core (одна транзакция с доменной записью), не функция доставки; разделение webhooks/broadcasting — разные гарантии (at-least-once vs best effort).

## Consequences

P02.3, P02.4, P06.5, P07.4, P08.3–P08.5.
