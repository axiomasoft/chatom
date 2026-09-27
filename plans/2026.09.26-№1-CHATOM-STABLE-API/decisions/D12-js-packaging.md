---
id: D12
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P02.7, P08.6]
supersedes: []
superseded_by: D27
---
# D12 — Форма JS-пакетов (Q-JS)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Один npm-пакет на Composer-пакет, колоцирован в `packages/<pkg>/js`, подпути `.`(headless) `./vue` `./react`; pnpm workspace; lockstep-версии с Composer; widget — подпуть `@chatom/core/widget` + prebuilt asset (R-12).

## Почему

Альтернативы: Отдельные npm-пакеты на фреймворк (`@chatom/voice-message-vue`); независимые версии (research pplx-13 не рекомендует форсировать lockstep — осознанное расхождение: узел и его renderer меняются вместе).

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D12]`.

## Consequences

P02.7, P08.6, P10.5, P14.
