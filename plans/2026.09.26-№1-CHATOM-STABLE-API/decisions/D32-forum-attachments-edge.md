---
id: D32
date: 2026-09-26
status: proposed
item: P08.4
items: [P02.2, P08.4]
supersedes: []
superseded_by: null
---
# D32 — Ребро зависимости forum → attachments (Q-P02-01)

**Actor:** plan-design/frontier/xhigh (claude-opus-5-5), дизайн P02.
**Evidence:** RAG:— `packages/forum/src/Models/Panel/ForumAttachment.php` (`extends Chatom\Models\Attachments\Attachment`),
`packages/forum/src/Panels/ForumPanelProvider.php:60,68,73` (таблица/модель/фича attachments у forum-панели),
`packages/forum/composer.json` (require только core); `artifacts/P02-design/facts/cross-package-edges.tsv`;
`research/02-target-architecture.md` §2 (правило рёбер: `companion → core`, `voice-message → attachments`).

## Решение

**Предложение (default, если P08.4 не решит иначе):** узаконить ребро `forum → attachments` на тех же условиях, что
`voice-message → attachments` (только `#[Spi]` attachments), и дописать его в правило рёбер `root/architecture.md`.
**Промежуточно (P02, D-P02-09 досье `research/P02-design.md`):** существующая скрытая зависимость объявляется явно —
`axiomasoft/chatom-forum` требует `axiomasoft/chatom-attachments: self.version`; forum-панель не меняется.

## Почему

Forum-панель уже включает вложения (отдельная таблица `forum_attachments`, собственная модель-наследник) — это
продуктовое поведение, а не случайность. Скрыть ребро нельзя: после P02.2 per-package тесты forum без attachments не
загружаются. Альтернатива «forum не зависит от attachments, модель вложений панели предоставляет плагин attachments
для любой панели» требует SPI моделей панели (D24, P08) — это решение P08.4, а не механической фазы P02.

## Отклонённые варианты

- Оставить ребро необъявленным до P08 — ломает изоляцию пакетов (P01.2) и ownership-гейт.
- Удалить вложения из forum-панели в P02 — изменение продукта вне скоупа P02.
