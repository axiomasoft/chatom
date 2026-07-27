# Ref: чат/тред-системы — внешний research для chatom API-freeze

Дата обращения ко всем URL: **2026-07-26** (если не отмечено иначе). Непроверенное помечено [UNVERIFIED].
Метод: параллельный RAG-обход официальных доков (WebFetch) + точечный WebSearch. Контекст-приёмник:
chatom = универсальный движок тредов/сообщений (core → feature-пакеты → консьюмер), PostgreSQL/MySQL,
REST + broadcasting, keyset-пагинация, денормализация last_message, outbox (бриф `brief/00-brief.md`).

---

## 1. Matrix / Synapse

Спека Matrix v1.19 (текущая на дату обращения).

### (а) Модель данных
- Комната = **DAG событий**: событие несёт `prev_events` (родители, частичный порядок); новое событие ссылается на все листья DAG. — https://spec.matrix.org/latest/server-server-api/ (PDUs, 2026-07-26)
- ClientEvent: `event_id`, `type`, `sender`, `origin_server_ts`, `content`, `room_id`, `unsigned`; **state events** отличаются наличием `state_key`. `m.room.message` типизируется `msgtype` (`m.text`, `m.image`, `m.file`…). — https://spec.matrix.org/latest/client-server-api/ (2026-07-26)
- **Room versions** управляют форматом событий, state resolution, auth/redaction-правилами (v2 — State Res v2, v6 — auth rules, v11 — redaction, v12 — state res; default v12). — https://spec.matrix.org/latest/rooms/ (2026-07-26)
- **Event ID по версиям комнат**: v1–v2 sender-assigned; v3 — хэш события; v4+ — URL-safe base64 от хэша. — https://spec.matrix.org/latest/rooms/ (2026-07-26)
- **Redaction** — «the only way to alter history»: `PUT /rooms/{roomId}/redact/{eventId}/{txnId}`; после redaction сохраняются `event_id`, `type`, `sender`, `origin_server_ts`, `room_id`, контент вычищается. — https://spec.matrix.org/latest/client-server-api/ (2026-07-26)
- **Relations**: `m.relates_to` c `rel_type`: `m.annotation` (реакции), `m.replace` (правки), `m.thread`, `m.reference`; серверные агрегации — в `unsigned.m.relations`. — https://spec.matrix.org/latest/client-server-api/ (2026-07-26)

### (б) Пагинация истории
- `GET /_matrix/client/v3/rooms/{roomId}/messages`: `from`, `to`, `dir=b|f`, `limit`, `filter`; ответ `start`/`end`/`chunk[]`; **отсутствие `end` = конца истории** (нет отдельного флага). — https://spec.matrix.org/latest/client-server-api/ (2026-07-26)
- Связка со `/sync`: `next_batch`, `timeline.prev_batch` (догрузка истории до окна sync), флаг `limited`; токены sync и /messages совместимы — бесшовный переход от инкрементального sync к пагинации. — там же (2026-07-26)
- Federation backfill: `GET /_matrix/federation/v1/backfill/{roomId}` (`v` + `limit`); `POST .../get_missing_events/{roomId}` — BFS по `prev_events`. — https://spec.matrix.org/latest/server-server-api/ (2026-07-26)

### (в) Read-state
- **`m.receipt`** — ephemeral; типы `m.read` (публичный, федерируется) и `m.read.private` (не виден другим); `POST /rooms/{roomId}/receipt/{receiptType}/{eventId}`. — https://spec.matrix.org/latest/client-server-api/ (2026-07-26)
- **`m.fully_read`** marker — персистентно в account data; `POST /rooms/{roomId}/read_markers`. — там же (2026-07-26)
- Счётчики в `/sync`: `unread_notifications` = `notification_count` + `highlight_count` (mentions отдельно); `unread_thread_notifications` — per thread. — там же (2026-07-26)
- `m.read.private` стабилизирован в v1.4 (MSC2285). — https://spec.matrix.org/v1.4/changelog/ (2026-07-26)

### (г) Треды
- Тред — **relation, не сущность**: `m.relates_to {rel_type: "m.thread", event_id: <корень>}`; корнем может быть любое событие. Стабилизировано в v1.4 (MSC3440). — https://spec.matrix.org/latest/client-server-api/ , https://spec.matrix.org/v1.4/changelog/ (2026-07-26)
- Fallback: реплики дублируют `m.in_reply_to` с `is_falling_back: true` — старые клиенты видят обычные ответы. — https://spec.matrix.org/latest/client-server-api/ (2026-07-26)
- Список тредов: `GET /_matrix/client/v1/rooms/{roomId}/threads`. — там же (2026-07-26)
- **Threaded receipts**: `thread_id` в receipt; `"main"` = основной timeline (MSC3771/3773, стабильно с v1.4). — там же (2026-07-26)

### (д) Публичный контракт и версионирование
- Спека — `vX.Y` (текущая v1.19): X — ломающее, Y — совместимое. — https://spec.matrix.org/latest/ (2026-07-26)
- **Endpoint'ы версионируются индивидуально**: «/v3/sync can get deprecated in favour of /v4/sync without affecting /v3/profile at all». — там же (2026-07-26)
- Deprecation — 3 шага: stable→deprecated (MSC) → удаление через ~1 версию спеки другим MSC → deprecated обязателен, пока рекламируется версия, где он ещё есть. — там же (2026-07-26)
- Room versions версионируются отдельно от спеки: контракт формата данных заморожен в комнате, не в версии сервера. — https://spec.matrix.org/latest/rooms/ (2026-07-26)
- Частота релизов спеки (исторически ~квартальная) — [UNVERIFIED]. Synapse-специфика (внутренняя схема, stream ordering) не обходилась.

### (е) Заимствования для chatom
1. **Read-state тремя механизмами**: receipts per (channel, user, thread_id nullable/'main', message_id, visibility public|private) + персистентный fully-read marker per (channel, user) + денормализованные `notification_count`/`highlight_count` (mentions отдельно) per channel и per thread.
2. **Токен-пагинация в стиле /messages + связка с realtime**: `from/to/dir/limit`, непрозрачные `start`/`end`; отсутствие `end` = конец; те же токены как `prev_batch` в realtime-ответах — закрывает gap между WebSocket-подпиской и историей.
3. **Threads/reactions как relations**: единая таблица `message_relations (message_id, target_id, rel_type: thread|annotation|replace|reference)` + серверные агрегации в ресурсе; правки как replace-событие (аудит), удаление — redaction-паттерн (каркас строки сохраняется — стабильные курсоры).
4. **Версионирование по-матричному**: `schema_version` данных канала (аналог room version) + `/chatom/v1/...` с политикой «endpoint версионируется индивидуально, deprecated живёт ≥1 minor».

---

## 2. GetStream Chat

### (а) Модель данных
- **Channel** = пара `type:id` (`cid`); id ≤64 символов; либо явный id (маппинг на сущность), либо **distinct channel** (id = хэш списка members; «You cannot add members for channels created this way, but members can be removed»). Custom fields ≤5KB. — https://getstream.io/chat/docs/php/creating_channels/ (2026-07-26)
- **Member vs Watcher**: «a watcher is a temporary, real-time subscription to updates, while a member is a persistent association with the channel»; `channel.watch()` = get-or-create + полный state. — https://getstream.io/chat/docs/php/watch_channel/ (2026-07-26)
- **Message**: id ≤255 (клиент может задавать сам); `type` ∈ regular/ephemeral/system/reply/deleted/error; attachments — массив объектов (≤30, суммарно ≤5KB): `{type, asset_url, thumb_url, title, text, +custom}`; custom fields ≤5KB; silent messages подавляют push. — https://getstream.io/chat/docs/php/send_message/ (2026-07-26)
- **Reaction**: `type` + `user_id`, «each user can have one reaction of each type per message»; `score` (default 1, кумулятив clap×25); custom ≤1KB; `enforce_unique=true`. Агрегаты на message: `reaction_counts`, `reaction_scores`, `reaction_groups` (count, sum, first/last_reaction_at), `latest_reactions` (10), `own_reactions`. — https://getstream.io/chat/docs/php/send_reaction/ (2026-07-26)

### (б) Пагинация
- **Messages — keyset по id**: `id_lt/id_gt/id_lte/id_gte/id_around` + `limit`; «ID-based pagination... improves performance and prevents issues when the message list changes while paginating». `created_at_before/after` для PHP SDK — [UNVERIFIED]. — https://getstream.io/chat/docs/php/channel_pagination/ (2026-07-26)
- Members/Watchers — offset: limit ≤300, offset ≤10 000. — там же (2026-07-26)
- **Query Channels**: фильтры Mongo-стиля (`members: {$in}`, `type`, `cid`, `last_message_at`), sort по `last_message_at`/`last_updated` desc; **limit/offset** (limit ≤30, default 10; offset ≤1000); вложенные `message_limit` ≤300, `member_limit` ≤100. — https://getstream.io/chat/docs/php/query_channels/ (2026-07-26)

### (в) Read-state
- Read state — **атрибут member'а**: «the read state for all members is included in the response» (user + last read ts + unread count). — https://getstream.io/chat/docs/php/unread/ (2026-07-26)
- API: `markRead()`, **mark unread** (сброс позиции на конкретное сообщение), mark all read; доступно server-side по user_id. — там же (2026-07-26)
- Счётчики двух уровней: user-level (total unread, channels with unread, unread threads, unread mentions) и channel-level; «Unread counts are first fetched when a user connects. After that they are updated by events». — там же (2026-07-26)

### (г) Треды
- Reply = message с `parent_id`; `show_in_channel` (default false); на родителе `reply_count`; replies **не входят** в обычный channel query — отдельный `getReplies(parent_id, ...)` с keyset. Инлайн-цитата без треда — `quoted_message_id`. Thread response: `thread_participants` + `participant_count`. — https://getstream.io/chat/docs/php/threads/ (2026-07-26)
- **Threads 2.0 / queryThreads**: тред как first-class объект списка «мои треды» (parent, participants, latest replies, per-thread unread); сортировка «unread replies first, sorted by the latest reply timestamp desc»; **cursor через `next` token**; `partialUpdateThread` (custom title и т.п.). — https://getstream.io/chat/docs/node/threads/ (2026-07-26); анонс https://getstream.io/blog/introducing-threads/ [UNVERIFIED]

### (д) Публичный контракт
- **Channel types = preset-конфиги**: messaging, livestream, team, gaming, AI; каждый тип = «good default permission policies» + набор фич; кастомные типы наследуют от messaging (commerce как текущий пресет — [UNVERIFIED]). — https://getstream.io/chat/docs/php/channel_features/ (2026-07-26)
- **Roles & permissions**: «is Subject A allowed to perform Action B on Resource C»; роли user/guest/anonymous/admin + channel_member/channel_moderator, ≤25 кастомных; grants на скоупах app → channel type → channel; ownership-грани («Update Own Message»). Ключевое: «permissions checking only happens on the client-side calls. Server-side allows everything». — https://getstream.io/chat/docs/php/chat_permission_policies/ (2026-07-26)
- **Rate limits в контракте**: per endpoint × per platform, окно 1 мин; user cap 60 req/min/endpoint; заголовки `X-RateLimit-Limit/-Remaining/-Reset`; 429 + `Retry-After`; интроспекция `getRateLimits()`. — https://getstream.io/chat/docs/php/rate_limits/ (2026-07-26)
- Версионирование: SDK — SemVer с deprecation-окнами [UNVERIFIED детали]; версионирование REST-endpoint'ов в обойдённых доках не описано [UNVERIFIED].

### (е) Заимствования для chatom
1. **Read-state в membership**: `last_read_at` + `last_read_message_id` + денормализованный `unread_count` в `channel_members`; «mark unread» (сброс позиции) — дешёвая фича при такой схеме.
2. **Двухрежимная пагинация в контракте явно**: messages — keyset по id (`id_lt/id_gt/id_around` на сортируемом ULID/snowflake PK); списки каналов — limit/offset с обязательным фильтром членства.
3. **Треды без отдельной таблицы messages**: `parent_id` + `show_in_channel` + `reply_count` на родителе; отдельная таблица `threads` только для «мои треды» (Threads-2.0-список: unread-first, cursor).
4. **Channel types как permission/feature presets в config**: `config/chatom.php` → типы каналов = массивы features + grants (роль → действия, скоупы app/type/channel, ownership-модификаторы); фасад-вызовы = server-side bypass. Капы (5KB custom data, 30 attachments, offset ≤1000) — защита контракта, зашить аналоги в config + FormRequest.

---

## 3. Rocket.Chat

### (а) Модель данных: rooms / subscriptions / messages
- **rooms**: `t` — тип (`c` public / `p` private / `d` direct / `l` livechat, `v` VoIP); `msgs` — денормализованный счётчик сообщений; `usersCount`; **`lastMessage` — целый объект последнего сообщения денормализован в room** + `lm` (ts последнего сообщения); `prid` — parent room ID (discussions); `ro`, `archived`, `broadcast`, `teamId`. — https://developer.rocket.chat/v1-api/apidocs/room (2026-07-26)
- **subscriptions** (связка user+room, per-user состояние): `rid` + `u`; `t` продублирован (денормализация для списка без join); **`unread`** — «Number of unread messages in the subscription»; `alert` (bool подсветки); `ls` — last seen, `lr` — last read; `open` (видимость в списке), `f` (favorite); per-user notification prefs (`desktopNotifications`, `mobilePushNotifications`, `userMentions`, `groupMentions`). — https://github.com/RocketChat/developer-docs/blob/master/reference/api/schema-definition/subscriptions.md (2026-07-26)
- **messages**: `rid`, `ts`, `msg`, `t` — тип (обычные и системные в одной коллекции), `editedAt/editedBy`, `mentions[]`; **`u` — денормализованный автор** (`_id`, `username`, `name`); `reactions` — объект emoji→`{usernames[]}` — https://github.com/RocketChat/Rocket.Chat/blob/develop/packages/core-typings/src/IMessage/IMessage.ts ; `attachments[]`. — https://github.com/RocketChat/developer-docs/blob/master/reference/api/schema-definition/message.md (2026-07-26)

### (б) Пагинация истории
- `GET /api/v1/channels.history`: `latest` (default now), `oldest`, `count` (default 20), `offset` (default 0, вторичен), `inclusive` (default false), `unreads`, `showThreadMessages` — **date-range + count**, newest-first [UNVERIFIED: сортировка выведена из примера ответа]. — https://github.com/RocketChat/developer-docs/blob/master/reference/api/rest-api/endpoints/rooms/channels-endpoints/get-channel-history.md (2026-07-26)
- Realtime `loadHistory(roomId, endTs|null, limit, lastSeen)` → `messages` + **`unreadNotLoaded`** (сколько непрочитанных не вошло). — https://martinschoeler.github.io/docs/developer-guides/realtime-api/method-calls/load-history/ (зеркало старых офиц. доков, 2026-07-26)
- Канонический паттерн — keyset по timestamp («до latest, count штук»), не page/offset.

### (в) Read-state
- Read-state живёт **в subscription**, не в messages: `unread` + `ls` + `alert` — один SELECT по subscriptions отрисовывает весь список комнат с бейджами. — схема subscriptions выше (2026-07-26)
- `POST /api/v1/subscriptions.read` (`rid` + опц. `readThreads`) — сброс unread-счётчика подписки. — https://developer.rocket.chat/reference/api/rest-api/endpoints/statistics/subscriptions-endpoints/mark-channel-as-read (2026-07-26)
- «First unread» клиент вычисляет из `ls` (первое сообщение `ts > ls`); `unreadNotLoaded` поддерживает баннер «N непрочитанных выше». [UNVERIFIED: точная клиентская формула — из поведения]

### (г) Треды: ДВА механизма
1. **Threads (in-room)**: `tmid` на message (id корневого сообщения); на родителе денормализованы `tcount` и `tlm` (ts последнего reply). API: `chat.getThreadMessages`, `chat.syncThreadMessages`, `chat.syncThreadsList`. — message-схема выше; https://developer.rocket.chat/apidocs/get-thread-messages (2026-07-26)
2. **Discussions**: полноценная **отдельная room** с `prid` (parent room ID); по REST — тип `p`, отличие от private group только в наличии `prid`. — https://developer.rocket.chat/apidocs/create-discussion , https://docs.rocket.chat/docs/discussions (2026-07-26)

### (д) Публичный контракт
- REST: единый префикс `/api/v1/*`; auth `X-Auth-Token` + `X-User-Id`; конверт `{"success": true, ...}`. — https://developer.rocket.chat/apidocs (2026-07-26)
- Realtime: DDP/websocket депрекейтится в пользу REST — legacy-DDP методы с warning до v9.0.0; `API_Use_REST_For_DDP_Calls` удалена. — https://github.com/RocketChat/Rocket.Chat/releases/tag/8.5.0 (2026-07-26)
- Deprecation-паттерн: живёт с warning ≥1 major, удаление в следующем major (пример: `banners.getnew` удалён в 8.0.0). — https://newreleases.io/project/github/RocketChat/Rocket.Chat/release/8.0.0 (2026-07-26)

### (е) Заимствования для chatom
1. **Membership-строка = read-state + UI-state** (главное): `chatom_memberships` — `unread_count`, `last_seen_at`, `alert`, `is_favorite`, `hidden`, notification prefs; `POST /channels/{id}/read` (+ `read_threads`).
2. **Денормализация на channel**: `last_message_id` (FK, не копия объекта) + `last_message_at` (non-nullable, default = created_at — cursor-ключ!) + `messages_count` + `members_count`.
3. **История — date/id-based keyset**: `?before=<ts|id>&count=N` (+ `inclusive`), newest-first, в ответе `unread_not_loaded`.
4. **Треды: `thread_id` (аналог tmid) + `thread_replies_count`/`thread_last_reply_at` на родителе**; discussions (под-канал с `parent_channel_id`) — не реализовывать сейчас, но зарезервировать nullable `parent_channel_id` в channels.
5. Реакции — не объект-в-документе, а таблица `chatom_reactions (message_id, emoji, user_id)` с unique-ключом; агрегат в API — в форме «emoji → users».

---

## 4. Discord API

Примечание: `discord.com/developers/docs/*` 301-редиректит на `docs.discord.com/developers/*` (проверено 2026-07-26).

### (а) Модель данных
- **Snowflake** — 64-bit: биты 63–22 timestamp (мс от Discord Epoch 1420070400000), 21–17 worker (5 бит), 16–12 process (5 бит), 11–0 increment (12 бит); **сортируемы по времени**; в JSON — **всегда строки** («to prevent integer overflows in some languages»). — https://docs.discord.com/developers/reference (2026-07-26)
- Иерархия guild → channel (`guild_id`, `parent_id` — категория или родитель треда) → message (`channel_id`). — https://docs.discord.com/developers/resources/channel (2026-07-26)
- **Channel types — единый int-enum на всё**: `GUILD_TEXT=0`, `DM=1`, `GROUP_DM=3`, `GUILD_CATEGORY=4`, `ANNOUNCEMENT_THREAD=10`, `PUBLIC_THREAD=11`, `PRIVATE_THREAD=12`, `GUILD_FORUM=15`, `GUILD_MEDIA=16`… Треды и DM — те же channel'ы. — там же (2026-07-26)
- Member vs user: user глобален; guild member — обёртка членства; thread member — отдельный объект (`id`, `user_id`, `join_timestamp`, `flags` нотификаций). — там же (2026-07-26)

### (б) Пагинация
- `GET /channels/{id}/messages`: `around`/`before`/`after` (snowflake) + `limit` (1–100, default 50); «mutually exclusive, only one may be passed at a time»; результат newest-first. — https://docs.discord.com/developers/resources/message (2026-07-26)
- Это keyset по snowflake-курсору (ID монотонен по времени); offset не используется нигде.

### (в) Read-state
- В публичном (bot) API — только `last_message_id` на channel; per-user read state **отсутствует**. — https://docs.discord.com/developers/resources/channel (2026-07-26)
- Подтверждение: read_state для ботов выпилен, ack-endpoint отдаёт 401 ботам. — https://github.com/discord/discord-api-docs/issues/13 , https://github.com/discord/discord-api-docs/pull/115 (2026-07-26)
- Клиентская модель (per-channel `last_acked_message_id` + `mention_count`) — только в недокументированном user-API. — https://luna.gitlab.io/discord-unofficial-docs/ [UNVERIFIED точная схема] (2026-07-26)
- Вывод-паттерн: unread = `channel.last_message_id > read_state.last_read_message_id` — сравнение двух snowflake, O(1) без COUNT; mention_count инкрементится отдельно.

### (г) Треды
- Треды — «temporary sub-channels», **переиспользуют channel object** (типы 10/11/12). — https://docs.discord.com/developers/topics/threads (2026-07-26)
- **Thread metadata**: `archived`, `auto_archive_duration` (60/1440/4320/10080 мин), `archive_timestamp`, `locked`, `invitable`; автоархив по неактивности; сообщение авто-разархивирует, если не locked. — https://docs.discord.com/developers/resources/channel , /topics/threads (2026-07-26)
- **Starter message**: тред из сообщения — «the created thread and the message it was started from will share the same id». — /topics/threads (2026-07-26)
- Счётчики: `message_count` (декрементится при удалении) vs `total_message_sent` (нет); `member_count` — approximate, cap 50. — там же (2026-07-26)

### (д) Публичный контракт
- **Версия в пути** `/api/v{N}`; lifecycle: v10/v9 Available; v8–v6 Deprecated (v6 default); ≤v5 Discontinued → «400 Bad Request». Трёхступенчато: Available → Deprecated → Discontinued. — https://docs.discord.com/developers/reference (2026-07-26)
- **Gateway**: dispatch-события `MESSAGE_CREATE/UPDATE/DELETE/DELETE_BULK`, `MESSAGE_REACTION_ADD/REMOVE/REMOVE_ALL/REMOVE_EMOJI`, `TYPING_START`, `THREAD_MEMBER(S)_UPDATE`; **intents** — bitwise opt-in (`GUILD_MESSAGES=1<<9`, `MESSAGE_CONTENT=1<<15` privileged). — https://docs.discord.com/developers/topics/gateway (2026-07-26)
- **Permissions**: bitfield «stored in a variable-length integer serialized into a string»; расчёт слоями: @everyone guild → роли (OR) → overwrite @everyone канала → overwrites ролей → overwrite member'а; `ADMINISTRATOR` обходит всё; overwrite = `{id, type: role|member, allow, deny}` (allow/deny/inherit). `SEND_MESSAGES_IN_THREADS` — отдельный флаг. — https://docs.discord.com/developers/topics/permissions (2026-07-26)

### (е) Заимствования для chatom
1. **Keyset `before/after/around` + `limit` (max 100, default 50)** по сортируемому ID; взаимоисключаемость в FormRequest; `around` = union двух keyset-запросов; PK bigint snowflake/ULID + индекс `(channel_id, id)`.
2. **Thread = channel специального типа**: `type` enum + `parent_id` self-FK в channels; thread-поля — nullable-группа/JSON `thread_metadata`; membership треда — та же таблица; starter message — явная колонка `starter_message_id` (трюк thread.id==message.id несовместим с auto-increment).
3. **Read-state**: `(channel_id, user_id, last_read_message_id, mention_count)` + `last_message_id` на канале: unread-флаг = сравнение двух ID; `POST /channels/{id}/ack {message_id}`.
4. **Контракт**: ID в JSON — строки; `/api/chatom/v1` + lifecycle available/deprecated/discontinued; permission overwrites `{allow, deny}`-битфилды строками; события по Discord-словарю (`MessageCreated`, `ReactionAdded`); intents → конфиг-опции подписки broadcast-каналов.

---

## 5. Slack API

Примечание: `api.slack.com/*` 302-редиректит на `docs.slack.dev` (проверено 2026-07-26).

### (а) Модель данных
- **Conversation — унифицированная абстракция**: «Public channels, private channels, DMs... They're all conversations!» — одно семейство методов `conversations.*`. — https://docs.slack.dev/apis/web-api/using-the-conversations-api (2026-07-26)
- Тип — boolean-флаги: `is_channel`, `is_group`, `is_im`, `is_mpim`, `is_private`, `is_shared`. — https://docs.slack.dev/reference/methods/conversations.info (2026-07-26)
- **`ts` как ID сообщения**: «essentially the ID of the message, guaranteed unique within the context of a channel» (вид `1593473566.000200`), сортируем внутри канала. — https://docs.slack.dev/messaging/retrieving-messages (2026-07-26)
- Каверза: «You cannot rely on a private shared channel's unique ID remaining constant during its entire lifetime». — using-the-conversations-api (2026-07-26)

### (б) Пагинация
- **Cursor-based**: `response_metadata.next_cursor`; пустой курсор = конец; **о конце нельзя судить по числу результатов — только по курсору**; рекомендация 100–200/страница; `limit` max 1000 «subject to change and may vary per method». — https://docs.slack.dev/apis/web-api/pagination (2026-07-26)
- `conversations.history`: `cursor` + `oldest` (default 0) / `latest` (default now) / `inclusive` + `limit` (default 100/max 999) + `has_more` — cursor- и time-based выборки сосуществуют. — https://docs.slack.dev/reference/methods/conversations.history (2026-07-26)
- С 2025-05-29 новые не-Marketplace-приложения: history/replies — 1 req/min, limit=15. — там же + https://docs.slack.dev/apis/web-api/rate-limits (2026-07-26)

### (в) Read-state
- **`conversations.mark`** — «Sets the read cursor in a channel» (`channel` + `ts`); курсор персистится и «broadcasts to all active connections for the calling user» (мультидевайс-синк); рекомендация — дебаунс ~5 сек при скролле. — https://docs.slack.dev/reference/methods/conversations.mark (2026-07-26)
- `last_read`, `unread_count`, `unread_count_display` — в `conversations.info`. — https://docs.slack.dev/reference/methods/conversations.info (2026-07-26)
- `unread_count` — все; `unread_count_display` — «messages people care about» (без служебных joined/left). — анонс @slackapi https://twitter.com/slackapi/status/562757573787791360 [UNVERIFIED в актуальных доках]

### (г) Треды
- **thread_ts-модель**: reply несёт `thread_ts` = `ts` родителя; `thread_ts == ts` → родитель, иначе reply; у reply есть `parent_user_id`. — https://docs.slack.dev/messaging/retrieving-messages , https://docs.slack.dev/reference/methods/conversations.replies/ (2026-07-26)
- **Денормализация на родителе**: `reply_count`, `latest_reply`, `reply_users`, `subscribed`; родитель хранит `thread_ts` даже после удаления всех reply. — там же (2026-07-26)
- `conversations.replies`: ответ = родитель + все reply; cursor + `oldest/latest/inclusive`. — conversations.replies (2026-07-26)
- **Плоские треды**: nesting запрещён — reply только на родителя. — https://docs.slack.dev/messaging/ (2026-07-26)
- **Broadcast reply**: `reply_broadcast=true` — в канал уходит референс (subtype `thread_broadcast`), не копия. — там же (2026-07-26); UI-имя `also_send_to_channel` [UNVERIFIED — в API это `reply_broadcast`]

### (д) Публичный контракт
- **Events API**: HTTP POST JSON; `url_verification` challenge; ответ 2xx за 3 сек; **retry 3×: сразу / 1 мин / 5 мин**; заголовки `x-slack-retry-num`, `x-slack-retry-reason`; envelope с глобальным `event_id`, `event_time`; лимит 30 000/workspace/app/60 мин → `app_rate_limited`; авто-отключение при >95% ошибок за 60 мин. — https://docs.slack.dev/apis/events-api (2026-07-26)
- **Ephemeral**: `chat.postEphemeral` — видно только адресату, не персистится, доставка не гарантирована; поддерживает `thread_ts`. — https://docs.slack.dev/reference/methods/chat.postEphemeral (2026-07-26)
- **Block Kit**: структурированный JSON-контент (section/header/divider/image/input/context/actions + rich_text; `mrkdwn`/`plain_text`); ≤50 blocks в сообщении; top-level `text` — accessibility-fallback. — https://docs.slack.dev/block-kit (2026-07-26)
- **Rate limits**: 4 тира per method × workspace × app (T1 1+/min … T4 100+/min); 429 + `Retry-After`; спец-лимит постинга **1 msg/sec per channel** (с burst). — https://docs.slack.dev/apis/web-api/rate-limits (2026-07-26)
- **Версионирование: URL-версий нет** — «HTTP RPC-style methods» `slack.com/api/METHOD_FAMILY.method`; эволюция новыми семействами методов (`channels.*`/`groups.*`/`im.*` → `conversations.*`), а не `/v2/`. — https://docs.slack.dev/apis/web-api/ (2026-07-26)

### (е) Заимствования для chatom
1. **Единая таблица conversations + type-enum вместо зоопарка сущностей**: один набор REST `/conversations/*` (или `/channels/*`) на public/private/dm/group_dm; DM — та же conversation с membership-ограничением.
2. **thread_ts → `thread_root_id` (nullable FK) + денормализация на родителе** (`reply_count`, `latest_reply_at`); плоские треды (проверка «родитель сам не reply» в Action); `GET /messages/{id}/replies` = родитель + reply; broadcast-reply — флаг-референс.
3. **Cursor-контракт `{data, meta: {next_cursor}}`**: пустой курсор = конец (клиент не судит по count); `oldest/latest/inclusive` для time-range; `limit` в config.
4. **Read-cursor, не per-message-флаги**: `last_read_message_id`/`last_read_at` в membership; `POST /conversations/{id}/mark`; два счётчика — `unread_count` и `unread_count_display` (без system-сообщений); после mark — broadcast на приватный канал юзера.
5. **Events-контракт для chatom-webhooks**: глобальный `event_id` + retry 3×(0/1min/5min) + `retry-num`-заголовок + circuit-breaker отключения подписки — поверх transactional outbox.

---

## 6. Signal protocol (серверная проекция)

### (а) Серверная модель
- Сервер хранит для пользователя публичные identity key, signed prekey (+подпись), пул one-time prekeys; «Bob only needs to upload his identity key to the server once»; OPK «provide ... and then delete it» — одноразовый, атомарное изъятие; при исчерпании bundle выдаётся без OPK (деградация forward secrecy). — https://signal.org/docs/specifications/x3dh/ (2026-07-26)
- Очереди: сервер «can store messages from Alice to Bob which Bob can later retrieve» — транзитное хранение ciphertext. — там же (2026-07-26)
- **Device list per account (Sesame)**: «a record of all users and devices»; **mailbox per device**; при отправке сервер возвращает дельту device list. — https://signal.org/docs/specifications/sesame/ (2026-07-26)
- **Нет истории после доставки**: «messages are removed from the mailbox when fetched» — сервер буфер, не архив. — там же (2026-07-26)
- Double Ratchet — целиком клиентский; для сервера payload = opaque ciphertext. — https://signal.org/docs/specifications/doubleratchet/ (2026-07-26)
- Trust model: сервер потенциально враждебен; нужен rate-limit на выдачу OPK (drain-атака). — https://signal.org/docs/specifications/x3dh/ (2026-07-26)

### (б) Что сервер НЕ знает
- Содержимое — всегда ciphertext. **Sealed sender**: сервер видит только получателя и 96-битный delivery token (производный от profile key получателя); sender certificate зашифрован к получателю; timing/IP-метаданные остаются. — https://signal.org/blog/sealed-sender/ (2026-07-26)
- Контакт-граф: private contact discovery в SGX enclave + ORAM — сервер не узнаёт адресную книгу. — https://signal.org/blog/private-contact-discovery/ (2026-07-26)

### (в) Очередь доставки → импликации
- Сообщение в этой модели — **запись очереди, а не вечная строка**: `(recipient_device_id, ciphertext, envelope_type, queued_at)`, умирает по ack. Для chatom: retention — **политика** (persistent history vs transient queue), не константа схемы.

### (г) Группы server-side
- **Groups v2**: «the Signal service has no record of your group memberships, group titles, group avatars, or group attributes» — membership хранится как encrypted group state (записи = шифрование UID GroupMasterKey), авторизация — zero-knowledge KVAC-креденшилы. Сервер хранит и версионирует состояние, но не читает его. — https://signal.org/blog/signal-private-group-system/ (2026-07-26, подтверждено)

### (д) Выводы для chatom
- Оставить точки расширения: opaque payload; per-device расширяемость delivery; key store как отдельный опциональный контракт (`KeyDirectory`); retention как политика per-conversation.
- НЕ тащить в core: X3DH/Double Ratchet/sealed sender/ZK-группы (клиентская криптография + отдельная инфраструктура); отказ от знания membership — осознанно другой продукт, ломает прикладную ценность chatom (права, поиск, история).

### (е) Заимствования
1. **Encryption-agnostic контент**: `messages.content` + дискриминатор `content_encryption` (enum `none` | consumer-defined); при `!= none` серверные фичи (поиск, превью) явно недоступны.
2. **Delivery receipt ≠ read receipt**: «доставлено» (серверное событие) и «прочитано» (клиентское) — разные записи/статусы с разными источниками истины, не один enum-переход.
3. **One-time-ресурсы с атомарным изъятием**: паттерн OPK «выдай и удали» (атомарный `SELECT ... FOR UPDATE + DELETE` + rate-limit) — шаблон для invite-токенов/join-кодов chatom.

---

## 7. ActivityPub (W3C)

### (а) Модель
- AS2: **Object** (base: `name`, `content`, `published`, `attributedTo`), **Activity** (`actor`, `object`, `target`…), **Actor** (Person/Group/Organization/Application/Service), **Collection**. — https://www.w3.org/TR/activitystreams-core/ (2026-07-26)
- **id как dereferenceable URL** (AP §3.1): «all objects ... MUST have unique global identifiers, unless they are intentionally transient»; HTTP GET по id разыменовывает объект. JSON-LD `@context`. — https://www.w3.org/TR/activitypub/ (2026-07-26)
- Чат-релевантные активности: `Create`, `Like` (аналог reactions), `Announce` (forward), `Delete` — сервер «MAY replace the object with a Tombstone», при запросе Tombstone — **HTTP 410 Gone**. — там же (2026-07-26)

### (б) Доставка
- Actor MUST иметь **inbox** и **outbox** (OrderedCollection); S2S = push: «An HTTP POST request ... to the inbox»; адресация `to`/`bto`/`cc`/`bcc`/`audience`; fan-out оптимизация — **sharedInbox** (§7.1.3). — https://www.w3.org/TR/activitypub/ (2026-07-26)

### (в) Пагинация
- `OrderedCollection` + `OrderedCollectionPage` со ссылками `first`/`last`/`next`/`prev`; inbox/outbox «MUST be presented consistently in reverse chronological order» — cursor-подобная навигация без offset. — https://www.w3.org/TR/activitystreams-core/ , https://www.w3.org/TR/activitypub/ (2026-07-26)

### (г) Треды/реплаи
- `inReplyTo` + коллекция `replies` + `context` (группировка беседы). — https://www.w3.org/TR/activitystreams-core/ (2026-07-26)
- Спека **не предписывает** серверу пополнять `replies` при получении `inReplyTo` — поведение тредов на совести реализации. — https://www.w3.org/TR/activitypub/ (2026-07-26)
- Mastodon: `inReplyTo` «for threading a status as a reply to another status». — https://docs.joinmastodon.org/spec/activitypub/ (2026-07-26)

### (д) Read-state — отсутствует
- В спеке AP нет понятий read state/receipt/unread (проверено по тексту спеки). — https://www.w3.org/TR/activitypub/ (2026-07-26). Дока Mastodon по AP тоже не упоминает. — https://docs.joinmastodon.org/spec/activitypub/ (2026-07-26)
- DM-практика: Mastodon DM = `Note` с адресацией (mentions в `to`/`cc`), приватность только через addressing; конкурирующий нестандарт `ChatMessage` (Lemmy/Pleroma) — DM-interop фрагментирован. — https://docs.joinmastodon.org/spec/activitypub/ ; https://chrastecky.dev/technology/activity-pub-the-good-the-bad-and-the-ugly [UNVERIFIED — по выдаче поиска] (2026-07-26)

### (е) Вердикт и заимствования
**Вердикт: применим ТОЛЬКО как опциональный S2S-adapter-пакет поверх ядра** (actor per user/channel, доставка через queue + transactional outbox), не как внутренняя модель. Trade-offs: нет E2EE; нет типизированного read-state (маркеры chatom не федерируются); push-inbox требует ретраев/идемпотентности; чат-семантика недоопределена; `Group`-actor без проработанного membership [UNVERIFIED].
1. **Globally unique id как URL**: каждому message/channel — стабильный dereferenceable URI наряду с локальным PK — бесплатный фундамент федерации и внешних ссылок.
2. **Tombstone-паттерн**: вместо hard-delete — tombstone-запись + 410 Gone в REST; сохраняет целостность тредов и read-курсоров.
3. **Addressing-модель**: явный recipients-список на уровне доставки события; видимость — производная от адресации (единый механизм для DM / channel-broadcast / будущего fan-out).

---

## Консенсус индустрии (дефолты chatom)

1. **Keyset/cursor-пагинация истории, offset нигде**: Discord (`before/after/around` по snowflake), Slack (`next_cursor`, «конец только по курсору»), GetStream (`id_lt/id_gt`, явно против изменяющегося списка), Matrix (from/to-токены), Rocket.Chat (`latest`+count), AP (`next`/`prev`-страницы). Все — URL в разделах выше.
2. **Read-state = курсор per (user, channel), хранимый в membership/subscription-строке, а не per-message флаги**: Slack `conversations.mark`, GetStream read-state member'а, Rocket.Chat subscription (`unread`+`ls`), Discord `last_acked_message_id`, Matrix receipt. Плюс денормализованный unread-счётчик рядом с курсором (Slack, GetStream, Rocket.Chat).
3. **Денормализация last_message/активности на канале**: Rocket.Chat `lastMessage`/`lm`/`msgs`, Discord `last_message_id`, GetStream sort по `last_message_at` — список каналов рендерится без агрегатов по messages.
4. **Треды плоские, reply ссылается на корень, счётчики денормализованы на родителе**: Slack `thread_ts`+`reply_count`/`latest_reply`, Rocket.Chat `tmid`+`tcount`/`tlm`, GetStream `parent_id`+`reply_count`, Matrix `m.thread`-relation + агрегации. Nesting запрещён везде, где определено (Slack явно).
5. **Единая сущность «канал» на все виды разговоров** (public/private/DM/group/thread): Slack conversations, Discord channel-enum, Rocket.Chat `t`-тип; отдельных таблиц под DM ни у кого нет.
6. **Сортируемые по времени ID сообщений**: Discord snowflake, Slack `ts`, Rocket.Chat `ts`, GetStream id-keyset, Matrix (ordering-токены). ID в JSON — строки (Discord явно).
7. **Мягкое удаление, сохраняющее каркас**: Matrix redaction (строка остаётся), AP Tombstone + 410, GetStream `type: deleted` — hard-delete истории не делает никто из протокольных систем.
8. **Реакции — (message, user, type) c uniq + денормализованные агрегаты** на message: GetStream `reaction_counts/scores`, Rocket.Chat `reactions`-объект, Matrix `m.annotation` + агрегации.
9. **Mentions считаются отдельно от общего unread**: Matrix `highlight_count`, Discord `mention_count`, GetStream unread mentions, Slack `unread_count_display`.
10. **Явный контракт лимитов**: max limit на страницу (Discord 100, Slack 999→15, GetStream 30/300), капы на custom data/attachments (GetStream), rate limits с 429+Retry-After (Slack, GetStream).

## Развилки (выбор с trade-off)

| Развилка | Варианты | Рекомендация для chatom |
|---|---|---|
| Тред: отдельный channel vs parent_id | Discord: thread = channel (`type` 10–12, своя membership, archived/locked) vs Slack/Rocket.Chat/GetStream/Matrix: `thread_root_id` на message | **`thread_root_id` + денормализация на родителе** — дешевле, покрывает комментарии/форум; зарезервировать `parent_channel_id` в channels под discussions-режим (Rocket.Chat `prid`) для feature-пакета «форум» |
| ID: server ts vs snowflake/ULID | Slack `ts`-строка (уник. внутри канала) vs Discord snowflake (глобальный, worker-биты) vs Matrix hash-based | **ULID/UUIDv7-класс PK (глобальный, time-ordered, генерится в PHP без координации)** + строковая сериализация в JSON; snowflake-генератор — driver-опция для мульти-нод |
| Unread: только курсор vs курсор+счётчик | Discord-паттерн: O(1) сравнение `last_message_id > last_read_id` (без счётчика) vs Slack/RC/GetStream: денормализованный `unread_count` | **Курсор — source of truth, счётчик — денормализованный кэш** в membership, пересчитываемый транзакционно/по событию; mentions — отдельный счётчик (консенсус №9) |
| Версионирование API | Discord `/v10` path + lifecycle vs Slack: без версий, эволюция методами vs Matrix: per-endpoint версии + data schema version | **`/api/chatom/v1` (path, major-only)** + матричная идея: per-endpoint deprecation ≥1 minor + `schema_version` в config для поведенческих миграций |
| Контент: plain text vs структурированный | Slack Block Kit (+text-fallback) vs Matrix `msgtype`+content-объект vs GetStream text+attachments+custom | **`content` (text) + `type` сообщения + attachments-таблица + JSON `meta`**; блоки — не в core (feature-пакет); text-fallback колонка обязательна при любом расширении |
| Realtime ↔ история | Matrix: единые токены sync/messages vs остальные: события + отдельная история | **Slack/Discord-паттерн (broadcast-события + REST-история)** как дефолт Laravel-стека; Matrix-связку (prev_batch в realtime-ответе) — как опцию контракта, чтобы клиент мог закрыть gap после подписки |
| Permissions | Discord bitfield+overwrites vs GetStream role→action grants по скоупам vs Rocket.Chat роли | **GetStream-модель (roles + grants per channel-type preset в config)** — идиоматичнее для Laravel (Gate/Policy); bitfield не тащить |
| E2EE | Matrix (в протоколе), Signal (сервер слепой) vs все SaaS: plaintext | **Ядро plaintext**, но `content_encryption`-дискриминатор + delivery/read-receipt разделение + KeyDirectory-контракт как опциональный пакет (Signal-урок: E2EE меняет схему, готовить точки расширения дёшево сейчас) |
| Федерация | Matrix DAG+state resolution vs AP push-inbox vs никакой | **Ядро — без федерации**; id-как-URL и addressing-модель заложить (AP-совместимость), adapter — отдельный пакет. Matrix-DAG не тащить — цена state resolution не окупается для пакета |

## Антипаттерны (грабли)

1. **Offset-пагинация истории** — дрейф при конкурентных вставках (дубли/пропуски); GetStream прямо мотивирует id-keyset «prevents issues when the message list changes while paginating» (https://getstream.io/chat/docs/php/channel_pagination/, 2026-07-26). Offset допустим только для медленно меняющихся коллекций (members) с капом (GetStream: offset ≤10 000).
2. **Unread через COUNT по messages (N+1 на список каналов)** — все зрелые системы денормализуют: счётчик в subscription/membership-строке (Rocket.Chat `unread`, GetStream, Slack) либо O(1)-сравнение ID (Discord). Список каналов с бейджами = один SELECT по memberships.
3. **Счётчики без транзакционной дисциплины** — Discord держит пару `message_count` (декрементится) / `total_message_sent` (нет) именно потому, что «один счётчик на всё» ломается на удалениях (https://docs.discord.com/developers/resources/channel, 2026-07-26). Для каждого денормализованного поля фиксировать: кто инкрементит, что происходит при delete, как пересчитать.
4. **Hard-delete сообщений** — рвёт треды, курсоры пагинации и read-маркеры; консенсус — redaction/tombstone/`type: deleted` (Matrix, AP, GetStream). Плюс Slack-урок: родитель треда хранит `thread_ts` даже после удаления всех reply.
5. **Nullable/несортируемый ключ курсора** — `last_message_at` должен быть non-nullable (default created_at), иначе сортировка списка каналов и keyset ломаются (вывод из Rocket.Chat `lm` + скилл cursor-pagination-design).
6. **Судить о конце страницы по count** — клиенты ломаются на фильтрации; Slack: «может вернуться меньше limit при наличии следующей страницы», конец — только пустой `next_cursor` (https://docs.slack.dev/apis/web-api/pagination, 2026-07-26).
7. **Hot-partition/rate на популярном канале** — Slack ограничивает постинг 1 msg/sec per channel (https://docs.slack.dev/apis/web-api/rate-limits, 2026-07-26); GetStream отключает URL-enrichment для livestream-типа. Для chatom: per-channel-type фичи и лимиты в config, индексы с channel_id первым столбцом, [UNVERIFIED — конкретные схемы шардирования вендоры не публикуют].
8. **Числовые ID в JSON как number** — переполнение в JS; Discord сериализует snowflake строками (https://docs.discord.com/developers/reference, 2026-07-26).
9. **Полагаться на неизменность ID канала** — Slack предупреждает про shared channels; в контракте chatom ID канала объявить стабильным явно (или не гарантировать — но решить).
10. **Ephemeral как персистентные** — Slack ephemeral не сохраняются и не гарантируются; не смешивать с обычными сообщениями в одной таблице без `type`-дискриминатора.

## Таблица заимствований

| Заимствование | Источник URL | Куда в chatom (схема/API/config) |
|---|---|---|
| Единая таблица каналов + type-enum на public/private/dm/group/thread | https://docs.slack.dev/apis/web-api/using-the-conversations-api ; https://docs.discord.com/developers/resources/channel | Схема: `channels.type` (backed enum) + `parent_channel_id` nullable; API: одно семейство `/channels/*` |
| Keyset-пагинация `before/after/around` + limit (default 50, max 100) | https://docs.discord.com/developers/resources/message | API: `GET /channels/{id}/messages`; FormRequest — взаимоисключаемость; config: `chatom.pagination` |
| Cursor-конверт `{data, meta:{next_cursor}}`, пустой курсор = конец | https://docs.slack.dev/apis/web-api/pagination | API: единый пагинационный конверт всех списков |
| Time-ordered PK (ULID/UUIDv7; snowflake как driver), ID в JSON — строки | https://docs.discord.com/developers/reference | Схема: PK messages; config: `chatom.ids.driver`; ресурсы — строковая сериализация |
| Read-state в membership: `last_read_message_id` + `last_read_at` + `unread_count` + `mention_count` | https://getstream.io/chat/docs/php/unread/ ; https://github.com/RocketChat/developer-docs/blob/master/reference/api/schema-definition/subscriptions.md | Схема: `memberships`; API: `POST /channels/{id}/read` |
| O(1)-unread: сравнение `channels.last_message_id` vs `last_read_message_id` | https://docs.discord.com/developers/resources/channel | Схема: `channels.last_message_id`; список каналов — один SELECT по memberships |
| Денормализация на канале: `last_message_id`, `last_message_at` (non-null), `messages_count`, `members_count` | https://developer.rocket.chat/v1-api/apidocs/room | Схема: `channels`; `last_message_at` — cursor-ключ сортировки списка |
| Треды: `thread_root_id` + `reply_count`/`latest_reply_at`/`thread_participants` на родителе, nesting запрещён | https://docs.slack.dev/reference/methods/conversations.replies/ ; https://github.com/RocketChat/developer-docs/blob/master/reference/api/schema-definition/message.md | Схема: `messages.thread_root_id`; API: `GET /messages/{id}/replies` (родитель+reply) |
| `show_in_channel` / broadcast-reply флаг | https://getstream.io/chat/docs/php/threads/ ; https://docs.slack.dev/messaging/ | Схема: `messages.show_in_channel` bool; лента канала рендерит референс |
| Threads-2.0-список «мои треды» (unread-first, cursor) | https://getstream.io/chat/docs/node/threads/ | Отдельная таблица `threads` (root_id PK, participant_count, last_reply_at) — feature-пакет |
| Per-thread read receipts (`thread_id` в receipt, 'main' = основной timeline) | https://spec.matrix.org/latest/client-server-api/ | Схема: `read_receipts.thread_root_id` nullable; счётчики per thread |
| Триада read-state: receipt (public/private) + fully-read marker + notification/highlight counts | https://spec.matrix.org/latest/client-server-api/ | Схема: receipts + memberships; mentions-счётчик отдельно от unread |
| Реакции: таблица (message_id, user_id, type) uniq + JSON-агрегаты `reaction_counts`/`scores` на message | https://getstream.io/chat/docs/php/send_reaction/ | Схема: `reactions` + `messages.reaction_counts` JSON; API: `enforce_unique`-флаг |
| Redaction/tombstone вместо hard-delete; 410 Gone | https://spec.matrix.org/latest/client-server-api/ ; https://www.w3.org/TR/activitypub/ | Схема: контент вычищается, каркас строки остаётся; API: deleted-тип ресурса |
| Правки как replace-событие (аудит), а не UPDATE | https://spec.matrix.org/latest/client-server-api/ | Схема: `message_relations` rel_type=replace ИЛИ `edited_at`+history-таблица — решить в ADR |
| Channel types как feature/permission presets | https://getstream.io/chat/docs/php/channel_features/ ; https://getstream.io/chat/docs/php/chat_permission_policies/ | Config: `chatom.channel_types.*` = features + grants; фасад = server-side bypass |
| Permission grants: роль → действия, скоупы app → type → channel, ownership-грани | https://getstream.io/chat/docs/php/chat_permission_policies/ | Gate/Policy-слой; config-переопределение per type |
| Версия в пути + lifecycle available/deprecated/discontinued; per-endpoint deprecation | https://docs.discord.com/developers/reference ; https://spec.matrix.org/latest/ | API: `/api/chatom/v1`; SemVer-политика пакета: deprecated ≥1 minor |
| Events-контракт webhooks: `event_id`, retry 0/1m/5m, retry-заголовки, circuit-breaker | https://docs.slack.dev/apis/events-api | Feature-пакет webhooks поверх transactional outbox |
| Broadcast-события по словарю MESSAGE_CREATE/REACTION_ADD + intents-подобные подписки | https://docs.discord.com/developers/topics/gateway | События `MessageCreated`/`ReactionAdded`…; config: какие каналы вещания включены |
| `prev_batch`-токен в realtime/списочных ответах (gap между подпиской и историей) | https://spec.matrix.org/latest/client-server-api/ | API: meta.prev_batch в ответах каналов/подключения |
| Encryption-agnostic контент: `content_encryption`-дискриминатор | https://signal.org/docs/specifications/doubleratchet/ ; https://signal.org/blog/sealed-sender/ | Схема: `messages.content_encryption` enum; фичи сервера гейтятся на `none` |
| Delivery receipt ≠ read receipt (разные источники истины) | https://signal.org/docs/specifications/sesame/ | Схема: статусы доставки отдельно от read-курсора; расширяемость до per-device |
| One-time-ресурсы: атомарный pop-and-delete + rate-limit | https://signal.org/docs/specifications/x3dh/ | Invite-токены/join-коды: `SELECT..FOR UPDATE+DELETE` в транзакции |
| Retention как политика per-conversation | https://signal.org/docs/specifications/sesame/ | Config/колонка `channels.retention_policy`; прунинг — команда пакета |
| id-как-URL наряду с PK; addressing-модель to/cc | https://www.w3.org/TR/activitypub/ | Ресурсы: канонический URI сообщения/канала; федерация — adapter-пакет, не core |
| Distinct channel (id = хэш множества участников) для DM/group-DM | https://getstream.io/chat/docs/php/creating_channels/ | Схема: `channels.distinct_key` уник. nullable — get-or-create DM без гонок |
| Starter message треда — явная колонка | https://docs.discord.com/developers/topics/threads | Схема: `channels.starter_message_id` (если discussions-режим) |
| Auto-archive тредов (archived, auto_archive_duration, locked) | https://docs.discord.com/developers/topics/threads | Feature-пакет форума: JSON `thread_metadata` / колонки на channels |
