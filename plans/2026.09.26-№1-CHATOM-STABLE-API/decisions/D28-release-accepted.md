---
id: D28
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P14.3]
supersedes: [D13]
superseded_by: null
---
# D28 — release (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Монорепо — источник истины; read-only split repos `axiomasoft/chatom-*` через `danharrin/monorepo-split-github-action`; lockstep-версии всех Composer и npm пакетов; npm publish из CI с provenance; первый релиз `1.0.0-rc.1`.

## Почему

Узел плагина и его renderer меняются вместе; одна версия = одна матрица совместимости (осознанное расхождение с pplx-13).

## Consequences

P14.3, P14.5.
