---
id: D19
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P01.4, P07.6, P11.3]
supersedes: [D04]
superseded_by: null
---
# D19 — databases (accepted)

**Actor:** owner 2026-09-26 (brief/01-owner-decisions.md) + author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Поддерживаемые СУБД 1.0: PostgreSQL 17 и 18 — основная (все гарантии конкурентности; CI обе); MySQL 8.4 LTS и 9.7 LTS — поддерживаются с полным CI; SQLite ≥ 3.45 — только dev/test, без гарантий конкурентности (явно в docs). MariaDB — не поддерживается (явное заявление в support matrix).

## Почему

Владелец: «бери свежие». Версии — `artifacts/research-rag/pplx-15-db-versions.md` (PG18 2025-09-25; MySQL LTS 8.4 и 9.7). MariaDB расходится с MySQL в DDL/JSON — отдельная матрица не оправдана.

## Consequences

P01.4 (CI jobs), P07 (шаги по драйверам), P07.6, P11.3, P13 support matrix.
