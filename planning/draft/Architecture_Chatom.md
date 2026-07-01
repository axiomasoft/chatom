---
type: architecture
tags: [chatomio, opensource, architecture, laravel-package]
created: 2026-06-12
updated: 2026-06-12
---

# ChatomIo OSS — Архитектура открытой части

> [!info] Связанные документы
> ← [[_index]] | → [[Package Structure]] | → [[Package Analysis]] | → [[Contracts]] | → [[Roadmap]]

**Архитектурные решения (ADR):**

| ADR | Решение |
|:---|:---|
| [[ADR-001 Chatable Interface + Trait]] | Интерфейс `Chatable` + опциональный трейт `InteractsWithChatom` |
| [[ADR-002 Laravel 11+ Only]] | PHP 8.2+, Laravel ^11\|^12 |
| [[ADR-003 Cursor-Only Pagination]] | Только `CursorPaginator`, offset не поддерживается |
| [[ADR-004 Manager + Pipeline]] | Драйверы через `ChatManager`, отправка через Pipeline |
| [[ADR-005 Channel Types as Config Entities]] | Тип канала — конфигурируемая сущность, не enum |

---

## 1. Принцип открытой части (Open-Core)

ChatomIo строится по модели **Open-Core**:

| Слой | Содержимое | Лицензия |
|:---|:---|:---|
| **OSS Core** (`chatom/core`) | Базовые сущности, контракты, минимальные реализации | MIT |
| **Cloud Add-ons** | Биллинг, AI-модули, СОРМ-интерфейс, SLA-мониторинг | Проприетарная |
| **On-Premise Add-ons** | ГОСТ-шифрование, LDAP/AD интеграция, ФСТЭК-профиль | Проприетарная |

**Правило:** в `chatom/core` попадает только то, что нужно любому разработчику, встраивающему чат, — независимо от масштаба и юрисдикции.

---

## 2. Scope открытого ядра

### 2.1 Что ВХОДИТ в OSS Core

- **Channel Management** — CRUD каналов (one-to-one, group), управление участниками, роли (owner / member)
- **Messaging** — отправка, редактирование, soft-delete сообщений; статусы `sending → sent → delivered → read`
- **Read Receipts** — трекинг прочтений на уровне пользователя и агрегация счётчиков
- **Typing Indicators** — событийная модель через широковещательный драйвер
- **Presence** — online/offline статус пользователя через heartbeat
- **Attachments (метаданные)** — модель вложения с типом, размером, ссылкой на хранилище; само хранилище — через драйвер
- **Events & Webhooks** — Laravel Events + Webhook Dispatcher (at-least-once, retry с backoff)
- **RBAC (канальный)** — роли owner / moderator / member на уровне канала
- **Driver Contracts** — интерфейсы для: BroadcastDriver, StorageDriver, SearchDriver, PushDriver

### 2.2 Что НЕ ВХОДИТ в OSS Core

- AI-функции (суммаризация, smart replies, модерация)
- WebRTC / LiveKit интеграция
- Биллинг и план-лимиты
- СОРМ / ФСТЭК профили
- React Native / Flutter SDK (только PHP-пакет и Laravel-контракты)
- Dashboard UI (Filament-панель — отдельный пакет `chatom/dashboard`)

---

## 3. Структура пакета

Полное дерево файлов, классы и сигнатуры методов — [[Package Structure]]. Слои:

```
Http (Controllers/Requests/Resources)   ← тонкая обёртка REST
   ↓
Services (ChannelService, MessageService, ...)   ← публичный PHP-API
   ↓ через контракты
Pipeline (отправка сообщений) · ChatManager (драйверы) · Repositories (Eloquent)
   ↓
Models (тонкие) · Drivers (Broadcast/Storage/Push/Search) · PresenceStore
```

---

## 3a. Ключевые паттерны

### Manager + Driver ([[ADR-004 Manager + Pipeline]])

`ChatManager` — аналог Laravel `Cache`/`Queue`: резолвит broadcast/storage/push/search-драйверы из `config('chatom.drivers.*')`. Кастомный драйвер: `ChatomIo::extend('broadcast', 'roadrunner', fn () => ...)`. Взаимозаменяемые реализации → Manager; упорядоченные шаги → Pipeline; side-effects → Events.

### Pipeline отправки сообщения

`MessageService::send(SendMessageData)` → Laravel Pipeline, состав из config:

```
Normalize → ParseMentions → Authorize → ValidateAttachments → ContentFilters
  → RateLimit (slow_mode) → Persist → Broadcast → Webhooks → NotifyOffline
```

Pipes до `Persist` — синхронные, могут отклонить (`MessageRejectedException`); после — side-effects (выносимы в очередь). Коммерческие add-on'ы (AI-модерация, биллинг-лимиты) — свои pipes без патчей ядра.

### Channel Types как сущности ([[ADR-005 Channel Types as Config Entities]])

Тип канала — строковый ключ + `ChannelTypeDefinition` (feature-флаги, permission-grants по ролям, extra-pipes), регистрируется в `ChannelTypeRegistry` из config. Пресеты: `messaging`, `team`, `support`; вертикали потребителей (CRM-чат, телемедицина) — кастомные типы без кода. Getstream-паттерн.

### Конфигурируемые модели

Классы всех Eloquent-моделей читаются из `config('chatom.models.*')` и резолвятся через контейнер — потребитель подменяет модель (tenancy, доп. колонки) без форка. Spatie-подход.

### extra_data

JSONB-поле `extra_data` на `channels` и `messages` (трейт `HasExtraData`) — custom fields потребителя без миграций. Аналог getstream `extraData`.

---

## 4. Модель данных (минимальная)

### Таблицы OSS Core

| Таблица | Ключевые поля | Описание |
|:---|:---|:---|
| `channels` | `id` (UUIDv7), `type` (ключ из ChannelTypeRegistry), `name`, `created_by`, `settings` (JSON), `extra_data` (JSON), `archived_at` | Каналы ([[ADR-005 Channel Types as Config Entities]]) |
| `channel_members` | `channel_id`, `user_id`, `role`, `joined_at`, `muted_until`, `last_read_message_id` | Участники |
| `messages` | `id` (UUIDv7), `channel_id`, `sender_id`, `body`, `type`, `status`, `reply_to_id`, `extra_data` (JSON), `created_at`, `deleted_at` | Сообщения |
| `message_reads` | `message_id`, `user_id`, `read_at` | Прочтения |
| `reactions` | `message_id`, `user_id`, `emoji`, `created_at` | Реакции |
| `attachments` | `message_id`, `type`, `url`, `size`, `meta` (JSON) | Вложения |
| `pins` | `channel_id`, `message_id`, `pinned_by`, `pinned_at` | Закреплённые |
| `webhook_endpoints` | `url`, `events` (JSON), `secret`, `is_active` | Вебхук-получатели |
| `webhook_deliveries` | `endpoint_id`, `payload`, `status`, `attempts`, `next_retry_at` | Лог доставки (DLQ) |

> Присутствие и typing — **эфемерные данные**: живут в `PresenceStore` (Redis/Cache) с TTL, таблицы нет.

> Детальная схема (индексы, типы): [[Database Schema]]

---

## 5. Broadcast / Real-time

Пакет не привязывается к конкретному real-time транспорту. Вместо этого вводится контракт `BroadcastDriver` (полная сигнатура — [[Contracts]]):

```php
interface BroadcastDriver
{
    public function toChannel(string $channelId, string $event, array $payload): void;
    public function toUser(string $userId, string $event, array $payload): void;
    public function toPresence(string $channelId, string $event, array $payload): void;
}
```

**Встроенные драйверы в OSS Core:**
- `RedisBroadcastDriver` — pub/sub через Laravel's Redis (Predis/PhpRedis)
- `LaravelEchoBroadcastDriver` — обёртка над `BroadcastEvent` Laravel для Pusher/Ably совместимых серверов
- `NullBroadcastDriver` — для тестовых окружений

**В коммерческой части:** RoadRunner WebSocket-сервер, Soketi, Reverb.

---

## 6. Аутентификация

Пакет не диктует модель аутентификации ([[ADR-001 Chatable Interface + Trait]]). Три уровня:

1. **`Chatable`** — интерфейс на User-модели потребителя (обязательный минимум)
2. **`InteractsWithChatom`** — опциональный трейт с дефолтной реализацией + хелперами (default path)
3. **`UserResolver`** — конфигурируемый резолвер для headless / On-Premise custom mapper (escape hatch)

```php
// config/chatom.php
'user' => ['resolver' => \App\ChatomIo\UserResolver::class],
```

```php
interface UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable;
    public function resolveById(string|int $id): ?Chatable;
}
```

Это закрывает требование F-OP-1 (кастомный маппер пользователей для On-Premise) на уровне ядра.

---

## 7. Принципы разработки

1. **Dependency Inversion** — все внешние зависимости (broadcast, storage, push) — через интерфейсы
2. **No Framework Lock-in inside Core** — сервисы в `src/Services/` не зависят от HTTP-слоя напрямую
3. **Driver Pattern** — аналогично Laravel Cache/Queue/Filesystem (через `ChatManager`)
4. **Event-Driven** — все значимые действия генерируют Laravel Events **парами** «намерение/факт» (`MessageSending` cancellable / `MessageSent`); side-effects — только в listeners и post-persist pipes
5. **Testability First** — каждый сервис тестируется с `NullDriver`-ами без реального Redis/S3; arch-тесты Pest охраняют границы слоёв
6. **Semantic Versioning** — строгий SemVer, breaking changes только в MAJOR; публичный API = контракты + DTO + события ([[Contracts]])
7. **DTO на вход, модель на выход** — write-операции принимают readonly-DTO (`SendMessageData`), возвращают модель; никаких массивов-мешков в публичном API
8. **Thin Models** — модели содержат связи/casts/scopes; бизнес-логика только в Services
9. **Spatie-конвенции** — единый `ChatomServiceProvider`, publishable config/migrations, `chatomio:install`, понятные точки кастомизации (config → class override → contract binding)
