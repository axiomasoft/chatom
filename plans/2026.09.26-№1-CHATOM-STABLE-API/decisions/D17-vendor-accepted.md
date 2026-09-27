---
id: D17
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P02.1, P02.7, P14.5]
supersedes: [D02]
superseded_by: null
---
# D17 — vendor (accepted)

**Actor:** owner 2026-09-26 (brief/01-owner-decisions.md) + author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Composer vendor `axiomasoft`: core `axiomasoft/chatom`, companions `axiomasoft/chatom-<pkg>`, metapackage `axiomasoft/chatom-full`, testkit `axiomasoft/chatom-testkit`, монорепо `axiomasoft/chatom-monorepo`. npm — зеркально под org `@axiomasoft`: `@axiomasoft/chatom`, `@axiomasoft/chatom-<pkg>` (1:1 с Composer-именами, один владелец обоих реестров; `@chatom` отклонён — чужой незарегистрированный scope). Регистрация Packagist vendor и npm org `axiomasoft` — owner-only действие до P14.5.

## Почему

Vendor назначен владельцем; npm-scope выбран автором: единое имя организации во всех реестрах и GitHub (`axiomasoft`) упрощает ownership-гейт и исключает захват scope.

## Consequences

P02.1, P02.7 (имена npm), P10.5, P13, P14.
