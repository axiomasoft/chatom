---
id: D35
date: 2026-09-27
status: accepted
item: P00.4
items: [P00.4, P00.5, P03.4, P03.5, P04.2, P05.2, P06.1, P07.2]
supersedes: []
superseded_by: null
---
# D35 — glossary v1 names (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (`brief/01-owner-decisions.md`).
**Evidence:** RAG:— `root/glossary.md` (`chatom-glossary-v1`), `findings/P00/surface-catalog.md`,
`findings/00-audit-verification.md` G-05; D23, D31.

## Решение

Принять `root/glossary.md` и его машиночитаемый блок `chatom-glossary-v1` как норму имён 1.0.
Новые предложения P00.3 приняты одним решением, в частности:

- `DefaultChatPanel` → `DefaultSpaceProvider`;
- `ExtensionPayload` → `MessageNodePayload`;
- `AttachExtensions` → `PersistExtensionNodeState`;
- `DeliveryAttempt` → `WebhookDeliveryAttempt`;
- `ChatomDocument` → `MessageDocument`;
- канонические имена остальных 49 терминов и их поверхностей без отдельной замены уже
  принятых D23/D31.

`PanelTablesBuilder` не переименовывается: он удаляется по D23, а его ответственность
перепроектируется как `SchemaComponent` + `SchemaStep`. Это removal/redesign, а не правило
механической замены.

## Почему

Каталог P00.2 и скан P00.3 подтвердили конкурирующие имена в PHP, config, wire, TS и docs.
Один нормативный блок даёт P03 детерминированный вход для rename-map и terminology gate.

## Consequences

P00.5 переносит `renames` в `rename-map-glossary.csv`, а `removals` — в карту архитектурных
переносов. P03 применяет имена и гейт запрещённых синонимов; P04–P07 используют те же
имена в API/SPI, config, pipeline и schema.
