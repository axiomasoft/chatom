# P0.2 — Baseline-реестр фактической публичной поверхности

Снимок на `45e14d5` (main), read-only. Реестр — join-ключ вердиктов P2–P4 и сводного диффа
P7.1: пятнадцать префиксов, устойчивые ID, пустая колонка «Вердикт». **Снимок неизменяем**
после закрытия item'а — новая правда оформляется новым датированным снимком и D-записью.

Формат строки: `| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |`

## CON-* — Контракты (`packages/core/src/Contracts`, 21)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| CON-01 | `AgentHandler` | core | `handle(SendMessageData $incoming, string $channelId): ?string` | packages/core/src/Contracts/AgentHandler.php:14 | — |
| CON-02 | `Chatable` | core | `getChatomId()`, `getChatomName()`, `getChatomAvatar()` | packages/core/src/Contracts/Chatable.php:12 | — |
| CON-03 | `ChatAgent extends Chatable` | core | `handlerKey(): string` | packages/core/src/Contracts/ChatAgent.php:12 | — |
| CON-04 | `IdStrategy` | core | `key()`, `reference()`, `actor()`, `cast()`, `modelConcern()` | packages/core/src/Contracts/IdStrategy.php:15 | — |
| CON-05 | `UserResolver` | core | `resolveFromRequest(Request): ?Chatable`; `resolveById($id): ?Chatable` | packages/core/src/Contracts/UserResolver.php:13 | — |
| CON-06 | `Attachments\AttachmentProbe` | core | `enrich(UploadedFile, AttachmentType, array $meta): array` | packages/core/src/Contracts/Attachments/AttachmentProbe.php:23 | — |
| CON-07 | `Attachments\AttachmentStoreRepository` | core | `storeForMessage(string $messageId, array $attachments, ?string $panel=null): void` | packages/core/src/Contracts/Attachments/AttachmentStoreRepository.php:18 | — |
| CON-08 | `Channels\ChannelRepository` | core | 18 методов CRUD+membership, `?string $panel=null` хвостом | packages/core/src/Contracts/Channels/ChannelRepository.php:20 | — |
| CON-09 | `Drivers\BroadcastDriver` | core | `toChannel/toUser/toPresence(...): void` | packages/core/src/Contracts/Drivers/BroadcastDriver.php:11 | — |
| CON-10 | `Drivers\PushDriver` | core | `send()`, `sendBulk()` | packages/core/src/Contracts/Drivers/PushDriver.php:13 | — |
| CON-11 | `Drivers\SearchDriver` | core | `indexMessage()`, `deleteMessage()`, `search()` | packages/core/src/Contracts/Drivers/SearchDriver.php:14 | — |
| CON-12 | `Drivers\StorageDriver` | core | `store()`, `delete()`, `temporaryUrl()` | packages/core/src/Contracts/Drivers/StorageDriver.php:13 | — |
| CON-13 | `Extensions\ExtensionHandler` | core | `handle(string $actionId, mixed $value, Model $instance, Chatable $actor): array` | packages/core/src/Contracts/Extensions/ExtensionHandler.php:28 | — |
| CON-14 | `Extensions\ExtensionPayload` | core | `fromArray()`, `toArray()`, `rules()` | packages/core/src/Contracts/Extensions/ExtensionPayload.php:23 | — |
| CON-15 | `Extensions\ProvidesViewerProjection` | core | `projectForViewer(string $viewerId, array $instances): array` | packages/core/src/Contracts/Extensions/ProvidesViewerProjection.php:32 | — |
| CON-16 | `Mentions\MentionRepository` | core | `forUser()`, `storeForMessage()` | packages/core/src/Contracts/Mentions/MentionRepository.php:17 | — |
| CON-17 | `Messages\MessagePipe` | core | `handle(SendMessageData $data, Closure $next): mixed` | packages/core/src/Contracts/Messages/MessagePipe.php:17 | — |
| CON-18 | `Messages\MessageRepository` | core | `create/find/update/softDelete`, `findByClientMessageId`, `getHistory`, `latestInChannel`, `countUnread` | packages/core/src/Contracts/Messages/MessageRepository.php:20 | — |
| CON-19 | `Pins\PinRepository` | core | `pin()`, `unpin()`, `paginateForChannel()` | packages/core/src/Contracts/Pins/PinRepository.php:15 | — |
| CON-20 | `Presence\PresenceStore` | core | `touch/forget/exists/keys/lastTouchedAt` | packages/core/src/Contracts/Presence/PresenceStore.php:13 | — |
| CON-21 | `Reactions\ReactionRepository` | core | `add/remove/forMessage/summaryFor/ownReactionsForViewer` | packages/core/src/Contracts/Reactions/ReactionRepository.php:15 | — |

## FAC-* — Прокси фасада `Chatom\Facades\Chatom` (10)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| FAC-01 | `channels()` | core | `: ChannelService` | packages/core/src/Chatom.php:39 | — |
| FAC-02 | `messages()` | core | `: MessageService` (send/edit/delete/history) | packages/core/src/Chatom.php:44 | — |
| FAC-03 | `reactions()` | core | `: ReactionService` | packages/core/src/Chatom.php:49 | — |
| FAC-04 | `pins()` | core | `: PinService` — НЕ задокументирован в `@method` фасада (doc-drift) | packages/core/src/Chatom.php:54 | — |
| FAC-05 | `readReceipts()` | core | `: ReadReceiptService` | packages/core/src/Chatom.php:59 | — |
| FAC-06 | `typing()` | core | `: TypingService` | packages/core/src/Chatom.php:64 | — |
| FAC-07 | `presence()` | core | `: PresenceService` | packages/core/src/Chatom.php:69 | — |
| FAC-08 | `panel(string $name='default')` | core | `: Panel`, throws `UnknownPanelException` | packages/core/src/Chatom.php:79 | — |
| FAC-09 | `panels()` | core | `: PanelRegistry` | packages/core/src/Chatom.php:87 | — |
| FAC-10 | `registerPanel(ChatPanelProvider или Panel)` | core | `: void` — runtime-регистрация панели | packages/core/src/Chatom.php:96 | — |

## EVT-* — События (`packages/core/src/Events`, 19, все `final`)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| EVT-01 | `Channels\ChannelCreated` | core | `Channel $channel` | packages/core/src/Events/Channels/ChannelCreated.php:14 | — |
| EVT-02 | `Channels\ChannelUpdated` | core | `Channel $channel` | packages/core/src/Events/Channels/ChannelUpdated.php:12 | — |
| EVT-03 | `Channels\ChannelArchived` | core | `Channel $channel`, `bool $archived=true` | packages/core/src/Events/Channels/ChannelArchived.php:14 | — |
| EVT-04 | `Members\MemberAdded` | core | `Channel $channel`, `ChannelMember $member` | packages/core/src/Events/Members/MemberAdded.php:14 | — |
| EVT-05 | `Members\MemberRemoved` | core | `Channel $channel`, `string либо int $userId` | packages/core/src/Events/Members/MemberRemoved.php:14 | — |
| EVT-06 | `Members\MemberRoleChanged` | core | `Channel $channel`, `ChannelMember $member`, `MemberRole $previousRole` | packages/core/src/Events/Members/MemberRoleChanged.php:15 | — |
| EVT-07 | `Members\MessagesRead` | core | `Channel $channel`, `Chatable $reader`, `string $lastReadMessageId` | packages/core/src/Events/Members/MessagesRead.php:15 | — |
| EVT-08 | `Messages\MessageSending` | core | `SendMessageData $data` | packages/core/src/Events/Messages/MessageSending.php:16 | — |
| EVT-09 | `Messages\MessageSent` | core | `Message $message`, `SendMessageData $data` | packages/core/src/Events/Messages/MessageSent.php:16 | — |
| EVT-10 | `Messages\MessageEdited` | core | `Message $message` | packages/core/src/Events/Messages/MessageEdited.php:14 | — |
| EVT-11 | `Messages\MessageDeleted` | core | `Message $message`, `Chatable $actor`, `DeleteScope $scope` | packages/core/src/Events/Messages/MessageDeleted.php:16 | — |
| EVT-12 | `Extensions\ExtensionUpdated` | core | `Message $message`, `string $instanceId`, `string $type`, `int $version`, `array $data`, `string $actorId`, `?string $idempotencyKey=null`, `?array $viewerState=null` | packages/core/src/Events/Extensions/ExtensionUpdated.php:31 | — |
| EVT-13 | `Pins\MessagePinned` | core | `Channel $channel`, `Message $message`, `Pin $pin` | packages/core/src/Events/Pins/MessagePinned.php:16 | — |
| EVT-14 | `Pins\MessageUnpinned` | core | `Channel $channel`, `Message $message`, `string либо int $userId` | packages/core/src/Events/Pins/MessageUnpinned.php:15 | — |
| EVT-15 | `Presence\PresenceChanged` | core | `Chatable $actor`, `bool $online` | packages/core/src/Events/Presence/PresenceChanged.php:14 | — |
| EVT-16 | `Presence\TypingStarted` | core | `Channel $channel`, `Chatable $actor` | packages/core/src/Events/Presence/TypingStarted.php:14 | — |
| EVT-17 | `Presence\TypingStopped` | core | `Channel $channel`, `Chatable $actor` | packages/core/src/Events/Presence/TypingStopped.php:14 | — |
| EVT-18 | `Reactions\ReactionAdded` | core | `Message $message`, `Reaction $reaction` | packages/core/src/Events/Reactions/ReactionAdded.php:15 | — |
| EVT-19 | `Reactions\ReactionRemoved` | core | `Message $message`, `string либо int $userId`, `string $emoji` | packages/core/src/Events/Reactions/ReactionRemoved.php:14 | — |

Forum не публикует своих событий — только слушает core-события (`MessageSent`→`MarkTopicNeedsRerank`+`ProjectSearchDocument::onSent`; `MessageEdited`→`onEdited`; `MessageDeleted`→`onDeleted`); poll/voice — тоже без своих событий.

## CFG-* — Config-ключи (корневые)

### core `config/chatom.php` (20)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| CFG-01 | `route.{prefix,middleware}` | core | env `CHATOM_ROUTE_PREFIX`→`api/v1/chatom`; `['api']` | packages/core/config/chatom.php:40 | — |
| CFG-02 | `user.{resolver,model}` | core | env `CHATOM_USER_RESOLVER`/`CHATOM_USER_MODEL` (null) | packages/core/config/chatom.php:54 | — |
| CFG-03 | `table_names.*` (10) | core | `channels/members/messages/reactions/attachments/pins/mentions/outbox/webhook_endpoints/webhook_deliveries` → `chatom_*` | packages/core/config/chatom.php:65 | — |
| CFG-04 | `models.*` (10) | core | FQCN дефолтных моделей на те же 10 сущностей | packages/core/config/chatom.php:85 | — |
| CFG-05 | `ids.{default,strategies}` | core | env `CHATOM_ID_STRATEGY`→`uuid7`; map uuid7/ulid/bigint → Uuid7Ids/UlidIds/AutoIncrementIds | packages/core/config/chatom.php:104 | — |
| CFG-06 | `drivers.{broadcast,storage,push,search,presence}` | core | `null / flysystem / null / database / cache` (env `CHATOM_BROADCAST/STORAGE/PUSH/SEARCH/PRESENCE`) | packages/core/config/chatom.php:118 | — |
| CFG-07 | `presence.{heartbeat_ttl,typing_ttl}` | core | 30 / 5 | packages/core/config/chatom.php:131 | — |
| CFG-08 | `pagination.{default_limit,max_limit}` | core | 50 / 100 | packages/core/config/chatom.php:141 | — |
| CFG-09 | `panels` | core | `[]` — список FQCN `ChatPanelProvider` | packages/core/config/chatom.php:151 | — |
| CFG-10 | `default_panel` | core | `DefaultChatPanel::class` | packages/core/config/chatom.php:153 | — |
| CFG-11 | `migrations.path` | core | `null` (=app `database/migrations`) | packages/core/config/chatom.php:162 | — |
| CFG-12 | `extra_data.enabled` | core | `true` | packages/core/config/chatom.php:171 | — |
| CFG-13 | `messages.{max_length,max_nodes,max_content_bytes,max_depth}` | core | 4000 / 5000 / 65536 / 64 | packages/core/config/chatom.php:194 | — |
| CFG-14 | `attachments.{disk,allowed_types,max_size.default}` | core | env `CHATOM_ATTACHMENTS_DISK` / `[]` / 25 MiB | packages/core/config/chatom.php:210 | — |
| CFG-15 | `content_filters.blocklist` | core | `[]` | packages/core/config/chatom.php:225 | — |
| CFG-16 | `pipeline.send_message` | core | 14 пайпов по порядку (см. EXT-05) | packages/core/config/chatom.php:254 | — |
| CFG-17 | `webhooks.{timeout,max_attempts,backoff,disable_after_failures,retention_days}` | core | 10 / 5 / `[10,30,60,300]` / 10 / 30 (env `CHATOM_WEBHOOK_*`) | packages/core/config/chatom.php:292 | — |
| CFG-18 | `channel_types` | core | `[]` — override/extend поверх presets messaging/team/support | packages/core/config/chatom.php:344 | — |
| CFG-19 | `extensions` | core | `[]` — override/extend поверх presets `chatom.image`/`chatom.link-card` | packages/core/config/chatom.php:395 | — |
| CFG-20 | `idempotency.{store,ttl}` | core | env `CHATOM_IDEMPOTENCY_STORE` (null=default) / 600 | packages/core/config/chatom.php:418 | — |

### forum `config/forum.php` (6)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| CFG-F-01 | `panel` | forum | `'forum'` — SINGLE source панельного имени | packages/forum/config/forum.php:29 | — |
| CFG-F-02 | `channel_type` | forum | `'forum_topic'` | packages/forum/config/forum.php:35 | — |
| CFG-F-03 | `creator_role` | forum | `'member'` | packages/forum/config/forum.php:44 | — |
| CFG-F-04 | `forum_mode` / `forum_modes` | forum | `'flat'` / `['flat','flat_with_reply_refs']` | packages/forum/config/forum.php:51 | — |
| CFG-F-05 | `moderation.{default_trust_level,new_member_trust_level}` | forum | 100 / `null` — **`new_member_trust_level` RESERVED, код его не читает** (docblock:96-104) | packages/forum/config/forum.php:94 | — |
| CFG-F-06 | `moderation.content_limits.{below_trust_level,max_links,max_mentions}` | forum | 10 / `null` / `null` | packages/forum/config/forum.php:114 | — |

### voice `config/voice.php` (1)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| CFG-V-01 | `waveform.{peaks,max_seconds}` | voice | 64 / 300 | packages/voice/config/voice.php:19 | — |

Poll не публикует config-файл (нет `packages/poll/config/*.php`).

## RTE-* — REST-роуты (`routes/api.php`, 46 = 28 core + 18 forum)

Оба файла: `prefix = Config::routePrefix()` (`api/v1/chatom`), middleware
`[...Config::routeMiddleware(), 'chatom.user']`; group core — имя `chatom.`, forum —
`chatom.forum.`.

### core (28)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| RTE-01 | `presence.heartbeat` | core | `POST presence/heartbeat` → `PresenceController@heartbeat` | packages/core/routes/api.php:35 | — |
| RTE-02 | `channels.index` | core | `GET channels` → `ChannelController@index` | packages/core/routes/api.php:38 | — |
| RTE-03 | `channels.store` | core | `POST channels` → `ChannelController@store` | packages/core/routes/api.php:39 | — |
| RTE-04 | `channels.show` | core | `GET channels/{channel}` → `ChannelController@show` | packages/core/routes/api.php:40 | — |
| RTE-05 | `channels.update` | core | `PATCH channels/{channel}` → `ChannelController@update` | packages/core/routes/api.php:41 | — |
| RTE-06 | `channels.destroy` | core | `DELETE channels/{channel}` → `ChannelController@destroy` | packages/core/routes/api.php:42 | — |
| RTE-07 | `channels.archive` | core | `POST channels/{channel}/archive` → `ChannelController@archive` | packages/core/routes/api.php:43 | — |
| RTE-08 | `channels.unarchive` | core | `POST channels/{channel}/unarchive` → `ChannelController@unarchive` | packages/core/routes/api.php:44 | — |
| RTE-09 | `channels.members.store` | core | `POST channels/{channel}/members` → `ChannelController@storeMember` | packages/core/routes/api.php:47 | — |
| RTE-10 | `channels.members.destroy` | core | `DELETE channels/{channel}/members/{member}` → `ChannelController@destroyMember` | packages/core/routes/api.php:48 | — |
| RTE-11 | `messages.index` | core | `GET channels/{channel}/messages` → `MessageController@index` | packages/core/routes/api.php:51 | — |
| RTE-12 | `messages.store` | core | `POST channels/{channel}/messages` → `MessageController@store` | packages/core/routes/api.php:52 | — |
| RTE-13 | `messages.update` | core | `PATCH messages/{message}` → `MessageController@update` | packages/core/routes/api.php:53 | — |
| RTE-14 | `messages.destroy` | core | `DELETE messages/{message}` → `MessageController@destroy` | packages/core/routes/api.php:54 | — |
| RTE-15 | `channels.search` | core | `GET channels/{channel}/search` → `SearchController@index` | packages/core/routes/api.php:57 | — |
| RTE-16 | `channels.attachments` | core | `POST channels/{channel}/attachments` → `AttachmentController@store` | packages/core/routes/api.php:60 | — |
| RTE-17 | `mentions.index` | core | `GET mentions` → `MentionController@index` | packages/core/routes/api.php:63 | — |
| RTE-18 | `reactions.store` | core | `POST messages/{message}/reactions` → `ReactionController@store` | packages/core/routes/api.php:66 | — |
| RTE-19 | `reactions.destroy` | core | `DELETE messages/{message}/reactions` → `ReactionController@destroy` | packages/core/routes/api.php:67 | — |
| RTE-20 | `extensions.actions` | core | `POST messages/{message}/extensions/{instance}/actions` → `ExtensionActionController@store` | packages/core/routes/api.php:70 | — |
| RTE-21 | `pins.store` | core | `POST messages/{message}/pin` → `PinController@store` | packages/core/routes/api.php:73 | — |
| RTE-22 | `pins.destroy` | core | `DELETE messages/{message}/pin` → `PinController@destroy` | packages/core/routes/api.php:74 | — |
| RTE-23 | `channels.pins` | core | `GET channels/{channel}/pins` → `PinController@index` | packages/core/routes/api.php:75 | — |
| RTE-24 | `reads.store` | core | `POST channels/{channel}/read` → `ReadReceiptController@store` | packages/core/routes/api.php:78 | — |
| RTE-25 | `reads.unread` | core | `GET channels/{channel}/unread` → `ReadReceiptController@unread` | packages/core/routes/api.php:79 | — |
| RTE-26 | `typing.start` | core | `POST channels/{channel}/typing/start` → `TypingController@start` | packages/core/routes/api.php:82 | — |
| RTE-27 | `typing.stop` | core | `POST channels/{channel}/typing/stop` → `TypingController@stop` | packages/core/routes/api.php:83 | — |
| RTE-28 | `presence.online` | core | `GET channels/{channel}/online` → `PresenceController@online` | packages/core/routes/api.php:86 | — |

### forum (18)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| RTE-F-01 | `categories.index` | forum | `GET forum/categories` → `ForumTaxonomyController@categories` | packages/forum/routes/api.php:34 | — |
| RTE-F-02 | `tags.index` | forum | `GET forum/tags` → `ForumTaxonomyController@tags` | packages/forum/routes/api.php:37 | — |
| RTE-F-03 | `topics.store` | forum | `POST forum/topics` → `ForumTopicController@store` | packages/forum/routes/api.php:40 | — |
| RTE-F-04 | `topics.index` | forum | `GET forum/topics` → `ForumTopicController@index` | packages/forum/routes/api.php:43 | — |
| RTE-F-05 | `search` | forum | `GET forum/search` → `ForumSearchController@search` | packages/forum/routes/api.php:48 | — |
| RTE-F-06 | `topics.show` | forum | `GET forum/topics/{slug}` → `ForumTopicController@show` | packages/forum/routes/api.php:51 | — |
| RTE-F-07 | `topics.accept` | forum | `POST forum/topics/{slug}/accept` → `ForumTopicController@accept` | packages/forum/routes/api.php:54 | — |
| RTE-F-08 | `messages.vote` | forum | `POST forum/messages/{id}/vote` → `ForumVoteController@store` | packages/forum/routes/api.php:57 | — |
| RTE-F-09 | `messages.flag` | forum | `POST forum/messages/{id}/flag` → `ForumModerationController@flag` | packages/forum/routes/api.php:64 | — |
| RTE-F-10 | `messages.hide` | forum | `POST forum/messages/{id}/hide` → `ForumModerationController@hide` | packages/forum/routes/api.php:67 | — |
| RTE-F-11 | `messages.restore` | forum | `POST forum/messages/{id}/restore` → `ForumModerationController@restore` | packages/forum/routes/api.php:70 | — |
| RTE-F-12 | `topics.flags` | forum | `GET forum/topics/{slug}/flags` → `ForumModerationController@queue` | packages/forum/routes/api.php:73 | — |
| RTE-F-13 | `flags.resolve` | forum | `POST forum/flags/{id}/resolve` → `ForumModerationController@resolve` | packages/forum/routes/api.php:76 | — |
| RTE-F-14 | `topics.read` | forum | `POST forum/topics/{slug}/read` → `ForumReadStateController@store` | packages/forum/routes/api.php:80 | — |
| RTE-F-15 | `subscriptions.index` | forum | `GET forum/subscriptions` → `ForumSubscriptionController@index` | packages/forum/routes/api.php:86 | — |
| RTE-F-16 | `subscriptions.store` | forum | `POST forum/subscriptions` → `ForumSubscriptionController@store` | packages/forum/routes/api.php:89 | — |
| RTE-F-17 | `subscriptions.update` | forum | `PUT forum/subscriptions` → `ForumSubscriptionController@store` (тот же экшен, upsert) | packages/forum/routes/api.php:92 | — |
| RTE-F-18 | `subscriptions.destroy` | forum | `DELETE forum/subscriptions` → `ForumSubscriptionController@destroy` | packages/forum/routes/api.php:95 | — |

Errors: `ChatomException` рендерится в JSON `{error, message[, reason]}` со status-map
(404/403/429/413/422/400) + `Retry-After` для rate-limit — часть публичного HTTP-контракта
(`packages/core/src/ChatomServiceProvider.php`, `renderChatomException`).

## TBL-* — Таблицы (33 = core 10 + forum 21 + poll 2)

### core (10)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| TBL-01 | `chatom_channels` | core | id(key),panel,type,name,title?,description,avatar_url,created_by(actor),settings json,extra_data json?,frozen bool,last_message_id(ref?),last_message_at,member_count,archived_at,locked_at,softDeletes,timestamps | packages/core/database/migrations/2024_01_01_000001_create_chatom_channels_table.php | — |
| TBL-02 | `chatom_members` | core | id,channel_id(ref),user_id(actor),channel_role,joined_at,left_at,muted_until,last_read_message_id(ref?),last_read_at,unread_count,notifications bool,timestamps; unique(channel_id,user_id) | packages/core/database/migrations/2024_01_01_000002_create_chatom_members_table.php | — |
| TBL-03 | `chatom_messages` | core | id,panel,channel_id(ref),sender_id(actor),type,content json,body text,status,silent bool,reply_to_id/parent_id/thread_root_id/quoted_message_id(ref?),reply_count,client_message_id,reaction_summary json,extra_data json,edited_at,softDeletes,timestamps; unique(channel_id,client_message_id) | packages/core/database/migrations/2024_01_01_000003_create_chatom_messages_table.php | — |
| TBL-04 | `chatom_reactions` | core | id,message_id(ref),user_id(actor),emoji,created_at; unique(message_id,user_id,emoji) | packages/core/database/migrations/2024_01_01_000004_create_chatom_reactions_table.php | — |
| TBL-05 | `chatom_attachments` | core | id,message_id(ref),type,url,size_bytes,name,meta json,timestamps | packages/core/database/migrations/2024_01_01_000005_create_chatom_attachments_table.php | — |
| TBL-06 | `chatom_pins` | core | id,channel_id(ref),message_id(ref),pinned_by(actor),pinned_at; unique(channel_id,message_id) | packages/core/database/migrations/2024_01_01_000006_create_chatom_pins_table.php | — |
| TBL-07 | `chatom_mentions` | core | id,message_id(ref),user_id(actor),created_at; unique(message_id,user_id) | packages/core/database/migrations/2024_01_01_000007_create_chatom_mentions_table.php | — |
| TBL-08 | `chatom_outbox` | core | id,event_id unique,panel,topic,event,payload json,available_at,dispatched_at,attempts,status='pending',timestamps | packages/core/database/migrations/2024_01_01_000008_create_chatom_outbox_table.php | — |
| TBL-09 | `chatom_webhook_endpoints` | core | id,url,events json,signing_secret,is_active,last_triggered_at,failure_count,timestamps | packages/core/database/migrations/2024_01_01_000009_create_chatom_webhook_endpoints_table.php | — |
| TBL-10 | `chatom_webhook_deliveries` | core | id,endpoint_id(ref,FK),event,payload json,status,attempts,next_retry_at,last_error,timestamps | packages/core/database/migrations/2024_01_01_000010_create_chatom_webhook_deliveries_table.php | — |

Follow-up 11-я миграция core (`2024_01_01_000011_add_title_and_locked_at_to_chatom_channels_table.php`) не заводит новую таблицу — добавляет `title`/`locked_at` к `TBL-01` (уже включены в сигнатуру строки).

### forum (21 = 6 panel-таблиц + 15 side-таблиц)

Panel-таблицы `forum_{channels,members,messages,reactions,attachments,mentions}` —
формы `PanelTablesBuilder` (pins off, `panel='forum'`); та же схема, что `TBL-01…07`
(кроме pins), физически — отдельные строки `chatom_forum_*` в БД. Их отдельные ID здесь не
заводятся: столбцовый SSOT — `TBL-01…07`, а panel-инстанцирование — `EXT-02`/`EXT-15`.

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| TBL-F-01 | `chatom_forum_topics` | forum | channel_id PK(FK forum_channels),category_id(FK),slug unique,accepted_message_id?,accepted_at,forum_mode='flat',sort_mode,view_count,pinned_at,closed_at,hot_score,top_score,needs_rerank,score_updated_at,seo_meta json,timestamps | packages/forum/database/migrations/2026_06_30_100001_create_chatom_forum_topics_table.php | — |
| TBL-F-02 | `chatom_forum_categories` | forum | id,parent_id(FK self),slug unique,title,position,config json,timestamps | packages/forum/database/migrations/2026_06_30_100002_create_chatom_forum_taxonomy_tables.php | — |
| TBL-F-03 | `chatom_forum_tags` | forum | id,parent_id(FK self),slug unique,title,type='facet',is_restricted,timestamps | packages/forum/database/migrations/2026_06_30_100002_create_chatom_forum_taxonomy_tables.php | — |
| TBL-F-04 | `chatom_forum_tag_groups` | forum | id,name,parent_tag_id(FK),timestamps | packages/forum/database/migrations/2026_06_30_100002_create_chatom_forum_taxonomy_tables.php | — |
| TBL-F-05 | `chatom_forum_tag_group_members` | forum | tag_group_id+tag_id PK, FK оба | packages/forum/database/migrations/2026_06_30_100002_create_chatom_forum_taxonomy_tables.php | — |
| TBL-F-06 | `chatom_forum_topic_tags` | forum | channel_id+tag_id PK, FK оба | packages/forum/database/migrations/2026_06_30_100002_create_chatom_forum_taxonomy_tables.php | — |
| TBL-F-07 | `chatom_forum_category_tag_rules` | forum | id,category_id(FK),tag_group_id(FK),required,min_count,max_count,exclusive,display_order,timestamps | packages/forum/database/migrations/2026_06_30_100002_create_chatom_forum_taxonomy_tables.php | — |
| TBL-F-08 | `chatom_forum_message_votes` | forum | message_id+member_id PK, vote smallint, timestamps | packages/forum/database/migrations/2026_06_30_100003_create_chatom_forum_vote_tables.php | — |
| TBL-F-09 | `chatom_forum_message_vote_stats` | forum | message_id PK(FK),up_count,down_count,score,wilson,controversy,last_vote_at,needs_rerank,timestamps | packages/forum/database/migrations/2026_06_30_100003_create_chatom_forum_vote_tables.php | — |
| TBL-F-10 | `chatom_forum_topic_user_state` | forum | member_id+channel_id PK(FK),last_seen_post_number,last_read_at,notification_level='normal',timestamps | packages/forum/database/migrations/2026_06_30_100005_create_chatom_forum_read_state_tables.php | — |
| TBL-F-11 | `chatom_forum_subscriptions` | forum | id,member_id,target_type,target_id,level='normal',timestamps; unique(member,target_type,target_id) | packages/forum/database/migrations/2026_06_30_100005_create_chatom_forum_read_state_tables.php | — |
| TBL-F-12 | `chatom_forum_flags` | forum | id,message_id(FK),flagger_member_id,reason,resolved_at,timestamps; unique(message,flagger) | packages/forum/database/migrations/2026_06_30_100006_create_chatom_forum_moderation_tables.php | — |
| TBL-F-13 | `chatom_forum_moderation` | forum | id,message_id(FK),actor,action,reason_code,note,prev_status,new_status,created_at | packages/forum/database/migrations/2026_06_30_100006_create_chatom_forum_moderation_tables.php | — |
| TBL-F-14 | `chatom_forum_member_trust` | forum | member_id PK,level smallint=0,posts_read,replies,likes_received,last_recalc_at,timestamps | packages/forum/database/migrations/2026_06_30_100007_create_chatom_forum_trust_table.php | — |
| TBL-F-15 | `chatom_forum_search_document` | forum | message_id PK(FK),channel_id,category_id,author_id,body_text,created_at | packages/forum/database/migrations/2026_06_30_100008_create_chatom_forum_search_table.php | — |

### poll (2)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| TBL-P-01 | `chatom_poll_extensions` | poll | generic extension child-table (делегат `PanelTablesBuilder::createExtensionTable`) | packages/poll/database/migrations/2026_06_30_000001_create_chatom_poll_extensions_table.php | — |
| TBL-P-02 | `chatom_poll_votes` | poll | id,poll_instance_id(FK poll_extensions cascade),user_id(actor),option_id idx,created_at; unique(poll_instance_id,user_id,option_id) | packages/poll/database/migrations/2026_06_30_000002_create_chatom_poll_votes_table.php | — |

Voice не заводит собственных таблиц (расширяет `chatom_attachments` через `AttachmentProbe`).

## MOD-* — Модели (10, `packages/core/src/Models`, без `Concerns/`)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| MOD-01 | `Channels\Channel` | core | casts settings:array,frozen:bool,last_message_at:datetime,member_count:int,archived_at:datetime,locked_at:datetime; members/messages/pins HasMany | packages/core/src/Models/Channels/Channel.php:36 | — |
| MOD-02 | `Members\ChannelMember` | core | casts channel_role:MemberRole,joined_at/left_at/muted_until/last_read_at:datetime,unread_count:int,notifications:bool; channel BelongsTo | packages/core/src/Models/Members/ChannelMember.php:29 | — |
| MOD-03 | `Messages\Message` | core | casts type:MessageType,content:array,status:MessageStatus,silent:bool,reply_count:int,reaction_summary:array,edited_at:datetime; SoftDeletes; channel BelongsTo, replyTo BelongsTo(Message), reactions/attachments HasMany | packages/core/src/Models/Messages/Message.php:37 | — |
| MOD-04 | `Reactions\Reaction` | core | casts created_at:datetime; message BelongsTo | packages/core/src/Models/Reactions/Reaction.php:22 | — |
| MOD-05 | `Attachments\Attachment` | core | casts type:AttachmentType,size_bytes:int,meta:array; message BelongsTo | packages/core/src/Models/Attachments/Attachment.php:26 | — |
| MOD-06 | `Pins\Pin` | core | casts pinned_at:datetime; channel/message BelongsTo | packages/core/src/Models/Pins/Pin.php:22 | — |
| MOD-07 | `Mentions\Mention` | core | casts created_at:datetime; message BelongsTo | packages/core/src/Models/Mentions/Mention.php:21 | — |
| MOD-08 | `Webhooks\OutboxMessage` | core | casts payload:array,available_at/dispatched_at:datetime,attempts:int | packages/core/src/Models/Webhooks/OutboxMessage.php:29 | — |
| MOD-09 | `Webhooks\WebhookEndpoint` | core | casts events:array,is_active:bool,last_triggered_at:datetime,failure_count:int; deliveries HasMany | packages/core/src/Models/Webhooks/WebhookEndpoint.php:26 | — |
| MOD-10 | `Webhooks\WebhookDelivery` | core | casts payload:array,attempts:int,next_retry_at:datetime; endpoint BelongsTo | packages/core/src/Models/Webhooks/WebhookDelivery.php:29 | — |

Все — `$guarded=[]`, `getTable()` через panel/config map, casts через метод `casts()`.
Трейты `HasChatomKey`/`HasChatomPanel`/`HasExtraData` (`packages/core/src/Models/Concerns/`)
— публичная поверхность расширения, не модели; их подмена — `EXT-02`. Forum panel-модели
(`ForumChannel` и т.д., `packages/forum/src/Models/Panel/`) наследуют `MOD-01…07` через
`HasChatomPanel` — отдельных ID здесь не заводят (тот же паттерн, что `TBL-F-*`).
`PollExtension`/`PollVote` (`packages/poll/src/Models/`) — типовые extension-модели, тоже
без отдельного ID (заводятся вместе с `EXT-04`/`TBL-P-*`).

## ENUM-* — Enum'ы (core 7, forum 5)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| ENUM-01 | `Attachments\AttachmentType: string` | core | Image, Document, Voice, Video | packages/core/src/Enums/Attachments/AttachmentType.php:11 | — |
| ENUM-02 | `ChannelTypes\ChannelAction: string` | core | SendMessage…ManageTags (14 кейсов; **CreateTopic/AcceptAnswer/ManageTags — форумные, доменная утечка**) | packages/core/src/Enums/ChannelTypes/ChannelAction.php:12 | — |
| ENUM-03 | `Members\MemberRole: string` | core | Owner, Moderator, Member, Guest | packages/core/src/Enums/Members/MemberRole.php:11 | — |
| ENUM-04 | `Messages\DeleteScope: string` | core | SelfOnly='self', Everyone | packages/core/src/Enums/Messages/DeleteScope.php:11 | — |
| ENUM-05 | `Messages\MessageStatus: string` | core | Sending, Sent, Delivered, Read, Pending, Hidden | packages/core/src/Enums/Messages/MessageStatus.php:21 | — |
| ENUM-06 | `Messages\MessageType: string` | core | Regular, System, Ephemeral, Error, Deleted | packages/core/src/Enums/Messages/MessageType.php:14 | — |
| ENUM-07 | `Webhooks\WebhookEvent: string` | core | message.created/updated/deleted, channel.created/updated, member.added/removed, reaction.added, message.read | packages/core/src/Enums/Webhooks/WebhookEvent.php:11 | — |
| ENUM-F-01 | `Ranking\ForumFeedSort` | forum | Hot, Top, Latest, New | packages/forum/src/Enums/Ranking/ForumFeedSort.php:22 | — |
| ENUM-F-02 | `Search\ForumSearchSort` | forum | Recent, Relevance | packages/forum/src/Enums/Search/ForumSearchSort.php:24 | — |
| ENUM-F-03 | `Subscriptions\ForumSubscriptionLevel` | forum | Muted, Normal, Tracking, Watching | packages/forum/src/Enums/Subscriptions/ForumSubscriptionLevel.php:19 | — |
| ENUM-F-04 | `Subscriptions\ForumSubscriptionTarget` | forum | Topic, Category, Tag | packages/forum/src/Enums/Subscriptions/ForumSubscriptionTarget.php:18 | — |
| ENUM-F-05 | `Taxonomy\ForumTagType` | forum | Facet, TopicType='topic_type', PseudoCategory='pseudo_category', Workflow, Audience | packages/forum/src/Enums/Taxonomy/ForumTagType.php:20 | — |

## EXC-* — Исключения (19, `packages/core/src/Exceptions`)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| EXC-01 | `ChatomException` | core | `abstract class … extends RuntimeException` — база всех доменных исключений | packages/core/src/Exceptions/ChatomException.php:14 | — |
| EXC-02 | `ActionNotAllowedException` | core | `extends ChatomException` | packages/core/src/Exceptions/ActionNotAllowedException.php:7 | — |
| EXC-03 | `NotAMemberException` | core | `extends ChatomException` | packages/core/src/Exceptions/NotAMemberException.php:7 | — |
| EXC-04 | `RateLimitExceededException` | core | `extends ChatomException` (несёт `Retry-After`) | packages/core/src/Exceptions/RateLimitExceededException.php:11 | — |
| EXC-05 | `Attachments\AttachmentsDisabledException` | core | `extends ChatomException` | packages/core/src/Exceptions/Attachments/AttachmentsDisabledException.php:15 | — |
| EXC-06 | `Attachments\AttachmentTooLargeException` | core | `extends ChatomException` | packages/core/src/Exceptions/Attachments/AttachmentTooLargeException.php:13 | — |
| EXC-07 | `Channels\ChannelNotFoundException` | core | `extends ChatomException` | packages/core/src/Exceptions/Channels/ChannelNotFoundException.php:9 | — |
| EXC-08 | `Channels\DirectChannelsUnsupportedException` | core | `extends ChatomException` | packages/core/src/Exceptions/Channels/DirectChannelsUnsupportedException.php:16 | — |
| EXC-09 | `ChannelTypes\InvalidChannelTypeException` | core | `extends ChatomException` | packages/core/src/Exceptions/ChannelTypes/InvalidChannelTypeException.php:9 | — |
| EXC-10 | `Drivers\StorageDriverUnavailableException` | core | `extends ChatomException` | packages/core/src/Exceptions/Drivers/StorageDriverUnavailableException.php:15 | — |
| EXC-11 | `Extensions\DuplicateExtensionException` | core | `extends ChatomException` | packages/core/src/Exceptions/Extensions/DuplicateExtensionException.php:15 | — |
| EXC-12 | `Extensions\ExtensionInstanceNotFoundException` | core | `extends ChatomException` | packages/core/src/Exceptions/Extensions/ExtensionInstanceNotFoundException.php:16 | — |
| EXC-13 | `Extensions\ExtensionNotInteractiveException` | core | `extends ChatomException` | packages/core/src/Exceptions/Extensions/ExtensionNotInteractiveException.php:17 | — |
| EXC-14 | `Extensions\InvalidExtensionDefinitionException` | core | `extends ChatomException` | packages/core/src/Exceptions/Extensions/InvalidExtensionDefinitionException.php:15 | — |
| EXC-15 | `Extensions\UnknownExtensionException` | core | `extends ChatomException` | packages/core/src/Exceptions/Extensions/UnknownExtensionException.php:15 | — |
| EXC-16 | `Messages\MessageNotFoundException` | core | `extends ChatomException` | packages/core/src/Exceptions/Messages/MessageNotFoundException.php:9 | — |
| EXC-17 | `Messages\MessageRejectedException` | core | `extends ChatomException` (несёт machine-`reason`) | packages/core/src/Exceptions/Messages/MessageRejectedException.php:13 | — |
| EXC-18 | `Panels\UnknownPanelException` | core | `extends ChatomException` | packages/core/src/Exceptions/Panels/UnknownPanelException.php:9 | — |
| EXC-19 | `Reactions\ReactionNotAllowedException` | core | `extends ChatomException` | packages/core/src/Exceptions/Reactions/ReactionNotAllowedException.php:14 | — |

forum/poll/voice — свои исключения только `ForumPanelMisconfiguredException`
(`packages/forum/src/Exceptions/ForumPanelMisconfiguredException.php`) и
`MediaProbeUnavailableException` (`packages/voice/src/Exceptions/MediaProbeUnavailableException.php`);
poll своих исключений не заводит. Отдельные ID не заводятся (2 файла, не core-домен) —
перечислены здесь прозой, полнота держится ревью (см. правило item'а для непронумерованных
классов).

## DRV-* — Реализации драйверов (8, `packages/core/src/Drivers`)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| DRV-01 | `Broadcast\NullBroadcastDriver` | core | `implements BroadcastDriver` (`CON-09`) | packages/core/src/Drivers/Broadcast/NullBroadcastDriver.php:14 | — |
| DRV-02 | `Broadcast\RedisBroadcastDriver` | core | `implements BroadcastDriver` | packages/core/src/Drivers/Broadcast/RedisBroadcastDriver.php:23 | — |
| DRV-03 | `Broadcast\LaravelEchoBroadcastDriver` | core | `implements BroadcastDriver` | packages/core/src/Drivers/Broadcast/LaravelEchoBroadcastDriver.php:27 | — |
| DRV-04 | `Push\NullPushDriver` | core | `implements PushDriver` (`CON-10`) — единственная реализация, FCM/APNs нет | packages/core/src/Drivers/Push/NullPushDriver.php:15 | — |
| DRV-05 | `Search\NullSearchDriver` | core | `implements SearchDriver` (`CON-11`) | packages/core/src/Drivers/Search/NullSearchDriver.php:15 | — |
| DRV-06 | `Search\DatabaseSearchDriver` | core | `final readonly class … implements SearchDriver` | packages/core/src/Drivers/Search/DatabaseSearchDriver.php:32 | — |
| DRV-07 | `Storage\NullStorageDriver` | core | `implements StorageDriver` (`CON-12`) | packages/core/src/Drivers/Storage/NullStorageDriver.php:18 | — |
| DRV-08 | `Storage\FlysystemStorageDriver` | core | `implements StorageDriver` | packages/core/src/Drivers/Storage/FlysystemStorageDriver.php:27 | — |
| DRV-09 | `Presence\Array/Cache/RedisPresenceStore` | core | 3 реализации `PresenceStore` (`CON-20`), тоже driver type у `ChatManager` | packages/core/src/Presence/{ArrayPresenceStore,CachePresenceStore,RedisPresenceStore}.php | — |

Примечание: `PresenceStore` — driver type ChatManager (§10 recon), но физически лежит в
`src/Presence/`, не `src/Drivers/`; строка `DRV-09` агрегирует все три реализации одним ID
(единая ось «presence backend»), а не по файлу — иначе нумерация DRV разошлась бы со счётом
«8 файлов под `Drivers/`» из Validation item'а. Итого физических файлов реализаций-драйверов —
8 (`find packages/core/src/Drivers -name '*.php' | wc -l`) + 3 presence-реализации вне
`Drivers/`.

## EXT-* — Точки расширения (15, из `findings/current-code-surface.md` §10)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| EXT-01 | Драйверы (5 типов) | core | `ChatManager` Manager-pattern; `chatom.drivers.{type}`; runtime `ChatManager::extend()`; fail-fast на неизвестном имени | packages/core/src/ChatManager.php:42 | — |
| EXT-02 | Панели (storage/isolation) | core | abstract `ChatPanelProvider`; config `chatom.panels[]`+`default_panel`; runtime `Chatom::registerPanel()`; `Panel` fluent VO | packages/core/src/Panels/ChatPanelProvider.php:16 | — |
| EXT-03 | Channel types (поведение/policy) | core | `ChannelTypeRegistry::fromConfig` — presets + `chatom.channel_types` override/add | packages/core/src/Support/ChannelTypeRegistry.php:14 | — |
| EXT-04 | Extensions (узлы документа) | core | `ExtensionRegistry::fromConfig` — presets + `chatom.extensions`; `ExtensionTypeDefinition` | packages/core/src/Support/ExtensionRegistry.php:27 | — |
| EXT-05 | Send-pipeline | core | `chatom.pipeline.send_message` (14 пайпов) + `ChannelTypeDefinition.extra_pipes` + `Panel::pipes()/pipeline()`; контракт `MessagePipe` (`CON-17`) | packages/core/config/chatom.php:254 | — |
| EXT-06 | ID-стратегии | core | контракт `IdStrategy` (`CON-04`); `chatom.ids.strategies`+`ids.default`; per-panel `Panel::idStrategy()`; `IdStrategyResolver` | packages/core/src/Schema/IdStrategyResolver.php:16 | — |
| EXT-07 | User resolution | core | контракт `UserResolver` (`CON-05`); `chatom.user.resolver` fallback `AuthUserResolver`; `chatom.user.model` | packages/core/src/Contracts/UserResolver.php:13 | — |
| EXT-08 | Attachment metadata | core | контракт `AttachmentProbe` (`CON-06`), container bind (Null дефолт, voice перебивает `FfprobeAttachmentProbe`) | packages/core/src/Contracts/Attachments/AttachmentProbe.php:23 | — |
| EXT-09 | Presence backend | core | контракт `PresenceStore` (`CON-20`) — тоже driver type `ChatManager` | packages/core/src/Contracts/Presence/PresenceStore.php:13 | — |
| EXT-10 | Модели/таблицы | core | `chatom.models.*` (`CFG-04`), `chatom.table_names.*` (`CFG-03`), per-panel `tables()`/`models()` | packages/core/config/chatom.php:65 | — |
| EXT-11 | Policies | core | `Panel::policies(['channel'=>…,'message'=>…])` + `PanelPolicyResolver`; Gate fallback | packages/core/src/Policies/Panels/PanelPolicyResolver.php:25 | — |
| EXT-12 | Репозитории | core | 6 контрактов `bind()` (не singleton) — swap-seam на не-Eloquent store | packages/core/src/ChatomServiceProvider.php (register(), binds 6 repo-контрактов) | — |
| EXT-13 | Агенты | core | контракты `ChatAgent`/`AgentHandler` (`CON-03`/`CON-01`, handlerKey→handler) — заготовка, реестра хендлеров в core нет | packages/core/src/Contracts/ChatAgent.php:12 | — |
| EXT-14 | Viewer projection | core | `ProvidesViewerProjection` (`CON-15`) на handler'е extension'а; встроенная реализация — `PollHandler` | packages/core/src/Contracts/Extensions/ProvidesViewerProjection.php:32 | — |
| EXT-15 | Schema reuse | core | `PanelTablesBuilder` public `define*`-методы + `createExtensionTable` для пакетов-расширений | packages/core/src/Schema/PanelTablesBuilder.php:26 | — |

## CMD-* — Консольные команды (8 = 7 core + 1 forum)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| CMD-01 | `InstallCommand` | core | `chatom:install {--force}` | packages/core/src/Console/Commands/InstallCommand.php:19 | — |
| CMD-02 | `MakeExtensionCommand` | core | `chatom:make-extension …` (scaffold) | packages/core/src/Console/Commands/MakeExtensionCommand.php:38 | — |
| CMD-03 | `MakePanelCommand` | core | `chatom:make-panel …` (scaffold) | packages/core/src/Console/Commands/MakePanelCommand.php:31 | — |
| CMD-04 | `PanelMigrationsCommand` | core | `chatom:panel:migrations {name} {--force}` | packages/core/src/Console/Commands/PanelMigrationsCommand.php:21 | — |
| CMD-05 | `PruneCommand` | core | `chatom:prune {--days=}` | packages/core/src/Console/Commands/PruneCommand.php:21 | — |
| CMD-06 | `RelayCommand` | core | `chatom:relay {--limit=}` | packages/core/src/Console/Commands/RelayCommand.php:30 | — |
| CMD-07 | `MakePanelCommand`/`MakeExtensionCommand` stubs | core | `stubs/panel/*`, `stubs/extension/*` — публикуемые шаблоны генераторов | packages/core/stubs/{panel,extension}/*.stub | — |
| CMD-F-01 | `RerankTopicsCommand` | forum | `chatom:forum:rerank {--chunk=200}` | packages/forum/src/Console/Commands/RerankTopicsCommand.php:38 | — |

Примечание: `CMD-07` — не отдельная команда, а публикуемые stub-шаблоны, которые
`MakePanelCommand`/`MakeExtensionCommand` разворачивают в консьюмере; заведена отдельной
строкой, т.к. содержимое шаблонов — тоже публичная поверхность (контракт генерируемого кода).

## PUB-* — Publish-теги (2, только core)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| PUB-01 | `chatom-config` | core | `config/chatom.php` → `config_path('chatom.php')` | packages/core/src/ChatomServiceProvider.php:163 | — |
| PUB-02 | `chatom-migrations` | core | `database/migrations` → `database_path('migrations')` | packages/core/src/ChatomServiceProvider.php:167 | — |

forum/poll/voice publish-тегов не заводят (`ForumServiceProvider`/`PollServiceProvider`/`VoiceServiceProvider` без `publishes()`).

## MID-* — Middleware (1)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| MID-01 | `chatom.user` (alias) → `ResolveChatomUser` | core | `final readonly class`; резолвит `Chatable` из запроса в pipeline контроллеров | packages/core/src/Http/Middleware/ResolveChatomUser.php:24 (alias — packages/core/src/ChatomServiceProvider.php:189) | — |

## SP-* — ServiceProvider'ы (4)

| ID | Элемент | Пакет | Сигнатура/значение (сжато) | Источник | Вердикт |
|---|---|---|---|---|---|
| SP-01 | `ChatomServiceProvider` | core | register: mergeConfigFrom, 6 singletons, 6 repo-binds; boot: migrations, middleware alias, routes, policies, event subscribe, exception render, 2 publish-тега, 6 команд | packages/core/src/ChatomServiceProvider.php:70 | — |
| SP-02 | `ForumServiceProvider` | forum | register: merge config, push `forum_topic` в `chatom.channel_types`, push `ForumPanelProvider` в `chatom.panels`; boot: migrations, routes, 3 event-listen, 1 команда; publish-тегов нет | packages/forum/src/ForumServiceProvider.php:35 | — |
| SP-03 | `PollServiceProvider` | poll | register: push `chatom.poll` в `chatom.extensions`; boot: migrations; без config-файла и publish | packages/poll/src/PollServiceProvider.php:29 | — |
| SP-04 | `VoiceServiceProvider` | voice | register: merge config, push `chatom.voice` в `chatom.extensions`, bind `AttachmentProbe`→`FfprobeAttachmentProbe`; boot() отсутствует, миграций нет, publish нет | packages/voice/src/VoiceServiceProvider.php:35 | — |

---

## Числа и как они получены

| Префикс | Что считаем | Команда | Число на 45e14d5 |
|---|---|---|---|
| CON-* | Файлы-интерфейсы `packages/core/src/Contracts` | `find packages/core/src/Contracts -name '*.php'` затем счёт строк (`wc -l`) | 21 |
| FAC-* | Публичные проксирующие методы `Chatom\Chatom` (root manager, за фасадом `Facades/Chatom.php`) | перечисление вручную по `packages/core/src/Chatom.php` (`grep -n 'public function' packages/core/src/Chatom.php` даёт полный список методов класса; из них ровно десять — фасадные прокси на сервисы, полнота проверена построчным сопоставлением с §3 `findings/current-code-surface.md`) | 10 |
| EVT-* | Файлы событий `packages/core/src/Events` | `find packages/core/src/Events -name '*.php'` затем счёт строк (`wc -l`) | 19 |
| CFG-*/CFG-F-*/CFG-V-* | Корневые config-ключи | перечисление вручную по `grep -n "^    '[a-z_]*' =>" packages/core/config/chatom.php` (core, двадцать) + ручной разбор `packages/forum/config/forum.php` (шесть корневых: `panel`,`channel_type`,`creator_role`,`forum_mode`,`forum_modes`,`moderation`) + `packages/voice/config/voice.php` (один: `waveform`); poll config-файла не имеет | 27 (20 core + 6 forum + 1 voice) |
| RTE-*/RTE-F-* | Строки `Route::get/post/patch/put/delete` | `grep -cE` по regex `Route::(get` + четыре альтернативы через regex-OR `patch put delete)` в `packages/core/routes/api.php` → 28; та же команда на `packages/forum/routes/api.php` → 18 | 46 (28 core + 18 forum) |
| TBL-*/TBL-F-*/TBL-P-* | Физические таблицы (миграции `create_*_table`, панельные включены) | Пересчёт по `database/migrations/*` каждого пакета сверкой с колонками `PanelTablesBuilder`: core десять + forum (шесть panel + пятнадцать side) двадцать один + poll два; voice — ноль (расширяет `chatom_attachments`, своих таблиц не заводит) | 33 |
| MOD-* | Файлы моделей `packages/core/src/Models`, без `Concerns/` | `find packages/core/src/Models -name '*.php' -not -path '*/Concerns/*'` затем счёт строк (`wc -l`) | 10 |
| ENUM-*/ENUM-F-* | Файлы enum'ов | `find packages/core/src/Enums -name '*.php'` затем счёт строк → семь; та же команда на `packages/forum/src/Enums` → пять | 12 (7 core + 5 forum) |
| EXC-* | Файлы исключений `packages/core/src/Exceptions` (вкл. базовый `ChatomException`) | `find packages/core/src/Exceptions -name '*.php'` затем счёт строк (`wc -l`) | 19 |
| DRV-* | Файлы реализаций-драйверов под `Drivers/` + presence-реализации вне `Drivers/` | `find packages/core/src/Drivers -name '*.php'` затем счёт строк → восемь; `find packages/core/src/Presence -name '*PresenceStore.php'` затем счёт строк → три (агрегированы последней строкой реестра DRV одной строкой — presence физически вне `Drivers/`) | 8 файлов `Drivers/` + 3 presence-реализации |
| EXT-* | Оси расширения | перечисление вручную по `findings/current-code-surface.md` §10 (таблица «Точки расширения»), сверено построчно с исходниками (`ChatManager`, `ChatPanelProvider`, `ChannelTypeRegistry`, `ExtensionRegistry`, config `pipeline.send_message`, `IdStrategyResolver`, `UserResolver`, `AttachmentProbe`, `PresenceStore`, `chatom.models`/`table_names`, `PanelPolicyResolver`, репо-биндов `ChatomServiceProvider`, `ChatAgent`/`AgentHandler`, `ProvidesViewerProjection`, `PanelTablesBuilder`) — класс без построчной команды подсчёта, т.к. «точка расширения» не файловая единица, а архитектурная ось | 15 |
| CMD-*/CMD-F-* | Файлы консольных команд `Console/Commands/*.php` + шаблоны stub | `find packages -path '*/Console/Commands/*' -name '*.php'` затем счёт строк → семь (core шесть + forum один); плюс последняя строка реестра CMD — публикуемые stub-шаблоны (`find packages/core/stubs -name '*.stub'` затем счёт строк → десять файлов, агрегированы одной строкой как единый генератор-контракт) | 8 команд (7 core+forum + 1 агрегированная строка stubs) |
| PUB-* | `publishes()` вызовы с тегом | `grep -c "publishes(" packages/core/src/ChatomServiceProvider.php` → два; forum/poll/voice — ноль (`grep -c publishes` по их `*ServiceProvider.php` → ноль везде) | 2 |
| MID-* | Файлы `Http/Middleware/*.php` | `find packages -path '*/Http/Middleware/*' -name '*.php'` затем счёт строк (`wc -l`) | 1 |
| SP-* | Файлы `*ServiceProvider.php` (по одному на пакет) | `find packages -maxdepth 3 -iname '*ServiceProvider.php'` затем счёт строк (`wc -l`) | 4 |

## Поправки к recon

- **RTE (core).** `findings/current-code-surface.md` §6 заголовком заявляет «26 роутов»; фактически
  `grep -cE '^\s*Route::(get|post|patch|put|delete)' packages/core/routes/api.php` → **28**
  (уже зафиксировано D12; здесь — повторное воспроизведение на исполнении item'а). Таблица §6
  того же файла перечисляет ровно 28 строк — расхождение только в заголовке раздела, не в теле.
- **EXC (core).** Заголовок §1 того же файла пишет «база + 19 доменных» (=20 файлов);
  фактически `find packages/core/src/Exceptions -name '*.php' | wc -l` → **19** (база
  `ChatomException` уже включена в счёт, не добавляется сверху; зафиксировано D12).
- **CFG.** Recon §5 не декларирует явное число «корневых ключей» для forum/voice (только
  перечисляет прозой). Артефакт впервые формализует их как root-level count (forum 6, voice 1) —
  это НЕ расхождение с recon (recon не заявлял числа), а восполнение пробела, обязательного по
  Implementation Rules item'а («каждый префикс несёт число»).
- **DRV/EXT.** Recon §10 перечисляет 15 осей расширения текстом без сквозной нумерации;
  артефакт присваивает им ID `EXT-01…15` без изменения содержания — построчная сверка совпадает.

---

**Строка в `## 6. Update Log` плана** — вносится закрывающей бухгалтерией item'а (§8 протокола
plan-exec), не этим артефактом.
