---
type: open-questions
tags: [chatomio, opensource, open-questions]
parent: "[[Chatom]]"
created: 2026-06-12
updated: 2026-06-12
---

# ChatomIo OSS — Открытые вопросы

> [!info] Связанные документы
> ← [[_index]] | Решения фиксируются в `ADR/`

---

## Открыто

| # | Вопрос | Влияние | Блокирует |
|:---|:---|:---|:---|
| OQ-OSS-1 | **Vendor-namespace на Packagist:** `chatom/core` требует владения vendor `chatomio`; альтернатива `academici/chatom` | Имя в composer.json, README, все примеры кода | v0.1 (создание репо) |
| OQ-OSS-2 | **Threads и Polls — ядро или add-on?** Флаг `threads` в `ChannelTypeDefinition` зарезервирован; схема не спроектирована | Схема messages (parent_id уже заложен в Startup-схеме), API | v2 / не блокирует v1.0 |
| OQ-OSS-3 | **Минимальный Reverb-драйвер как fallback для corex/messenger:** нужен ли отдельный референс-setup (docker compose с Reverb) в составе ядра или достаточно документации? | DX потребителей CoreX; см. [[ADR-007 Messenger via ChatomIo]] (fallback-контракт) | v0.3 |
| OQ-OSS-4 | **`chatom/dashboard` (Filament):** отдельный пакет — когда стартовать и в OSS ли он? | Roadmap экосистемы | не блокирует v1.0 |

---

## Решено (→ ADR)

| Вопрос | Решение | ADR |
|:---|:---|:---|
| Trait `Messagable` vs `UserResolver` | Интерфейс `Chatable` + опциональный трейт `InteractsWithChatom` + резолвер для headless | [[ADR-001 Chatable Interface + Trait]] |
| Laravel 10 или 11+ | Только Laravel 11+ (PHP 8.2+) | [[ADR-002 Laravel 11+ Only]] |
| Cursor pagination из коробки? | Только cursor, offset не поддерживается | [[ADR-003 Cursor-Only Pagination]] |
| Механизм расширяемости | ChatManager (драйверы) + Pipeline (отправка) | [[ADR-004 Manager + Pipeline]] |
| Типы каналов | Конфигурируемые сущности, не enum | [[ADR-005 Channel Types as Config Entities]] |
| Лицензия ядра | **MIT** (консистентность с CoreX-экосистемой; конфликт «Apache 2.0» в бизнес-концепции Startup исправлен) | зафиксировано в [[Architecture_Chatom]] §1 |
