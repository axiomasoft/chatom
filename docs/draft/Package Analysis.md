---
type: research
tags: [chatomio, php-packages, alternatives, references, musonza, chat]
created: 2026-06-12
updated: 2026-06-12
---

# ChatomIo OSS — Анализ PHP-пакетов

> [!info] Связанные документы
> ← [[_index]] | ← [[Architecture_Chatom]] | → [[Roadmap]]

Анализ существующих открытых PHP/Laravel-пакетов для реализации чат-функционала. Цель — выбрать референсы, избежать велосипедов и понять, что должно быть в `chatom/core`.

---

## 1. Обзор пакетов

### 1.1 musonza/chat

**Репозиторий:** https://github.com/musonza/chat  
**Stars:** ~1 000  
**Последнее обновление:** активный  
**Laravel совместимость:** 9–11  

| Параметр | Оценка |
|:---|:---|
| **Что делает** | Базовые каналы (Conversations), сообщения, участники, прочтения, уведомления |
| **Архитектура** | Trait-based (`Messagable`), Fluent API (`Chat::createConversation(...)`) |
| **Real-time** | ❌ нет — только хранилище, broadcast нужно добавлять самостоятельно |
| **Attachments** | ❌ нет встроенной модели |
| **Typing / Presence** | ❌ нет |
| **Webhooks** | ❌ нет |
| **Тесты** | ✅ есть |
| **Документация** | 🟡 базовая README |

**Что взять как референс:**
- Fluent API (`Chat::send($message)->from($sender)->to($conversation)->dispatch()`) — лаконичный DX
- Trait `Messagable` для привязки модели пользователя без изменения схемы
- Концепция `Conversation` → переименовываем в `Channel` для ясности
- Структура миграций (conversations, participants, messages, message_notifications)

**Почему недостаточно для ChatomIo:**
- Нет real-time транспорта и контрактов для него
- Нет typing indicators и presence
- Нет webhooks
- Нет RBAC на уровне канала
- Нет поддержки вложений
- Не рассчитан на высокую нагрузку (нет партиционирования, cursor-pagination)

---

### 1.2 fico7489/laravel-pivot (вспомогательный)

**Репозиторий:** https://github.com/fico7489/laravel-pivot  
**Назначение:** события на pivot-таблицах (channel_members)  
**Вывод:** Может упростить реализацию событий `UserJoinedChannel` / `UserLeftChannel` через pivot.

---

### 1.3 laravel/reverb

**Репозиторий:** https://github.com/laravel/reverb  
**Тип:** Официальный WebSocket-сервер для Laravel  
**Stars:** 2 500+  

| Параметр | Оценка |
|:---|:---|
| **Что делает** | WebSocket сервер, совместимый с Pusher Channels API |
| **Интеграция** | Native Laravel Broadcasting |
| **Масштабирование** | Горизонтальное через Redis pub/sub |
| **Производительность** | До ~10 000 соединений на одном сервере |

**Вывод:** `LaravelEchoBroadcastDriver` в `chatom/core` оборачивает именно этот транспорт. Reverb — рекомендуемый драйвер для self-hosted установок.

---

### 1.4 beyondcode/laravel-websockets (устарел)

**Репозиторий:** https://github.com/beyondcode/laravel-websockets  
**Статус:** ⚠️ deprecated в пользу laravel/reverb  
**Вывод:** Не использовать. Упомянуть в документации как legacy-альтернативу.

---

### 1.5 soketi/soketi

**Репозиторий:** https://github.com/soketi/soketi  
**Тип:** Node.js WebSocket сервер (Pusher-совместимый)  

| Параметр | Оценка |
|:---|:---|
| **Производительность** | Высокая, ~100k+ соединений |
| **Совместимость** | Pusher Channels API |
| **Self-hosted** | ✅ |

**Вывод:** Альтернатива Reverb для On-Premise инсталляций. `chatom/core` совместим через тот же `LaravelEchoBroadcastDriver` — никаких изменений в PHP-коде.

---

### 1.6 spatie/laravel-model-states

**Репозиторий:** https://github.com/spatie/laravel-model-states  
**Stars:** 1 700+  

**Вывод:** Использовать для машины состояний сообщения (`sending → sent → delivered → read`). Spatie-подход хорошо известен в Laravel-сообществе, не изобретаем велосипед.

---

### 1.7 spatie/laravel-event-sourcing (опционально)

**Репозиторий:** https://github.com/spatie/laravel-event-sourcing  
**Stars:** 2 600+  

**Вывод:** Полезен для audit log административных действий (F-SEC из BRD). В OSS Core — только как опциональная зависимость через контракт `AuditLogDriverInterface`. Не включать как обязательную зависимость.

---

### 1.8 Queueable / Job-based Webhooks

Для WebhookDispatcher достаточно стандартного `Dispatchable` + `Queue`. Референс реализации — [spatie/laravel-webhook-server](https://github.com/spatie/laravel-webhook-server):
- Retry-логика с exponential backoff
- Signature-верификация (HMAC-SHA256)
- Dead Letter Queue через `failed_jobs`

**Вывод:** Взять как референс, но не как зависимость — реализуем свою минимальную версию внутри `chatom/core` чтобы не тянуть лишних зависимостей.

---

## 2. GetStream.io — функциональный паритет

ChatomIo вдохновлён getstream.io. Карта фич Stream Chat → где они живут у нас:

| Фича Stream | Описание | Решение ChatomIo | Версия |
|:---|:---|:---|:---|
| Channel Types | Конфигурируемые типы каналов с feature-флагами и automod per type | **OSS Core**: `ChannelTypeRegistry` ([[ADR-005 Channel Types as Config Entities]]) | v0.2 |
| Permission policies | Grants по ролям per channel type, оценка по приоритету | **OSS Core**: grants в `ChannelTypeDefinition` + `ChannelPolicy` | v0.2 |
| Роли | Глобальные (admin/user/guest) + канальные (channel_moderator/member) | **OSS Core**: `MemberRole` (owner/moderator/member/guest); глобальные — на стороне приложения | v0.2 |
| extraData (custom fields) | Произвольные поля на users/channels/messages | **OSS Core**: JSONB `extra_data` + трейт `HasExtraData` | v0.2 |
| Query channels с фильтрами | `{"type":"messaging","members":{"$in":[...]}}` | **OSS Core**: упрощённый `QueryChannelsData` (type/archived); полный фильтр-синтаксис — Cloud API | v0.2 / Cloud |
| Watchers vs Members | Подключённые ≠ участники | **OSS Core**: members в БД, watchers = presence в канале (`onlineInChannel`) | v0.3 |
| Reactions | Эмодзи-реакции с агрегацией | **OSS Core**: `ReactionService` | v0.5 |
| Pinned messages | Закреплённые | **OSS Core**: `Pin` + `MessageService::pin()` | v0.5 |
| Quoted reply | Ответ цитатой | **OSS Core**: `messages.reply_to_id` | v0.2 |
| Threads | Ветки обсуждений | Флаг `threads` в definition зарезервирован; реализация — **add-on/v2** (OQ) | backlog |
| Polls | Опросы | **Не в ядре** — add-on (OQ) | backlog |
| Drafts / Reminders | Черновики, напоминания | **Не делаем** в ядре; client-side / Cloud | — |
| Slash commands | /giphy, /mute | **Не в ядре**; точка расширения — pipe `ParseCommands` потребителя | — |
| Translation | Автоперевод сообщений | **Cloud** (AI add-on, YandexGPT/GigaChat) | Cloud |
| 4 слоя модерации | Лимиты → фильтры → flag/mute/ban → AI automod | Слои 1–3 **OSS Core** (definition, `ApplyContentFilters`, mute/ban); слой 4 — **Cloud** (AI-pipe) | v0.2 / Cloud |
| Slow mode | Интервал между сообщениями | **OSS Core**: `slowModeSeconds` + `EnforceRateLimit` | v0.2 |
| Campaigns / Bulk messaging | Массовые рассылки | **Не делаем** (вне scope чат-ядра) | — |

---

## 3. Выводы: best practices Laravel-пакетов (2025–2026)

Применённые паттерны (детали — [[Package Structure]]):

| Практика | Источник | Где у нас |
|:---|:---|:---|
| Manager + Driver (как Cache/Queue) | Laravel core | `ChatManager` ([[ADR-004 Manager + Pipeline]]) |
| Pipeline для потока обработки | Laravel Pipeline, kirschbaum | `pipeline.send_message`, контракт `MessagePipe` |
| Конфигурируемые классы моделей | spatie (medialibrary, permission) | `config('chatom.models.*')` + контейнер |
| Интерфейс + трейт на User | spatie/medialibrary (`HasMedia`+`InteractsWithMedia`) | `Chatable` + `InteractsWithChatom` ([[ADR-001 Chatable Interface + Trait]]) |
| Пары событий (cancellable/done) | Laravel model events | `MessageSending`/`MessageSent` и др. |
| DTO на вход, модель на выход | spatie/laravel-data-стиль (без зависимости) | `src/Data/` readonly-DTO |
| Один PackageServiceProvider + install command | spatie package-tools-конвенции | `ChatomServiceProvider`, `chatomio:install` |
| Pest arch-тесты на границы слоёв | Pest 3 | `tests/Arch` |

Правило выбора точки расширения: **заменяемое → контракт (binding); настраиваемое → config; побочное → событие; шаг обработки → pipe.**

---

## 4. Сравнительная таблица

| Пакет | Channels | Messages | Read Receipts | Typing | Presence | Webhooks | RBAC | RT Transport |
|:---|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|
| **musonza/chat** | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ |
| **chatom/core** (цель) | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | Contract |
| Laravel Reverb | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ |
| Soketi | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ✅ |

---

## 5. Рекомендованный стек зависимостей

```json
{
  "require": {
    "php": "^8.2",
    "laravel/framework": "^11.0|^12.0",
    "spatie/laravel-model-states": "^2.7"
  },
  "require-dev": {
    "orchestra/testbench": "^9.0",
    "mockery/mockery": "^1.6"
  },
  "suggest": {
    "laravel/reverb": "Real-time WebSocket transport (recommended)",
    "spatie/laravel-event-sourcing": "Audit log for admin actions",
    "spatie/laravel-webhook-server": "Alternative webhook delivery implementation"
  }
}
```

---

## 6. Открытые вопросы по пакетам

Все три исходных вопроса решены, см. [[Открытые вопросы (Chatom)]] и ADR:

- [x] Laravel 10 или 11+ → **только 11+** ([[ADR-002 Laravel 11+ Only]])
- [x] Trait vs `UserResolver` → **интерфейс `Chatable` + опциональный трейт + резолвер** ([[ADR-001 Chatable Interface + Trait]])
- [x] Cursor Pagination → **только cursor, из коробки** ([[ADR-003 Cursor-Only Pagination]])
