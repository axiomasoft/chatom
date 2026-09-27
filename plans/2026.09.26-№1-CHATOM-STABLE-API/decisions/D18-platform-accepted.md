---
id: D18
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P01.4, P04.2, P12.2]
supersedes: [D03]
superseded_by: null
---
# D18 — platform (accepted)

**Actor:** owner 2026-09-26 (brief/01-owner-decisions.md) + author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

PHP `^8.4` (CI: 8.4, 8.5). Laravel `^12.0|^13.0` (L11 EOL). Testbench `^10.0|^11.0`, Pest `^5`, PHPStan 2 + Larastan актуальные. Используются возможности PHP 8.4 (property hooks, asymmetric visibility, `new` без скобок) там, где они улучшают публичный API.

## Почему

Минимум PHP 8.4 — решение владельца; Laravel-диапазон — по R-01 (L12 security до 2027-02-24, L13 до 2028-03-17).

## Consequences

P01.4 (CI), P04 (DTO), P12.2 (Rector php84).
