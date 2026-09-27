---
id: D05
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P02.3, P02.4, P08.5]
supersedes: []
superseded_by: D20
---
# D05 — Состав пакетов (Q-TOPOLOGY)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Outbox (generic durable events + relay contract) — в core; `delivery` → `webhooks` + `broadcasting`; `push` удалить до реального драйвера (контракт PushDriver остаётся в core); `attachments` — плагин, core не знает об attachments; + `testkit`, `full` (см. `research/02-target-architecture.md` §2).

## Почему

Альтернативы: Аудит: отдельный `chatom-outbox` пакет и `delivery` как мета-пакет — делает надёжность событий опциональной, хотя receipts ссылаются на delivery intent.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D05]`.

## Consequences

P02.3, P02.4, P06.5, P07.4, P08.3–P08.5.
