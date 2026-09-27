---
id: D24
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P04.2, P04.4]
supersedes: [D09]
superseded_by: null
---
# D24 — models (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Application API возвращает immutable `*View`/`*Result` DTO; Eloquent-модели — `Internal`. Точка расширения моделей — `#[Spi]` абстрактные base-модели для `Space::models()` с контрактом «только документированные колонки/связи».

## Почему

Схема и поведение Eloquent не становятся SemVer-поверхностью; views = единый mapper для wire.

## Consequences

P04.2, P04.4, P08.3–P08.4, P10.
