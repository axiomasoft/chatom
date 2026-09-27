---
id: D23
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.3, P00.4, P03.3, P03.4, P03.5]
supersedes: [D08]
superseded_by: null
---
# D23 — naming (accepted)

**Actor:** owner 2026-09-26 (brief/01-owner-decisions.md) + author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (brief/01-owner-decisions.md)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md`, `artifacts/research-rag/`

## Решение

`Panel` → `Space` (`Space`, `SpaceProvider`, `SpaceRegistry`, `SpaceDefinition`, config `chatom.spaces`, колонка/wire `space`, команды `chatom:space:*`). Также: `Chatable` → `Actor`; `participants` → `members`; `voice` → `voice-message`; config `extensions` → `nodes`; `OperationReceipt` → `IdempotencyReceipt`; `PanelTablesBuilder` удаляется (schema steps). Полный список — glossary P00.3.

## Почему

`Space` выбран владельцем; остальные — устранение синонимов (glossary).

## Consequences

P03 целиком, P07, P10, TS.
