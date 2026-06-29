---
type: index
project: ChatomIo OSS
tags: [chatomio, opensource, adr, index]
created: 2026-06-22
updated: 2026-06-22
---

# ADR — ChatomIo OSS

> [!info] Связанные документы
> ← [[_index]] | ← [[Architecture_Chatom]] | вопросы → [[Открытые вопросы (Chatom)]]

Реестр архитектурных решений ядра `chatom/core`. 1 файл = 1 решение.

| ADR | Контекст | Решение | Статус |
|:---|:---|:---|:---|
| [[ADR-001 Chatable Interface + Trait]] | Пакет не владеет моделью пользователя — её приносит потребитель (Laravel/On-Premise/headless) | Интерфейс `Chatable` + опциональный трейт `InteractsWithChatom` + `UserResolver` для headless | accepted |
| [[ADR-002 Laravel 11+ Only]] | Поддерживать ли Laravel 10 в матрице (L10 EOL, Reverb first-party с 11) | PHP `^8.2`, `laravel/framework ^11\|^12`; L10 не поддерживается | accepted |
| [[ADR-003 Cursor-Only Pagination]] | История сообщений и каналы — realtime-ленты, offset даёт сдвиг страниц | Только `CursorPaginator`, offset/page не принимаются нигде | accepted |
| [[ADR-004 Manager + Pipeline]] | Расширяемость без форка: замена транспорта/хранилища, вставка логики в путь сообщения | `ChatManager` (драйверы из config) + Laravel Pipeline (send), отмена через `MessageRejectedException` | accepted |
| [[ADR-005 Channel Types as Config Entities]] | Жёстко закодированные типы каналов не обслуживают вертикали (CRM-чат, support) | Тип = строковый ключ + `ChannelTypeDefinition` в `ChannelTypeRegistry` (config), не enum | accepted |
