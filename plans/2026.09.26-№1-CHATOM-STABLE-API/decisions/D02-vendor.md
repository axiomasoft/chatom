---
id: D02
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P02.1, P14.5]
supersedes: []
superseded_by: D17
---
# D02 — Composer vendor и npm scope (Q-VENDOR)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Composer `axiomasoft/chatom` (core) и `axiomasoft/chatom-<pkg>` (совпадает с GitHub org); npm scope `@chatom`. Регистрация Packagist vendor и npm org — owner-only действие (не default-ится; блокирует только P14.5).

## Почему

Альтернативы: `axioma-studio/*` (текущий, не совпадает с GitHub org); npm `@axiomasoft/chatom-*` (длиннее, но scope гарантированно наш после регистрации org).

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D02]`.

## Consequences

P02.1 (все manifests), P13 (docs), P14 (публикация).
