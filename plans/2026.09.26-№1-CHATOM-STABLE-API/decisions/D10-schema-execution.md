---
id: D10
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P07.2, P07.5]
supersedes: []
superseded_by: D25
---
# D10 — Механизм исполнения schema steps (Q-SCHEMA)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Laravel `migrations` — единственный журнал; детерминированные тонкие миграции на (space×component×step); `chatom:schema:sync|status|doctor|repair` (R-05).

## Почему

Альтернативы: Собственный installer + таблица `chatom_schema_versions` (checksum, plugin id) — вторая «истина», риск рассинхрона.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D10]`.

## Consequences

P07.2, P07.5, P08.1 (schema components), P14.2.
