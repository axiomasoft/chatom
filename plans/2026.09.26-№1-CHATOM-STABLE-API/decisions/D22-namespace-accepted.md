---
id: D22
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.4, P02.2, P03.1]
supersedes: [D07]
superseded_by: null
---
# D22 — namespace (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

Корень core — `Chatom\` с закрытым списком модулей; пакет `chatom-<x>` владеет `Chatom\<X>\` (PascalCase, напр. `Chatom\VoiceMessage\`); сегменты companions зарезервированы и запрещены в core.

## Почему

Короткие публичные FQCN; однозначность FQCN→пакет обеспечивает ownership-гейт, а не длина namespace.

## Consequences

P01.3, P02.2, P03.1.
