---
id: D09
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P04.2, P04.4]
supersedes: []
superseded_by: D24
---
# D09 — Возвращает ли Application API Eloquent-модели? (Q-MODELS)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Нет: `*View`/`*Result` immutable DTO; Eloquent — internal; `#[Spi]` base-модели для override через `Space::models()` с контрактом «только документированные колонки/связи».

## Почему

Альтернативы: Возвращать модели — привычно для Laravel, но делает схему и Eloquent-поведение частью публичного API.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D09]`.

## Consequences

P04.2, P04.4, P08.3–P08.4, P10 (views = wire mapper).
