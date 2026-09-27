---
id: D04
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P01.4, P07.6, P11.3]
supersedes: []
superseded_by: D19
---
# D04 — Поддерживаемые СУБД (Q-DB)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** PostgreSQL 16/17 — основная (все гарантии конкурентности); MySQL 8.4 LTS — поддерживается с полным CI; SQLite — только dev/test, без гарантий конкурентности (явно в docs).

## Почему

Альтернативы: Только PostgreSQL + SQLite (дешевле; снять заявление docs о MySQL); + MariaDB 11 (дороже).

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D04]`.

## Consequences

P01.4 (CI jobs), P07 (шаги схемы по драйверам), P11 (планы запросов), P13.
