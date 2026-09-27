---
id: D27
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P02.7, P08.6]
supersedes: [D12]
superseded_by: null
---
# D27 — js-packaging (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

JS колоцирован: `packages/<pkg>/js`, один npm-пакет на Composer-пакет (`@axiomasoft/chatom[-<pkg>]`, D17) с подпутями `.` (headless), `./vue`, `./react` (если реализован), CSS-подпути; core дополнительно `./widget` + prebuilt asset; pnpm workspace, один lockfile; ESM-only; peers с диапазонами; publint + attw обязательны.

## Почему

Независимость пакетов (бриф №2), R-12.

## Consequences

P02.7, P08.6, P10.5, P14.
