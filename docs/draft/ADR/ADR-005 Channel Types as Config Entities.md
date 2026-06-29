---
type: adr
project: ChatomIo OSS
status: accepted
created: 2026-06-12
updated: 2026-06-12
---

# ADR-005: Channel Types — конфигурируемые сущности, не enum

## Контекст

Текущая схема жёстко кодирует типы каналов (`direct/group/public/announcement`). У getstream.io тип канала — первоклассная конфигурируемая сущность (messaging, livestream, team, commerce + custom): несёт feature-флаги, permission-политики и automod-настройки. Это главный механизм, которым один и тот же API обслуживает разные вертикали (CRM-чат, support, маркетплейс) — ровно наш кейс с [[FlexCRM]] и вертикальными шаблонами.

## Решение

Тип канала — **строковый ключ + `ChannelTypeDefinition`**, регистрируемый в `ChannelTypeRegistry` (из `config('chatom.channel_types')` или рантайм `register()`). Definition содержит:

- **feature-флаги:** `typing_events`, `read_events`, `reactions`, `threads`, `attachments`, `slow_mode_seconds`
- **permission-grants:** карта `MemberRole` → действия (`send_message`, `delete_any_message`, `add_members`, `pin_message`, ...)
- **хуки модерации:** список дополнительных pipes для каналов этого типа

Предустановки в ядре: `messaging` (1-to-1/группы), `team` (рабочие пространства, history для новых участников), `support` (клиент+агенты, read-only после закрытия). Кастомные типы — без кода, через config.

Enum остаётся только для `MemberRole` (owner/moderator/member/guest) — роли стабильны, а grants per-type конфигурируемы.

## Альтернативы

1. **PHP enum `ChannelType`.** Отклонено: новый тип = форк пакета; невозможны custom-вертикали потребителей.
2. **Таблица `channel_types` в БД.** Отклонено для ядра: config проще, версионируется в git, не требует UI администрирования. Коммерческий Cloud может добавить DB-backed registry поверх того же `ChannelTypeRegistry` (контракт это позволяет).

## Последствия

- (+) Вертикальные шаблоны (FlexCRM-чат сделки, телемедицина, EdTech) = пресет конфига, не код
- (+) Permission-проверки единообразны: `ChannelPolicy` спрашивает definition, а не switch по типу
- (−) `channels.type` в БД — строка без FK → валидация на уровне `ChannelTypeRegistry` при создании канала
- (→) Схема БД (Startup [[Database Schema]]): `channels.type VARCHAR` + JSONB `settings` для overrides на конкретном канале
