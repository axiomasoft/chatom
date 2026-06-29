---
type: contracts
status: approved
tags: [chatomio, opensource, contracts, interfaces, dto]
created: 2026-06-12
updated: 2026-06-12
---

# ChatomIo OSS — Контракты (Interfaces & DTO)

> [!info] Связанные документы
> ← [[_index]] | ← [[Architecture_Chatom]] | → [[Package Structure]]
> Именование: без суффикса `Interface` — как `Illuminate\Contracts` ([[ADR-001 Chatable Interface + Trait]])

Публичный API пакета. Изменение сигнатур ниже = breaking change (MAJOR по SemVer).

---

## 1. Пользователь

### Chatable

Единственное требование к пользовательскому классу (бывш. `ChatomUserContract`):

```php
interface Chatable
{
    public function getChatomId(): string|int;
    public function getChatomName(): string;
    public function getChatomAvatar(): ?string;
}
```

### Трейт InteractsWithChatom (опциональный, ADR-001)

Дефолтная реализация `Chatable` для Eloquent + хелперы:

```php
trait InteractsWithChatom
{
    public function getChatomId(): string|int;     // getKey()
    public function getChatomName(): string;       // $this->name ?? (string) getKey()
    public function getChatomAvatar(): ?string;    // $this->avatar_url ?? null

    public function channels(?QueryChannelsData $filters = null): CursorPaginator;
    public function directChannelWith(Chatable $other): Channel;
    public function unreadCount(): int;
    public function isOnline(): bool;
}
```

### UserResolver

Escape hatch для headless / On-Premise custom mapper (F-OP-1):

```php
interface UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable;
    public function resolveById(string|int $id): ?Chatable;
}
```

Дефолт в ядре — `AuthUserResolver` (Laravel guard). Подмена: `config('chatom.user.resolver')`.

---

## 2. Драйверы (резолвятся через ChatManager, [[ADR-004 Manager + Pipeline]])

### BroadcastDriver

```php
interface BroadcastDriver
{
    public function toChannel(string $channelId, string $event, array $payload): void;
    public function toUser(string $userId, string $event, array $payload): void;
    public function toPresence(string $channelId, string $event, array $payload): void;
}
```

Встроенные: `RedisBroadcastDriver`, `LaravelEchoBroadcastDriver` (Reverb/Pusher/Soketi), `NullBroadcastDriver`.

### StorageDriver

```php
interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string;   // URL
    public function delete(string $url): bool;
    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
```

Встроенные: `FlysystemStorageDriver` (любой Laravel-диск: S3/MinIO/local), `NullStorageDriver`.

### PushDriver

```php
interface PushDriver
{
    public function send(string $userId, PushNotificationData $notification): void;
    public function sendBulk(array $userIds, PushNotificationData $notification): void;
}
```

Встроенный: только `NullPushDriver` (FCM/APNs — коммерческие add-on'ы или пакет потребителя).

### SearchDriver

```php
interface SearchDriver
{
    public function indexMessage(Message $message): void;
    public function deleteMessage(string $messageId): void;
    public function search(string $channelId, string $query, int $limit = 20): Collection;
}
```

Встроенные: `DatabaseSearchDriver` (LIKE/pg_trgm), `NullSearchDriver`. Manticore/Elastic — add-on'ы.

### PresenceStore

Эфемерное состояние (presence heartbeat, typing TTL) — отдельный контракт, не Eloquent:

```php
interface PresenceStore
{
    public function touch(string $key, int $ttlSeconds): void;
    public function forget(string $key): void;
    public function exists(string $key): bool;
    public function keys(string $pattern): array;          // typing:{channel}:*
    public function lastTouchedAt(string $key): ?CarbonInterface;
}
```

Встроенные: `RedisPresenceStore`, `CachePresenceStore` (для установок без Redis), `ArrayPresenceStore` (тесты).

---

## 3. Pipeline

### MessagePipe

```php
interface MessagePipe
{
    /** @throws MessageRejectedException для отмены отправки */
    public function handle(SendMessageData $data, Closure $next): mixed;
}
```

Состав цепочки — `config('chatom.pipeline.send_message')`, схема в [[Package Structure]] §5.

---

## 4. Репозитории

### ChannelRepository

```php
interface ChannelRepository
{
    public function create(array $attributes): Channel;
    public function find(string $id): ?Channel;
    public function findDirectChannel(string|int $userA, string|int $userB): ?Channel;
    public function getForUser(string|int $userId, QueryChannelsData $filters): CursorPaginator;
    public function archive(string $id): void;
}
```

### MessageRepository

```php
interface MessageRepository
{
    public function create(array $attributes): Message;
    public function find(string $id): ?Message;
    public function getHistory(string $channelId, ?string $cursor = null, int $limit = 50): CursorPaginator;
    public function update(string $id, array $attributes): Message;
    public function softDelete(string $id, string|int $deletedBy, DeleteScope $scope = DeleteScope::Everyone): void;
}
```

Дефолтные реализации — Eloquent. Коммерческий Cloud подменяет `MessageRepository` на ScyllaDB-реализацию через binding — сервисы ядра не меняются.

---

## 5. DTO (`src/Data/`, readonly)

```php
final readonly class SendMessageData
{
    public function __construct(
        public string $channelId,
        public string|int $senderId,
        public string $body,
        public MessageType $type = MessageType::Text,
        public ?string $replyToId = null,
        /** @var AttachmentData[] */
        public array $attachments = [],
        public array $extraData = [],
        public ?string $idempotencyKey = null,
        public array $mentions = [],            // заполняет ParseMentions
    );

    public static function from(array $payload): static;   // + валидация
}

final readonly class EditMessageData
{
    public function __construct(public string $body, public ?array $extraData = null);
}

final readonly class CreateChannelData
{
    public function __construct(
        public string $type,                    // ключ из ChannelTypeRegistry
        public string|int $createdBy,
        public ?string $name = null,
        /** @var array<string|int> */
        public array $memberIds = [],
        public array $extraData = [],
        public array $settings = [],            // overrides ChannelTypeDefinition
    );
}

final readonly class QueryChannelsData
{
    public function __construct(
        public ?string $type = null,
        public bool $includeArchived = false,
        public ?string $cursor = null,
        public int $limit = 50,
    );
}

final readonly class AttachmentData
{
    public function __construct(
        public AttachmentType $type,
        public string $url,
        public int $sizeBytes,
        public ?string $name = null,
        public array $meta = [],                // width/height/duration/waveform
    );
}

final readonly class PushNotificationData
{
    public function __construct(
        public string $title,
        public string $body,
        public array $data = [],                // deep-link: channel_id, message_id
    );
}
```

---

## 6. Сводная карта «контракт → кто подменяет»

| Контракт | Дефолт в ядре | Кто и зачем подменяет |
|:---|:---|:---|
| `Chatable` | трейт `InteractsWithChatom` | каждый потребитель — своя User-модель |
| `UserResolver` | `AuthUserResolver` | On-Premise mapper, corex/messenger |
| `BroadcastDriver` | `LaravelEchoBroadcastDriver` | Cloud → RoadRunner WS |
| `StorageDriver` | `FlysystemStorageDriver` | редко: нестандартные хранилища |
| `PushDriver` | `NullPushDriver` | потребитель → FCM/APNs |
| `SearchDriver` | `DatabaseSearchDriver` | Cloud → Manticore |
| `PresenceStore` | `RedisPresenceStore` | малые установки → Cache |
| `MessageRepository` | Eloquent | Cloud → ScyllaDB |
| `MessagePipe` (состав) | 10 pipes ядра | add-on'ы: AI-модерация, биллинг |
