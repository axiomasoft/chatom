# Канон chatom из памяти проекта (mAInd) — recall 2026-07-26

Слой 1 (raw). Источник — `maind memory recall "chatom"` (бакеты `project:chatom`,
`ns:axioma`), 2026-07-26. Все факты — внутренние решения проекта:
`RAG:— (memory: project:chatom / ns:axioma, recall 2026-07-26)`. Внешней
верификации не требуют, НО обязаны быть сверены с кодом (это делает
`findings/current-code-surface.md`).

## 1. Идентичность пакета

- `axioma-studio/chatom`, PHP namespace `Chatom\`, монорепо `packages/core`
  (фактически в репо: `packages/{core,forum,poll,voice}`), PHP ^8.2 / Laravel ^11|^12, MIT open-core.
- План-источники (вне репо): `~/.claude/plans/stateless-tickling-pnueli.md` (ядро, D1–D15,
  F1–F11, приложения G/H/I), `~/.claude/plans/idempotent-whistling-eagle.md` (rich messages
  + extensions).

## 2. Решения D1–D15 (канон ядра)

| D# | Решение |
|:--|:--|
| D2 | Панель = сгенерированный КЛАСС-провайдер (как AzGuard PanelProvider / Filament), регистрируется в `ChatPanelRegistry`; `config('chatom.panels')=[FQCN]` — config-cache safe. Кастомные колонки НЕ в определении панели, а отдельными follow-up миграциями + хуки `fillMessage`/`presentMessage` + per-panel model-map. |
| D3 | Полная per-panel table-map + model-map на сущность; фиче-флаги решают, какие таблицы генерить. |
| D4 | Реальные колонки — primary; `extra_data jsonb` — опциональный, выключаемый по панели escape-hatch. |
| D5 | Postgres-first, портируемо (SQLite для тестов, MySQL ок). |
| D6 | PK конфигурируем НА ПАНЕЛЬ + интерактивный prompt при install/make-panel; классы-стратегии `IdStrategy` (uuid7 ДЕФОЛТ, ulid де-рекомендован, bigint). |
| D7 | Realtime transport-agnostic `BroadcastDriver`: Echo дефолт + Redis + Null. |
| D9 | Типизация участника/отправителя per-panel: МОНО-FK по умолчанию (без `*_type`); компактный morph (smallint/alias) только при флаге `mixed_participants` (бот-кейс). |
| D10 | Агенты/боты: бот = `Chatable` в СВОЕЙ таблице, живые люди = `users`. Seam backend-агностичный: контракты `ChatAgent`/`AgentHandler`/`AgentRegistry` в ядре; триггер — listener на `Chatom\Events\MessageSent` (дефолт @mention через `ParseMentions` ИЛИ direct-канал; только на сообщения людей; анти-цикл по message id; async-очередь); ответ бота — через `MessageService::send()`, НЕ raw create. «Мозги» — в `botkit`; мост — ОТДЕЛЬНЫЙ пакет `chatom-botkit` (ядро chatom НЕ зависит от botkit; botkit = PHP ^8.4/Laravel ^13 → мост наследует строгие требования, ядро остаётся ^8.2/L11-12). |
| D12 | ГИБРИД хранения: default + простые встраивания = SHARED schema (одна типизированная `chatom_messages` + колонка-дискриминатор `panel` + Postgres declarative partitioning; это НЕ полиморфный morph); схемно-расходящиеся домены (CRM `task_id`, support `is_internal`), ≤~10, code-time = OPT-IN per-panel отдельные таблицы. |
| D13 | Конкретный тонкий класс-модель НА ПАНЕЛЬ (через model-map), НЕ shared-модель с runtime-`$table` (footgun: ломает serialize→rehydrate в очередях/broadcast/webhooks/Scout). |
| D14 | Threads: колонки `parent_id`/`thread_root_id`/`reply_count` в v1; поведение/UI — v2. |
| D15 | Direct 1:1 `id` = хэш отсортированного множества участников (один канонический DM, идемпотентный get-or-create, frozen). |

## 3. Схема БД (research-validated, из памяти `chatom-schema`)

- **Channel**: `id`, `panel` (дискриминатор, дефолт `'default'`), `type` (ключ ChannelType),
  `name?`, `description?`, `avatar_url?`, `created_by`, `settings json`, `extra_data? jsonb` (опц.),
  `frozen bool`, `last_message_id?` (денорм), `member_count`, `archived_at`, timestamps.
  Direct: `id` = хэш отсортированного множества участников.
- **ChannelMember**: `channel_id`, `user_id` (или participant morph при `mixed_participants`),
  `channel_role` (owner|moderator|member|guest), `joined_at`, `left_at?` (soft-leave),
  `last_read_message_id?` (**authoritative курсор**), `last_read_at?`, `unread_count?` (денорм),
  `muted_until?`, `notifications`; PK/unique `(channel_id, user_id)`.
- **Message**: `id` uuid7 (или panel-стратегия), `channel_id`, `sender_id`, `body?`,
  `type` (regular|system|ephemeral|error|deleted), `status` («принято сервером» —
  delivered/read ВЫВОДЯТСЯ из курсоров), `silent?`, `parent_id?`, `thread_root_id?`,
  `reply_count`, `quoted_message_id?`, `pinned`/`pin_expires?`,
  `client_message_id?` (идемпотентность, unique `(channel, client_message_id)`),
  `reaction_summary` (денорм), `extra_data? jsonb`, `created_at`, `edited_at?`, `deleted_at?`.
- **Mention**: `(message_id, user_id)` durable — для нотификаций/инбокса, не репарсить body.
- **Outbox**: `id`, `event_id` (идемпотентность), `panel`, `topic`, `event`, `payload json`,
  `available_at`, `dispatched_at?`, `attempts`, `status` — пишется в ОДНОЙ транзакции с сообщением;
  relay публикует realtime + webhooks.
- **Reaction**: `(message_id, user_id, emoji)` + денорм summary на message.
- **Attachment**: `message_id`, `type`, `url`, `size`, `meta` (байты за `StorageDriver`).
- **Pin**, **WebhookEndpoint**, **WebhookDelivery** (DLQ).
- **Presence/Typing** — эфемерно в `PresenceStore` (Redis/Cache TTL), БЕЗ таблиц.
- Read-state = курсор `last_read_message_id`, БЕЗ обязательного fan-out; `MessageRead`-строки
  только для 1:1/малых каналов.
- Pipeline send — 10 шагов (ADR-004); Manager + драйверы; cursor-only пагинация (ADR-003).
- Scale-levers: партиционирование `messages` по `created_at`; broadcast-каналы без per-member
  строк; swappable `MessageRepository` → ScyllaDB на SaaS.
- Требование безопасности: pin Reverb ≥ 1.7.0 (CVE).

## 4. Фактический статус сборки (что УЖЕ построено)

**Ветка `feat/message-extensions`** (от `feat/core-scaffold`), HEAD ~`cb77193`;
ветка `feat/core-scaffold` — 66 коммитов от `094cd9e`. НЕ запушено (по состоянию памяти).

- Backend: **1046 Pest-тестов** зелёные, PHPStan level 6 clean, Pint clean.
- Frontend: 200 тестов (client 72 / vue 94 / poll 10 / react 10 / widget 10 / playground 4).
- CI `.github/workflows/ci.yml`: lint (8.4) + матрица PHP 8.2/8.3/8.4 × Laravel 11/12 (SQLite)
  + отдельный job на реальном Postgres-16 (isolation-guard `_test`).
- **28 REST-роутов**, префикс `api/v1/chatom`, cursor-пагинация, auth через
  `Chatable`/`UserResolver` (`X-Chatom-Actor`), realtime через `BroadcastDriver`-события.

### Структура src (ИСПРАВЛЕНА по фидбэку владельца — важно для фазы структуры)

НЕ домен-в-корне, а **Laravel tech-папки в КОРНЕ** (`Models/Services/Contracts/Data/Enums/
Events/Policies/Repositories/Exceptions`) + **ДОМЕННЫЕ ПОДПАПКИ ВНУТРИ каждой**:
`Models/Channels/Channel.php` = `Chatom\Models\Channels\Channel`,
`Services/Messages/MessageService` и т.д. `Concerns` — в `Models/Concerns`;
`Pipeline/Http/Drivers/Schema/Support/Console/Facades` — плоско; кросс-катящие контракты
(`Chatable`/`UserResolver`/`IdStrategy`/`ChatAgent`/`AgentHandler`) и базовые exceptions
(`ChatomException`/`NotAMember`/`ActionNotAllowed`/`RateLimitExceeded`) — в корне своих папок.
Первая попытка «домен-в-корне» (коммит `847742b`) ОТКАЧЕНА (`3c91fd5`), пересобрано
правильно (`9fee8ff`). **Это решение владельца — новый план не имеет права его тихо
переигрывать.**

### Закрытый функционал

- Ядро + pipeline (10 пайпов) + сервисы (Channel/Message/Reaction/ReadReceipt/Typing/Presence)
  + HTTP access-layer + драйверы (echo/redis broadcast, flysystem storage, database search,
  redis presence) + **transactional outbox** + webhook-доставка (HMAC/retry/backoff/DLQ)
  + команды relay/prune.
- Per-panel overrides: полный pipeline-override; per-panel policy через `PanelPolicyResolver`;
  driver-override broadcast/push; channel-types scope guard; settings panel ?? global.
- Error-contract: `MessageNotFoundException` 404 + `ActionNotAllowedException` 403 (разводит
  «не участник» vs «участник без гранта»).
- `ChannelTypePresets` — типизированный источник истины грантов из enum `MemberRole`/
  `ChannelAction`; `config channel_types=[]` как override-surface.
- F1 Pins (pin/unpin/list, грант `PinMessage`); F2 Search (channel-scoped,
  `SearchService`→`SearchDriver`) + Mentions-inbox (`GET /mentions`) + persistence
  (`PersistMentions` после `PersistMessage` в транзакции); F3 Attachments upload
  (`POST channels/{id}/attachments`, panel-aware валидация MIME/size); F4 Realtime broadcast
  coverage (`Broadcasting/BroadcastDomainEvents`: message.updated/deleted,
  reaction.added/removed, member.added/removed, message.read — после коммита, panel-aware,
  `message.created` не дублируется).

### Канон событий (зафиксирован ревью F1)

«**Событие = переход состояния, а не запрос**». Применён: Pins/Reactions (dispatch только при
`wasRecentlyCreated`/реальном удалении, не на идемпотентный no-op); `ReadReceiptService`
(`MessagesRead` только при forward-сдвиге курсора).

### Rich messages + extensions (веха завершена 2026-06-30)

- `body` = **JSON-документ** (chatom-owned, TipTap/ProseMirror-совместимая схема) +
  производный `body` plaintext для поиска/нотификаций/fallback; `content jsonb` — канонический.
- Типизированный extension-фреймворк: контракты `ExtensionPayload`/`ExtensionHandler`,
  VO `ExtensionTypeDefinition`, `ExtensionRegistry`, валидатор с registry-allowlist + depth bound.
- Хранение: stateful = типизированная child-таблица mono-FK на kind через
  `PanelTablesBuilder.defineExtensionTable`; render-only = inline в node attrs; snapshot +
  optional source reference. **NO blanket morph-таблицы.**
- Интерактивность: `POST messages/{m}/extensions/{instance}/actions` →
  `ExtensionActionService` (authorize-first, атомарная `Cache::add` идемпотентность,
  transition-or-noop) → actor-tagged broadcast `extension.updated`; retrofit
  reactions/message.created с `actor_id`/`client_message_id`.
- Scaffold `chatom:make-extension` + stubs; пакет `chatom/poll` — dogfood-пример.
- Пайпы: `ValidateContent` (перед `PersistMessage`) + `AttachExtensions` (после).

### UI/View SDK (построен, Vue-first)

Каталог `clients/` (**npm** workspaces, не pnpm — дрейф доков): `@chatom/client`
(framework-agnostic TS, все 28 роутов, свой signal-стор, `ChatomTransport`/LaravelEcho,
оптимистичный send по `client_message_id`, reconnect-backoff, headless `ChatomChat`),
`@chatom/vue` (composables + DTCG дизайн-токены + компоненты + типизированный override-реестр
+ виджет-Shell Popup/Drawer/Page), `clients/{react,widget,poll,playground}`, Playwright e2e.
Отложено: Web Component (Shadow DOM), полный React-адаптер, threads-UI, виртуализация,
i18n/RTL, Inertia-SSR.

## 5. Границы пакета (важно для решения «что в ядре»)

- **Ядро chatom** = chat-домен + domain-events + тонкие драйверы + webhook/outbox/push-контракты
  (self-hostable механизм В ЯДРЕ).
- **SaaS ChatomIo** = managed/global слой: горизонтальный transport scale, ScyllaDB
  `MessageRepository`, Manticore `SearchDriver`, RoadRunner WS, AI-модуль, биллинг, hosted
  push-gateway, webhook-replay-UI, multi-tenant control plane. **Не в ядре.**
- `chatom-botkit`, Filament-дашборд — отдельные пакеты вне v1.
- Форум — downstream-пакет на chatom (topics = forum channel-type, comment-tree = threads-v2,
  likes = reactions, score = reaction-agg/voting-ext, rich posts = doc+ext; НОВОЕ =
  tags/taxonomy + ranking + moderation). В репо уже есть `packages/forum`.

## 6. Известные открытые follow-ups (из памяти, для сверки с планом)

1. Генератор `MakeExtensionCommand`: **double vendor-prefix** — slug `chatom.poll` даёт
   `chatom_chatom_poll_extensions` (в poll сделано вручную правильно).
2. `packages/poll/tests/Support/Poll/PollTestCase.php` — dead code (YAGNI), удалить если нет
   spin-off.
3. Dotted extension slug (`chatom.poll`) нельзя читать через `config()` dot-notation
   (спускается `chatom->poll`) — registry итерирует массив, но gotcha надо задокументировать.
4. Per-viewer `voted` на свежем READ не выведен (OQ#4) — нужен batched-in-read projection-хук.
5. `MakeExtension --source` print-only, не вшит в стаб; `--force` не подчищает старую миграцию
   (паритет с `make-panel`).
6. Идемпотентность `ExtensionActionService`: at-most-once на rollback (claim до транзакции);
   требует SHARED cache store (`config chatom.idempotency.store`), warn-once на array/null.
7. `ExtensionActionController` — устаревший docblock.
8. `error-код message_rejected` → surface reason отдельным кодом (затронет все
   `MessageRejectedException`).
9. Search-гидрация: re-scope для будущих внешних драйверов (Manticore/Meilisearch).
10. `AttachmentService` path — от резолвнутой панели.
11. Core follow-ups UI: `client_message_id` в `message.created` broadcast (+`toOthers`) для
    zero-flicker; селектор `selectMembers(channelId)`.
12. Дрейф доков: docs/ROADMAP говорят pnpm, фактически npm.
13. Мусор в корне репо: `u4a-playground-*.png`, `u4b-*.png`, `u4c-*.png`, `slice2-*.png` —
    неотслеживаемые PNG.
14. Владельцу осталось: push / PR / релиз.
