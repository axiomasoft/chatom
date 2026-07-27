# Reference: block/buzz

> **Дополнено (2026-07-26):** глубокий добор по исходникам — `findings/ref-block-buzz-deep.md`
> (коммит `dd222a5`). Там закрыты все 6 пометок `[UNVERIFIED]` этого файла, разобраны 9
> непокрытых осей и даны **две поправки** к §3: лимит кадра 64 KiB и «500 результатов на фильтр»
> взяты из `ARCHITECTURE.md`, который отстаёт от кода (фактический дефолт кадра — 512 KiB).
> Текст ниже сохранён как есть.

## Что это

- Репозиторий: https://github.com/block/buzz (дата обращения: 2026-07-26, ветка `main`)
- **Buzz** — self-hostable workspace «люди + AI-агенты в одних комнатах» от Block (Джек Дорси). Анонс ~22.07.2026. НЕ «просто мессенджер»: чат (каналы/треды/DM/voice) + git-хостинг + workflow-автоматизация + агенты как полноправные участники.
- Архитектурное ядро: **Nostr-relay на Rust** (Axum, WebSocket + REST), Postgres (события + FTS), Redis (pub/sub), S3/MinIO (медиа, протокол Blossom). Клиенты: Tauri+React (desktop), Flutter (mobile, в работе), agent-first CLI.
- Ключевая цитата README: «every message, reaction, workflow step, review approval, and git event is a signed event in one log» — https://github.com/block/buzz/blob/main/README.md
- Важно: **decentralization — заявка, не реализация**: «The relay is the single source of truth. All reads and writes flow through it. There is no peer-to-peer event exchange, no gossip, no replication» — https://github.com/block/buzz/blob/main/ARCHITECTURE.md
- Пресса: Decrypt — https://decrypt.co/374026/jack-dorseys-block-launches-buzz-a-nostr-based-slack-and-github-rival-for-ai-agents

## 1. Модель данных

Источник схемы: https://github.com/block/buzz/blob/main/migrations/0001_initial_schema.sql

- **Единица данных — подписанное Nostr-событие**, а не «строка сообщения»: «Every action — a chat message, a reaction, a workflow step … — is a cryptographically signed Nostr event identified by a `kind` integer» (ARCHITECTURE.md). Kind-диапазоны: 0–9999 стандартные, 10000–19999 replaceable, 20000–29999 ephemeral (не хранятся), 30000–39999 parameterized replaceable, **40000–49999 кастомные Buzz** (40002 stream message v2, 40003 message edit, 45001–45003 forum, 46001–46012 workflow).
- **Идентификаторы**: событие — Nostr event id = SHA-256 hash содержимого, хранится как `id BYTEA`; участник — Schnorr `pubkey BYTEA` (ключ = идентичность, нет таблицы «accounts» с паролями); каналы/сообщества — **UUID**. Всё мультитенантно: PK почти всюду начинается с `community_id UUID`.
- **events** (партиционирована помесячно по `created_at`): `PK (community_id, created_at, id)`, `pubkey, kind INT, tags JSONB, content TEXT, sig BYTEA, received_at, channel_id UUID, deleted_at TIMESTAMPTZ, d_tag TEXT, search_tsv TSVECTOR GENERATED` (GIN-индекс; kinds 1059/30300/… исключены из индексации на уровне колонки).
- **channels**: `PK (community_id, id)`, `channel_type` ∈ `Stream | Forum | Dm | Workflow` (ARCHITECTURE.md) — **direct-чат = канал типа Dm**, единая модель для группового и личного. Поля: `visibility, topic, canvas, nip29_group_id, participant_hash BYTEA, ttl_seconds, ttl_deadline`. `participant_hash` — по всей видимости дедупликация DM-канала по множеству участников [UNVERIFIED — колонка есть в 0001_initial_schema.sql, семантика в доках не описана].
- **channel_members**: `PK (community_id, channel_id, pubkey)`, `role, joined_at, removed_at, hidden_at` — **soft-delete членства**: «`remove_member` sets `removed_at`; re-adding reverses it» (ARCHITECTURE.md).
- **users**: `PK (community_id, pubkey)` — профиль (display_name, avatar_url, about, nip05_handle), не аккаунт.
- **thread_metadata**: `PK (community_id, event_created_at, event_id)`, `parent_event_id, root_event_id, depth, reply_count` — денормализованная проекция тредов поверх event-лога.
- **reactions**: `PK (community_id, event_created_at, event_id, pubkey, emoji)` + `removed_at` — тоже проекция (источник — события kind 7, NIP-25), уникальность «один emoji на пользователя на сообщение» зашита в PK.
- **event_mentions**: `PK (community_id, pubkey_hex, event_id)` — выделенная проекция упоминаний для быстрых выборок.
- **Правки**: отдельное событие kind 40003 «Edit of a stream message» (ARCHITECTURE.md) — оригинал immutable (id = hash содержимого), правка = новое событие-ссылка. **Удаления**: `deleted_at` в events = tombstone; audit-лог фиксирует `EventDeleted`; детали (NIP-09?) в доках не описаны [UNVERIFIED].
- Отдельной таблицы вложений в 0001 нет — медиа через Blossom/S3 (`buzz-media`), в событиях ссылки [UNVERIFIED деталь].

## 2. Слои и модули

Источник: README «Architecture» + список crates https://github.com/block/buzz/tree/main/crates

- ~26 крейтов, границы жёсткие: «Subsystems (`buzz-db`, `buzz-auth`, `buzz-pubsub`, `buzz-search`, `buzz-audit`, `buzz-workflow`) are isolated from each other. Cross-subsystem coordination happens only through the relay» (ARCHITECTURE.md).
- Ключевые: **buzz-core** «zero-I/O types, NIP-01 filters, Schnorr verify» (чистое ядро без I/O); **buzz-relay** «Axum WS + REST» (оркестратор); buzz-db (Postgres), buzz-auth (NIP-42/98), buzz-pubsub (Redis presence/typing), buzz-search (Postgres FTS), buzz-audit (hash-chain лог), buzz-sdk «typed event builders», buzz-media (Blossom/S3), buzz-push-gateway, buzz-workflow (YAML-автоматизация), агентный слой (buzz-cli/acp/agent/dev-mcp/persona), git-слой (git-sign-nostr, git-credential-nostr).
- Формальные спеки: TLA+ (MultiTenantRelay.tla, GitOnObjectStore.tla) и Tamarin (MultiTenantAuth.spthy) в https://github.com/block/buzz/tree/main/docs/spec — редкая практика для чат-продукта.
- Подменяемость достигается не интерфейсами хранилища (Postgres/Redis прибиты), а тем, что весь домен = события: новые фичи — новые kind-диапазоны, не новые таблицы-ядра.

## 3. Транспорт и синхронизация

Источник: ARCHITECTURE.md

- **Протокол**: NIP-01 поверх WebSocket. Клиент→релей: `["EVENT",…]`, `["REQ", sub_id, filter…]`, `["CLOSE"]`, `["AUTH"]`. Релей→клиент: `["EVENT"]`, `["EOSE"]` (end of stored events), `["OK", event_id, true/false, ""]`, `["CLOSED"]`, `["NOTICE"]`, `["AUTH", challenge]`. Лимиты: «Max frame size: 65,536 bytes. Max subscriptions per connection: 1024. Max historical results per filter: 500».
- **Модель sync — pull истории + push live**: REQ с фильтром отдаёт сохранённые события, затем `EOSE`-маркер, затем живой поток по той же подписке. Курсор — `since`/`until` по `created_at` в фильтре NIP-01 (стандарт Nostr). Отдельный push-канал для мобильных: buzz-push-gateway + таблицы push_leases/push_match_queue (миграции 0012–0023).
- **Идемпотентность**: id события = детерминированный hash → «`db.insert_event (ON CONFLICT DO NOTHING — idempotent)` … The same event submitted twice succeeds both times but is stored only once». Это client-generated id и exactly-once-хранение бесплатно.
- **Пайплайн приёма** (строгий порядок): auth check → pubkey match (событие подписано тем же ключом, что и соединение) → verify (Schnorr + id hash) → membership check → DB insert → Redis publish → fan-out подписчикам → search/audit/workflow **fire-and-forget**: «A failure in any of these does not fail the event submission. The client receives `["OK",…]` at the end of the pipeline».
- **Порядок**: серверных lamport/vector clocks нет — сортировка по клиентскому `created_at` (+ `received_at` хранится отдельно); есть защита от скачков часов: миграция `0021_created_at_fence_floor.sql` (fence/floor по created_at) и правило NIP-RS «if local time lags fetched created_at values, publish at max_fetched_created_at + 1». Конфликт-резолюшн для replaceable-событий — last-write-wins по адресу `(pubkey, kind, d)`; для read-state — **монотонный max-merge** (см. §5).
- **Fan-out**: трёхуровневый индекс подписок `(channel_id, kind)` → `channel_id` → глобальные; «Channel-scoped events are delivered exclusively to subscriptions that carry a matching channel_id — global subscriptions are explicitly excluded … as a security boundary». REQ проверяет членство ДО регистрации подписки (закрыта гонка «неучастник получает live-события»).
- Offline-очередь исходящих — клиентская, в доках релея не специфицирована [UNVERIFIED].

## 4. E2E-семантика

- **Идентичность = криптография**: каждый участник (человек и агент) держит Schnorr-ключ; всё подписано; NIP-42 (challenge-response на WS, окно ±60 сек против replay) и NIP-98 (подписанный kind:27235 для HTTP). «Agents have their own keys, their own channel memberships, and their own audit trail» (README).
- **Но сплошного E2E-шифрования контента НЕТ**: content хранится в Postgres открытым (иначе не работал бы `to_tsvector(content)` FTS и workflow-триггеры). Сервер — не «слепой релей», а полноценный авторитет: membership, поиск, автоматизация — серверные.
- Точечное шифрование: kind 1059 (**NIP-59 gift wrap**, транспорт NIP-17 приватных DM) хранится, исключён из поиска и workflow-триггеров: «kinds IN (1059, 30300, …) THEN NULL, so those rows are storage-level unsearchable» (ARCHITECTURE.md). Используются ли gift-wrap DM в основном UX — в доках не сказано [UNVERIFIED]. NIP-ER (напоминания): «reminder target, note, and state are encrypted to the author with NIP-44», релей видит только публичный `not_before` — паттерн «зашифрованный контент + открытые routing-метаданные».
- **Целостность вместо конфиденциальности**: hash-chain audit-лог — «each entry's SHA-256 covers all fields including prev_hash — tampering any entry breaks all subsequent hashes … Single-writer lock: pg_advisory_lock» (ARCHITECTURE.md).
- Multi-device: одна пара ключей на пользователя, устройства различаются `client_id` только в read-state (NIP-RS); отдельного device-key-management (как в Signal/MLS) нет [подтверждено отсутствием в доках, UNVERIFIED по коду].

## 5. Read-state

Источник: https://github.com/block/buzz/blob/main/docs/nips/NIP-RS.md («Cross-Device Read State Sync»)

- **Per-device blob**: каждое устройство публикует своё replaceable-событие `kind:30078` с тегом `["d", "read-state:<slot-id>"]`; blob = мапа context → unix timestamp: «all messages in this context at or before this time have been read».
- **Merge — монотонный максимум**: «the effective read timestamp for each context is the maximum timestamp across all blobs» — эффективный курсор пользователя = max по устройствам. Конфликт слотов: не перезаписывать чужой slot-id (проверка `client_id`).
- **Unread counts не хранятся** — считаются клиентом: count(события в контексте с created_at > эффективный курсор). Retention-горизонт (7 дней) — «a storage and fetch optimization, not a semantic claim about read status».
- **Приватность**: read-state виден только владельцу — «without exposing this data to other users» → публичных read receipts («прочитано Васей») в протоколе нет. На релее NIP-RS защищён серьёзно: миграции 0007–0011 (retention, database guards, exact replay guard, tag cardinality).

## 6. Применимость к chatom (Laravel, server-side БД-модель)

Buzz — это **сервер-авторитет с Postgres**, несмотря на Nostr-обёртку: membership-гейты, поиск, проекции, автоматизация — всё серверное. Это делает его гораздо более релевантным для chatom, чем ожидалось бы от «e2e-мессенджера». Не переносится: криптоидентичность как замена auth, Nostr wire-протокол, Rust-специфика.

## Заимствования для chatom

| Идея | Как применить в chatom | Источник |
|---|---|---|
| Client-generated deterministic message id → идемпотентная отправка | `client_message_id` (UUID от клиента) + unique index + upsert `ON CONFLICT DO NOTHING`; повторный POST того же сообщения = 200, не дубль | ARCHITECTURE.md «ON CONFLICT DO NOTHING — idempotent» |
| DM = тот же thread, что и группа, + `participant_hash` | Один тип `Thread` с `type` enum; `participant_hash` = hash(sorted participant ids) с unique index для «найди-или-создай direct-тред» без гонок | migrations/0001_initial_schema.sql (channels.participant_hash, channel_type Dm) |
| Soft-delete членства с обратимостью | `thread_participants.removed_at` nullable; re-join = NULL-инг, история членства не теряется; + `hidden_at` для «скрыл чат у себя» | ARCHITECTURE.md «remove_member sets removed_at; re-adding reverses it» |
| Tombstone сообщений | `messages.deleted_at`, контент можно занулять отдельно; выборки фильтруют, но id/позиция в треде сохраняются для reply-ссылок | 0001_initial_schema.sql (events.deleted_at) |
| Правка = отдельная запись, оригинал immutable | Таблица `message_revisions` (или edit-событие) вместо UPDATE content — бесплатная история правок и аудит | ARCHITECTURE.md kind 40003 «Edit of a stream message» |
| Денормализованные проекции: thread_metadata (root/parent/depth/reply_count), reactions с PK-уникальностью, event_mentions | `messages.root_id/parent_id/depth`, counter-cache `reply_count`; `reactions PK (message_id, user_id, emoji)` + `removed_at`; таблица mentions для «где меня упомянули» | 0001_initial_schema.sql |
| Read-state = один timestamp-курсор на контекст, merge = max | `read_states (user_id, thread_id, last_read_at)`, апдейт только через `GREATEST(old, new)` — монотонность, гонки устройств безопасны; unread = count(created_at > cursor), не хранимый счётчик | docs/nips/NIP-RS.md «maximum timestamp across all blobs» |
| Fire-and-forget побочки после commit | Запись сообщения — транзакция; search-индекс, пуши, webhooks — queued jobs after-commit; их фейл не фейлит отправку | ARCHITECTURE.md «A failure in any of these does not fail the event submission» |
| Membership-проверка ДО подписки на live-канал | В Laravel Broadcasting: authorize channel по членству в треде; при выдаче истории и при подписке — один и тот же гейт | ARCHITECTURE.md «CLOSED restricted: not a channel member» до register |
| Партиционирование messages по времени + композитные индексы (tenant, thread, created_at) | Для chatom: хотя бы индекс `(thread_id, created_at, id)` под keyset-пагинацию; партиционирование — опция для largescale-потребителей | 0001_initial_schema.sql (events partitioned monthly, idx_events_community_channel_created) |
| created_at-fence против часов клиента | Если принимаем клиентский timestamp — clamp: `max(client_ts ≤ now+ε, last_ts_in_thread)`; иначе серверный ts и `client_created_at` отдельным полем | migrations/0021_created_at_fence_floor.sql; NIP-RS «publish at max_fetched_created_at + 1» |
| Ephemeral-класс событий (typing/presence) мимо БД | Typing/presence в chatom — только broadcast (Reverb/Redis), никогда не в таблицы | ARCHITECTURE.md «Ephemeral … bypass database storage, audit, and search» |
| Иммутабельный audit-trail модерационных действий | Опциональная `chatom_audit` (actor, action, payload hash, prev_hash) для delete/ban/edit — hash-chain даёт tamper-evidence дёшево | ARCHITECTURE.md «tampering any entry breaks all subsequent hashes» |

## НЕ применимо

| Идея | Почему |
|---|---|
| Nostr-протокол (NIP-01 REQ/EVENT/EOSE, kind-числа, подписанные события) | chatom — серверный пакет с Eloquent-моделями и HTTP/broadcast API потребителя; Nostr wire-формат и generic event log вместо типизированных таблиц ломают DX Laravel-пакета |
| Криптоидентичность (Schnorr pubkey = аккаунт, NIP-42/98) | chatom привязывается к auth хост-приложения (User model / morph); ключи-как-identity — чужой слой ответственности |
| E2E/gift-wrap шифрование контента (NIP-59/44/17) | chatom по ТЗ — серверная БД-модель: поиск, модерация, выборки требуют plaintext; Buzz сам де-факто хранит основной контент открыто |
| Ephemeral/replaceable/parameterized kind-диапазоны как система типов | В реляционной модели это просто разные таблицы/колонки; переносить числовые диапазоны — cargo cult |
| Relay-mesh, push-gateway, TLA+/Tamarin-спеки, multi-tenant по host | Инфраструктура standalone-продукта; мультитенантность chatom (если нужна) — забота хост-приложения/scopes, не host-резолюция |
| Per-device read-state blobs с client_id/slot-id | Нужно только когда сервер не доверен/клиенты сами мержат; в chatom сервер авторитетен — достаточно строки (user, thread) с GREATEST-мержем |
