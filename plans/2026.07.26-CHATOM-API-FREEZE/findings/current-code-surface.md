# chatom — фактическая карта публичной поверхности (v2 API-freeze baseline)

Дата снятия: 2026-07-26, ветка `main` (HEAD 45e14d5). Read-only recon; источник — код `packages/*`.

Монорепо `axioma-studio/chatom-monorepo`; пакеты: `axioma-studio/chatom` (core, ns `Chatom\`),
`chatom/forum` (ns `Chatom\Forum\`), `chatom/poll` (ns `Chatom\Poll\`), `chatom/voice` (ns `Chatom\Voice\`).
PHP ^8.2, Laravel ^11|^12, Testbench + Pest.

---

## 1. Дерево packages/*/src

### packages/core (ns `Chatom\`) — 199 PHP-файлов

| Директория | Содержимое |
|---|---|
| `src/` (корень) | `Chatom.php` (root manager), `ChatManager.php` (driver registry), `ChatomServiceProvider.php` |
| `Broadcasting/` | `BroadcastDomainEvents` (event subscriber → realtime bridge) |
| `Console/Commands/` | `InstallCommand`, `MakeExtensionCommand`, `MakePanelCommand`, `PanelMigrationsCommand`, `PruneCommand`, `RelayCommand` |
| `Content/` | `ChatomDocument`, `DocumentValidator`, `PlainTextRenderer` |
| `Contracts/` | 21 интерфейс (см. §2): корень + `Attachments/ Channels/ Drivers/ Extensions/ Mentions/ Messages/ Pins/ Presence/ Reactions/` |
| `Data/` | `Attachments/AttachmentData`, `Channels/{CreateChannelData,QueryChannelsData}`, `Extensions/{ImageData,LinkCardData,ResolvedExtension}`, `Messages/{SendMessageData,EditMessageData,PushNotificationData}` |
| `Drivers/` | `Broadcast/{LaravelEcho,Null,Redis}BroadcastDriver`, `Push/NullPushDriver`, `Search/{Database,Null}SearchDriver`, `Storage/{Flysystem,Null}StorageDriver` |
| `Enums/` | 7 enum'ов (§11) |
| `Events/` | 19 событий (§4) |
| `Exceptions/` | `ChatomException` (база) + 19 доменных: `ActionNotAllowed`, `NotAMember`, `RateLimitExceeded`, `Attachments/{AttachmentsDisabled,AttachmentTooLarge}`, `Channels/{ChannelNotFound,DirectChannelsUnsupported}`, `ChannelTypes/InvalidChannelType`, `Drivers/StorageDriverUnavailable`, `Extensions/{DuplicateExtension,ExtensionInstanceNotFound,ExtensionNotInteractive,InvalidExtensionDefinition,UnknownExtension}`, `Messages/{MessageNotFound,MessageRejected}`, `Panels/UnknownPanel`, `Reactions/ReactionNotAllowed` |
| `Facades/` | `Chatom` (§3) |
| `Http/Controllers/` | `Controller` (база) + 11: Attachment, Channel, ExtensionAction, Mention, Message, Pin, Presence, Reaction, ReadReceipt, Search, Typing |
| `Http/Middleware/` | `ResolveChatomUser` (alias `chatom.user`) |
| `Http/Requests/` | 9: AddMember, AddReaction, CreateChannel, EditMessage, ExtensionAction, MarkRead, SendMessage, UpdateChannel, UploadAttachment |
| `Http/Resources/` | 8 + `Concerns/FormatsTimestamps`: Attachment, Channel, Extension, Member, Mention, Message, Pin, Reaction |
| `Http/UserResolution/` | `AuthUserResolver`, `IdChatable` |
| `Jobs/` | `DeliverWebhook` |
| `Models/` | 10 моделей (§7) + `Concerns/{HasChatomKey,HasChatomPanel,HasExtraData}` |
| `Panels/` | `Panel`, `ChatPanelProvider` (abstract), `PanelRegistry`, `DefaultChatPanel`, `PanelTableResolver`, `PanelMigrationGenerator` |
| `Pipeline/` | `SendMessagePipeline`, `SendContext` + `Pipes/` 14 пайпов (§10) |
| `Policies/` | `Channels/ChannelPolicy`, `Messages/MessagePolicy`, `Panels/PanelPolicyResolver` |
| `Presence/` | `ArrayPresenceStore`, `CachePresenceStore`, `RedisPresenceStore` |
| `Repositories/` | 6 Eloquent-реализаций контрактов: `EloquentAttachmentStoreRepository`, `EloquentChannelRepository`, `EloquentMentionRepository`, `EloquentMessageRepository`, `EloquentPinRepository`, `EloquentReactionRepository` |
| `Schema/` | `ChatomSchema`, `IdStrategyResolver`, `PanelTablesBuilder`, `AutoIncrementIds`, `UlidIds`, `Uuid7Ids` |
| `Services/` | `Attachments/AttachmentService`, `Channels/ChannelService`, `ChannelTypes/SenderAuthorization`, `Extensions/{ExtensionActionService,ExtensionChildWriter,MessageExtensionResolver}`, `Members/ReadReceiptService`, `Mentions/MentionService`, `Messages/{MessageService,SearchService}`, `Pins/PinService`, `Presence/{PresenceService,TypingService}`, `Reactions/ReactionService`, `Viewer/ViewerProjection`, `Webhooks/{OutboxRelay,WebhookDispatcher}` |
| `Support/` | `Config`, `ChannelTypeDefinition`, `ChannelTypePresets`, `ChannelTypeRegistry`, `ExtensionPresets`, `ExtensionRegistry`, `ExtensionTypeDefinition`, `Attachments/NullAttachmentProbe` |

Прочее в core: `config/chatom.php`; `routes/api.php`; `database/migrations/` — 11 файлов;
`stubs/extension/{extension-handler,extension-migration,extension-model,extension-payload,extension-renderer-vue}.stub`,
`stubs/panel/{chat-panel-provider,panel-migration,panel-model}.stub`. Директории `resources/` НЕТ (нет views/translations).

### packages/forum (ns `Chatom\Forum\`) — 126 PHP-файлов

| Директория | Содержимое |
|---|---|
| `src/` | `ForumServiceProvider` |
| `Actions/` | `Moderation/{FlagPost,HidePost,ResolveFlag,RestorePost}Action`, `ReadState/MarkTopicReadAction`, `Subscriptions/{Delete,Set}SubscriptionAction`, `Topics/{AcceptAnswer,CreateTopic}Action`, `Votes/CastVoteAction` |
| `Console/Commands/` | `RerankTopicsCommand` (`chatom:forum:rerank`) |
| `Data/` | Command-DTO на каждый Action + `Ranking/TopicSignal`, `Search/{ForumSearchQuery,ForumSearchResults}`, `Votes/{ForumVoteProjection,ForumVoteTally}` |
| `Enums/` | 5 enum'ов (§11) |
| `Exceptions/` | `ForumPanelMisconfiguredException` |
| `Http/` | `Concerns/ResolvesForumPanel`; Controllers 7 (Moderation, ReadState, Search, Subscriptions, Taxonomy, Topics, Votes); Requests 9; Resources 10 |
| `Listeners/` | `Ranking/MarkTopicNeedsRerank`, `Search/ProjectSearchDocument` |
| `Models/` | `Panel/{ForumAttachment,ForumChannel,ForumMember,ForumMention,ForumMessage,ForumReaction}` (наследуют core-модели через HasChatomPanel), `Moderation/{ForumFlag,ForumMemberTrust,ForumModerationAction}`, `ReadState/ForumTopicUserState`, `Search/ForumSearchDocument`, `Subscriptions/ForumSubscription`, `Taxonomy/{ForumCategory,ForumCategoryTagRule,ForumTag,ForumTagGroup,ForumTagGroupMember,ForumTopicTag}`, `Topics/ForumTopic`, `Votes/{ForumMessageVote,ForumMessageVoteStat}` |
| `Panels/` | `ForumPanelProvider` |
| `Pipeline/` | `Concerns/GatesForumPosts`, `Pipes/ContentLimitsPipe` |
| `Repositories/` | 23 read/store-репозитория (Moderation ×7, Ranking ×2, ReadState ×2, Search ×2, Subscriptions ×2, Taxonomy ×4, Topics ×2, Votes ×2) |
| `Schema/` | `ForumTables`, `ForumModerationTables`, `ForumReadStateTables`, `ForumSearchTables`, `ForumTrustTables`, `ForumVoteTables` |
| `Services/` | `Moderation/{ForumDocumentInventory,ForumModerationAuthorization,ForumTrust}`, `Ranking/{HotScore,RecomputeTopicScoresService}`, `ReadState/ForumReadStateAuthorization`, `Search/ForumSearchService`, `Subscriptions/ForumSubscriptionTargetValidator`, `Taxonomy/ForumTagRuleValidator`, `Topics/ForumTopicAuthorization`, `Votes/{ForumVoteAuthorization,WilsonScore}` |

Плюс `config/forum.php`, `routes/api.php`, `database/migrations/` — 9 файлов.

### packages/poll (ns `Chatom\Poll\`) — 8 файлов
`PollServiceProvider`; `Data/{PollData,PollOption}`; `Handlers/PollHandler`; `Models/{PollExtension,PollVote}`; `Schema/PollTables`; миграции ×2. Конфига нет.

### packages/voice (ns `Chatom\Voice\`) — 6 файлов
`VoiceServiceProvider`; `Data/VoiceData`; `Exceptions/MediaProbeUnavailableException`; `Probes/FfprobeAttachmentProbe`; `Testing/FakeAttachmentProbe`; `config/voice.php`. Миграций нет.

---

## 2. Контракты (packages/core/src/Contracts) — 21 интерфейс

| Интерфейс | Методы (сигнатуры сжато) |
|---|---|
| `AgentHandler` | `handle(SendMessageData $incoming, string $channelId): ?string` |
| `Chatable` | `getChatomId(): string\|int`; `getChatomName(): string`; `getChatomAvatar(): ?string` |
| `ChatAgent extends Chatable` | `handlerKey(): string` |
| `IdStrategy` | `key(Blueprint, string $column='id'): void`; `reference(Blueprint, string $column, bool $nullable=false): void`; `actor(...)`: как reference; `cast(): string`; `modelConcern(): ?string` |
| `UserResolver` | `resolveFromRequest(Request): ?Chatable`; `resolveById(string\|int $id): ?Chatable` |
| `Attachments\AttachmentProbe` | `enrich(UploadedFile, AttachmentType, array $meta): array` |
| `Attachments\AttachmentStoreRepository` | `storeForMessage(string $messageId, array $attachments, ?string $panel=null): void` |
| `Channels\ChannelRepository` | 18 методов: `create/update/delete/find/archive`; `paginateForUser(userId, ?type, includeArchived, ?cursor, limit=50, ?panel): CursorPaginator`; `addMember/removeMember/updateMemberRole/setMemberMute`; `findDirectChannel`; `getForUser`; `memberOf`; `activeMembers`; `membershipsOf`; `markMemberRead(member, lastReadMessageId, readAt)`; `isMember`; `roleOf`; `notifiableMemberIds(channelId, exceptUserId, ?panel)` — везде `?string $panel = null` хвостом |
| `Drivers\BroadcastDriver` | `toChannel(channelId, event, payload)`; `toUser(userId, event, payload)`; `toPresence(channelId, event, payload)` — все `void` |
| `Drivers\PushDriver` | `send(userId, PushNotificationData): void`; `sendBulk(array $userIds, PushNotificationData): void` |
| `Drivers\SearchDriver` | `indexMessage(channelId, messageId, body, meta=[]): void`; `deleteMessage(messageId): void`; `search(channelId, query, limit=20): Collection` |
| `Drivers\StorageDriver` | `store(UploadedFile, string $path): string`; `delete(string $url): bool`; `temporaryUrl(string $url, int $ttlSeconds=3600): string` |
| `Extensions\ExtensionHandler` | `handle(string $actionId, mixed $value, Model $instance, Chatable $actor): array` |
| `Extensions\ExtensionPayload` | `static fromArray(array): self`; `toArray(): array`; `rules(): array` |
| `Extensions\ProvidesViewerProjection` | `projectForViewer(string $viewerId, array $instances): array` |
| `Mentions\MentionRepository` | `forUser(userId, ?cursor, limit=50, ?panel): CursorPaginator`; `storeForMessage(messageId, array $userIds, ?panel): void` |
| `Messages\MessagePipe` | `handle(SendMessageData $data, Closure $next): mixed` |
| `Messages\MessageRepository` | `create/find/update/softDelete`; `findByClientMessageId(channelId, clientMessageId, ?panel)`; `getHistory(channelId, ?cursor, limit=50, ?panel): CursorPaginator`; `latestInChannel`; `countUnread(channelId, readerId, ?afterMessageId, ?panel): int` |
| `Pins\PinRepository` | `pin(channelId, messageId, pinnedBy, ?panel): Pin`; `unpin(...): bool`; `paginateForChannel(channelId, ?cursor, limit=50, ?panel): CursorPaginator` |
| `Presence\PresenceStore` | `touch(key, ttlSeconds): void`; `forget(key): void`; `exists(key): bool`; `keys(pattern): array`; `lastTouchedAt(key): ?CarbonInterface` |
| `Reactions\ReactionRepository` | `add(messageId, userId, emoji, ?panel): Reaction`; `remove(...): bool`; `forMessage(...): Collection`; `summaryFor(...): array`; `ownReactionsForViewer(array $messageIds, userId, ?panel): array` |

Замечание для freeze: `?string $panel = null` — сквозной хвостовой параметр всех репозиториев (панельная адресация); контракты БЕЗ него: драйверы, PresenceStore, ExtensionHandler.

---

## 3. Фасады (src/Facades)

Единственный фасад — `Chatom\Facades\Chatom`, accessor `'chatom'` → синглтон `Chatom\Chatom` (root manager; alias зарегистрирован в register()). Проксирует (по @method + реальным методам `Chatom\Chatom`):

| Прокси | Возврат | Дальше в |
|---|---|---|
| `channels()` | `ChannelService` | create/direct/find/query/update/addMember/removeMember/updateRole/mute/unmute/archive/unarchive/delete |
| `messages()` | `MessageService` | `send(SendMessageData): Message`; `edit(Message, EditMessageData)`; `delete(Message, Chatable, DeleteScope)`; `history(Channel, ?cursor, ?limit): CursorPaginator` |
| `reactions()` | `ReactionService` | add/remove/summary |
| `pins()` | `PinService` | pin/unpin/pinsFor — **есть в Chatom, НЕ задокументирован в @method фасада** (drift docblock'а) |
| `readReceipts()` | `ReadReceiptService` | markRead/unreadCount/totalUnread/readBy |
| `typing()` | `TypingService` | start/stop/typingIn |
| `presence()` | `PresenceService` | heartbeat/markOffline/isOnline/onlineInChannel/lastSeen |
| `panel(string $name='default')` | `Panel` | throws `UnknownPanelException` |
| `panels()` | `PanelRegistry` | register/registerProvider/get/has/all/default |
| `registerPanel(ChatPanelProvider\|Panel)` | `void` | runtime-регистрация панели |

---

## 4. События (src/Events) — 19, все `final`, plain (не ShouldBroadcast; мост — `BroadcastDomainEvents` подписчик + `BroadcastMessage` pipe)

| Событие | Публичные readonly-свойства |
|---|---|
| `Channels\ChannelCreated` | `Channel $channel` |
| `Channels\ChannelUpdated` | `Channel $channel` |
| `Channels\ChannelArchived` | `Channel $channel`, `bool $archived = true` |
| `Members\MemberAdded` | `Channel $channel`, `ChannelMember $member` |
| `Members\MemberRemoved` | `Channel $channel`, `string\|int $userId` |
| `Members\MemberRoleChanged` | `Channel $channel`, `ChannelMember $member`, `MemberRole $previousRole` |
| `Members\MessagesRead` | `Channel $channel`, `Chatable $reader`, `string $lastReadMessageId` |
| `Messages\MessageSending` | `SendMessageData $data` |
| `Messages\MessageSent` | `Message $message`, `SendMessageData $data` |
| `Messages\MessageEdited` | `Message $message` |
| `Messages\MessageDeleted` | `Message $message`, `Chatable $actor`, `DeleteScope $scope` |
| `Extensions\ExtensionUpdated` | `Message $message`, `string $instanceId`, `string $type`, `int $version`, `array $data`, `string $actorId`, `?string $idempotencyKey = null`, `?array $viewerState = null` |
| `Pins\MessagePinned` | `Channel $channel`, `Message $message`, `Pin $pin` |
| `Pins\MessageUnpinned` | `Channel $channel`, `Message $message`, `string\|int $userId` |
| `Presence\PresenceChanged` | `Chatable $actor`, `bool $online` |
| `Presence\TypingStarted` / `TypingStopped` | `Channel $channel`, `Chatable $actor` |
| `Reactions\ReactionAdded` | `Message $message`, `Reaction $reaction` |
| `Reactions\ReactionRemoved` | `Message $message`, `string\|int $userId`, `string $emoji` |

Forum подписывается на core-события: `MessageSent` → `MarkTopicNeedsRerank` + `ProjectSearchDocument::onSent`; `MessageEdited` → `onEdited`; `MessageDeleted` → `onDeleted`. Своих событий forum/poll/voice не публикуют.

---

## 5. Config-ключи

### `chatom.*` (core, 20 корневых ключей)

| Ключ | Дефолт |
|---|---|
| `route.prefix` | env CHATOM_ROUTE_PREFIX, `'api/v1/chatom'` |
| `route.middleware` | `['api']` |
| `user.resolver` / `user.model` | env CHATOM_USER_RESOLVER / CHATOM_USER_MODEL (null) |
| `table_names.{channels,members,messages,reactions,attachments,pins,mentions,outbox,webhook_endpoints,webhook_deliveries}` | `chatom_*` |
| `models.{channel,member,message,reaction,attachment,pin,mention,outbox,webhook_endpoint,webhook_delivery}` | FQCN дефолтных моделей |
| `ids.default` | env CHATOM_ID_STRATEGY, `'uuid7'` |
| `ids.strategies` | `uuid7=>Uuid7Ids, ulid=>UlidIds, bigint=>AutoIncrementIds` |
| `drivers.{broadcast,storage,push,search,presence}` | `null` / `flysystem` / `null` / `database` / `cache` (env CHATOM_BROADCAST/STORAGE/PUSH/SEARCH/PRESENCE) |
| `presence.{heartbeat_ttl,typing_ttl}` | 30 / 5 |
| `pagination.{default_limit,max_limit}` | 50 / 100 |
| `panels` | `[]` (список FQCN ChatPanelProvider) |
| `default_panel` | `DefaultChatPanel::class` |
| `migrations.path` | null (=app database/migrations) |
| `extra_data.enabled` | true |
| `messages.{max_length,max_nodes,max_content_bytes,max_depth}` | 4000 / 5000 / 65536 / 64 |
| `attachments.{disk,allowed_types,max_size.default}` | env CHATOM_ATTACHMENTS_DISK / `[]` / 25 MiB |
| `content_filters.blocklist` | `[]` |
| `pipeline.send_message` | 14 пайпов по порядку (§10) |
| `webhooks.{timeout,max_attempts,backoff,disable_after_failures,retention_days}` | 10 / 5 / [10,30,60,300] / 10 / 30 (env CHATOM_WEBHOOK_*) |
| `channel_types` | `[]` (override/extend поверх presets messaging\|team\|support) |
| `extensions` | `[]` (override/extend поверх presets chatom.image, chatom.link-card) |
| `idempotency.{store,ttl}` | env CHATOM_IDEMPOTENCY_STORE (null=default) / 600 |

### `forum.*`
`panel` = `'forum'`; `channel_type` = `'forum_topic'`; `creator_role` = `'member'`; `forum_mode` = `'flat'`; `forum_modes` = `['flat','flat_with_reply_refs']`; `moderation.default_trust_level` = 100; `moderation.new_member_trust_level` = null (RESERVED, не читается); `moderation.content_limits.{below_trust_level=10, max_links=null, max_mentions=null}`.

### `voice.*`
`waveform.peaks` = 64; `waveform.max_seconds` = 300.

---

## 6. REST-роуты

Оба route-файла: `prefix = Config::routePrefix()` (`api/v1/chatom`), middleware `[...Config::routeMiddleware(), 'chatom.user']`.

### core `routes/api.php` — имя-группа `chatom.` — 26 роутов

| Метод | URI (под префиксом) | Имя | Контроллер@экшен |
|---|---|---|---|
| POST | presence/heartbeat | presence.heartbeat | PresenceController@heartbeat |
| GET | channels | channels.index | ChannelController@index |
| POST | channels | channels.store | ChannelController@store |
| GET | channels/{channel} | channels.show | ChannelController@show |
| PATCH | channels/{channel} | channels.update | ChannelController@update |
| DELETE | channels/{channel} | channels.destroy | ChannelController@destroy |
| POST | channels/{channel}/archive | channels.archive | ChannelController@archive |
| POST | channels/{channel}/unarchive | channels.unarchive | ChannelController@unarchive |
| POST | channels/{channel}/members | channels.members.store | ChannelController@storeMember |
| DELETE | channels/{channel}/members/{member} | channels.members.destroy | ChannelController@destroyMember |
| GET | channels/{channel}/messages | messages.index | MessageController@index |
| POST | channels/{channel}/messages | messages.store | MessageController@store |
| PATCH | messages/{message} | messages.update | MessageController@update |
| DELETE | messages/{message} | messages.destroy | MessageController@destroy |
| GET | channels/{channel}/search | channels.search | SearchController@index |
| POST | channels/{channel}/attachments | channels.attachments | AttachmentController@store |
| GET | mentions | mentions.index | MentionController@index |
| POST | messages/{message}/reactions | reactions.store | ReactionController@store |
| DELETE | messages/{message}/reactions | reactions.destroy | ReactionController@destroy |
| POST | messages/{message}/extensions/{instance}/actions | extensions.actions | ExtensionActionController@store |
| POST | messages/{message}/pin | pins.store | PinController@store |
| DELETE | messages/{message}/pin | pins.destroy | PinController@destroy |
| GET | channels/{channel}/pins | channels.pins | PinController@index |
| POST | channels/{channel}/read | reads.store | ReadReceiptController@store |
| GET | channels/{channel}/unread | reads.unread | ReadReceiptController@unread |
| POST | channels/{channel}/typing/start | typing.start | TypingController@start |
| POST | channels/{channel}/typing/stop | typing.stop | TypingController@stop |
| GET | channels/{channel}/online | presence.online | PresenceController@online |

### forum `routes/api.php` — имя-группа `chatom.forum.` — 18 роутов

| Метод | URI | Имя | Контроллер@экшен |
|---|---|---|---|
| GET | forum/categories | categories.index | ForumTaxonomyController@categories |
| GET | forum/tags | tags.index | ForumTaxonomyController@tags |
| POST | forum/topics | topics.store | ForumTopicController@store |
| GET | forum/topics | topics.index | ForumTopicController@index |
| GET | forum/search | search | ForumSearchController@search |
| GET | forum/topics/{slug} | topics.show | ForumTopicController@show |
| POST | forum/topics/{slug}/accept | topics.accept | ForumTopicController@accept |
| POST | forum/messages/{id}/vote | messages.vote | ForumVoteController@store |
| POST | forum/messages/{id}/flag | messages.flag | ForumModerationController@flag |
| POST | forum/messages/{id}/hide | messages.hide | ForumModerationController@hide |
| POST | forum/messages/{id}/restore | messages.restore | ForumModerationController@restore |
| GET | forum/topics/{slug}/flags | topics.flags | ForumModerationController@queue |
| POST | forum/flags/{id}/resolve | flags.resolve | ForumModerationController@resolve |
| POST | forum/topics/{slug}/read | topics.read | ForumReadStateController@store |
| GET | forum/subscriptions | subscriptions.index | ForumSubscriptionController@index |
| POST | forum/subscriptions | subscriptions.store | ForumSubscriptionController@store |
| PUT | forum/subscriptions | subscriptions.update | ForumSubscriptionController@store (тот же экшен, upsert) |
| DELETE | forum/subscriptions | subscriptions.destroy | ForumSubscriptionController@destroy |

Errors: `ChatomException` рендерится в JSON `{error, message[, reason]}` со status-map (404/403/429/413/422/400) + `Retry-After` для rate-limit — это часть публичного HTTP-контракта (см. ChatomServiceProvider::renderChatomException).

---

## 7. Модели

Все core-модели: `$guarded = []` (никакого $fillable), `getTable()` через panel/config map, casts через метод `casts()`. Трейты: `HasChatomKey` (генерация string-ключа по IdStrategy, НЕ HasUuids), `HasChatomPanel` (панельная адресация таблиц/стратегий — публичный трейт для консьюмерских панельных моделей), `HasExtraData`.

| Модель | Casts | Связи |
|---|---|---|
| `Channels\Channel` | settings:array, frozen:bool, last_message_at:datetime, member_count:int, archived_at:datetime, locked_at:datetime | members HasMany(ChannelMember), messages HasMany(Message), pins HasMany(Pin) |
| `Members\ChannelMember` | channel_role:MemberRole, joined_at/left_at/muted_until/last_read_at:datetime, unread_count:int, notifications:bool | channel BelongsTo |
| `Messages\Message` | type:MessageType, content:array, status:MessageStatus, silent:bool, reply_count:int, reaction_summary:array, edited_at:datetime; SoftDeletes | channel BelongsTo, replyTo BelongsTo(Message), reactions HasMany, attachments HasMany |
| `Reactions\Reaction` | created_at:datetime | message BelongsTo |
| `Attachments\Attachment` | type:AttachmentType, size_bytes:int, meta:array | message BelongsTo |
| `Pins\Pin` | pinned_at:datetime | channel BelongsTo, message BelongsTo |
| `Mentions\Mention` | created_at:datetime | message BelongsTo |
| `Webhooks\OutboxMessage` | payload:array, available_at/dispatched_at:datetime, attempts:int | — |
| `Webhooks\WebhookEndpoint` | events:array, is_active:bool, last_triggered_at:datetime, failure_count:int | deliveries HasMany |
| `Webhooks\WebhookDelivery` | payload:array, attempts:int, next_retry_at:datetime | endpoint BelongsTo |

Связи резолвят related-класс через `chatom.models.*` map (подмена модели без форка). Forum panel-модели (`ForumChannel` и т.д.) наследуют core-модели + `HasChatomPanel` с `TABLE`-константами `forum_*`. Forum-side модели держат `public const TABLE` (список в §8). `PollExtension` — типовая child-table модель extension'а; `PollVote` — `chatom_poll_votes`.

---

## 8. Миграции и схема БД

Ключевой факт: колонковый SSOT для per-panel таблиц — `Chatom\Schema\PanelTablesBuilder` (миграции — однострочные делегаты `createTable(panel,'entity')`); id/reference/actor-колонки параметризованы `IdStrategy` (uuid7|ulid|bigint). `panel` — string-дискриминатор default `'default'` на channels/messages/outbox/extension-таблицах.

### core — 11 миграций, 10 таблиц

| Таблица | Колонки (сжато) | Индексы/FK |
|---|---|---|
| `chatom_channels` | id(key), panel, type, name, title(nullable, миграция 11), description, avatar_url, created_by(actor), settings json, extra_data json (gated), frozen bool, last_message_id(ref null), last_message_at, member_count, archived_at, locked_at(миграция 11), softDeletes, timestamps | idx type, last_message_at, (panel,type), (panel,last_message_at) |
| `chatom_members` | id, channel_id(ref), user_id(actor), channel_role, joined_at, left_at, muted_until, last_read_message_id(ref null), last_read_at, unread_count, notifications bool, timestamps | unique(channel_id,user_id); idx(user_id,left_at); FK channel cascade |
| `chatom_messages` | id, panel, channel_id(ref), sender_id(actor), type, content json, body text, status, silent bool, reply_to_id/parent_id/thread_root_id/quoted_message_id(ref null), reply_count, client_message_id, reaction_summary json, extra_data json, edited_at, softDeletes, timestamps | idx(channel_id,created_at); unique(channel_id,client_message_id); FK channel cascade |
| `chatom_reactions` | id, message_id(ref), user_id(actor), emoji, created_at | unique(message_id,user_id,emoji); FK message cascade |
| `chatom_attachments` | id, message_id(ref), type, url, size_bytes, name, meta json, timestamps | FK message cascade |
| `chatom_pins` | id, channel_id(ref), message_id(ref), pinned_by(actor), pinned_at | unique(channel_id,message_id); FK оба cascade |
| `chatom_mentions` | id, message_id(ref), user_id(actor), created_at | unique(message_id,user_id); FK message cascade |
| `chatom_outbox` | id, event_id unique, panel, topic, event, payload json, available_at, dispatched_at, attempts, status='pending', timestamps | idx(status,available_at) |
| `chatom_webhook_endpoints` | id, url, events json, signing_secret, is_active, last_triggered_at, failure_count, timestamps | — |
| `chatom_webhook_deliveries` | id, endpoint_id(ref,FK), event, payload json, status, attempts, next_retry_at, last_error, timestamps | idx(status,next_retry_at) |

Extension child-table (generic shape, `defineExtensionTable`): id, panel, instance_id idx, message_id(ref,FK cascade), version smallint=1, data json, source_type/source_id (nullable cold morph), timestamps; unique(panel,message_id,instance_id); idx(source_type,source_id).

### forum — 9 миграций, 6 panel-таблиц + 15 side-таблиц (SSOT — `Forum*Tables` schema-классы)

Panel-таблицы `forum_{channels,members,messages,reactions,attachments,mentions}` — те же формы из PanelTablesBuilder (pins off); миграция 100004 добавляет title/locked_at к forum_channels.

| Таблица | Колонки (сжато) | Ключи |
|---|---|---|
| `chatom_forum_topics` | channel_id PK(FK forum_channels), category_id(FK, отдельная wire для SQLite), slug unique, accepted_message_id?, accepted_at, forum_mode='flat', sort_mode, view_count, pinned_at, closed_at, hot_score, top_score, needs_rerank, score_updated_at, seo_meta json, timestamps | idx (hot_score,channel_id), (top_score,channel_id), needs_rerank |
| `chatom_forum_categories` | id, parent_id(FK self), slug unique, title, position, config json, timestamps | |
| `chatom_forum_tags` | id, parent_id(FK self), slug unique, title, type='facet', is_restricted, timestamps | |
| `chatom_forum_tag_groups` | id, name, parent_tag_id(FK), timestamps | |
| `chatom_forum_tag_group_members` | tag_group_id+tag_id PK, FK оба | |
| `chatom_forum_topic_tags` | channel_id+tag_id PK, FK оба | |
| `chatom_forum_category_tag_rules` | id, category_id(FK), tag_group_id(FK), required, min_count, max_count, exclusive, display_order, timestamps | |
| `chatom_forum_message_votes` | message_id+member_id PK, vote smallint, timestamps | idx(member_id,message_id); FK message |
| `chatom_forum_message_vote_stats` | message_id PK(FK), up_count, down_count, score, wilson, controversy, last_vote_at, needs_rerank, timestamps | idx wilson |
| `chatom_forum_topic_user_state` | member_id+channel_id PK(FK), last_seen_post_number, last_read_at, notification_level='normal', timestamps | |
| `chatom_forum_subscriptions` | id, member_id, target_type, target_id, level='normal', timestamps | unique(member,target_type,target_id); idx target |
| `chatom_forum_flags` | id, message_id(FK), flagger_member_id, reason, resolved_at, timestamps | unique(message,flagger); idx(message,resolved_at) |
| `chatom_forum_moderation` | id, message_id(FK), actor, action, reason_code, note, prev_status, new_status, created_at | idx(message,created_at) |
| `chatom_forum_member_trust` | member_id PK, level smallint=0, posts_read, replies, likes_received, last_recalc_at, timestamps | |
| `chatom_forum_search_document` | message_id PK(FK), channel_id, category_id, author_id, body_text, created_at | idx recent(channel,created,message), category, author |

### poll — 2 миграции, 2 таблицы
`chatom_poll_extensions` — generic extension child-table (делегат `PanelTablesBuilder::createExtensionTable`); `chatom_poll_votes` — id, poll_instance_id(FK poll_extensions cascade), user_id(actor), option_id idx, created_at; unique(poll_instance_id,user_id,option_id); idx(poll_instance_id,option_id).

Итого таблиц: core 10 + forum 21 + poll 2 = **33**.

---

## 9. ServiceProvider'ы

### `ChatomServiceProvider` (core)
**register():** `mergeConfigFrom(chatom)`; singletons: `PanelRegistry` (fromConfig chatom.panels+default_panel), `ChatManager`, `ChannelTypeRegistry` (fromConfig chatom.channel_types), `ExtensionRegistry` (fromConfig chatom.extensions), `IdStrategyResolver`, `Chatom` (+alias `'chatom'`); binds: 6 repo-контрактов → Eloquent-реализации, `AttachmentProbe`→`NullAttachmentProbe`, `PresenceStore`/`PushDriver` → через ChatManager.
**boot():** `loadMigrationsFrom`; alias middleware `chatom.user`; `loadRoutesFrom(routes/api.php)`; `Gate::policy(Channel→ChannelPolicy, Message→MessagePolicy)`; `Event::subscribe(BroadcastDomainEvents)`; exception rendering (`renderable` → JSON error map). Console-only: publishes `chatom-config` (config→config_path) и `chatom-migrations` (migrations→database_path); commands: `InstallCommand`, `MakeExtensionCommand`, `MakePanelCommand`, `PanelMigrationsCommand`, `RelayCommand`, `PruneCommand`. **Publish-теги: только `chatom-config` и `chatom-migrations`. Views/translations — нет.**

### `ForumServiceProvider`
**register():** merge `forum` config; PUSH `forum_topic` в `chatom.channel_types` (config-cache-safe, host-declared wins; `const TYPE`, `static definition()` с грантами из enum'ов + `extra_pipes: [ContentLimitsPipe]`, slow_mode 5s); PUSH `ForumPanelProvider::class` в `chatom.panels`.
**boot():** loadMigrationsFrom, loadRoutesFrom; `Event::listen` MessageSent→MarkTopicNeedsRerank, MessageSent/Edited/Deleted→ProjectSearchDocument; console: `RerankTopicsCommand`. Publish-тегов нет.

### `PollServiceProvider`
**register():** PUSH `chatom.poll` definition в `chatom.extensions` (`const SLUG`; interactive, storage:child_table, snapshot, handler PollHandler, model PollExtension, node block). **boot():** loadMigrationsFrom. Ни config-файла, ни publish.

### `VoiceServiceProvider`
**register():** merge `voice` config; PUSH `chatom.voice` в `chatom.extensions` (render-only, storage:attachment, snapshot, без handler/model); bind `AttachmentProbe`→`FfprobeAttachmentProbe` (поверх Null; host re-bind wins). boot() отсутствует; migrations нет. Publish нет.

---

## 10. Точки расширения (что уже подменяемо)

| Ось | Механизм | Встроенные реализации |
|---|---|---|
| Драйверы (5 типов) | `ChatManager` (Manager-pattern): `chatom.drivers.{type}` name → фабрика; runtime `ChatManager::extend(type, name, Closure)`; fail-fast на неизвестном имени | broadcast: null/echo/redis; storage: null/flysystem; push: null; search: null/database; presence: array/cache/redis |
| Панели (storage/isolation) | abstract `ChatPanelProvider` (переопределяемые `panel()`, `fillMessage()`, `presentMessage()`, `pipes()`, `booted()`); config `chatom.panels[]` + `default_panel`; runtime `Chatom::registerPanel()`; `Panel` — fluent VO: id, host, participants, channelType, idStrategy, tablePrefix, tables/models/policies maps, driver overrides per panel, channelTypes allowlist, features, pipes (extra) / pipeline (полная замена), settings, resource | `DefaultChatPanel`; `ForumPanelProvider`; генерация схемы — `PanelMigrationGenerator` + `chatom:make:panel` / `chatom:panel:migrations` + stubs |
| Channel types (поведение/policy) | `ChannelTypeRegistry::fromConfig` — presets + `chatom.channel_types` override/add; `ChannelTypeDefinition::fromArray` (typing_events, read_events, reactions, threads, attachments, slow_mode_seconds, grants[role→actions], extra_pipes); ключ = имя типа | presets в `ChannelTypePresets`: messaging, team, support; forum пушит forum_topic |
| Extensions (узлы документа) | `ExtensionRegistry::fromConfig` — presets + `chatom.extensions`; `ExtensionTypeDefinition` (version, payload FQCN ExtensionPayload, interactive, storage child_table\|inline\|attachment, reference_policy snapshot\|reference\|both, handler FQCN ExtensionHandler, model, node_kind block\|inline); registry = allowlist DocumentValidator; scaffold `chatom:make:extension` + stubs | presets: `chatom.image`, `chatom.link-card`; пакеты: `chatom.poll` (interactive), `chatom.voice` (render-only) |
| Send-pipeline | config `chatom.pipeline.send_message` (полный список), + `ChannelTypeDefinition.extra_pipes`, + `Panel::pipes()` (append) / `Panel::pipeline()` (полная замена — задокументированный hazard про ValidateContent); контракт `MessagePipe` | 14 пайпов: ValidateContent, NormalizeContent, ParseMentions, AuthorizeSender, ValidateAttachments, ApplyContentFilters, EnforceRateLimit, PersistMessage, PersistMentions, PersistAttachments, AttachExtensions, BroadcastMessage, TriggerWebhooks, NotifyOfflineMembers |
| ID-стратегии | контракт `IdStrategy`; `chatom.ids.strategies` map + `ids.default`; per-panel `Panel::idStrategy()`; `IdStrategyResolver` | Uuid7Ids, UlidIds, AutoIncrementIds |
| User resolution | контракт `UserResolver`; `chatom.user.resolver` (FQCN) fallback `AuthUserResolver`; `chatom.user.model` | AuthUserResolver, IdChatable |
| Attachment metadata | контракт `AttachmentProbe`, container bind (Null по умолчанию, voice перебивает) | NullAttachmentProbe, FfprobeAttachmentProbe |
| Presence backend | контракт `PresenceStore` — тоже driver type у ChatManager | Array/Cache/Redis |
| Модели/таблицы | `chatom.models.*`, `chatom.table_names.*`, per-panel `tables()`/`models()` | — |
| Policies | `Panel::policies(['channel'=>…,'message'=>…])` + `PanelPolicyResolver`; Gate fallback | ChannelPolicy, MessagePolicy |
| Репозитории | 6 контрактов bind() (не singleton) — swap-seam на не-Eloquent store | Eloquent* |
| Агенты | контракты `ChatAgent`/`AgentHandler` (handlerKey → handler) — заготовка, реестра хендлеров в core нет | — |
| Viewer projection | `ProvidesViewerProjection` на handler'е extension'а (per-viewer state) | PollHandler |
| Schema reuse | `PanelTablesBuilder` public define*-методы + `createExtensionTable` для пакетов-расширений | poll/forum используют |

---

## 11. Enums

### core (7)
| Enum | Кейсы |
|---|---|
| `Attachments\AttachmentType: string` | Image, Document, Voice, Video |
| `ChannelTypes\ChannelAction: string` | SendMessage, EditOwnMessage, DeleteOwnMessage, DeleteAnyMessage, AddMembers, RemoveMembers, UpdateChannel, PinMessage, MuteMembers, AddReaction, InteractWithExtension, CreateTopic, AcceptAnswer, ManageTags |
| `Members\MemberRole: string` | Owner, Moderator, Member, Guest |
| `Messages\DeleteScope: string` | SelfOnly='self', Everyone |
| `Messages\MessageStatus: string` | Sending, Sent, Delivered, Read, Pending, Hidden |
| `Messages\MessageType: string` | Regular, System, Ephemeral, Error, Deleted |
| `Webhooks\WebhookEvent: string` | message.created/updated/deleted, channel.created/updated, member.added/removed, reaction.added, message.read |

### forum (5)
| Enum | Кейсы |
|---|---|
| `Ranking\ForumFeedSort` | Hot, Top, Latest, New |
| `Search\ForumSearchSort` | Recent, Relevance |
| `Subscriptions\ForumSubscriptionLevel` | Muted, Normal, Tracking, Watching |
| `Subscriptions\ForumSubscriptionTarget` | Topic, Category, Tag |
| `Taxonomy\ForumTagType` | Facet, TopicType='topic_type', PseudoCategory='pseudo_category', Workflow, Audience |

Замечание: `ChannelAction` уже содержит форумные кейсы (CreateTopic, AcceptAnswer, ManageTags) — доменная утечка forum→core на уровне enum.

---

## 12. Тесты

Единый корневой `tests/` на весь монорепо (не per-package): **113 *Test.php** (Feature 81, Unit 29, Arch 3), ~1357 `it()/test()`-кейсов; + фикстуры `Fixtures/Extensions/*` (Counter-extension) и `Support/Forum/RenamesForumPanel`.

- `phpunit.xml`: suites Unit/Feature/Arch; `executionOrder=random`, failOnWarning/Risky/EmptyTestSuite; coverage source — только `packages/core/src`; env: sqlite :memory:, cache array, queue sync.
- `tests/Pest.php`: `uses(TestCase::class)->in('Unit','Feature')` (Arch — без TestCase).
- `tests/TestCase.php` (Orchestra Testbench): providers = ChatomServiceProvider + PollServiceProvider + ForumServiceProvider + VoiceServiceProvider (как реальный консьюмер всех четырёх); connection `testing` — sqlite :memory: по умолчанию, `DB_CONNECTION=pgsql` переключает на реальный Postgres c guard'ом «имя БД обязано заканчиваться `_test`»; re-bind `AttachmentProbe`→`FakeAttachmentProbe` (герметичность без ffprobe).
- Forum-тесты — подпапки `Feature/Forum` (17), `Unit/Forum` (1); Poll — `Feature/Poll` (3); Voice — `Feature/Voice` (3) + `Unit/Voice` (3).
- Arch: `ArchTest`, `ContractsTest`, `ForumStructureTest`.

## 13. clients/ (JS/TS)

| Пакет | Назначение |
|---|---|
| `@chatom/client` | framework-agnostic TS-клиент REST API (api/v1/chatom) |
| `@chatom/vue` | Vue 3 адаптер UI-SDK (composables + базовые компоненты) |
| `@chatom/react` | React 18/19 адаптер (hooks + базовые компоненты) |
| `@chatom/widget` | embeddable Web Component (`<chatom-widget>`, Shadow DOM) |
| `@chatom/forum` | TS-клиент forum REST surface + опц. Vue UI (`@chatom/forum/vue`) |
| `@chatom/poll` | Vue-рендерер узла `chatom.poll` поверх @chatom/vue |
| `@chatom/voice` | Vue-плеер узла `chatom.voice` поверх @chatom/vue |
| `playground` | in-memory демо @chatom/vue (fake fetch/FakeTransport), не публикуется |
