# P8.2 — Prior art: постоянный реестр reference-источников

Артефакт производит **P8.2**. `block/buzz` и семь изученных систем зафиксированы как
ПОСТОЯННЫЙ reference-источник документации chatom (D8), а не разовая справка — реестр
живёт после заморозки и обновляется НОВЫМИ снимками, а не переписывается.

## 1. Как читать этот документ

**Статус источников.** Все восемь систем ниже — постоянные reference-источники будущей
документации chatom (D8), не разовые справки текущего плана: реестр `REF-*` переживает
freeze и обновляется новыми снимками при следующем обращении к источнику, старый снимок
не удаляется, а помечается устаревшим.

**Заимствуются идеи и цитаты с указанием источника; копирование кода и текста — нет.**

**Правило снимка.** Повествовательная документация источника (`ARCHITECTURE.md` и
аналоги) может отставать от его же кода: у `block/buzz` подтверждено дважды (лимит
кадра WS заявлен 64 KiB в доке, фактический дефолт в коде — 512 KiB; заявленный лимит
`500` результатов на фильтр не подтверждён единой точкой клампа в коде —
`findings/ref-block-buzz-deep.md` §0, поправки 1–2). Расхождение ФИКСИРУЕТСЯ строкой
реестра, а не сглаживается пересказом повествовательной доки: факт цитируется по коду
или миграции, где это возможно, а не по `ARCHITECTURE.md`/аналогичной прозе источника.

**Понижение D51/D61 действует и здесь.** Количественные замеры `block/buzz` (в частности
латентность коммита `0,07 мс` → `~15 мс` [UNVERIFIED] на кейсе `FOR UPDATE` при `200 QPS`
[UNVERIFIED]) первоисточником не подтверждены — подтверждена только ФОРМА правки (миграция
`0022_event_ttl_refresh.sql` → `0024_event_ttl_refresh_shared_lock.sql`,
`findings/P0-P3-rag-sweep-2026-07-26.md` F10). Такие числа приводятся ТОЛЬКО с пометкой
`[UNVERIFIED]`; заимствуется ФОРМА решения (разделяемая блокировка вместо исключительной),
не измеренная цена.

**Лицензии источников — не установлены этим item'ом.** Слой 1 (`findings/**`, read-only,
Required Reads P8.2) не несёт проверки лицензии ни одного из восьми источников; новый
внешний research для этой проверки — вне Scope Included P8.2 (Scope Excluded: «новый
внешний research по системам»). Колонка «Лицензия источника» реестра `REF-*` поэтому несёт
`не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит)` для
всех восьми строк. **Публикация цитат из этих источников в документации chatom с
непроверенной лицензией запрещена** — проверка лицензии переадресуется исполняющему плану
документации (тот же адресат, что и физическая публикация страниц, `root/docs-plan.md` §6).

## 2. Реестр `REF-01…REF-08`

| ID | Система | Что изучено | Снимок (дата · коммит/версия) | Лицензия источника | Источник (URL) |
|---|---|---|---|---|---|
| REF-01 | block/buzz | Модель данных (Nostr-событие как единица данных), слои/крейты, транспорт NIP-01, e2e-семантика, read-state (NIP-RS), партиционирование, outbox/push-очередь, роли и rate-limiting, workflow-kinds — `findings/ref-block-buzz.md` + добор `findings/ref-block-buzz-deep.md` (14 разделов, 9 непокрытых осей закрыты) | 2026-07-26 · коммит `dd222a5` (глубокий разбор; первичный обзор — ветка `main` на ту же дату) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://github.com/block/buzz |
| REF-02 | Matrix / Synapse | Модель данных (DAG событий, room versions), пагинация истории (`/messages` + `/sync` токены), read-state (`m.receipt`/`m.fully_read`), треды как relation (`m.thread`), версионирование per-endpoint | 2026-07-26 · спека v1.19 (текущая на дату обращения) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://spec.matrix.org/latest/ |
| REF-03 | GetStream Chat | Модель канала (`cid`, distinct channel), member vs watcher, keyset-пагинация сообщений (`id_lt/id_gt`), read-state как атрибут member'а, threads/threads-2.0, channel types как presets, roles & permissions | 2026-07-26 · офиц. доки PHP/Node SDK (версия не пронумерована источником) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://getstream.io/chat/docs/php/ |
| REF-04 | Rocket.Chat | Модель rooms/subscriptions/messages, денормализация `lastMessage`/`lm`/`msgs`, read-state в subscription (`unread`/`ls`), два механизма тредов (`tmid` + discussions), REST-конверт, deprecation DDP→REST | 2026-07-26 · офиц. REST/developer-docs (версия не пронумерована источником) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://developer.rocket.chat/ |
| REF-05 | Discord API | Snowflake ID, единый int-enum channel types (треды и DM — тот же channel), keyset `before/after/around`, read-state через сравнение `last_message_id`, permission overwrites (bitfield), lifecycle available/deprecated/discontinued | 2026-07-26 · `docs.discord.com/developers` (текущая версия API v10) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://docs.discord.com/developers/reference |
| REF-06 | Slack API | Conversation как унифицированная абстракция, `ts` как ID сообщения, cursor-пагинация (`next_cursor`), read-cursor (`conversations.mark`), `thread_ts`-модель (плоские треды), Events API (retry 3×), Block Kit | 2026-07-26 · `docs.slack.dev` (версия не пронумерована источником) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://docs.slack.dev/apis/web-api/ |
| REF-07 | Signal protocol | Серверная проекция (identity/prekey bundle, one-time prekey с атомарным изъятием), очередь доставки без истории, sealed sender, Groups v2 (zero-knowledge state), delivery ≠ read receipt | 2026-07-26 · `signal.org/docs/specifications/*` (без единого номера версии спеки) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://signal.org/docs/specifications/x3dh/ |
| REF-08 | ActivityPub (W3C) | Модель AS2 (Object/Activity/Actor/Collection), id как dereferenceable URL, inbox/outbox доставка (push, sharedInbox), `OrderedCollection`-пагинация, `inReplyTo`+`replies`, Tombstone + 410 Gone | 2026-07-26 · W3C Recommendation (текущая, без отдельного номера ревизии на дату обращения) | не установлена: не проверялась этим item'ом (слой 1 фактов о лицензии не содержит) | https://www.w3.org/TR/activitypub/ |

**Анти-подгонка чисел.** Восемь строк реестра при требовании «не менее восьми систем» —
точное совпадение, а не округление; воспроизводится построчной сверкой с D8 (`block/buzz`,
Matrix, GetStream, Rocket.Chat, Discord, Slack, Signal, ActivityPub — семь систем внешнего
research по C8 трассировки + `block/buzz` по C1/C2).

## 3. Таблица заимствований `BOR-01…BOR-38`

Статус — ровно одно из `применено` / `отклонено` / `отложено: <адресат>`. Строка со
статусом `применено` несёт непустого адресата (`D#` плана либо `<артефакт> · <тег>`);
строка `отложено` называет фазу-адресата исполнения БЕЗ придумывания несуществующего `D#`
(Code Guidance «Анти-подгонка (join)»: решение либо существует в D-логе под другим именем
— тогда цитируется, либо ещё не принято — тогда `отложено`, а не `применено` по умолчанию).

| ID | Источник (REF-*) | Идея | Как применено в chatom | Адресат | Статус |
|---|---|---|---|---|---|
| BOR-01 | REF-01 | Client-generated deterministic message id → идемпотентная отправка (`ON CONFLICT DO NOTHING`) | `client_message_id` уже читается пайпом `BroadcastMessage` на `45e14d5` (`grep -c 'client_message_id' packages/core/src/Pipeline/Pipes/BroadcastMessage.php` → `2`) — факт, на котором стоит корреляция доставки | D35 (`MEAS-1`, вердикт по корреляционному признаку payload) | применено |
| BOR-02 | REF-01 | DM = тот же тип сущности, что группа, + `participant_hash`-дедупликация без гонок | Схемное решение (форма PK direct-канала, unique-индекс по хэшу участников) — предмет `root/data-model.md`, вне Required Reads этого item'а | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-03 | REF-01 | Soft-delete членства с обратимостью (`removed_at`, re-add реверсирует) | Схемное решение по колонкам членства | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-04 | REF-01 | Tombstone сообщений вместо hard-delete, оригинал immutable | Схемное решение по `deleted_at`/контенту | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-05 | REF-01 | Правка = отдельная запись (аудит), не `UPDATE content` | Схемное решение — таблица правок vs `edited_at` | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2; D26 фиксирует лишь смежный факт про PostgreSQL FK, не эту развилку) | отложено |
| BOR-06 | REF-01 | Денормализованные проекции (thread_metadata, reactions с PK-уникальностью, event_mentions) | Схемное решение по составу денормализованных таблиц | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-07 | REF-01 | Read-state — один timestamp-курсор на контекст, merge = монотонный максимум (`GREATEST`) | Схемное/API решение (`read_states`, апдейт через `GREATEST`) | отложено: P2/P4 (`root/contracts/rest-wire.md`, `root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-08 | REF-01 | Fire-and-forget побочки после commit (search/push/webhooks не валят отправку) | `chatom_outbox` + `OutboxRelay` уже существуют на `45e14d5`; эквивалентная гарантия требует записи в outbox в ТОЙ ЖЕ транзакции, что и сообщение — это отдельная проверка (`findings/ref-block-buzz-deep.md` §4.4 адресует **P4**, **P5**) | отложено: P4/P5 (проверка транзакционности уже существующего `chatom_outbox`, вне Required Reads P8.2) | отложено |
| BOR-09 | REF-01 | Membership-проверка ДО регистрации подписки на live-канал (закрывает гонку «неучастник получает live-события») | Broadcasting-authorization — предмет `root/contracts/events-wire.md` (P2.3) | отложено: P2.3 (`root/contracts/events-wire.md`, вне Required Reads P8.2) | отложено |
| BOR-10 | REF-01 | Партиционирование по времени + композитные индексы `(container, created_at, id)` | `SCHEMA-1`/`SCHEMA-2` — PK `chatom_messages` не несёт ключа партиционирования, зависимые таблицы держат FK-каскад на партиционируемую таблицу; адресовано items фазы P4 | D23 (`SCHEMA-1`, `SCHEMA-2`) — премиса «FK на партиционированную таблицу запрещена» скорректирована D26 (PostgreSQL 12+ поддерживает; ограничение реально в MySQL, не в PostgreSQL) | применено |
| BOR-11 | REF-01 | `created_at`-fence против скачков клиентских часов | Схемное решение (clamp/floor на insert) | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-12 | REF-01 | Ephemeral-класс событий (typing/presence) мимо БД, только broadcast | Presence — feature-пакет ЗА контрактом ядра (вариант C границы), typing/presence не входят в 6 таблиц домена разговора | D11 (вариант C: «realtime/webhooks/поиск/**presence**/вложения/push — feature-пакеты за контрактами») | применено |
| BOR-13 | REF-01 | Иммутабельный hash-chain audit-trail модерационных действий (опциональная `chatom_audit`) | Не решено — опциональный механизм, D-записи нет | отложено: P4/P8 (обязательство не заведено, опциональный механизм) | отложено |
| BOR-14 | REF-01 | Per-channel `UPDATE` на каждое сообщение сериализует горячий канал (кейс миграции `0022`→`0024`, `[UNVERIFIED]` замер `0,07 мс` → `~15 мс` [UNVERIFIED] при `200 QPS` [UNVERIFIED]) | Обязательный нагрузочный профиль «один горячий канал» для инварианта `S13` | D31 (`S13`, обязательный профиль «один горячий канал» из P1.6/P4.3) | применено |
| BOR-15 | REF-01 | `PresenceStore::keys(pattern)` замораживает `KEYS`-семантику — нужен bulk-контракт по списку ключей | Заведено адресатом в item P2.1 с обязательным вердиктом до закрытия | D18 (`BLOCK-1`) | применено |
| BOR-16 | REF-01 | Роль `bot` вне иерархии ролей; право обязано зависеть и от роли ЦЕЛИ, не только актёра | Заведено адресатами в item P2.1/P1 с обязательным вердиктом до закрытия | D18 (`BLOCK-2`, `BLOCK-3`) | применено |
| BOR-17 | REF-01 | Правило живой поверхности: элемент без точки чтения/испускания в коде И теста — не «keep по умолчанию» | Правило разложено по items P2.4 (уровень config-ключа) и P2.8 (исполняемый гейт) | D17 | применено |
| BOR-18 | REF-01 | Outbox-очередь: claim-lease с `lease_until` + recovery-индекс + gate «нет подписчиков — нет работы» | `SCHEMA-3` — `chatom_outbox` несёт `status`/`attempts`/`available_at`/`dispatched_at`, но НЕ несёт аренды (`claim_id`/`lease_until`); заведено адресатом в P4.5 | D23 (`SCHEMA-3`) | применено |
| BOR-19 | REF-01 | Reference-факт цитируется по коду/миграции, а не по повествовательной доке источника (мораль поправок `findings/ref-block-buzz-deep.md` §0) | Правило применено в ЭТОМ документе: снимок `dd222a5` и все факты §1 цитируются по коду/миграции, а не по устаревшему `ARCHITECTURE.md` | P8.2 (этот документ, раздел 1 «Правило снимка») | применено |
| BOR-20 | REF-01 | Storage «не авторитетно»: право на файл — из БД, не из знания URL; развилка proxy vs presigned решается явно | Кандидат `open-questions.md` (`findings/ref-block-buzz-deep.md` §13 п.5), D-записи нет | отложено: P2.5/P4 (кандидат трекера, не заведён D-записью) | отложено |
| BOR-21 | REF-01 | `hidden_at` (скрыл у себя) ≠ `left_at` (вышел) — разные записи | Схемное решение по составу колонок членства | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-22 | REF-01 | Fail-closed при недоступности хранилища rate-limit (503, не «пропустить») | У chatom `RateLimiter` на cache-драйвере; поведение при недоступности кэша не зафиксировано контрактом | отложено: P2.5/P5 (`findings/ref-block-buzz-deep.md` §8 «Вердикт для chatom», вне Required Reads P8.2) | отложено |
| BOR-23 | REF-01 | Падение шины (Redis/аналог) не должно валить отправку сообщения — broadcast идёт `DB::afterCommit` | У chatom `broadcast` уже идёт через `DB::afterCommit` на `45e14d5` (тот же контракт) — требует фиксации как ГАРАНТИЯ, а не деталь реализации | отложено: P2.3/P5 (фиксация контракта и тест «broadcast-драйвер падает → сообщение сохранено», вне Required Reads P8.2) | отложено |
| BOR-24 | REF-01 | Реплей после обрыва: `since = last_seen − ε`, keyset-курсор устойчив к «догнать с момента X», ε-перекрытие → клиент дедуплицирует по id | Требование к курсору realtime-контракта | отложено: P2.3/P2.5/P4 (курсор + индекс, вне Required Reads P8.2) | отложено |
| BOR-25 | REF-02 | Read-state тремя механизмами: receipts per (channel, user, thread_id nullable, message_id, visibility) + персистентный fully-read marker + денормализованные `notification_count`/`highlight_count` (mentions отдельно) | Консенсус-паттерн «курсор в membership + денормализованный счётчик» (п. 2 консенсуса `findings/ref-chat-systems.md`) | отложено: P2/P4 (`root/contracts/rest-wire.md`, `root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-26 | REF-02 | Токен-пагинация `/messages` + связка с realtime (`prev_batch` закрывает gap между подпиской и историей) | Требование к API-контракту курсора в realtime-ответах | отложено: P2.5 (`root/contracts/rest-wire.md`, вне Required Reads P8.2) | отложено |
| BOR-27 | REF-02 | Треды/реакции как relations в единой таблице `message_relations`; правки — replace-событие, удаление — redaction-паттерн | Схемное решение по составу relation-таблицы | отложено: P4 (`root/data-model.md`, вне Required Reads P8.2) | отложено |
| BOR-28 | REF-03 | Read-state как атрибут membership: `last_read_at`+`last_read_message_id`+денормализованный `unread_count`; mark unread | Консенсус-паттерн (п. 2 консенсуса), см. BOR-25 | отложено: P2/P4 (вне Required Reads P8.2) | отложено |
| BOR-29 | REF-03 | Двухрежимная пагинация в контракте явно: messages — keyset по id; списки каналов — limit/offset с обязательным фильтром членства | Требование к REST-контракту (консенсус п. 1) | отложено: P2.5 (`root/contracts/rest-wire.md`, вне Required Reads P8.2) | отложено |
| BOR-30 | REF-03 | Channel types как permission/feature presets в config; фасад-вызовы = server-side bypass | Config-контракт типов канала — грант-модель роль→действия | отложено: P2.4/P1 (`root/contracts/config-schema.md`, вне Required Reads P8.2) | отложено |
| BOR-31 | REF-04 | Membership-строка = read-state + UI-state (`unread_count`, `last_seen_at`, `alert`, `is_favorite`, `hidden`) | Схемное решение по составу `memberships` | отложено: P4 (вне Required Reads P8.2) | отложено |
| BOR-32 | REF-04 | Денормализация на канале: `last_message_id` (FK, не копия) + `last_message_at` (non-nullable, cursor-ключ) + счётчики | Консенсус-паттерн (п. 3 консенсуса `findings/ref-chat-systems.md`) | отложено: P4 (вне Required Reads P8.2) | отложено |
| BOR-33 | REF-05 | Keyset `before/after/around` + `limit` (max 100, default 50) по сортируемому ID; взаимоисключаемость в FormRequest | Требование к REST-контракту истории сообщений (консенсус п. 1) | отложено: P2.5 (`root/contracts/rest-wire.md`, вне Required Reads P8.2) | отложено |
| BOR-34 | REF-05 | ID в JSON — строки (защита от переполнения в JS) | Требование к сериализации ресурсов | отложено: P2.5 (вне Required Reads P8.2) | отложено |
| BOR-35 | REF-06 | Cursor-конверт `{data, meta:{next_cursor}}`, пустой курсор = конец, клиент не судит по count | Требование к общему пагинационному конверту (антипаттерн-урок №6 `findings/ref-chat-systems.md`) | отложено: P2.5 (вне Required Reads P8.2) | отложено |
| BOR-36 | REF-06 | Events-контракт webhooks: `event_id` + retry 3×(0/1мин/5мин) + retry-заголовок + circuit-breaker поверх outbox | Требование к контракту webhooks поверх уже существующего `chatom_outbox` | отложено: P2.3/P2.5 (вне Required Reads P8.2) | отложено |
| BOR-37 | REF-07 | Encryption-agnostic контент: дискриминатор `content_encryption`, серверные фичи (поиск, превью) гейтятся на `none` | Точка расширения под опциональное E2EE, ядро остаётся plaintext | отложено: P2.6/P4 (`root/contracts/extension-points.md`, вне Required Reads P8.2) | отложено |
| BOR-38 | REF-08 | Tombstone-паттерн вместо hard-delete + `410 Gone` в REST; id как dereferenceable URL наряду с PK | Консенсус-паттерн мягкого удаления (п. 7 консенсуса) + точка расширения федерации | отложено: P2.5/P2.6 (вне Required Reads P8.2) | отложено |

**Анти-карго-культ.** Ни одна строка `применено` не опирается на формулировку «как у
Discord» / «по образцу Slack» без названной проблемы и цены: `BOR-10`/`BOR-14`/`BOR-15`/
`BOR-16`/`BOR-17`/`BOR-18` называют конкретный дефект (нарушенный инвариант схемы,
непроверяемый бесконечный `KEYS`, одномерная матрица прав, мёртвая поверхность,
безлизинговая очередь) и конкретную цену (ломающая миграция, блокировка релея, дыра в
модели прав, вводящее в заблуждение обещание, зависшая/задублированная работа). Большинство
строк реестра — `отложено`, а не `применено`: это не недоработка item'а, а честный итог
Anti-подгонки — вопрос схемы/API/config, ФАКТИЧЕСКИ решённый фазами P2/P4 в артефактах
(`root/data-model.md`, `root/contracts/*.md`), не входящих в Required Reads P8.2, остаётся
`отложено` с точным адресатом, а не помечается `применено` по «наверное, уже сделано».

## 4. Таблица сознательных отказов `REJ-01…REJ-13`

«Взяли всё» — запрещённый ответ (Implementation Rules item'а). У каждой из восьми систем
реестра — минимум одна отвергнутая часть.

| ID | Источник | Идея | Почему НЕ взято | Что взято взамен |
|---|---|---|---|---|
| REJ-01 | buzz | Nostr-протокол (NIP-01 REQ/EVENT/EOSE, подписанные события, kind-числа как система типов) | chatom — серверный Laravel-пакет с Eloquent-моделями и HTTP/broadcast API потребителя; generic event-log вместо типизированных таблиц и Nostr wire-формат ломают DX пакета | Типизированные Eloquent-таблицы домена разговора; REST + broadcasting вместо relay-протокола |
| REJ-02 | buzz | Криптоидентичность как замена auth (Schnorr pubkey = аккаунт, NIP-42/98) | chatom привязывается к auth хост-приложения (User model / morph); ключи-как-идентичность — чужой слой ответственности пакета | Auth хост-приложения (стандартный Laravel-guard/morph) |
| REJ-03 | buzz | Ephemeral/replaceable/parameterized kind-диапазоны как система типов события | В реляционной модели это просто разные таблицы/колонки; перенос числовых диапазонов kind — карго-культ | Реляционные таблицы с явной семантикой (события/реакции/упоминания как отдельные сущности) |
| REJ-04 | buzz | Relay-mesh, TLA+/Tamarin формальные спеки, push-gateway как отдельный доверительный домен | Инфраструктура standalone-продукта с собственной командой формальной верификации; для пакета — оверинжиниринг | Push — драйвер-абстракция (feature-пакет за контрактом, D11) |
| REJ-05 | buzz | Per-device read-state blobs с `client_id`/slot-id (модель «сервер не доверен») | chatom — сервер-авторитет по построению (D11 вариант C); достаточно строки `(user, channel)` с `GREATEST`-мержем без per-device слота | Read-state = один курсор per (user, channel), см. BOR-07 |
| REJ-06 | Matrix | DAG событий + federation + state resolution (`prev_events`, room versions v2/v6/v11/v12) | Федерации в ядре нет (D11: реализм границы «домен разговора», не межсерверный протокол); «Matrix-DAG не тащить — цена state resolution не окупается для пакета» (`findings/ref-chat-systems.md`, «Развилки», строка «Федерация») | Ядро без федерации; id-как-URL и addressing-модель закладываются под будущий adapter-пакет (см. REJ-08) |
| REJ-07 | GetStream | «Permissions checking only happens on the client-side calls. Server-side allows everything» — доверие клиенту в проверке прав | chatom server-authoritative: авторизация обязана быть server-side (Laravel Gate/Policy), клиентский bypass — дыра безопасности, а не оптимизация | GetStream-модель ролей/грантов (роль → действия, скоупы app→type→channel) БЕЗ клиентского bypass — Gate/Policy-слой (`findings/ref-chat-systems.md`, «Развилки», строка «Permissions») |
| REJ-08 | Rocket.Chat | DDP/websocket как основной realtime-протокол (сам вендор депрекейтит его в пользу REST) | Устаревающий протокол первой стороны; chatom с самого начала строится на Laravel Broadcasting/Reverb, а не на кастомном DDP | Broadcasting-контракт поверх Reverb/Echo (события по словарю, не DDP-методы) |
| REJ-09 | Discord | Permission-битфилды с четырёхслойным overwrite-разрешением (@everyone guild → роли → overwrite канала → overwrite роли → overwrite member'а) | Излишняя сложность для пакета вне контекста guild-масштаба; «bitfield не тащить» — GetStream-модель ролей идиоматичнее для Laravel (`findings/ref-chat-systems.md`, «Развилки», строка «Permissions») | Grants per channel-type preset в config (см. REJ-07) |
| REJ-10 | Slack | Block Kit — структурированный JSON UI-контент (section/header/actions/rich_text, ≤50 blocks) | Продуктовый UI-слой, не ядро домена сообщения; «блоки — не в core (feature-пакет)» (`findings/ref-chat-systems.md`, «Развилки», строка «Контент») | `content` (text) + `type` + attachments-таблица + JSON `meta`; блоки — потенциальный feature-пакет |
| REJ-11 | Signal | X3DH/Double Ratchet, sealed sender, zero-knowledge Groups v2 | Клиентская криптография + отдельная инфраструктура (SGX enclave/ORAM для contact discovery); «отказ от знания membership — осознанно другой продукт, ломает прикладную ценность chatom (права, поиск, история)» (`findings/ref-chat-systems.md`, (д) «Выводы для chatom») | Encryption-agnostic `content_encryption`-дискриминатор как опциональная точка расширения (см. BOR-37) |
| REJ-12 | ActivityPub | Полная федеративная модель как ВНУТРЕННЯЯ (не опциональная) — S2S push-inbox, sharedInbox fan-out | «Применим ТОЛЬКО как опциональный S2S-adapter-пакет поверх ядра, не как внутренняя модель» (`findings/ref-chat-systems.md`, (е) «Вердикт и заимствования») — федерация вне ядра по D11 | id-как-URL + addressing-модель как задел под будущий adapter-пакет (см. BOR-38) |
| REJ-13 | ActivityPub | Типизированный read-state/receipt — в спеке AP такого понятия нет вовсе | chatom обещает read-курсоры как часть контракта (см. BOR-07/BOR-25/BOR-28); заимствовать «отсутствие read-state» значило бы отказаться от уже принятого обязательства | Read-state — собственный контракт chatom (курсор + денормализованный счётчик), AP здесь не источник |

## 5. Что из prior art стало обязательством chatom

Идеи ниже пересекли черту «справочное → инвариант/контракт»: они не просто упомянуты в
prior art, а закреплены D-записью или тегом замороженного контракта.

- **D8** — сам факт постоянного reference-статуса восьми источников (учреждение этого
  документа).
- **D17** — правило живой поверхности (мёртвая поверхность не входит в контракт), прямой
  вывод из мёртвых kind-диапазонов и мёртвых конфиг-ключей buzz.
- **D18** (`BLOCK-1`, `BLOCK-2`, `BLOCK-3`) — bulk-контракт вместо `KEYS`-паттерна, роль
  `bot` в `MemberRole`, двумерная матрица прав (роль актёра × роль цели).
- **D23** (`SCHEMA-1`, `SCHEMA-2`, `SCHEMA-3`) — требование ключа партиционирования в PK,
  запрет FK-каскада на партиционируемую таблицу без пересмотра, аренда (`claim_id`/
  `lease_until`) в outbox.
- **D26** — корректирующая поправка премисы `SCHEMA-1`/`SCHEMA-2`: запрет FK на
  партиционированную таблицу — не свойство PostgreSQL (поддерживается с версии 12), а
  проектное решение buzz под их нагрузку; инвариант `S12` сохраняется, но с исправленным
  обоснованием (портируемость/цена проверки, а не несуществующий запрет СУБД).
- **D31** (`S13`) — обязательный нагрузочный профиль «один горячий канал», прямое следствие
  наблюдения о сериализации per-channel `UPDATE`.
- **D35** (`MEAS-1`) — корреляционный признак доставки (`client_message_id`+`actor_id` в
  broadcast-payload) как условие измеримости latency-метрики — тот же паттерн
  client-generated id, что у buzz.
- **D4** — инварианты схемы `S1–S11` выведены в том числе из консенсуса Matrix/Discord/
  Slack/GetStream/Rocket.Chat (keyset/ID/денормализация/outbox/партиционирование).
- **D11** (вариант C границы ядра) — presence как feature-пакет за контрактом ядра,
  согласуется с ephemeral-паттерном buzz (typing/presence мимо персистентного домена).

## 6. Судьба документа

`root/docs-plan.md` (P8.1, разделы 1–3) не несёт собственной строки `PG-*`/`DOC-*` для
`root/prior-art.md`: карта Diátaxis покрывает страницы `docs/**` и приёмный реестр
`LEG-*`/`WRK-*`/`TST-*`, а `root/prior-art.md` — root-артефакт ЭТОГО плана (тот же класс,
что `root/code-plan.md`, `root/test-strategy.md`), не кандидат `docs/**` на этом проходе.
Это зафиксированный факт, а не додуманное решение: `grep -n 'prior-art' root/docs-plan.md`
даёт пустой вывод на всём файле.

Тип назначен в `plan.md` `## 7. Contracts` (строка `Exported`, столбец «Потребители»):
`root/prior-art.md` → **`документация проекта (explanation) · отдельный план работ по
докам`** — то есть если содержимое этого реестра когда-либо попадёт на страницу `docs/**`,
её тип по Diátaxis — `explanation` (контекст и происхождение решений, не инструкция и не
справочник сигнатур), а физическую публикацию и выбор конечного пути назначает будущий
проход `docs-plan` вместе с исполняющим планом документации — та же переадресация, что
`root/docs-plan.md` §6 уже применяет ко всем шести вердиктам `rewrite`/`split`.
