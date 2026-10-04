---
id: D04
date: 2026-10-01
status: accepted
item: P08.4
items: [P08.4]
supersedes: []
superseded_by: null
---
# D04 — Ребро forum → attachments узаконено (закрывает `PLAN2.D32`)

**Actor:** author-choice (claude-opus-5-5/high, plan-design P08); `PLAN2.D32` (proposed) делегировал решение в P08.4 — принято при дизайне,
чтобы исполнителю P08.4 не оставалось развилок.
**Evidence:** RAG:— `packages/forum/src/Internal/Models/ForumAttachment.php` (`final class ForumAttachment extends Chatom\Attachments\Models\Attachment`,
`HasChatomSpace`), `packages/forum/src/ForumSpaceProvider.php:61` (модель вложений forum-space), `packages/forum/composer.json`
(`axiomasoft/chatom-attachments: self.version` уже в require), forum не импортирует `Chatom\Attachments\…\Internal` (facts `package-sizes.txt`,
`grep -rln "Chatom\\Attachments" packages/forum/src` → 1 файл).

## Solution

`chatom.forum` манифестом объявляет `requires: ['chatom.attachments']`; Composer-ребро `forum → attachments` сохраняется;
forum использует только `#[Spi]`/`#[Api]` типы attachments (`Models\Attachment`). Правило рёбер `docs/architecture/`
(`companion → core`, `voice-message → attachments`, **`forum → attachments`**) дописывается в P08.4.

## Why

Все модели forum-space — space-конкретные наследники (`ForumChannel`, `ForumMember`, …); вложения — тот же паттерн и
продуктовое поведение forum. Опциональное ребро потребовало бы условных моделей space и подавления shadow-dependency в
`composer-dependency-analyser` — сложность без выгоды для 1.0.

## Consequences

`PLAN2.D32` считается решённым этим D# (PLAN2 неизменяем после архивации; ссылка односторонняя). P08.4 Files: `docs/architecture/core-boundary.md`
(правило рёбер), манифест `ForumPlugin`.
