---
type: spec
tags: [chatomio, opensource, package-structure, laravel-package, contracts, pipeline]
created: 2026-06-12
updated: 2026-06-12
---

# ChatomIo OSS — Структура пакета `chatom/core`

> [!info] Связанные документы
> ← [[_index]] | ← [[Architecture_Chatom]] | → [[Contracts]] | → [[Roadmap]]
> Решения: [[ADR-001 Chatable Interface + Trait]] · [[ADR-002 Laravel 11+ Only]] · [[ADR-003 Cursor-Only Pagination]] · [[ADR-004 Manager + Pipeline]] · [[ADR-005 Channel Types as Config Entities]]

Центральный документ ТЗ пакета: дерево файлов, классы, сигнатуры методов, паттерны. Лицензия — **MIT**.

---

## 1. Дерево файлов

```
chatom/core/
├── composer.json                       # php ^8.2, laravel ^11|^12, MIT
├── LICENSE.md                          # MIT
├── README.md
├── config/
│   └── chatom.php                     # см. §9
├── database/
│   └── migrations/
│       ├── 0001_create_channels_table.php
│       ├── 0002_create_channel_members_table.php
│       ├── 0003_create_messages_table.php
│       ├── 0004_create_message_reads_table.php
│       ├── 0005_create_reactions_table.php
│       ├── 0006_create_attachments_table.php
│       ├── 0007_create_pins_table.php
│       ├── 0008_create_webhook_endpoints_table.php
│       └── 0009_create_webhook_deliveries_table.php
├── routes/
│   ├── api.php                         # REST /api/v1 (префикс из config)
│   └── channels.php                    # Laravel Broadcasting authorization
├── src/
│   ├── ChatomServiceProvider.php      # единственный провайдер
│   ├── ChatManager.php                 # Manager-паттерн (ADR-004)
│   ├── Facades/
│   │   └── ChatomIo.php
│   ├── Contracts/
│   │   ├── Chatable.php                # ADR-001
│   │   ├── UserResolver.php
│   │   ├── BroadcastDriver.php
│   │   ├── StorageDriver.php
│   │   ├── PushDriver.php
│   │   ├── SearchDriver.php
│   │   ├── PresenceStore.php
│   │   ├── MessagePipe.php
│   │   ├── ChannelRepository.php
│   │   └── MessageRepository.php
│   ├── Enums/
│   │   ├── MessageType.php             # text|image|video|audio|file|system
│   │   ├── MessageStatus.php           # sending|sent|delivered|read
│   │   ├── MemberRole.php              # owner|moderator|member|guest
│   │   ├── AttachmentType.php          # image|document|voice|video
│   │   ├── DeleteScope.php             # self|everyone
│   │   └── WebhookEvent.php            # message.created|message.updated|...
│   ├── Data/                           # readonly DTO
│   │   ├── SendMessageData.php
│   │   ├── EditMessageData.php
│   │   ├── CreateChannelData.php
│   │   ├── QueryChannelsData.php
│   │   ├── AttachmentData.php
│   │   └── PushNotificationData.php
│   ├── Models/
│   │   ├── Channel.php
│   │   ├── ChannelMember.php
│   │   ├── Message.php
│   │   ├── MessageRead.php
│   │   ├── Reaction.php
│   │   ├── Attachment.php
│   │   ├── Pin.php
│   │   ├── WebhookEndpoint.php
│   │   ├── WebhookDelivery.php
│   │   └── Concerns/
│   │       ├── InteractsWithChatom.php   # трейт для User-модели (ADR-001)
│   │       └── HasExtraData.php           # JSONB extra_data cast
│   ├── Services/
│   │   ├── ChannelService.php
│   │   ├── MessageService.php
│   │   ├── ReactionService.php
│   │   ├── ReadReceiptService.php
│   │   ├── TypingService.php
│   │   ├── PresenceService.php
│   │   └── WebhookDispatcher.php
│   ├── Pipeline/
│   │   └── Pipes/                      # см. §5
│   │       ├── NormalizeContent.php
│   │       ├── ParseMentions.php
│   │       ├── AuthorizeSender.php
│   │       ├── ValidateAttachments.php
│   │       ├── ApplyContentFilters.php
│   │       ├── EnforceRateLimit.php
│   │       ├── PersistMessage.php
│   │       ├── BroadcastMessage.php
│   │       ├── TriggerWebhooks.php
│   │       └── NotifyOfflineMembers.php
│   ├── Events/                         # см. §6
│   ├── Exceptions/                     # см. §7
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── ChannelController.php
│   │   │   ├── MessageController.php
│   │   │   ├── ReactionController.php
│   │   │   ├── ReadReceiptController.php
│   │   │   ├── TypingController.php
│   │   │   └── PresenceController.php
│   │   ├── Requests/                   # FormRequest на каждый write-эндпоинт
│   │   ├── Resources/                  # ChannelResource, MessageResource, ...
│   │   └── Middleware/
│   │       └── ResolveChatomUser.php  # через UserResolver
│   ├── Drivers/
│   │   ├── Broadcast/
│   │   │   ├── RedisBroadcastDriver.php
│   │   │   ├── LaravelEchoBroadcastDriver.php   # Reverb/Pusher/Soketi
│   │   │   └── NullBroadcastDriver.php
│   │   ├── Storage/
│   │   │   ├── FlysystemStorageDriver.php       # любой диск Laravel (S3/MinIO/local)
│   │   │   └── NullStorageDriver.php
│   │   ├── Push/
│   │   │   └── NullPushDriver.php               # FCM/APNs — в add-on'ах
│   │   └── Search/
│   │       ├── DatabaseSearchDriver.php         # LIKE/pg_trgm, для малых установок
│   │       └── NullSearchDriver.php
│   ├── Policies/
│   │   ├── ChannelPolicy.php
│   │   └── MessagePolicy.php
│   ├── Support/
│   │   ├── ChannelTypeRegistry.php     # ADR-005
│   │   ├── ChannelTypeDefinition.php
│   │   └── ExtraDataCast.php
│   └── Console/
│       └── Commands/
│           ├── InstallCommand.php      # chatomio:install
│           └── PruneCommand.php        # chatomio:prune (webhook_deliveries, typing TTL)
└── tests/
    ├── Unit/
    ├── Feature/
    └── Arch/                           # Pest architecture tests, см. §10
```

---

## 2. Сервисы — сигнатуры методов

Сервисы — публичный PHP-API пакета (REST-слой — тонкая обёртка над ними). Все типизированы на контракты, не на конкретные классы моделей.

### 2.1 ChannelService

```php
final class ChannelService
{
    public function create(CreateChannelData $data): Channel;

    /** Детерминированный 1-to-1: повторный вызов возвращает существующий канал */
    public function direct(Chatable $userA, Chatable $userB): Channel;

    public function find(string $id): ?Channel;

    /** Каналы пользователя с фильтрами; только cursor (ADR-003) */
    public function query(Chatable $user, QueryChannelsData $filters): CursorPaginator;

    public function update(Channel $channel, array $attributes): Channel;

    public function addMember(Channel $channel, Chatable $user, MemberRole $role = MemberRole::Member): ChannelMember;
    public function removeMember(Channel $channel, Chatable $user): void;
    public function updateRole(Channel $channel, Chatable $user, MemberRole $role): ChannelMember;

    /** null = навсегда */
    public function mute(Channel $channel, Chatable $user, ?DateTimeInterface $until = null): void;
    public function unmute(Channel $channel, Chatable $user): void;

    public function archive(Channel $channel): void;
    public function unarchive(Channel $channel): void;
    public function delete(Channel $channel): void;   // soft delete
}
```

### 2.2 MessageService

```php
final class MessageService
{
    /** Единственная точка отправки — через pipeline (ADR-004) */
    public function send(SendMessageData $data): Message;

    public function edit(Message $message, EditMessageData $data): Message;

    public function delete(Message $message, Chatable $by, DeleteScope $scope = DeleteScope::Everyone): void;

    /** История канала, cursor-only (ADR-003), сортировка по id DESC (UUIDv7) */
    public function history(Channel $channel, ?string $cursor = null, int $limit = 50): CursorPaginator;

    public function find(string $id): ?Message;

    public function pin(Message $message, Chatable $by): Pin;
    public function unpin(Message $message, Chatable $by): void;
    public function pinned(Channel $channel): Collection;
}
```

### 2.3 ReactionService

```php
final class ReactionService
{
    public function add(Message $message, Chatable $user, string $emoji): Reaction;
    public function remove(Message $message, Chatable $user, string $emoji): void;

    /** Агрегат: [emoji => ['count' => int, 'me' => bool, 'users' => array]] */
    public function summary(Message $message, ?Chatable $for = null): Collection;
}
```

### 2.4 ReadReceiptService

```php
final class ReadReceiptService
{
    /** $upTo = null → до последнего сообщения */
    public function markRead(Channel $channel, Chatable $user, ?Message $upTo = null): void;

    public function unreadCount(Channel $channel, Chatable $user): int;
    public function totalUnread(Chatable $user): int;

    /** Кто прочитал сообщение (для больших каналов — count + top-N, см. конфиг) */
    public function readBy(Message $message): Collection;
}
```

### 2.5 TypingService

```php
final class TypingService
{
    /** Эфемерно: пишет в PresenceStore с TTL (config: typing_ttl, default 5s) и бродкастит */
    public function start(Channel $channel, Chatable $user): void;
    public function stop(Channel $channel, Chatable $user): void;
    public function typingIn(Channel $channel): Collection;   // кто печатает сейчас
}
```

### 2.6 PresenceService

```php
final class PresenceService
{
    /** Клиент шлёт heartbeat каждые N секунд; TTL в PresenceStore (default 30s) */
    public function heartbeat(Chatable $user): void;
    public function markOffline(Chatable $user): void;        // явный disconnect

    public function isOnline(Chatable $user): bool;
    public function onlineInChannel(Channel $channel): Collection;
    public function lastSeen(Chatable $user): ?CarbonInterface;
}
```

### 2.7 WebhookDispatcher

```php
final class WebhookDispatcher
{
    /** Находит подписанные endpoints, создаёт WebhookDelivery, ставит job в очередь */
    public function dispatch(WebhookEvent $event, array $payload): void;

    /** Исполняется job'ом: POST + подпись; at-least-once, backoff 10s→30s→1m→5m→30m,
     *  max 5 попыток, 10 подряд провалов endpoint'а → is_active = false (DLQ) */
    public function deliver(WebhookDelivery $delivery): void;

    /** HMAC-SHA256(payload, secret) → заголовок X-Chatom-Signature */
    public function sign(string $payload, string $secret): string;
}
```

### 2.8 ChatManager

```php
class ChatManager
{
    public function broadcastDriver(?string $name = null): BroadcastDriver;
    public function storageDriver(?string $name = null): StorageDriver;
    public function pushDriver(?string $name = null): PushDriver;
    public function searchDriver(?string $name = null): SearchDriver;

    /** Регистрация кастомного драйвера: ChatomIo::extend('broadcast', 'roadrunner', fn ($app) => ...) */
    public function extend(string $type, string $name, Closure $factory): static;
}
```

Фасад `ChatomIo` дополнительно проксирует сервисы: `ChatomIo::channels(): ChannelService`, `ChatomIo::messages(): MessageService`, `ChatomIo::presence(): PresenceService` — fluent-DX в духе musonza/chat, но поверх типизированных сервисов.

---

## 3. Трейт `InteractsWithChatom` (ADR-001)

Подключается к User-модели приложения вместе с интерфейсом `Chatable`:

```php
class User extends Authenticatable implements Chatable
{
    use InteractsWithChatom;
}
```

Что даёт трейт:

```php
trait InteractsWithChatom
{
    // Дефолтная реализация Chatable
    public function getChatomId(): string|int;        // → $this->getKey()
    public function getChatomName(): string;          // → $this->name ?? $this->getKey()
    public function getChatomAvatar(): ?string;       // → $this->avatar_url ?? null

    // Хелперы (делегируют в сервисы через контейнер)
    public function channels(QueryChannelsData $filters = null): CursorPaginator;
    public function directChannelWith(Chatable $other): Channel;
    public function unreadCount(): int;
    public function isOnline(): bool;
}
```

Headless-альтернатива (без Eloquent) — реализация `UserResolver`, см. [[Contracts]].

---

## 4. Channel Types (ADR-005)

```php
final class ChannelTypeRegistry
{
    public function register(string $type, ChannelTypeDefinition $definition): void;
    public function get(string $type): ChannelTypeDefinition;   // InvalidChannelTypeException
    public function has(string $type): bool;
    public function all(): array;
}

final readonly class ChannelTypeDefinition
{
    public function __construct(
        public bool $typingEvents = true,
        public bool $readEvents = true,
        public bool $reactions = true,
        public bool $threads = false,          // backlog, флаг зарезервирован
        public bool $attachments = true,
        public int $slowModeSeconds = 0,       // 0 = выключен
        public array $grants = [],             // MemberRole->value => string[] действий
        public array $extraPipes = [],         // доп. pipes для каналов этого типа
    );

    public function allows(MemberRole $role, string $action): bool;
}
```

**Действия для grants:** `send_message`, `edit_own_message`, `delete_own_message`, `delete_any_message`, `add_members`, `remove_members`, `update_channel`, `pin_message`, `mute_members`, `add_reaction`.

**Пресеты ядра** (в `config/chatom.php`, потребитель меняет/добавляет свои):

| Тип | Назначение | Особенности |
|:---|:---|:---|
| `messaging` | 1-to-1 и группы | всё включено, grants по умолчанию |
| `team` | Рабочие пространства | история видна новым участникам, `add_members` у всех member |
| `support` | Клиент + агенты | `delete_any_message` у moderator, slow_mode опционален |

`ChannelPolicy` и `AuthorizeSender` спрашивают definition — никаких `switch ($channel->type)` в коде.

---

## 5. Pipeline отправки сообщения (ADR-004)

`MessageService::send()` прогоняет `SendMessageData` через `Illuminate\Pipeline\Pipeline`. Состав и порядок — из `config('chatom.pipeline.send_message')`:

```
SendMessageData
   │
   ├─ NormalizeContent        # trim, нормализация unicode, max length
   ├─ ParseMentions           # @user → mentions[] в DTO
   ├─ AuthorizeSender         # membership + grants channel type + не забанен/замьючен
   ├─ ValidateAttachments     # тип/размер из config, метаданные через StorageDriver
   ├─ ApplyContentFilters     # блок-листы слов из config (слой 2 модерации)
   ├─ EnforceRateLimit        # RateLimiter; slow_mode из ChannelTypeDefinition
   ├─ PersistMessage          # MessageRepository::create + status=sent
   ├─ BroadcastMessage        # BroadcastDriver::toChannel('message.created')
   ├─ TriggerWebhooks         # WebhookDispatcher::dispatch(WebhookEvent::MessageCreated)
   └─ NotifyOfflineMembers    # PushDriver для офлайн-участников (не замьюченных)
   │
   ▼
Message
```

```php
interface MessagePipe
{
    /** Бросает MessageRejectedException для отмены отправки */
    public function handle(SendMessageData $data, Closure $next): mixed;
}
```

Правила:
- pipes **до** `PersistMessage` — синхронные, могут отклонить сообщение;
- pipes **после** — side-effects; в конфиге помечаются `'queued' => true` для выноса в очередь;
- коммерческие add-on'ы (AI-модерация, биллинг-лимиты) вставляют свои pipes без изменения ядра;
- `ChannelTypeDefinition::$extraPipes` добавляются после `ApplyContentFilters`.

---

## 6. События

Пары «намерение (cancellable) / факт». Cancellable-события нужны только там, где нет pipeline; отправка сообщения отклоняется через pipes, поэтому `MessageSending` помечено как sugar для простых кейсов.

| Событие | Когда | Payload |
|:---|:---|:---|
| `MessageSending` | до pipeline (cancellable: return false) | SendMessageData |
| `MessageSent` | после PersistMessage | Message |
| `MessageUpdated` | после edit | Message, старый body |
| `MessageDeleted` | после delete | Message, DeleteScope, by |
| `ChannelCreated` | после create/direct | Channel |
| `ChannelUpdated` | после update | Channel, dirty-атрибуты |
| `ChannelArchived` | после archive | Channel |
| `MemberAdded` / `MemberRemoved` | изменение состава | Channel, Chatable, MemberRole |
| `MemberRoleChanged` | updateRole | Channel, Chatable, old/new role |
| `ReactionAdded` / `ReactionRemoved` | реакции | Message, Chatable, emoji |
| `MessagesRead` | markRead | Channel, Chatable, upTo Message |
| `TypingStarted` / `TypingStopped` | typing | Channel, Chatable |
| `PresenceChanged` | online↔offline | Chatable, bool isOnline |

Каждое событие реализует `ShouldBroadcastNow`-совместимый payload (но бродкаст идёт через `BroadcastDriver`, не через Laravel Broadcasting напрямую — кроме `LaravelEchoBroadcastDriver`).

---

## 7. Исключения

```
ChatomException (база, abstract)
├── ChannelNotFoundException
├── NotAMemberException            # 403: пользователь не участник канала
├── MessageRejectedException       # отклонено pipe'ом; ->reason: string
├── RateLimitExceededException     # ->retryAfter: int (секунды)
├── InvalidChannelTypeException    # тип не зарегистрирован в registry
└── AttachmentTooLargeException    # ->maxBytes, ->actualBytes
```

HTTP-слой маппит их на коды через `exception renderer` в провайдере: 404 / 403 / 422 / 429 / 422 / 413.

---

## 8. Модели и конфигурируемость

Все классы моделей читаются из `config('chatom.models.*')` и резолвятся через контейнер — потребитель подменяет модель (UUID → int, tenancy, доп. колонки) без форка:

```php
$message = app(config('chatom.models.message'))::query()->create([...]);
```

- Модели **тонкие**: связи, casts, scopes. Бизнес-логика — только в Services.
- `Channel`, `Message` используют `HasExtraData` (JSONB `extra_data` — custom fields, getstream-паттерн).
- PK: UUIDv7 (`HasVersion7Uuids`) — временная сортировка для cursor-пагинации.
- `MessageStatus` — через `spatie/laravel-model-states` (машина `sending → sent → delivered → read`).

---

## 9. Спецификация `config/chatom.php`

```php
return [
    'route' => ['prefix' => 'api/v1/chatomio', 'middleware' => ['api']],

    'models' => [
        'channel'          => \ChatomIo\Core\Models\Channel::class,
        'channel_member'   => \ChatomIo\Core\Models\ChannelMember::class,
        'message'          => \ChatomIo\Core\Models\Message::class,
        'message_read'     => \ChatomIo\Core\Models\MessageRead::class,
        'reaction'         => \ChatomIo\Core\Models\Reaction::class,
        'attachment'       => \ChatomIo\Core\Models\Attachment::class,
        'pin'              => \ChatomIo\Core\Models\Pin::class,
    ],

    'user' => [
        'model'    => null,   // null → config('auth.providers.users.model')
        'resolver' => null,   // null → AuthUserResolver (Laravel guard); класс для headless
    ],

    'channel_types' => [
        'messaging' => [/* ChannelTypeDefinition-массив, см. §4 */],
        'team'      => [/* ... */],
        'support'   => [/* ... */],
    ],

    'pipeline' => [
        'send_message' => [
            \ChatomIo\Core\Pipeline\Pipes\NormalizeContent::class,
            \ChatomIo\Core\Pipeline\Pipes\ParseMentions::class,
            \ChatomIo\Core\Pipeline\Pipes\AuthorizeSender::class,
            \ChatomIo\Core\Pipeline\Pipes\ValidateAttachments::class,
            \ChatomIo\Core\Pipeline\Pipes\ApplyContentFilters::class,
            \ChatomIo\Core\Pipeline\Pipes\EnforceRateLimit::class,
            \ChatomIo\Core\Pipeline\Pipes\PersistMessage::class,
            \ChatomIo\Core\Pipeline\Pipes\BroadcastMessage::class,
            \ChatomIo\Core\Pipeline\Pipes\TriggerWebhooks::class,
            \ChatomIo\Core\Pipeline\Pipes\NotifyOfflineMembers::class,
        ],
    ],

    'drivers' => [
        'broadcast' => env('CHATOM_BROADCAST', 'echo'),   // redis|echo|null
        'storage'   => env('CHATOM_STORAGE', 'flysystem'),
        'push'      => env('CHATOM_PUSH', 'null'),
        'search'    => env('CHATOM_SEARCH', 'database'),
    ],

    'presence' => ['heartbeat_ttl' => 30, 'typing_ttl' => 5],   // секунды

    'attachments' => [
        'max_size' => ['image' => 25 * 1024 * 1024, 'document' => 100 * 1024 * 1024],
        'disk'     => env('CHATOM_DISK', 's3'),
    ],

    'webhooks' => [
        'timeout'      => 5,    // секунд на ответ endpoint'а (F-WH-SLA-3)
        'max_attempts' => 5,
        'backoff'      => [10, 30, 60, 300, 1800],
        'disable_after_failures' => 10,
    ],

    'rate_limits' => ['send_message' => '60,1'],   // 60/мин на пользователя

    'pagination' => ['default_limit' => 50, 'max_limit' => 100],
];
```

---

## 10. Тестирование

| Уровень | Инструмент | Что покрывает |
|:---|:---|:---|
| Unit | Pest | DTO, ChannelTypeDefinition::allows, sign(), отдельные pipes c моками |
| Feature | Pest + Orchestra Testbench | Сервисы end-to-end на SQLite + Null-драйверах; REST-эндпоинты |
| Arch | Pest arch | инварианты, см. ниже |

Архитектурные тесты (контракт качества пакета):

```php
arch('драйверы реализуют контракты')
    ->expect('ChatomIo\Core\Drivers\Broadcast')->toImplement(BroadcastDriver::class);

arch('модели не зависят от HTTP-слоя')
    ->expect('ChatomIo\Core\Models')->not->toUse('ChatomIo\Core\Http');

arch('сервисы не зависят от контроллеров')
    ->expect('ChatomIo\Core\Services')->not->toUse('ChatomIo\Core\Http\Controllers');

arch('pipes реализуют MessagePipe')
    ->expect('ChatomIo\Core\Pipeline\Pipes')->toImplement(MessagePipe::class);
```

CI-матрица: PHP 8.2/8.3 × Laravel 11/12 (ADR-002). Null-драйверы делают тесты независимыми от Redis/S3.

---

## 11. Что остаётся за пределами ядра

| Возможность | Где живёт | Механизм подключения |
|:---|:---|:---|
| AI-модерация, суммаризация | Cloud add-on | свой pipe + свой `SearchDriver`/LLM-коннектор |
| Биллинг, план-лимиты | Cloud add-on | pipe `EnforcePlanLimits` перед `PersistMessage` |
| RoadRunner WS-сервер | коммерческий транспорт | `ChatomIo::extend('broadcast', 'roadrunner', ...)` |
| ГОСТ/СОРМ/ФСТЭК | On-Premise add-on | свои драйверы + middleware |
| Dashboard (Filament) | `chatom/dashboard` | отдельный пакет, потребляет события и сервисы |
| Vue/Flutter SDK | отдельные репо | REST/WS API ядра |
| corex/messenger | [[CoreX]] | контракты `Chatable`, `BroadcastDriver`; см. [[ADR-007 Messenger via ChatomIo]] |
