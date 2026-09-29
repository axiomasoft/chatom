# План разработки пакета `chatom` (axioma-studio/chatom)

## Context — зачем это

`chatom` — лёгкий, self-hosted Laravel-пакет для встраиваемых чатов (каналы, участники, сообщения). Он — **открытое ядро** (MIT) экосистемы academici. Поверх него строится непубличный высоконагруженный SaaS **ChatomIo** (аналог GetStream.io, ScyllaDB/RoadRunner), а потребители (`corex/messenger` → FlexCRM и др.) встраивают чаты в свои доменные сущности (задачи, заказы, сделки).

В репозитории уже есть проработанный `docs/draft/` (контракты, Manager+Pipeline, Channel Types как конфиг, ADR-001…006). Этот план **финализирует и переустраивает** черновик по решениям владельца — прежде всего главную идею «**панелей**» (как в Filament): её черновая реализация (ADR-006, `ChatPanel::make()->extraColumns()`) забраковала способ задавать кастомные колонки прямо в определении панели.

**Цель плана:** зафиксировать философию → базу данных → структуру папок → конфигурацию/гибкость → структуру пакета настолько детально, чтобы после утверждения сразу начать разработку. Порядок разделов ниже соответствует требованию владельца.

> Это промежуточный рабочий документ для пошаговой реализации. После завершения он мигрирует в финальную VitePress-документацию (`docs/` — Get Started, Installation, Guides, API), а `docs/plan/` и `docs/draft/` удаляются.

---

## Зафиксированные решения (из Q&A)

| # | Решение | Значение |
|---|---------|----------|
| D1 | Composer / namespace | **`axioma-studio/chatom`**, PHP-namespace **`Chatom\`**; **монорепо** с `packages/core` (как azguard/doc-vault/corex) |
| D2 | Механизм панели | Панель = **сгенерированный класс-провайдер**, который наследуешь/переопределяешь (паттерн AzGuard `PanelProvider` ≈ Filament `PanelProvider`). Колонки — **отдельными follow-up миграциями**, не в определении панели |
| D3 | Гибкость имён/моделей | **Полная per-panel карта таблиц + карта моделей** на каждую сущность; фиче-флаги решают, какие таблицы вообще генерировать |
| D4 | `extra_data` JSONB | Реальные колонки — основной путь; `extra_data` — опциональный, **выключаемый по панели** escape-hatch |
| D5 | СУБД | **Postgres-first, портируемо** (SQLite для тестов, MySQL поддержан; PG-only фичи — opt-in) |
| D6 | Первичные ключи | **Конфигурируемый тип, выбор на уровне каждой панели**, интерактивный вопрос при install/make-panel; конфиг хранит дефолт. Реализация — классы-стратегии «вид столбцов» |
| D7 | Realtime | Transport-agnostic `BroadcastDriver`; **по умолчанию Echo/Reverb + Redis + Null**. SaaS подменяет на RoadRunner WS |
| D8 | Прочее (из черновика, подтверждено) | Laravel `^11\|^12`, PHP `^8.2`; cursor-only пагинация; Manager+Pipeline; Channel Types как конфиг; MIT open-core |
| D9 | Типизация участника/отправителя | **Per-panel: моно-FK по умолчанию** (без `*_type`), полиморфизм с **компактным morph-type** (smallint/alias) только при флаге `mixed_participants` (бот-кейс). Масштаб на `messages` не страдает (см. §2.6) |
| D10 | Агенты/боты | Бот = `Chatable` в своей таблице (люди — `users`). Seam **backend-агностичный** (`ChatAgent`/`AgentHandler`/`AgentRegistry` в ядре); «мозги» — в `botkit` (laravel/ai) через отдельный адаптер `chatom-botkit` (ядро НЕ зависит от botkit). Триггер по умолчанию — @mention/direct; ответ — через `MessageService::send()`. chatom — источник истины по чату, может позже вобрать чат-слой botkit (см. §1.6) |
| D11 | Масштаб | Ядро не препятствует high-load; обязательный чек-лист scale-levers (§2.8): без обязательного fan-out, broadcast-каналы без per-member строк, партиционирование messages (opt-in), cursor+время-PK, swappable Scylla-repo. Экстрим — SaaS ChatomIo |
| D12 | Стратегия хранения (спина) | **Гибрид**: default + простые/однотипные встраивания → **shared schema** (одна типизированная таблица + дискриминатор `panel` + Postgres-партиционирование; НЕ полиморфный morph). Схемно-расходящиеся домены (CRM/support, ≤~10, code-time) → **opt-in per-panel отдельные таблицы**. Per-panel — тяжёлый дифференциатор с ops-ценой, не дефолт |
| D13 | Модель на панель | Панель с отдельными таблицами → **свой тонкий конкретный класс-модель** (генерируется, через model-map), НЕ одна shared-модель с runtime-`$table` (footgun: ломает serialize→rehydrate в очередях/broadcast/Scout) |
| D14 | Threads | Колонки `parent_id`/`thread_root_id`/`reply_count` — в v1-схеме (дёшево), полноценное thread-поведение/UI — v2 |
| D15 | Direct 1:1 | Детерминированный `id` = хэш отсортированного множества участников (один канонический DM, идемпотентный get-or-create, `frozen` для добавлений) |

---

## Раздел 1 — Философия пакета

### 1.1 Что это и чем НЕ является

**`chatom` — это:** доменное ядро чата (каналы/участники/сообщения/реакции/прочтения/пины/вложения-метаданные), публичный PHP-API (Services + DTO), контракты драйверов (Broadcast/Storage/Search/Push/Presence), событийная модель + вебхуки, RBAC на уровне канала, и — ключевое — **механизм панелей** для изоляции доменных чатов в собственные таблицы.

**`chatom` — это НЕ:** транспорт реального времени (только контракт + дефолтный драйвер), хранилище под нагрузку (ScyllaDB/ClickHouse/Manticore — уровень SaaS), AI-модерация/саммари, WebRTC, биллинг, дашборд (отдельный пакет), система аутентификации (User — на стороне потребителя через `Chatable`).

**Граница «пакет ↔ SaaS ChatomIo»:** пакет хранит всё в реляционной БД (Eloquent-миграции), эмитит события и реализует контракты; ChatomIo подменяет `MessageRepository` (ScyllaDB), `BroadcastDriver` (RoadRunner), `SearchDriver` (Manticore), добавляет аналитику/биллинг/AI как драйверы и pipes — **без патчей ядра**.

### 1.2 Главная идея — Панели (Panels)

Панель — **именованная, изолированная конфигурация чата** внутри одного приложения. По аналогии с Filament: у каждой панели свой класс-провайдер, своя «карта» сущностей, свои фиче-флаги и хуки.

- **`default`-панель** — обычный мессенджер на базовых таблицах `chatom_*`. Ставится из коробки.
- **Доменная панель** — встраивание чата в сущность (напр. `App\Models\CrmTask`): генерируется собственный набор таблиц (напр. `crm_task_channels`, `crm_task_messages`, …), своя модель-карта, свои pipes/хуки. Сообщения этого домена **физически не смешиваются** с базовыми и с другими доменами.

**Почему не полиморфная `morph`-связь в одной таблице** (как musonza/chat): полиморфизм засоряет базовые таблицы, мешает типизированным FK и доменным колонкам, усложняет индексы/партиционирование/ретеншн и tenant-границы. musonza/chat (1.2k★) — наглядный анти-кейс: его собственные issue просят cursor-пагинацию (#324) и фиксят `participation_id=null` при выходе (#257). Мы берём у него сильное (трейт `Messageable`+`getParticipantDetails` → наш `Chatable`+`InteractsWithChatom`; fluent-эргономику) и осознанно уходим от слабого.

### 1.3 Честная позиция по масштабу (per-panel таблицы)

Раздельные таблицы на панель — **правильно**, когда: панелей немного и они доменно-осмысленны (CRM-задачи, заявки поддержки, модерация); нужны типизированные доменные колонки и FK; нужен независимый ретеншн/партиционирование/индексы на домен. **Опасно**, когда: панелей десятки/сотни (взрыв числа таблиц) или нужен глобальный кросс-панельный поиск/единый инбокс.

**Митигации (закладываем сразу):**
- Документируем рекомендованный максимум (~10–15 доменных панелей); больше — это сигнал к партиционированию базовых таблиц или к переходу на SaaS-хранилище.
- Кросс-панельные сценарии (глобальный поиск, единый инбокс) обслуживаются через `SearchDriver` и агрегацию на стороне SaaS/потребителя, а не через JOIN базовых таблиц.
- Для крупного одиночного канала закладываем opt-in партиционирование `messages` (Postgres) по времени/каналу — на уровне follow-up миграции, без изменения ядра.

### 1.4 Принципы (что любим/избегаем)

Любим: интерфейс + опциональный трейт (не trait-invasion); конфиг-резолв моделей и таблиц (Spatie/AzGuard-стиль, без closure — config-cache safe); DTO на вход, модель на выход; события парами (cancellable/fact); side-effects через pipes/события, не в доменной логике; cursor-only пагинация; реальные типизированные колонки вместо schemaless по умолчанию.

Избегаем: морф в базовых таблицах; enum для типов каналов (берём конфиг-реестр); offset-пагинацию; runtime-регистрацию панелей через API (только code-time); closures в конфиге; обязательный `extra_data` как способ «прокинуть всё».

### 1.5 Прецеденты/референсы (прямо в философию-док)

GetStream channel-types (→ Channel Types as Config), Spatie laravel-permission (`models`/`table_names`/`column_names` + Registrar), Filament Panels (PanelProvider-класс), AzGuard (`make:guard-panel` + `config.panels` + stub-генератор), DocVault (`Config::table()` + Schema-хелперы + конфигурируемый `id_type`), musonza/chat (контраст-baseline), Discord/Scylla (партиционирование сообщений — ориентир для SaaS).

### 1.6 — Агенты и чат-боты как участники (аддитивно, не ломает базу)

Требование: в чат встраиваются AI-агенты/боты; бот живёт в **своей** таблице, реальные люди — в `users`; решение не должно рушить существующее.

**Ключ: это уже поддержано фундаментом.** Участник — любой `Chatable` (полиморфные `Member.participant_*` и `Message.sender_*` внутри панели). Значит бот = модель потребителя в своей таблице (напр. `bots`/`chat_agents`), реализующая `Chatable` через `InteractsWithChatom`. Люди остаются `users`. **Изменений базовых таблиц нет.** Мульти-модельный паттерн (musonza User+Bot; в экосистеме — `botkit/bot-assistant`: `BotDefinitionRegistry` + `AbstractBotPackageServiceProvider`).

Разделяем **идентичность** и **поведение** (deep module):
- *Идентичность*: бот как `Chatable` (своя таблица). Готово, ничего не добавляем.
- *Поведение* (новое, аддитивно):
  - Контракт `Chatom\Contracts\ChatAgent` (метит `Chatable` как агента) + `AgentHandler::handle(AgentContext): void` — может звать LLM/внешний API и слать ответ через `MessageService::send()` от имени бота.
  - `AgentRegistry` (как `ChannelTypeRegistry`/`PanelRegistry`): маппинг участник-агент → handler.
  - Триггер: opt-in pipe `DispatchToAgents` (после Persist/Broadcast) **или** listener на `MessageSent` → находит агентов-участников канала и ставит job `RunAgent` на каждого (кроме отправителя).
  - Анти-цикл: агент реагирует только на сообщения людей и/или по @-упоминанию (настраивается), идемпотентность по message id.
  - Async через очередь (LLM могут быть медленными).
  - Фиче-флаг `agents` (вкл/выкл на панель/тип канала).
- *Граница (решено)*: «мозги» бота — в **botkit** (на `laravel/ai`, у каждого бота запись в `bot_agents`). chatom даёт только seam: контракты `ChatAgent`/`AgentHandler` + `AgentRegistry` + триггер + анти-цикл + Null/echo-пример. SaaS ChatomIo может иметь свой AI-модуль через тот же seam. Ядро lightweight, **chatom НЕ зависит от botkit**.
- *Триггер (решено)*: настраиваемо; по умолчанию — @-упоминание (через `ParseMentions`/`mentions[]`) или direct-канал; только на сообщения людей; анти-цикл по message id; async-очередь.

**Мост `chatom-botkit` (отдельный пакет-адаптер).** Направление зависимости: `botkit → ... ← chatom`, мост зависит от обоих, ядра — нет.
- Регистрирует `Botkit\Core\Models\BotAgent` как `Chatable` (morph-map) → бот становится участником (`Member.participant_*`), люди остаются `users`.
- Listener на `Chatom\Events\MessageSent` → находит агентов-участников канала → `dispatch` job (кроме отправителя, по триггеру).
- Job/`AgentHandler` зовёт публичный seam botkit: `Botkit::run(type: $bot->type, message: $body, context: [channel_id, message_id, sender], configureAgent: …, scope: $channel->host)` → `BotRunResult::text()`.
- **Ответ бота отправляется через `MessageService::send()`** (с `panel`-контекстом) — НЕ через прямой `Message::create()` — чтобы пройти pipeline/broadcast/webhooks/анти-цикл единообразно. `sender` = бот (`Chatable`).
- История диалога: если канал «разговорный», `configureAgent` инъектирует `agent->continue($conversationId, as: $sender)` (laravel/ai conversation store botkit). chatom — источник истины по каналам/сообщениям; laravel/ai — по LLM-истории бота.
- **Совместимость**: botkit = PHP ^8.4 / Laravel ^13; ядро chatom = PHP ^8.2 / L11–12. Мост-пакет наследует строгие требования botkit; ядро остаётся широким. (Зафиксировать в матрице совместимости моста.)

(Контракты `ChatAgent`/`AgentHandler`/`AgentRegistry` живут в `chatom/core`; реализация `BotAgentHandler` — в `chatom-botkit`. Пакет-адаптер — отдельная фаза вне v1-ядра.)

**Принцип: НЕ привязываться к botkit.** Seam агентов — **backend-агностичный**: `AgentHandler` — generic-контракт, botkit лишь одна из реализаций (могут быть другие движки, кастомные хендлеры, AI-модуль SaaS). botkit нужен мне как *понимание формы* (бот = запись в БД + `run(message)→text`), а не как зависимость. Более того, chatom проектируется как «идеальное» чат-ядро, в которое позже можно **перенести** бот-центричный чат-слой botkit (`AssistantConversation`/`AssistantConversationOperator`): тогда botkit оставит у себя только «мозги» (laravel/ai + identity бота), а каналы/участники/история станут источником истины в chatom. Поэтому базовая модель (каналы/участники/сообщения/прочтения) должна покрывать и этот сценарий (operator-роли, guest-участник, conversation-meta как доменная панель).

---

## Раздел 2 — База данных (сущности, не SQL)

Проектируем **концептуально**: сущность → атрибуты → связи. Это схема **базовой (`default`) панели**; доменные панели получают ту же форму с префиксом/картой имён и вариациями по фиче-флагам (см. §4).

### 2.1 Базовые сущности (ядро)

**Channel** — канал/беседа
| Атрибут | Тип (концептуально) | Назначение |
|---|---|---|
| id | PK (стратегия по панели: uuid7/ulid/bigint) | идентификатор |
| type | string | ключ Channel Type из реестра (`messaging`/`team`/`support`/кастом) |
| name | string, null | имя группы (null для direct — выводится из участников) |
| description | text, null | описание |
| avatar_url | string, null | аватар группы |
| created_by | ref → Chatable | создатель |
| settings | json | overrides поверх ChannelTypeDefinition (slow_mode, read_only, max_members) |
| extra_data | json, null | **опционально**, если включён на панели (D4) |
| last_message_at | timestamp, null | денормализация для сортировки списка |
| last_message_id | ref → Message (soft) | превью последнего |
| member_count | int | денормализованный счётчик |
| archived_at | timestamp, null | архив |
| timestamps | | |

Связи: hasMany Member, hasMany Message, hasMany Pin.
Индексы: `(type)`, `(last_message_at desc)`, детерминированный уникальный ключ для direct-каналов (см. §2.7).

**Member** — участник канала (membership)
| Атрибут | Тип | Назначение |
|---|---|---|
| id | PK | |
| channel_id | ref → Channel | |
| participant_type / participant_id | ref → Chatable (см. §2.6) | кто участник |
| role | enum(owner/moderator/member/guest) | роль (гранты — из ChannelTypeDefinition) |
| last_read_message_id | ref → Message, null | указатель прочитанного |
| last_read_at | timestamp, null | |
| unread_count | int | денормализованный счётчик непрочитанного |
| muted_until | timestamp, null | null=не заглушен; «навсегда» — спец-значение |
| notifications | bool | push для канала |
| joined_at | timestamp | |
| left_at | timestamp, null | null=активен (soft-leave, не удаляем строку → нет фрагментации musonza) |

Связи: belongsTo Channel; morphTo/refTo participant.
Индексы: `unique(channel_id, participant_type, participant_id)`, `(participant_*, left_at)`.

**Message** — сообщение
| Атрибут | Тип | Назначение |
|---|---|---|
| id | PK (стратегия по панели) | uuid7/ulid дают временную сортировку для cursor |
| channel_id | ref → Channel | |
| sender_type / sender_id | ref → Chatable | автор (стабильная ссылка, не на membership) |
| type | enum(text/image/video/audio/file/system/deleted) | |
| body | text, null | null для media-only |
| status | enum(sending/sent/delivered/read) | state-machine (spatie/laravel-model-states) |
| reply_to_id | ref → Message, null | цитата |
| parent_id | ref → Message, null | корень ветки (threads — backlog-флаг) |
| extra_data | json, null | опционально по панели (D4) |
| edited_at | timestamp, null | |
| deleted_at | timestamp, null | soft-delete (scope=self/everyone) |
| timestamps | | |

Связи: belongsTo Channel; refTo sender; hasMany Reaction, hasMany Attachment; belongsTo replyTo.
Индексы: `(channel_id, id desc)` — для cursor-истории; `(channel_id, created_at)`.

### 2.2 Дополнительные сущности (фиче-флаги)

**Reaction** (`reactions`): id?, message_id, participant ref, emoji, created_at — `unique(message_id, participant, emoji)`. Флаг `reactions`.

**Attachment** (`attachments`): id, message_id, type(image/document/voice/video), url, size_bytes, name?, meta(json — width/height/duration/waveform). Файлы — через `StorageDriver`; в БД только метаданные. Флаг `attachments`.

**Pin** (`pins`): id, channel_id, message_id, pinned_by ref, pinned_at — `unique(channel_id, message_id)`; лимит на канал — на уровне сервиса. Флаг `pins`.

> **Read-state — намеренно НЕ per-message** (контраст с musonza `MessageNotification`): используем указатель `Member.last_read_message_id` + денормализованный `unread_count`. Для «кто прочитал сообщение X» в больших каналах — агрегат/верхние-N (порог по настройке), детальные строки не храним.

### 2.3 Инфраструктурные сущности (ядро, не зависят от панели)

**WebhookEndpoint** (`chatom_webhook_endpoints`): id, url, events(json массив), signing_secret, is_active, last_triggered_at, failure_count. Глобальные для приложения.

**WebhookDelivery** (`chatom_webhook_deliveries`): id, endpoint_id, event, payload(json), status, attempts, next_retry_at, last_error — журнал at-least-once + DLQ + бэкофф.

### 2.4 Эфемерные данные (без таблиц)

Presence (online/last-seen) и Typing — в `PresenceStore` (Redis/Cache, TTL), **не в БД**. `heartbeat_ttl≈30s`, `typing_ttl≈5s`.

### 2.5 Что в backlog (не в v1)

Threads (есть флаг + `parent_id`, но без полноценного UI/агрегаций), Polls (отдельный пакет `chatom/polls` — OQ), message_edits-история (в SaaS отдельной таблицей; в ядре — `edited_at` + событие).

### 2.6 Типизация участника/отправителя — per-panel, scale-aware (НЕ blanket-полиморфизм)

Честный вердикт по опасению о масштабе: blanket-полиморфизм опасен именно на `messages.sender_*` (миллиарды строк — лишняя строковая колонка типа + нет FK; Discord держит просто `author_id`), и в меньшей степени на `members` в мега-каналах (раздувание индекса). Поэтому полиморфизм — **не глобальный дефолт, а per-panel опция**:
- **По умолчанию панель моно-типная**: участник = модель из model-map панели (обычно `users`). Тогда `member.user_id` / `message.sender_id` — **обычные типизированные FK без `*_type`-колонки**. Дёшево, есть FK-целостность, компактные индексы. Путь дефолтной messaging-панели и «человеческих» каналов на 100k+.
- **Смешанные участники (флаг `mixed_participants`)** — когда реально нужны разные типы (люди + боты, §1.6): включается полиморфизм, но с **компактным morph-type** (smallint/enum или короткий alias через `Relation::enforceMorphMap`, как `column_names.morph_type` у spatie/azguard), а не FQCN-строкой. Платишь за морф только там, где он нужен.

Итог: гибкость (боты/гетерогенные участники) сохранена, но не облагает налогом самую горячую таблицу сообщений в обычных каналах. (Read-state в любом случае — указатель `last_read_message_id`, не привязан к membership-строке.)

### 2.7 Direct-каналы

Детерминированный идентификатор пары (отсортированные id участников → хэш) даёт идемпотентное «получить/создать 1:1», без дублей. Хранится как уникальный ключ на `channels`.

### 2.8 Адаптация под нагрузку (scale levers ядра) — «проконтролировать в конце»

Ядро не обязано БЫТЬ WhatsApp (экстрим — SaaS ChatomIo на ScyllaDB), но не должно архитектурно мешать масштабу. Обязательный чек-лист, закладываемый в дизайн:
1. **Без обязательного fan-out**: на новое сообщение НЕ пишем `unread_count` в N строк участников. Непрочитанное считаем от указателя `last_read_message_id` по запросу; денормализованный счётчик — опционален, обновляется лениво/в очереди. Для мега-каналов — порог детальных прочтений (как `detailed_reads_threshold` в ChatomIo).
2. **Broadcast/announcement-каналы без per-member строк**: тип канала с неявным членством (подписчики/роль), чтобы не материализовать 100k+ строк `members`. Фиче-флаг.
3. **Партиционирование `messages`** (Postgres, opt-in follow-up миграцией) по каналу/времени для горячих каналов; per-panel таблицы уже изолируют домены.
4. **Cursor-only + время-сортируемые PK** (uuid7/ulid/snowflake) — без offset, стабильный infinite-scroll (ADR-003).
5. **Swappable `MessageRepository`** → ScyllaDB на уровне SaaS без правок ядра (главный клапан экстрим-масштаба).
6. **Компактный morph только где нужно** (§2.6) — моно-FK по умолчанию.
7. **Очереди для side-effects** (broadcast/webhooks/push/agents) — после `PersistMessage`, не в синхронном пути.

> Этот чек-лист — финальный «контроль масштаба» перед утверждением. Research-workflow (тема chat-db-bigtech: WhatsApp/Discord/Slack) валидирует пункты и уточнит пороги/числа; впишу его вердикт сюда и в §1.3.

---

## Раздел 3 — Структура папок (монорепо)

```
chatom/                                  # корень монорепо (private, type:project)
├── composer.json                        # repositories: path packages/*; autoload-dev; scripts test/lint/analyse
├── pint.json · phpstan.neon · rector.neon · phpunit.xml · infection.json5
├── .github/workflows/                   # CI: PHP 8.2/8.3 × L11/L12, +Postgres job
├── docs/                                 # ФИНАЛ: VitePress (Get Started/Installation/Guides/API)
│   ├── plan/                             # этот план (фазовые файлы; удаляется после реализации)
│   └── draft/                            # архив черновика (удаляется)
└── packages/
    └── core/                             # composer: axioma-studio/chatom · namespace Chatom\
        ├── composer.json
        ├── config/chatom.php
        ├── routes/{api.php, channels.php}
        ├── database/
        │   ├── migrations/               # базовые (default-панель) chatom_*
        │   └── factories/
        ├── stubs/                        # шаблоны генераторов
        │   ├── panel/chat-panel-provider.stub
        │   └── migrations/{channels,members,messages,reactions,attachments,pins}.stub
        ├── src/
        │   ├── ChatomServiceProvider.php
        │   ├── ChatManager.php · Facades/Chatom.php
        │   ├── Contracts/               # Chatable, UserResolver, *Driver, PresenceStore, MessagePipe, *Repository, IdStrategy
        │   ├── Enums/                   # MessageType, MessageStatus, MemberRole, AttachmentType, DeleteScope, WebhookEvent
        │   ├── Data/                    # readonly DTO (SendMessageData, CreateChannelData, …)
        │   ├── Models/                  # Channel, Member, Message, Reaction, Attachment, Pin, WebhookEndpoint, WebhookDelivery
        │   │   └── Concerns/            # InteractsWithChatom, HasExtraData, ResolvesPanelTable
        │   ├── Services/                # Channel/Message/Reaction/ReadReceipt/Typing/Presence/WebhookDispatcher
        │   ├── Pipeline/Pipes/          # Normalize…NotifyOffline
        │   ├── Events/ · Exceptions/
        │   ├── Http/{Controllers,Requests,Resources,Middleware}/
        │   ├── Drivers/{Broadcast,Storage,Push,Search}/
        │   ├── Policies/                # ChannelPolicy, MessagePolicy
        │   ├── Panels/                  # Panel (builder), ChatPanelProvider (base), PanelRegistry, PanelTableResolver, PanelMigrationGenerator
        │   ├── Schema/                  # IdStrategy реализации (AutoIncrement/Ulid/Uuid7) + ChatomSchema хелперы
        │   ├── Support/                 # Config (typed accessors), ChannelTypeRegistry, ChannelTypeDefinition
        │   └── Console/Commands/        # InstallCommand, MakePanelCommand, PanelMigrationsCommand, PruneCommand
        └── tests/{Unit,Feature,Arch}/   # Pest + Orchestra Testbench
```

Будущие пакеты монорепо (вне v1): `packages/filament` (дашборд-панель), `packages/dashboard`.

---

## Раздел 4 — Конфигурация и гибкость (ядро задачи)

### 4.1 `config/chatom.php` — форма (Spatie/AzGuard-стиль, без closure)

```php
return [
    'route'   => ['prefix' => 'api/v1/chatom', 'middleware' => ['api']],

    // ── Базовые (default-панель) модели и таблицы ──────────────
    'models' => [
        'channel' => Chatom\Models\Channel::class,
        'member'  => Chatom\Models\Member::class,
        'message' => Chatom\Models\Message::class,
        'reaction'=> Chatom\Models\Reaction::class,
        'attachment'=> Chatom\Models\Attachment::class,
        'pin'     => Chatom\Models\Pin::class,
    ],
    'table_names' => [
        'channels'   => 'chatom_channels',
        'members'    => 'chatom_members',
        'messages'   => 'chatom_messages',
        'reactions'  => 'chatom_reactions',
        'attachments'=> 'chatom_attachments',
        'pins'       => 'chatom_pins',
        'webhook_endpoints'  => 'chatom_webhook_endpoints',
        'webhook_deliveries' => 'chatom_webhook_deliveries',
    ],

    // ── Стратегия первичных ключей (D6) ────────────────────────
    'ids' => [
        'default' => 'uuid7',        // дефолт-ответ интерактивного вопроса; uuid7|ulid|bigint
        'strategies' => [
            'uuid7'  => Chatom\Schema\Internal\Uuid7Ids::class,
            'ulid'   => Chatom\Schema\Internal\UlidIds::class,
            'bigint' => Chatom\Schema\Internal\AutoIncrementIds::class,
        ],
    ],

    // ── User / Chatable ────────────────────────────────────────
    'user' => ['model' => null /* → auth.providers.users.model */, 'resolver' => null],

    // ── Панели (D2/D3): список FQCN классов-провайдеров ─────────
    'panels' => [
        // App\Chatom\Panels\CrmTasksChatPanel::class,
    ],
    'default_panel' => Chatom\Panels\DefaultChatPanel::class,

    // ── Channel Types (конфиг-реестр, ADR-005) ─────────────────
    'channel_types' => [ 'messaging' => [...], 'team' => [...], 'support' => [...] ],

    // ── Pipeline / Drivers / Presence / Attachments / Webhooks ──
    'pipeline' => ['send_message' => [ /* 10 pipes */ ]],
    'drivers'  => [
        'broadcast' => env('CHATOM_BROADCAST', 'echo'),   // echo|redis|null (D7)
        'storage'   => env('CHATOM_STORAGE', 'flysystem'),
        'push'      => env('CHATOM_PUSH', 'null'),
        'search'    => env('CHATOM_SEARCH', 'database'),
    ],
    'presence'    => ['heartbeat_ttl' => 30, 'typing_ttl' => 5],
    'attachments' => ['disk' => env('CHATOM_DISK', 's3'), 'max_size' => [...]],
    'webhooks'    => ['timeout' => 5, 'max_attempts' => 5, 'backoff' => [10,30,60,300,1800]],
    'pagination'  => ['default_limit' => 50, 'max_limit' => 100],
    'extra_data'  => ['enabled' => true],   // глобальный дефолт; панель может выключить (D4)
];
```

Доступ — через типизированный `Chatom\Support\Config` (как AzGuard `Config::rolesTable()`): `Config::table('messages', panel: 'crm_tasks')`, `Config::model('message', panel)`, `Config::idStrategy(panel)`, `Config::featureEnabled('reactions', panel)`.

### 4.2 Панель как класс-провайдер (D2) — переустройство ADR-006

Каждая панель — класс, который потребитель **владеет и переопределяет**. Базовый класс + fluent-builder `Panel`:

```php
// Сгенерированный потребителем класс — его можно править/наследовать
final class CrmTasksChatPanel extends Chatom\Panels\ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('crm_tasks')
            ->host(\App\Models\CrmTask::class)          // сущность, к которой привязан чат
            ->participants(\App\Models\User::class)      // или ->withoutParticipants()
            ->channelType('support')
            ->idStrategy('ulid')                         // PK именно этой панели (D6)
            ->tables([                                   // ПОЛНАЯ карта имён (D3)
                'channels' => 'crm_task_channels',
                'members'  => 'crm_task_members',
                'messages' => 'crm_task_messages',
            ])
            ->models([                                   // ПОЛНАЯ карта моделей (D3)
                'message' => \App\Chatom\Models\CrmTaskMessage::class,
            ])
            ->features(reactions: true, attachments: true, pins: false, extraData: false)
            ->pipes([\App\Chatom\Pipes\NotifyAssignee::class]);
    }

    // ── ХУКИ заполнения/чтения кастомных колонок (вместо extraColumns) ──
    public function fillMessage(SendMessageData $data): array
    {
        return ['is_internal' => $data->meta['is_internal'] ?? false];
    }

    public function presentMessage(Message $m): array  // для Resource/API
    {
        return ['is_internal' => (bool) $m->is_internal];
    }
}
```

Регистрация — code-time, через `config('chatom.panels')` (FQCN, без closure → config-cache safe). Доступ: `Chatom::panel('crm_tasks')`. Фасад/DTO принимают `panel: 'crm_tasks'`; итоговый pipeline = global → channel_type → panel pipes.

**Кастомные колонки (D4) — НЕ в определении панели.** Поток:
1. `chatom:make-panel crm_tasks --host=App\Models\CrmTask` → скаффолдит класс панели (стаб) + регистрирует в конфиге.
2. Правишь класс: фиче-флаги, карта таблиц/моделей, id-стратегия.
3. `chatom:panel:migrations crm_tasks` → генерирует **реальные файлы базовых миграций** по карте/флагам/стратегии (интерактивный вопрос про PK, если не задан).
4. **Свои колонки** добавляешь **обычной follow-up миграцией** (`Schema::table('crm_task_messages', …)`), указываешь свою модель в `->models()` (с `$casts`/аксессорами), заполняешь/читаешь через хуки `fillMessage`/`presentMessage` или observers/pipes, шлёшь во внешние API через pipe/событие.

### 4.3 Карта таблиц + карта моделей (D3)

`PanelTableResolver::table(panel, base)` резолвит имя из карты панели (фолбэк — `{prefix}_{base}` или базовое `chatom_*`). Модели читают `$table`/связи через `Config` (как AzGuard/DocVault), поэтому одна модель-класс работает на любой панели; при необходимости панель подменяет класс через `->models()`.

### 4.4 Фиче-флаги (D3) — какие таблицы/возможности существуют

`participants` (есть ли `members`/роли/прочтения — «чат без участников»), `reactions`, `attachments`, `pins`, `read_receipts`, `extra_data`, `threads`(backlog). Флаги влияют и на генерацию миграций (нет таблицы), и на pipeline/валидацию/Resource. Часть пересекается с `ChannelTypeDefinition` (typing/read/reactions/slow_mode/grants) — панель может переопределить тип.

### 4.5 Первичные ключи как классы-стратегии (D6)

Контракт `Chatom\Contracts\IdStrategy` с методами вида: `key(Blueprint $t)`, `reference(Blueprint $t, string $col, bool $nullable=false)`, `actor(Blueprint $t, string $col)`, `cast(): string`, `modelConcern(): ?string`. Реализации `Uuid7Ids` / `UlidIds` / `AutoIncrementIds`. Стаб-миграции вызывают стратегию (`$ids->key($table)`), а не хардкодят тип. Стратегия выбирается: дефолт из `config('chatom.ids.default')` → перекрывается интерактивным вопросом install/make-panel → фиксируется в классе панели (`->idStrategy()`). Модель применяет соответствующий трейт ключа (`HasVersion7Uuids`/`HasUlids`/—) через `modelConcern()`. Итог: «id vs ulid» решается **на панель, в момент генерации**, а не глобально и не навсегда.

### 4.6 Точки расширения (хуки)

- **Классы панели**: переопределяемые методы `panel()`, `fillMessage()`, `presentMessage()`, `pipes()`, `booted()`.
- **Pipes** (`MessagePipe`): вставка шагов до/после `PersistMessage` без патчей ядра.
- **События** парами (cancellable/fact): `MessageSending/Sent`, `ChannelCreated`, `MemberAdded`, `ReactionAdded`, `MessagesRead`, `PresenceChanged`, … → слушатели/вебхуки/внешние API.
- **Драйверы** через `ChatManager::extend()`.
- **Модель-карта**: подмена любой Eloquent-модели (свои casts/scopes/accessors для кастомных колонок).
- **`extra_data`** (опц., D4): для редких/нетипизированных полей, где миграция избыточна.

---

## Раздел 5 — Структура пакета (классы и контракты)

Берём за основу `docs/draft/Package Structure.md` и Contracts.md (они уже зрелые), с правками под D1–D7. Ключевые элементы:

- **Public API**: фасад `Chatom` → `channels()/messages()/reactions()/presence()/panel()/registerPanel()`. Services: `ChannelService`, `MessageService` (единственная точка отправки — `send(SendMessageData)` через Pipeline), `ReactionService`, `ReadReceiptService`, `TypingService`, `PresenceService`, `WebhookDispatcher`. Сигнатуры — как в черновике (cursor-only `history()/query()`).
- **Contracts**: `Chatable`, `UserResolver`, `BroadcastDriver`, `StorageDriver`, `PushDriver`, `SearchDriver`, `PresenceStore`, `MessagePipe`, `ChannelRepository`, `MessageRepository`, **`IdStrategy`** (новое, D6).
- **Panels**: `Panel` (fluent builder), `ChatPanelProvider` (база, D2), `DefaultChatPanel`, `PanelRegistry`, `PanelTableResolver`, `PanelMigrationGenerator`, `UnknownPanelException`.
- **Schema**: `IdStrategy`-реализации + `ChatomSchema` (условные колонки по флагам/стратегии, аналог `DocVaultSchema`).
- **Console**: `chatom:install` (публикация конфига, вопрос про PK для default-панели, миграции), `chatom:make-panel {name} --host= --force` (скаффолд класса панели + регистрация), `chatom:panel:migrations {panel} [--force]` (генерация реальных миграций по панели), `chatom:prune` (вебхук-журнал/эфемерное).
- **ServiceProvider**: либо Spatie `PackageServiceProvider` (как doc-vault/botkit), либо «сырой» (как azguard) — выбрать на старте; регистрирует конфиг/миграции/роуты/команды, биндит модели/драйверы/стратегии из конфига, собирает `PanelRegistry` и `ChannelTypeRegistry`.
- **Enums / DTO / Events / Exceptions / Http / Policies / Drivers** — по черновику (MessageType/Status, MemberRole, DeleteScope, WebhookEvent; readonly DTO; событийные пары; маппер исключений 4xx; FormRequest+Resource на endpoint; Null-драйверы для тестов).
- **Тесты**: Pest + Orchestra Testbench; Unit (DTO, ChannelTypeDefinition::allows, IdStrategy, sign(), pipes с моками), Feature (Services e2e на SQLite + Null-драйверы; REST), Arch (границы слоёв; драйверы реализуют контракты; модели не зависят от Http; **генератор панели создаёт корректные миграции** — отдельный фокус покрытия).

---

## Раздел 6 — Дорожная карта (фазы реализации)

0. **Док-скаффолд**: создать `docs/plan/{00-overview,01-philosophy,02-database,03-structure,04-config-extensibility,05-package,06-roadmap}.md` из этого плана (рабочая навигация для пошаговой реализации).
1. **v0.1 Scaffold**: монорепо `packages/core`, composer `axioma-studio/chatom`, ServiceProvider, config, Contracts/Enums/DTO/Events, ChannelTypeRegistry+пресеты, IdStrategy-классы, базовые миграции (default-панель), Null-драйверы, `chatom:install` (+вопрос PK), CI-матрица + PG-job.
2. **v0.2 Panels & Generator**: `Panel`/`ChatPanelProvider`/`PanelRegistry`/`PanelTableResolver`, stub-генератор `chatom:make-panel` + `chatom:panel:migrations` (карта таблиц/моделей, фиче-флаги, per-panel PK), Arch/Feature-тесты на генерацию. **Это материализует главную идею.**
3. **v0.3 Core Services**: ChannelService, MessageService через Pipeline (10 pipes), edit/delete(scope)/history(cursor), ReadReceipt (pointer + unread_count), ChannelPolicy+гранты, WebhookDispatcher (at-least-once/backoff/DLQ/HMAC), REST API.
4. **v0.4 Realtime (D7)**: RedisBroadcastDriver, LaravelEchoBroadcastDriver (Reverb/Pusher/Soketi), Redis/Cache/Array PresenceStore, Typing/Presence, docs по Reverb.
5. **v0.5 Attachments**: FlysystemStorageDriver, ValidateAttachments, миниатюры.
6. **v0.6 Reactions/Pins/Mentions/Search**: ReactionService, Pin, ParseMentions, DatabaseSearchDriver (pg_trgm/LIKE).
7. **v1.0 Stable**: ≥80% покрытие, Arch-инварианты, **миграция плана/черновика в VitePress-доки** (Get Started/Installation/Guides/API), example-app (Reverb+Vue), Packagist, релиз. Удаление `docs/plan/` и `docs/draft/`.

---

## Открытые вопросы (под утверждение/доопрос)

1. **Threads/Polls** — backlog в ядре (флаг + parent_id) и Polls отдельным пакетом? (рекомендация: да).
2. **ServiceProvider** — Spatie `PackageServiceProvider` (меньше бойлерплейта) vs «сырой» (полный контроль, как azguard)? (рекомендация: Spatie, при необходимости сырой для тонкой настройки контейнера).
3. **Стандарт имён доменных таблиц** при `make-panel` без явной карты — префикс от host-модели (`crm_task_*`)?
4. **`chatom/filament` (дашборд-панель)** — отдельная фаза вне v1?
5. **DTO sender**: передавать `Chatable $sender` (объект) или `sender_id` (как в части черновика) — унифицировать на объект `Chatable`?

---

## Verification (как проверять по ходу)

- **После каждого среза** — `chatom-reviewer` (read-only ревью канона) + целевые Pest через `/usr/bin/php8.4`; Pint `--test`; PHPStan.
- **Генератор панелей** (риск-зона): тест создаёт панель с разными фиче-флагами и id-стратегиями → проверяет, что сгенерированные миграции применяются на SQLite и PG, таблицы/колонки/ключи соответствуют карте, follow-up миграция с кастомной колонкой накатывается и читается через модель-карту/хук.
- **Изоляция панелей**: сообщения панели A не попадают в таблицы панели B/default; авторизация/broadcast/webhooks работают единообразно через резолвер таблиц.
- **Контрактные тесты драйверов**: Null/Echo/Redis реализуют `BroadcastDriver`; Database/Null — `SearchDriver`; стратегии — `IdStrategy`.
- **Совместимость**: CI-матрица PHP 8.2/8.3 × L11/L12 + отдельный Postgres-job (Docker, БД `*_test`).
- **e2e ручная проверка**: example-app на Reverb+Vue — отправка/получение сообщения, typing, presence, unread.
```

# Финализация дизайна (свод правок по research + D12–D15)

Research-workflow завершён (детали — Приложение F). Ниже — обязательные правки к §1–§6. **При конфликте этот свод приоритетнее ранних формулировок §1.2/§1.3.**

**К §1.2/§1.3 — гибридное хранение (D12).**
- **Default-панель и простые/однотипные встраивания → shared schema**: одна типизированная `chatom_messages` + колонка-дискриминатор `panel` + `extra_data`; масштаб — Postgres declarative partitioning по `created_at`/каналу. (НЕ полиморфный morph `chatable_type/id`.)
- **Схемно-расходящиеся домены (CRM `task_id`+priority; support `is_internal`+resolution), ≤~10, долгоживущие, code-time → opt-in per-panel отдельные таблицы** (типизированные FK, доменные индексы, изолированный vacuum). Тяжёлый дифференциатор с ops-ценой, документируется как осознанный выбор, не дефолт.
- **Запрет per-panel таблиц**: panel==tenant, много однотипных контекстов, runtime/user-created, кросс-панельный глобальный поиск/единый инбокс как core-UX.

**К §2 — схема (D13–D15, F7).**
- **Channel**: + `panel` (дискриминатор, дефолт `default`), `frozen` (bool), `last_message_id` (денорм). Direct 1:1 (D15): `id` = хэш отсортированного множества участников → идемпотентный get-or-create, `frozen` для добавлений.
- **Message**: + `client_message_id` (идемпотентность, unique `(channel, client_message_id)`), `parent_id`+`thread_root_id`+`reply_count` (D14 — колонки сейчас, поведение v2), `quoted_message_id`, `reaction_summary` (денорм). `status` = «принято сервером»; delivered/read per-recipient — ВЫВОДИТЬ из курсоров.
- **Mention** (новая durable-сущность): `(message_id, user_id)` — для нотификаций/инбокса, не репарсить body.
- **Outbox** (новая, F10): `id, event_id, panel, topic, event, payload, available_at, dispatched_at?, attempts, status` — пишется в одной транзакции с сообщением; relay публикует realtime+webhooks.
- **MessageRead**: только явное «прочитано X в HH:MM» в 1:1/малых; в больших — агрегат, не строка на получателя.
- **Модель на панель (D13)**: панель с отдельными таблицами → СВОЙ тонкий конкретный класс-модель (генерируется, model-map), НЕ shared-модель с runtime-`$table`.

**К §4 — конфиг/гибкость (F4–F6, real-vs-jsonb).**
- **Config-flag honesty (F4)**: инфра-зависимые фичи (push/search/automod/retention/url_enrichment) = driver-биндинги, дефолт OFF/unbound, **fail-fast** с понятным исключением — НЕ фейковый bool. Реальные флаги — только дешёвый sync-путь (replies/reactions/slow-mode/max_len/grants).
- **НЕ god-resolver (F5)**: model-swap = container `bind()`; имя таблицы — конкретная модель резолвит сама (`getTable()` из panel-config); фиче-флаги — на типе/панели. Не единый роутер `modelFor/tableFor/featureEnabled`.
- **Real columns vs jsonb (вердикт)**: queried/sorted/joined/FK/reported → РЕАЛЬНАЯ колонка (panel `extraColumns` → отдельная миграция); sparse/read-as-whole/experimental → `extra_data` jsonb (escape-hatch). Реальные — primary, jsonb — осознанный hatch (= D4).
- **Default-панель — через ОДИН центральный resolver** `?string $panel = null`, не магия-строка `'default'` в каждом DTO.
- **FILL кастомных колонок** — per-panel pipe или event-listener (не толстый observer); `mergeFillable`/`mergeCasts` (кэш по классу, фильтр `Schema::hasColumn`); НИКОГДА не авто-`$fillable` из `getColumnListing()`. **READ/shape** — касты/аксессоры + swappable Resource через `config('chatom.resources.*')` + валидирующий резолвер.
- **PK (F8)**: дефолт UUIDv7; ULID де-рекомендуем (остаётся выбором в D6 с пометкой минусов); bigint override для экстрим-объёма. Per-panel выбор + prompt (D6) сохраняется.
- **Плагин-контракт панели — v2** (Rule of Three); в v1 хватает `extraPipes`/`channelType`/model-map/хуков.

**К §5/§6 — миграции и realtime (F9–F10).**
- **Генерация (F9)**: первая установка панели → stub-генерация ОДНОГО timestamped, git-видимого, rollback-able файла через реимплементацию `MigrationCreator`-контракта (НЕ `GeneratorCommand` — он не умеет timestamp; его — только для не-миграционных стабов: класс панели, pipe). `extraColumns` рендерить в ТЕКСТ миграции (не eval). Фикс коллизии timestamp при нескольких панелях за прогон (один Carbon + offset).
- **Эволюция схемы**: НЕ регенерация, а версионные **delta-миграции с фанаутом по реестру** (`Schema::table` по всем префиксам, guard `hasColumn`, список панелей заморожён в дельте). Команда `chatomio:panel-feature <name> <feature>` — включить фичу позже.
- **Realtime (F10)**: `BroadcastDriver` — Null (zero-dep, тесты/CI), Echo (дефолт по D7), Redis. `MessageSent` = `ShouldBroadcast` + `ShouldDispatchAfterCommit` на очереди `broadcasts`, slim `broadcastWith()`. Presence-auth возвращает member-data. **Outbox + webhook-диспетчер (at-least-once/backoff/HMAC/DLQ) + PushDriver(Null/FCM) — в ядре**. Пин Reverb `>=1.7.0` (CVE).

**Остаточные мелкие OQ (дефолчу, поправь при желании):** OQ5 «чат без участников» — фиче-флаг `participants:off` (юзкейс broadcast/лог-лента; read-state там не работает). OQ9 multi-DB per-connection панели — в v1 single-DB префиксы, отдельное соединение — later. extra_data — подтверждено (D4).

---

# Приложение — Реестр находок (durable, чтобы ничего не потерять)

> Это выгрузка разведки (3 Explore-агента + анализ черновика + musonza/chat + схема ChatomIo + reference-пакеты) из рабочего контекста в долговечный файл. После утверждения плана этот реестр (а) разбивается на `docs/plan/*`, (б) ключевые факты пишутся в память mAInd (видны субагентам-исполнителям). Статус research-workflow — см. конец §6/примечание выше.

## A. Экосистема и граница пакета

- **Узлы**: `chatom` (этот пакет, OSS-ядро, MIT) → `ChatomIo` (непубличный SaaS, аналог GetStream) → `corex/messenger` (тонкий слой контрактов+UI над ChatomIo, ADR-007 в Brain) → `FlexCRM` (якорный клиент, ADR-005).
- **Open-core (ADR-004 Brain)**: в ядре — channels/messages/members, read receipts, typing/presence, webhooks, channel types как конфиг, RBAC на канал, контракты драйверов (Broadcast/Storage/Search/Push), **всё в PostgreSQL (Eloquent-миграции)**. НЕ в ядре (Cloud/On-Prem add-ons): ScyllaDB message-repo, RoadRunner WS, AI-модуль, Manticore, биллинг/MAU, ClickHouse-аналитика, GOST/СОРМ/ФСТЭК, дашборд.
- **Brain-доки ChatomIo**: `/home/vostrikov/Vaults/Brain/05-Projects/01-Products/ChatomIo/` (ChatomIo.md, docs/03_Dev/{BRD, Архитектура и стек, Database Schema, API Reference}, ADR-001..005, Message Lifecycle).
- **FlexCRM**: Laravel 12 + corex/*, Inertia+Vue3, Realtime = Reverb (совместное редактирование) + ChatomIo (мессенджер). Чаты привязаны к сделкам/задачам; messages выгружены в ChatomIo (PG не масштабируют под сообщения). `corex/messenger` экономит ~2–3 мес.

## B. Схема ChatomIo SaaS (ориентир масштаба; в ядре — PG-аналог)

Распределение: **PostgreSQL** (apps, users, channels, members, webhooks, bans, mutes, pins, push_tokens, billing) · **ScyllaDB** (messages, message_reads, reactions, message_edits, attachments_meta) · **ClickHouse** (analytics) · **Manticore** (поиск, рус. морфология).
- `channels`: id UUIDv7, app_id, **type** (ключ из ChannelTypeRegistry, не enum; определения типов — конфиг/JSONB), name(null для direct), settings JSONB (overrides типа), **extra_data JSONB (GIN, custom fields клиента: deal_id/order_id)**, last_message_at/id (денорм), member_count, is_archived. Уник. детерминир. ключ для direct.
- `members`: channel_id, user_id, role(owner/moderator/member/guest), **last_read_message_id + last_read_at + unread_count (денорм)**, is_muted/muted_until, push, joined_at/left_at(null=активен). `unique(channel_id,user_id)`.
- ScyllaDB `messages`: PK=(app_id, channel_id), clustering message_id TIMEUUID DESC; type, body, attachments(UDT list), reply_to_id, thread_id, extra_data MAP, is_edited/deleted. **Hot-partition → bucket по дню**. В OSS-ядре это PG-таблица с `reply_to_id`, `parent_id`, `extra_data` JSONB.
- `message_reads` (Scylla): PK=(app_id,channel_id), clustering user_id, last_read_message_id. В каналах >10k — только агрегат read_count + детально top-100 (порог `detailed_reads_threshold`).
- Поток сообщения: REST/WS → JWT → проверка членства (PG) → INSERT (Scylla) → Redis PUBLISH (WS) + Kafka (unread++, webhook-dispatcher, ClickHouse, AI-moder) + Manticore RT.
- ADR Brain: PHP8.3/L11/RoadRunner; ScyllaDB(не Mongo); Redis→Kafka при >100k RPS; open-core; FlexCRM якорь. NFR: <100ms p99 доставка, 100k msg/s, 1M WS.

## C. Существующий черновик chatom (`docs/draft/`, уже зрелый — переиспользуем)

- **Файлы**: Architecture_Chatom, ChatPanel, Contracts, Package Structure, Package Analysis, Roadmap, Открытые вопросы, ADR/{001 Chatable Interface+Trait, 002 Laravel 11+ Only, 003 Cursor-Only Pagination, 004 Manager+Pipeline, 005 Channel Types as Config, 006 ChatPanel Registry(proposed)}.
- **Контракты (готовы, берём как есть, +IdStrategy)**: `Chatable`(getChatomId/Name/Avatar) + трейт `InteractsWithChatom`; `UserResolver`(headless); `BroadcastDriver`(toChannel/toUser/toPresence; Redis/Echo/Null), `StorageDriver`(Flysystem/Null), `PushDriver`(Null; FCM/APNs — add-on), `SearchDriver`(Database/Null), `PresenceStore`(Redis/Cache/Array), `MessagePipe`(handle($data,$next), throws MessageRejectedException), `ChannelRepository`, `MessageRepository`.
- **DTO (readonly)**: SendMessageData, EditMessageData, CreateChannelData, QueryChannelsData, AttachmentData, PushNotificationData. (Решить OQ-5: sender как объект `Chatable`, не id.)
- **Services**: ChannelService (create/direct/query(cursor)/addMember/role/mute/archive), MessageService (**send() — единств. точка через Pipeline**; edit/delete(scope)/history(cursor)/pin), ReactionService (add/remove/summary), ReadReceiptService (markRead/unreadCount/totalUnread/readBy), TypingService (TTL 5s), PresenceService (heartbeat 30s/online/lastSeen), WebhookDispatcher (dispatch/deliver/sign HMAC-SHA256).
- **Pipeline send (10 шагов)**: Normalize → ParseMentions → AuthorizeSender → ValidateAttachments → ApplyContentFilters → EnforceRateLimit → **PersistMessage** → Broadcast → TriggerWebhooks → NotifyOfflineMembers. До Persist = синхронно/может отклонить; после = side-effects (queued). Панель/тип добавляют extraPipes после ContentFilters/типа.
- **ChatManager** (Manager+Driver как Cache/Queue): broadcastDriver/storageDriver/pushDriver/searchDriver + extend(). **Facade `Chatom`** (в черновике `ChatomIo`): channels()/messages()/presence()/panel()/registerPanel().
- **Channel Types (ADR-005)**: `ChannelTypeRegistry`(register/get/has/all) + `ChannelTypeDefinition`(readonly: typingEvents, readEvents, reactions, threads, attachments, slowModeSeconds, grants[role=>actions], extraPipes; allows(role,action)). Пресеты messaging/team/support. Actions: send_message, edit/delete_own, delete_any, add/remove_members, update_channel, pin_message, mute_members, add_reaction.
- **Enums**: MessageType(text/image/video/audio/file/system), MessageStatus(sending/sent/delivered/read — spatie/laravel-model-states), MemberRole(owner/moderator/member/guest), AttachmentType, DeleteScope(self/everyone), WebhookEvent.
- **Events (пары cancellable/fact)**: MessageSending/Sent, MessageUpdated/Deleted, ChannelCreated/Updated/Archived, MemberAdded/Removed/RoleChanged, ReactionAdded/Removed, MessagesRead, TypingStarted/Stopped, PresenceChanged.
- **Exceptions → HTTP**: ChannelNotFound(404), NotAMember(403), MessageRejected(422,->reason), RateLimitExceeded(429,->retryAfter), InvalidChannelType(422), AttachmentTooLarge(413).
- **Модели тонкие**: Channel/Message — HasExtraData (JSONB, теперь опц. по D4); PK UUIDv7 (теперь — стратегия по панели D6); статус через model-states.
- **Roadmap черновика**: v0.1 Scaffold → v0.2 Core Services → v0.3 Realtime → v0.4 Attachments → v0.5 Reactions/Pins/Mentions → v1.0 Stable (>80% cov, Arch, VitePress, example-app, Packagist).
- **OQ черновика**: OSS-1 namespace (**решено: axioma-studio/chatom, Chatom\**), OSS-2 threads/polls (backlog?), OSS-3 минимальный Reverb-fallback для corex/messenger, OSS-4 chatom/dashboard (Filament) когда/OSS-или-commercial.

## D. Паттерны reference-пакетов (мирроринг для chatom)

- **Монорепо** (azguard/doc-vault/corex/botkit): корень `composer.json` (type:project, private, `repositories: path packages/*`, autoload-dev для tests+factories, скрипты test/lint/analyse/refactor/mutate) + `packages/core/{src,config,database/migrations,database/factories,routes,stubs,tests}`. ERP-SDK — не монорепо (исключение).
- **AzGuard PanelProvider (ГЛАВНЫЙ образец для D2)**: команда `make:guard-panel {panel} {domain} {--path} {--role}` через stub-генератор; класс `XGuardPanelProvider extends PanelProvider` с `panel(Panel $p): Panel { return $p->id()->path()->permissionEnums([...]); }`; регистрация в `config('az-guard.panels')` (массив FQCN) + `default_panel`; после генерации `registerPanelInConfig()`. Stubs в `/stubs/panel/*.stub` с токенами `{{ namespace }}`, `{{ panel }}`, `{{ domain }}`; хелпер `generateFile(path, filename, stubName, replacements)`.
- **DocVault (образец для D5/D6 — конфиг-driven схема)**: `config('docvault.id_type')` (id|ulid); миграции вызывают `Config::table('documents')` + `DocVaultSchema::{key,tenant,actor,foreignKey,morphs}($table)` — **условные типы колонок по конфигу, без регенерации**. `table_prefix`, `models`-карта, `route_prefix`, драйверы коллаборации (reverb|hocuspocus) через config-массив с `class`. → наши `Chatom\Schema\IdStrategy` + `ChatomSchema` строятся ровно по этому образцу.
- **Config-хелпер (обязателен, паттерн azguard `Support\Config`)**: типизированные статические аксессоры `rolesTable()`, `roleModel()`, `panels()`, `isEnabled(feature)` поверх `config()` с дефолтами. → наш `Chatom\Support\Config` с per-panel сигнатурами `table(base, panel)`, `model(key, panel)`, `idStrategy(panel)`, `featureEnabled(flag, panel)`.
- **ServiceProvider — 2 стиля (OQ-2)**: (а) Spatie `PackageServiceProvider` через `configurePackage(Package)` — `->name()->hasConfigFile()->discoversMigrations()->runsMigrations()->hasRoute('api')->hasInstallCommand(...)` (doc-vault, botkit; минимум бойлерплейта; есть `AbstractBotPackageServiceProvider` — template-method для вариантов); (б) «сырой» (azguard) — ручной mergeConfigFrom/loadMigrationsFrom/scoped-bindings/tagged/Gate::before/Blade/commands (полный контроль контейнера, важно для Octane через `scoped()`). Рекомендация: Spatie, сырой — если нужна тонкая настройка.
- **Модель-карта/таблицы**: модели резолвят `$table`/связи через `Config::*Table()` и `config('auth.providers.users.model')`; `static::query()` для inheritance-safe; миграции читают `config('*.table_names')` в рантайме.
- **Тесты**: `tests/Pest.php` (uses TestCase + RefreshDatabase по папкам); `TestCase extends Orchestra\Testbench`; `getPackageProviders`, `getEnvironmentSetUp` (sqlite :memory:, auth user model, panels), `defineDatabaseMigrations`→loadMigrationsFrom; factories в autoload-dev; `phpunit.xml` (DB sqlite :memory:). Публикация — именованные теги (`<pkg>-config`, `-assets`).
- **Тек. состояние репо chatom**: только `docs/draft/`, `.claude/` (агенты chatom-*, rules api-controllers/tests/migrations), `.mcp.json` (context7/maind/serena), README-стаб. **Нет composer.json/src/config/migrations/tests** — greenfield.

## E. musonza/chat — контраст-референс (что берём / чего избегаем)

Берём: трейт `Messageable` + `getParticipantDetails()` (→ `Chatable`+`InteractsWithChatom`); fluent-эргономику `Chat::message('..')->from($u)->to($conv)->send()`, `->setParticipant($u)->markRead()/react()`; режимы direct/private/public; participant settings (mute на membership). Таблицы: `chat_conversations/messages/participations/message_notifications/reactions` (префикс `chat_`).
Избегаем (подтверждено его же issue): offset-пагинация (#324 просят cursor) → у нас cursor-only; per-message `MessageNotification` read-state → у нас pointer `last_read_message_id`+`unread_count`; полиморфные участники в общих таблицах усложняют join/index/tenant → у нас per-panel типизированные таблицы; `participation_id=null` при выходе ломает linkage (#257) → у нас sender=стабильная `Chatable`-ссылка, `left_at` soft; кастомизация через subclass+redirect relations неэргономична → у нас config model-map first-class. Зрелость: 1.2k★, v6.5.0 (июль 2025), но архитектура «старого поколения» — хорош как baseline для встроенного чата, не для realtime-масштаба.

## F. Research-workflow — РЕЗУЛЬТАТ (вердикты и коррекции; влить в §1–§6)

Завершён: 22 агента, 7 тем, adversarial-верификация (2 верификатора упали на retry-cap Perplexity — некритично). Полный бриф synthesis-агент записал в `…/stateless-tickling-pnueli-agent-a8f0b1ce5a3b26fb4.md`. Ключевые вердикт-коррекции против черновика:

**F1. Два ОРТОГОНАЛЬНЫХ axis — НЕ смешивать (критично).** Channel Type (ADR-005) = поведение/политика (фиче-флаги, гранты, extra-pipes), app-global, дёшево. Panel (ADR-006) = хранение/изоляция (table-map + model-map + extra-columns + extra-pipes + host). Panel ССЫЛАЕТСЯ на тип, НЕ поглощает его конфиг (не класть max_message_length/automod/push на панель). **Panel ≠ tenant axis** (заявить громко). Наш план уже так — подтверждено.

**F2. Per-panel таблицы — OPT-IN тяжеловес, НЕ универсальный дефолт (спина, OQ1).** Big-tech (Stream/Slack/Discord) = ОДНА типизированная messages-таблица + дискриминатор + партиционирование. Рекомендация: **default-панель = shared schema** (`chatom_*` + колонка-дискриминатор `panel` + extra_data) для 90% потребителей; масштаб — Postgres declarative partitioning, не новые таблицы. (Это НЕ полиморфный morph `chatable_type/id`, который не любим — это одна типизированная таблица с дискриминатором.) **Per-panel отдельные таблицы = осознанный opt-in** ровно для схемно-расходящихся доменов (CRM `task_id` FK+priority; support `is_internal`+resolution), ≤10, долгоживущих, code-time-known — тут они дают типизированные FK + доменные индексы + изолированный vacuum. ВРЕДНЫ для: panel==tenant, много однотипных контекстов, runtime/user-created, кросс-панельный глобальный поиск/единый инбокс как core-UX. Рамка: тяжёлый дифференциатор с реальной ops-ценой, НЕ «дёшево как Filament-панель».

**F3. Footgun «модель-хамелеон» (критично, OQ2).** Одна shared-модель с runtime-`$table` из реестра ЛОМАЕТ serialize→rehydrate в очередях/broadcast/webhooks/Scout — горячий путь chatom. Решение: **тонкий конкретный класс-модель на панель** (через per-panel model-map), НЕ runtime-`$table`. Внутри загруженной панели всё равно партиционировать `messages` по `created_at`.

**F4. Config-flag honesty.** Инфра-зависимые фичи (automod/push/url_enrichment/search/retention) = driver-биндинги, дефолт OFF/unbound, **fail-fast** с понятным исключением, НЕ фейковый bool. Реальные config-флаги — только дешёвый sync-путь (replies/reactions/slow-mode/max_len/grants).

**F5. НЕ god-resolver.** model-swap = container `bind()`; имя таблицы — каждая конкретная модель резолвит сама (`getTable()` из своего panel-config, Spatie-паттерн); фиче-флаги — на типе/панели. Три жизненных цикла, НЕ один роутер `modelFor/tableFor/featureEnabled` (черновой PanelTableResolver-god понижен).

**F6. Панель-API (вердикт solid).** Центральный `ChatPanelRegistry` + value-object, fluent-регистрация; НЕ Filament-per-provider-discovery (over-engineered для headless data-пакета); НЕ single-global-config-map (refuted — панели несут несериализуемое). Наш D2 (класс-провайдер регистрируется в реестр, config = список FQCN, hooks на классе, колонки отдельными миграциями) — ЭТО И ЕСТЬ, и лучше черновика. Default-панель — через ОДИН центральный resolver `?string $panel=null`, не магия-строка в каждом DTO. Плагин-контракт — v2 (Rule of Three).

**F7. Data-model добавки (аддитивные, влить в §2).** `client_message_id` (идемпотентность, unique `(channel,client_message_id)`) — в черновике НЕ было; durable `Mention` (не репарсить body); **Outbox** (`event_id`, транзакционно с сообщением; relay публикует realtime+webhooks); `reaction_summary` денорм на message; `thread_root_id`+`reply_count` (колонки сейчас, поведение позже); `frozen` на channel; distinct-DM id = хэш отсортированного множества участников (один канонический DM, frozen для добавлений). `messages.status` = «принято сервером»; delivered/read per-recipient ВЫВОДИТЬ из курсоров, не из глобального status. MessageRead — только для явного «прочитано X в HH:MM» в 1:1/малых.

**F8. PK.** Research → UUIDv7 дефолт (время-сортируемый, BRIN-friendly), **не ULID**; bigint override для экстрим-объёма одной ноды. Наш D6 «конфигурируемо на панель + prompt» сохраняем, но дефолт=uuid7, ulid де-рекомендуем (с пометкой минусов).

**F9. Migrations.** Stub-генерация timestamped-файла для ПЕРВОЙ установки панели (git/rollback-видимость); НЕ `GeneratorCommand` для миграций (не умеет timestamp) — реимплементировать `MigrationCreator`-контракт; `extraColumns` рендерить в ТЕКСТ миграции (не eval). Фикс коллизии timestamp при нескольких панелях за прогон (один Carbon + offset). ЭВОЛЮЦИЯ схемы — НЕ регенерация, а **версионные delta-миграции с фанаутом по реестру** (`Schema::table` по всем префиксам, guard `hasColumn`, список панелей заморозить в дельте). Команда `chatomio:panel-feature <name> <feature>` — включить фичу позже.

**F10. Realtime/boundary (corrected).** В ядре — domain-events + узкий `BroadcastDriver` (**Null zero-dep**, Echo, Redis), `ShouldDispatchAfterCommit` на очереди `broadcasts`, presence-auth возвращает member-data. **Webhook-диспетчер (at-least-once/backoff/HMAC/DLQ) + Outbox + PushDriver(Null/FCM) — В ЯДРЕ** (тонкий self-hostable механизм; «всё в SaaS» переоценено). SaaS = managed/global (горизонтальный scale, hosted push-gateway, webhook-replay-UI, multi-tenant control plane, AI). Пин Reverb `>=1.7.0` (CVE десериализации Redis-scaling).

**F11. Open Questions владельцу:** OQ1 shared-default vs per-panel-default (спина); OQ2 конкретная модель/панель vs runtime-$table; OQ4 distinct-DM по хэшу; OQ5 чат без участников (юзкейс?); OQ6 threads v1/v2 (колонки сейчас?); OQ9 multi-DB панель; OQ10 extra_data escape-hatch (подтвердить).

---

# Приложение G — RFC: доменная структура + типизация (запрос владельца, после Unit 9a)

## G0. Pipeline/middleware обработки сообщений — УЖЕ РЕАЛИЗОВАНО (вопрос снят)
`Chatom\Contracts\MessagePipe::handle(SendMessageData, Closure $next): mixed` + `SendMessagePipeline` + `config('chatom.pipeline.send_message')` (FQCN по порядку) + per-channelType `extraPipes` + per-panel `extraPipes`. **Спам-фильтр** = класс, реализующий `MessagePipe`, бросающий `MessageRejectedException` для блокировки; добавляется глобально / на тип / на панель. Любое число обработчиков, до/после Persist. ✓

## G1. Доменная структура папок (вместо технической)
Сейчас по ТЕХ-оси (`Models/`, `Contracts/`, `Enums/`, `Repositories/Eloquent/`, `Services/`, `Events/`). Цель — доменные папки, каждая владеет своими слоями:
```
src/
  Channels/    Channel, ChannelRepository(+contract), ChannelService, ChannelPolicy, Events/*, Data/*
  Messages/    Message, MessageRepository, MessageService, Pipeline/{SendMessagePipeline,Pipes/*}, Events/*, Data/*, Enums/{MessageType,MessageStatus,DeleteScope}
  Members/     ChannelMember, Enums/MemberRole, Events/*
  Reactions/ · Attachments/(+AttachmentType) · Pins/ · Mentions/
  Presence/    PresenceService, TypingService, ArrayPresenceStore, CachePresenceStore
  Webhooks/    WebhookEndpoint, WebhookDelivery, OutboxMessage, WebhookDispatcher, Enums/WebhookEvent
  ChannelTypes/ ChannelTypeRegistry, ChannelTypeDefinition, Enums/ChannelAction, Presets
  Panels/      (как есть)
  — общие/технические —
  Drivers/{Broadcast,Storage,Push,Search}/  (тех-домены — оставить)
  Schema/      IdStrategy*, ChatomSchema, PanelTablesBuilder, IdStrategyResolver
  Support/     Config, ChatManager
  Concerns/    InteractsWithChatom, HasChatomKey, HasExtraData, HasChatomPanel  (в КОРНЕ, как у Laravel)
  Console/     Commands · Facades/ · ChatomServiceProvider
```
- **Репозитории**: убрать `Eloquent/`-подпапку (Eloquent — основной канал БД, другого не предвидится) → репозиторий в доменной папке.
- **Contracts**: доменные → в домен; кросс-катящие драйвер-контракты → `Drivers/Contracts` или общий.
- **Enums** по доменам; тесты зеркалят структуру (layer-mirror). Источник конвенции — скилл `php:laravel-structure`.

## G2. Типизированные гранты (enum вместо строк в конфиге)
Источник истины ПРЕСЕТОВ — типизированный PHP (`ChannelTypePresets`) на `MemberRole`+`ChannelAction`; config остаётся cache-safe (скаляры) для override, дефолт-пресеты строятся в коде из enum-ов. `ChannelTypeDefinition::allows(MemberRole, ChannelAction)` уже типизирован. Опц. `Grant`/`RolePermissions` VO.

## G3. Типизированная схема конфига из объектов (опционально/фазно)
`Support\Config` уже даёт typed-аксессоры. Расширить: enum/VO где ценно (`idStrategy`→`IdStrategyType` enum, `driver`→enum) и/или typed config-DTO, валидируемые из config. Полный «config из объектов» — больший шаг (опция).

## G4. Когда применять (timing) — на решение
- **Вариант A**: ОДИН restructure+typing-pass в КОНЦЕ (после 9b/9c/10), 375+ тестов как сеть; один аккуратный механический рефактор namespace/импортов/FQCN.
- **Вариант B**: решить структуру СЕЙЧАС → 9b/9c/10 строить уже в новой + рефактор 1–9a (меньше «строим в старой, потом двигаем», но смешанное состояние).
Риск (оба): меняются namespace всех классов + импорты + FQCN в config/стабах/тестах; с pint/phpstan/тестами управляемо, но отдельный фокус-pass с риск-чеком.

> **Статус RFC: РЕШЕНО (владелец).** G1 = доменные папки (Channels/Messages/Members/...) + общие технические (Drivers/Schema/Support; **Concerns в корне**; **убрать Repositories/Eloquent** → репозиторий в доменной папке). G4 = **ОДИН restructure+typing-pass В КОНЦЕ** (после 9b/9c/10), 380+ тестов как сеть. G3 = **гранты-enum** (пресеты в типизированном PHP на `MemberRole`+`ChannelAction`; config-override остаётся cache-safe) + `Support\Config` typed-аксессоры (`idStrategy`/`driver`→enum где ценно). → в дорожную карту добавлен **Unit R: domain restructure + typed grants/config** (перед CI/доками).

---

# Приложение H — Per-panel конфигурируемость (панель = самодостаточный модуль; запрос владельца)

## H1. Что УЖЕ per-panel (сейчас, без доработок)
table-map, model-map, idStrategy, features (флаги), channelType (какой тип), host-model, хуки (`fillMessage`/`presentMessage`/`booted`), **`extraPipes` — pipeline РАСШИРЯЕТСЯ на уровне панели**, `resource` (поле есть). ⇒ разные обработчики сообщений (спам-фильтр и т.п.) на разных панелях — возможно уже сейчас.

## H2. Поведение/политики per-panel — сейчас ЧЕРЕЗ Channel Type (F1)
По F1 поведение (гранты/флаги/extra-pipes) живёт на Channel Type; панель ССЫЛАЕТСЯ на тип. Разные политики/гранты per-panel достигаются так: панель ВЛАДЕЕТ своим channel type (регистрирует в `booted()` со своими грантами/pipes/флагами). `ChannelPolicy` авторизует по грантам типа → per-panel-тип = per-panel-авторизация. Работает уже сейчас.

## H3. Что ДОБАВИТЬ для полной per-panel гибкости (Unit R / enhancement)
Каждое — точечный резолвер «panel-override ?? global»:
- **Per-panel POLICY override**: `panel->policies(['channel'=>X,'message'=>Y])`; резолвер политик выбирает policy панели (фолбэк — глобальная) — для кастомной логики СВЕРХ грантов.
- **Полный per-panel PIPELINE override**: `panel->pipeline([...])` — заменить базовый send-список (не только доп-pipes). Итог: `panel-pipeline ?? global` + `type.extraPipes` + `panel.extraPipes`.
- **Per-panel SETTINGS**: rate-limits, attachment-лимиты, slow_mode — `panel->setting(key) ?? global` (сейчас глобальный config; сервисы/pipes резолвят через панель).
- **Per-panel DRIVER override**: `panel->broadcast('redis')/storage(...)` — `ChatManager` резолвит с panel-override.
- **Per-panel channel-types scope**: панель регистрирует/ограничивает доступные типы.
Принцип: чистота осей F1 сохраняется — поведение концептуально на типах, но панель-МОДУЛЬ может (a) владеть своими типами, (b) переопределять policy/pipeline/settings/drivers как panel-level override. Самодостаточность без размывания осей.

## H4. РЕШЕНО (владелец): полный объём + F1-чисто.
- **Объём**: ВСЕ override-точки H3 — per-panel **policy** override, **полный pipeline** override, **settings** (rate/attachment/slow_mode), **driver** override, channel-types scope. Панель = полностью самодостаточный модуль.
- **Подход**: панель ВЛАДЕЕТ своим channel type (поведение концептуально на типе) + panel-level override-точки «panel-override ?? global». Оси F1 чисты.
- **Timing**: выделен **Unit P (per-panel overrides)** как функциональный юнит ПЕРЕД Unit R (restructure). Порядок: 10a/10b → Unit P → Unit R → CI → доки → **UI/View SDK (финальная фаза, Приложение I)**.

---

# Приложение I — UI/View SDK (финальная фаза; запрос владельца)

**Запрос:** разработать View-компоненты для чата (встраиваемый виджет-иконка → попап со списком каналов + отдельные страницы каналов, как у ВКонтакте/Intercom), за образец архитектуры взять **GetStream.io** (их open-source SDK, прежде всего `stream-chat-react`): максимальная разбивка по переиспользуемым компонентам, кастомизация (темы/цвета через дизайн-токены), встраиваемость. Дальше — интеграции для других фреймворков (Vue для экосистемы FlexCRM=Inertia+Vue3; Flutter позже).

**Решения-направления (предварительно, уточняются на ресете):**
- **НЕ отдельные репозитории на старте** — чтобы не тянуть время, UI-SDK живут в ЭТОМ монорепо отдельной группой пакетов (имя группы — на выбор, кандидаты в плане: `clients/` или `sdks/` или подпакеты `packages/*`). Полиглот-монорепо (PHP composer-ядро + JS/TS UI-SDK через pnpm-workspace) — взвешивается research'ем.
- Архитектурный образец — `stream-chat-react`: framework-agnostic JS-клиент (аналог `stream-chat-js`) поверх REST + broadcast/webhook API ядра chatom, и поверх него UI-SDK по фреймворкам.
- UI биндится к РЕАЛЬНОМУ публичному API ядра: REST `routes/api.php` + Resources (Channel/Message/Member), broadcast-события (`message.created` и пр.), `chatom.user`-middleware/`Chatable`-auth, webhooks.

**Статус:** отдельный самодостаточный план генерируется research-workflow'ом (Perplexity + анализ исходников GetStream React на GitHub + карта API ядра) и пишется в durable-файл репозитория (`docs/draft/ui-sdk-plan.md`) — чтобы владелец сбросил контекст и продолжил с него начисто. Этот пункт — указатель; полнота — в том файле.
