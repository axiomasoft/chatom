---
id: D16
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P02.1, P03.3, P07.3, P14.4]
supersedes: [D01]
superseded_by: null
---
# D16 — compat (accepted)

**Actor:** owner 2026-09-26 (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Совместимость с `v0.5.0` не сохраняется: без алиасов, `replace`/`abandoned`, upgrade-пути и migration guide. Версионирование свободно; целевой первый публичный релиз экосистемы — `1.0.0-rc.1` (lockstep, D28). Тег `v0.5.0` остаётся историческим; его удаление не требуется и не выполняется.

## Почему

Владелец: «Пакет нигде не публиковался, можешь делать что угодно с версиями». Подтверждено `artifacts/research-rag/http-01-registry-probes.md`.

## Consequences

P02, P03, P07.3 (сквош), P14.4 (release notes без migration guide).
