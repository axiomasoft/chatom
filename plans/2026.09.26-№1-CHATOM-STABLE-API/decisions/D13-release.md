---
id: D13
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P14.3]
supersedes: []
superseded_by: D28
---
# D13 — Дистрибуция (Q-RELEASE)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Монорепо — источник истины; read-only split repos `axiomasoft/chatom-*` через `danharrin/monorepo-split-github-action`; lockstep версии; npm publish из CI с provenance (R-11).

## Почему

Альтернативы: Packagist из монорепо без split; независимые версии пакетов.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D13]`.

## Consequences

P14.3, P14.5.
