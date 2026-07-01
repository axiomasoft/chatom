---
type: roadmap
tags: [chatomio, opensource, roadmap, mvp]
created: 2026-06-12
updated: 2026-06-12
---

# ChatomIo OSS — Дорожная карта

> [!info] Связанные документы
> ← [[_index]] | ← [[Architecture_Chatom]] | ← [[Package Analysis]]

---

## v0.1 — Scaffold (текущий этап)

**Цель:** заложить структуру репозитория, контракты и базовые тесты. Никакого рабочего кода.

- [ ] Создать репозиторий `academici/chatom` (или `chatom/core` — OQ vendor-namespace, см. [[Открытые вопросы (Chatom)]])
- [ ] Инициализация composer-пакета: `autoload`, `extra.laravel.providers`, лицензия MIT
- [ ] Определить все контракты по [[Contracts]] (`Chatable`, драйверы, `PresenceStore`, `MessagePipe`, репозитории)
- [ ] DTO в `src/Data/` (SendMessageData, CreateChannelData, QueryChannelsData, ...)
- [ ] Enums (`MessageType`, `MessageStatus`, `MemberRole`, `AttachmentType`, `DeleteScope`, `WebhookEvent`)
- [ ] Определить все события (Events) по [[Package Structure]] §6
- [ ] `ChannelTypeRegistry` + `ChannelTypeDefinition` + пресеты messaging/team/support ([[ADR-005 Channel Types as Config Entities]])
- [ ] Базовые миграции (channels, channel_members, messages, message_reads, reactions, attachments, pins, webhook_*)
- [ ] Null-драйверы всех типов + `ArrayPresenceStore`
- [ ] Конфигурационный файл `chatom.php` по [[Package Structure]] §9
- [ ] `chatomio:install` command
- [ ] CI: GitHub Actions (matrix PHP 8.2/8.3 × Laravel 11/12, [[ADR-002 Laravel 11+ Only]])

---

## v0.2 — Core Services

**Цель:** рабочая реализация без real-time.

- [ ] `ChannelService` (полные сигнатуры — [[Package Structure]] §2.1): create, direct, query, члены, mute, archive
- [ ] `MessageService::send()` через Pipeline ([[ADR-004 Manager + Pipeline]]): 10 pipes ядра
- [ ] `MessageService`: edit, delete (DeleteScope), history (cursor-only, [[ADR-003 Cursor-Only Pagination]])
- [ ] `ReadReceiptService`: markRead, unreadCount, totalUnread, readBy
- [ ] `ChatManager` + резолв драйверов из config + `extend()`
- [ ] Permission-grants через `ChannelTypeDefinition::allows()` + `ChannelPolicy`
- [ ] `WebhookDispatcher`: at-least-once, exponential backoff, dead letter, HMAC-подпись
- [ ] REST API routes (`/api/v1/chatomio/*`) + FormRequests + Resources
- [ ] Feature тесты на все сервисы (Null-драйверы)

---

## v0.3 — Real-time

**Цель:** подключить real-time через контракт `BroadcastDriver`.

- [ ] `RedisBroadcastDriver` — pub/sub
- [ ] `LaravelEchoBroadcastDriver` — Reverb / Pusher / Soketi
- [ ] `RedisPresenceStore` + `CachePresenceStore`
- [ ] `TypingService` (TTL 5s через PresenceStore)
- [ ] `PresenceService`: heartbeat (TTL 30s), onlineInChannel (watchers)
- [ ] Документация: как подключить Reverb / Soketi

---

## v0.4 — Attachments & Storage

**Цель:** поддержка вложений через `StorageDriverInterface`.

- [ ] `FlysystemStorageDriver` (любой Laravel-диск: S3/MinIO/local)
- [ ] Модель `Attachment` с типами: image, document, voice, video
- [ ] Pipe `ValidateAttachments` (лимиты из config)
- [ ] Генерация thumbnail для изображений (через `intervention/image`)
- [ ] Resumable upload (chunked via TUS protocol или кастомный чанкинг)

---

## v0.5 — Reactions, Pins, Mentions

**Цель:** богатые сообщения (Stream-parity, см. [[Package Analysis]] §2).

- [ ] `ReactionService`: add, remove, summary (агрегация + «me»)
- [ ] `Pin` + `MessageService::pin/unpin/pinned`
- [ ] Pipe `ParseMentions` → mentions[] + событие для нотификаций
- [ ] Quoted reply (`reply_to_id`) в API-ресурсах
- [ ] `DatabaseSearchDriver` (LIKE/pg_trgm)

---

## v1.0 — Stable Release

**Цель:** стабильный публичный релиз.

- [ ] Полное покрытие тестами (> 80% coverage)
- [ ] Arch-тесты Pest на границы слоёв ([[Package Structure]] §10)
- [ ] Документация (README, ARCHITECTURE.md, CONTRIBUTING.md, CHANGELOG)
- [ ] VitePress-сайт с API Reference
- [ ] Примеры интеграции (example-app с Reverb + Vue 3)
- [ ] Публикация на Packagist
- [ ] GitHub Release с семантической версией
