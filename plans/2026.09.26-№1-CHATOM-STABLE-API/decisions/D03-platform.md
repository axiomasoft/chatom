---
id: D03
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P01.4, P12.2]
supersedes: []
superseded_by: D18
---
# D03 — Матрица поддержки 1.0 (Q-PLATFORM)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** PHP `^8.4` (CI 8.4, 8.5); Laravel `^12.0|^13.0`; Testbench `^10|^11`; Pest 5. Laravel 11 EOL (security до 2026-03-12), PHP 8.3 security-only; Pest 5 и Roave BC требуют PHP 8.4 (R-01, R-02).

## Почему

Альтернативы: PHP `^8.3` + CI 8.3 (шире аудитория, но dev-инструменты всё равно на 8.4, нельзя использовать property hooks/asymmetric visibility).

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D03]`.

## Consequences

P01.4 (CI), P05/P04 (PHP 8.4 features), P12 (Rector php84 set), P13 support matrix.
