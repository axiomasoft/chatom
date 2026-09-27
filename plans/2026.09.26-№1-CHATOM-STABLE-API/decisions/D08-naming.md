---
id: D08
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.3, P00.4, P03.3, P03.4, P03.5]
supersedes: []
superseded_by: D23
---
# D08 — Глоссарий-переименования (Q-NAMING)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** `Panel`→`Space` (docs: «chat space»; `SpaceProvider`, `SpaceRegistry`, config `chatom.spaces`, колонка `space`); `Chatable`→`Actor`; `participants`→`members`; `voice`→`voice-message`; config `extensions`→`nodes`; `OperationReceipt`→`IdempotencyReceipt`; `PanelTablesBuilder` удаляется (schema steps). Полный список — P00.3 glossary.

## Почему

Альтернативы: `ChatSpace` вместо `Space`; оставить `Panel` (путает с UI/admin panel, Filament).

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D08]`.

## Consequences

P03 целиком, wire (P10), TS (P03.5), docs.
