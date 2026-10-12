# P1.5 r8 — инвентаризация чтений `messages` и наружных поверхностей

База: `b66d26cb` (P1.5 r7 GREEN). Владельческое переоткрытие 2026-10-12, исполнитель claude-code/claude-opus-5-5/xhigh.
Метод: grep по `packages/*/src` (статусы, `model('message')`, `table('messages')`, классы моделей, отношения
`message`/`replyTo`/`messages`, `->find*` по репозиториям сообщений) + AST-скан `tests/Arch/MessageVisibilityTest.php`
(тот же скан, что теперь держит инвариант). Пакет `testkit` и `*/Schema/Steps/*` (DDL) исключены из скана с причиной.

## 1. Правило и аудитории (D18)

Одна точка: `Chatom\Messages\MessageVisibility` (SpiC, core). Показано = не удалено и (не withheld ИЛИ читатель —
модератор канала). Withheld = `MessageStatus::isHiddenFromStream()` (`pending`, `hidden`). Модератор = активный
участник с grant `ChannelAction::DeleteAnyMessage` (решение `Authorizer::can`). Удалённое не видно никому; у автора
исключения нет. Канал решает `ChannelPolicy::view` до этого правила.

| Аудитория | Конструктор | Где применяется |
|:--|:--|:--|
| stream | `MessageVisibility::stream()` | всё общее для читателей: история, сообщение, пины, упоминания, поиск, счётчики, номера постов, ранги, accepted-пойнтер, листинги по нескольким каналам, realtime fan-out, цели контентных операций |
| модератор одного канала | `MessageVisibility::forViewer($actor, $channel)` | модераторские поверхности форума: посты темы, пойнтеры темы, очередь флагов, flag/hide/restore, resolve flag |
| решение под lock | `MessageVisibility::decided(bool)` | только `PersistFlagPost::handle` (canModerate на строках Reauthorize; arch-allowlist `decided`) |
| system (без читателя) | — (allowlist `reads`) | доверенный PHP API (`Messages::find/findMany`), проекции, repair, diagnostics, запись и lock |

Недопоказ (stream там, где модератор мог бы видеть больше) никогда не утечка; поэтому core-чтения остаются на
stream, а модераторское исключение есть только на модераторских поверхностях форума.

## 2. Чтения, доходящие до читателя

Предикат «до» — состояние на `b66d26cb`; «после» — r8. Тесты: VM = `tests/Integration/Security/VisibilityMatrixTest.php`
(маршрут × статус × зритель, дифференциальный оракул), VO = `VisibilityOracleTest.php`, WE = `WithheldEventSurfaceTest.php`,
пакетные тесты — `packages/<pkg>/tests/...`.

| # | Поверхность | Код | До | После | Зрители | Тест |
|:--|:--|:--|:--|:--|:--|:--|
| R1 | `GET channels/{c}/messages` | `EloquentMessageRepository::getHistory` | `whereNotIn(status, [pending,hidden])` + SoftDeletes | `stream()->constrain` | все участники одинаково | VM messages.index, HistoryCursorTest |
| R2 | `GET messages/{m}`, PATCH/DELETE, reactions, pin/unpin, node action, forum vote | `ResolvesChatomHttp::visibleMessageOrFail` | `isHiddenFromStream && !seesWithheld(closure)` | `stream()` / `forViewer()` при `moderation: true`; `shows()` | stream; модератор только на forum flag/hide/restore | VM messages.*, reactions.*, pins.*, nodes.actions, forum.messages.*; VO |
| R3 | `GET mentions` | `EloquentMentionRepository::visibleMessageIds` (+ `forUser` eager load) | `whereNotIn` | `stream()->constrain` (подзапрос) | stream | VM mentions.index, MentionsHttpTest |
| R4 | `GET channels/{c}/pins` | `EloquentPinRepository::paginateForChannel` | `whereNotIn` + SoftDeletes | `stream()->constrain` | stream | VM channels.pins, PinHttpTest |
| R5 | `GET channels/{c}/recovery` | `EloquentRecoveryReader::readSpace/messageRow` | ручной `deleted`/`isHiddenFromStream`; pins: `whereNull+whereNotIn` | `stream()->shows` (тело/контент), pins `stream()->constrain`; tombstone всех строк — по протоколу | stream | VM channels.recovery (+ проверка пустого tombstone), RecoveryHttpTest |
| R6 | `GET channels/{c}/unread`, viewer read bits | `EloquentMessageRepository::countUnread`, `latestInChannel`; `ViewerProjection::loadReadState` | `whereNotIn`; `isHiddenFromStream` | `stream()` | stream | VM reads.unread, ReadReceiptServiceTest |
| R7 | total unread | `EloquentChannelRepository::totalUnreadForUser` | `whereNotIn + whereNull` (raw) | `stream()->constrain($q, $table)` | stream | ReadReceiptServiceTest |
| R8 | `POST channels/{c}/read` (up_to) | `AdvanceReadWatermark` | `!trashed && !isHiddenFromStream` | `stream()->shows` | stream | VM reads.store |
| R9 | readBy (PHP API) | `ReadReceiptService::readBy` | `trashed || isHiddenFromStream` | `stream()->shows` | stream | ReadReceiptServiceTest |
| R10 | `GET channels/{c}/search` | `DatabaseSearchDriver::search`, `SearchService::search` | `whereNotIn`; `!isHiddenFromStream` (удалённое внешнего драйвера проходило) | `constrain`; `shows` (ловит и trashed от внешнего драйвера) | stream | VM channels.search, packages/search tests |
| R11 | channel activity (repair) | `ActivityRebuilder::latest` | `whereNotIn` + условный `whereNull` | `stream()->constrain` | общий агрегат | — (repair) |
| R12 | `GET forum/topics/{slug}` посты | `ForumPostReadRepository::history` | `unless(includeHidden, whereNotIn)` | `history(..., MessageVisibility $visibility)`; контроллер `forViewer()` | модератор видит withheld | VM forum.topics.show, ForumModerationTest |
| R13 | пойнтеры темы (feed/show/accept/create) | `ForumTopicWithheldPointers` + `ForumPostReadRepository::withheldAmong` | `whereNotNull(deleted_at) OR status IN hidden` + `canModerate` | `whereNot(stream()->constrain)`; `forViewer()->includesWithheld` | модератор видит withheld-пойнтер | VM forum.topics.index/show |
| R14 | номера постов, latest_post_number, unread | `ForumReadStateReadRepository` (4 запроса) | `WITHHELD` + `whereNull` | `shown()` → `stream()->constrain` | общий агрегат | VM forum.topics.index, forum.topics.read; ForumReadStateTest |
| R15 | ранги (top/hot), accepted-бонус | `ForumRankingReadRepository` (3 запроса) | `WITHHELD` + `whereNull` | `stream()->constrain` | общий агрегат | VM forum.topics.index (после recompute), ForumRankingTest |
| R16 | `GET forum/search` (+ `solved`) | `ForumSearchReadRepository::applyVisibility`, solved-подзапрос | join без `deleted_at`; `hiddenStatuses()`; `includeHidden` bool | `ForumSearchQuery::$visibility`; `constrain($builder, $messages)`, `constrain($sub, 'accepted_post')` | stream | VM forum.search, forum.search solved; ForumOperationsTest |
| R17 | accept answer | `PersistAcceptAnswer::assertBelongsToTopic` | `isHiddenFromStream` | `stream()->shows` | stream | VM forum.topics.accept |
| R18 | vote / flag под lock | `ForumActorGuard::lockShownPost` | `bool $seesWithheld` | `MessageVisibility $visibility` (`stream()` / `decided(canModerate locked)`) | stream / модератор | ForumReauthorizeRaceTest (pgsql), VM |
| R19 | очередь флагов | `ForumFlagReadRepository::openQueue` | join без фильтра (флаги удалённых постов видны) | `constrain($query, $messagesTable)`, `forViewer()` | модератор | VM forum.topics.flags |
| R20 | resolve flag | `ForumModerationController::resolve` | `messages->find` (без статуса) | `forViewer()->shows` → 404 missing flag | модератор | VM forum.flags.resolve |

## 3. Чтения без читателя (allowlist `tests/Arch/message-visibility-allowlist.php`)

Каждая запись с причиной; устаревшая запись роняет тест.

- **model / metadata:** `Message::getTable/configuredModelClass`, отношения `Attachment::message`, `PollExtension::message`,
  `PollVote/PollExtension::newRelatedInstance`, `AttachmentsServiceProvider::register`, `Space::storage*`.
- **factory:** `EloquentMessageRepository::query/wellFormed`, `EloquentChannelRepository::message`, `EloquentPinRepository::message`,
  `EloquentReactionRepository::message`, `DatabaseSearchDriver::message`, `ForumFlagReadRepository::messagesTable`,
  `ForumPostReadRepository::messageModel`.
- **lookup** (вызывающий решает `shows()`): `EloquentMessageRepository::find/findWithTrashed/findByClientMessageId`;
  вызывающие: `visibleMessageOrFail`, Authorize/Reauthorize-стадии, `ValidateReferences` (структура), `EnforceRateLimit`
  (свой idempotent retry), `MessagesApi` (system), `ProjectSearchDocument` (проекция), `ForumActorGuard::flaggedPostIn`
  (resolve flag решает в контроллере).
- **lock:** `lockMessageTransition`, `lockPinTransition`, `lockReactionTransition` — решение в `AuthorizeMessageUpdate`,
  `AuthorizePin`, `AuthorizeReaction` на заблокированной строке; node action — `NodeActions::resolve` после lock канала.
- **structure:** `threadRootOf/storedRoot` (reply/parent/root — структура, §6).
- **system / write / projection / repair / diagnostics:** `MessageBatchReader::findMany` (`Messages::findMany`),
  `EloquentMessageRepository::create`, `UpgradeNodesCommand`, `ForumSearchRebuilder`, `ReactionRebuilder`,
  `ThreadRootRebuilder`, `DoctorReportBuilder`.
- **listing с сужением в хелпере:** `EloquentMentionRepository::forUser`, `MentionViewMapper::map/mapMany`.
- **status (решение по статусу вне предиката):** только `MessageVisibility` и запись модерации
  (`PersistHidePost::handle`, `PersistRestorePost::handle/restoreTarget`).

## 4. Наружные поверхности id/тела

| Поверхность | Что несёт | Аудитория | Состояние r8 |
|:--|:--|:--|:--|
| HTTP `MessageResource` | id, body, content, status, reply_to_id, parent_id, reaction_summary, nodes, viewer_state | читатель | только показанные строки (R1–R4, R10, R12); reply/parent — структура (§6) |
| HTTP `MentionResource`, `PinResource` | message_id + MessageResource | читатель | R3, R4 |
| HTTP recovery | tombstone всех строк: id, position, revision, status, sender, created_at, reply/parent; тело — только показанных | участник | по протоколу; P2: минимизация tombstone (§7) |
| HTTP `ForumTopicResource` | first/accepted pointers, scores, latest_post_number, unread | читатель | R13–R15 |
| HTTP `ForumSearchResultResource` | message_id, snippet, author, is_accepted | читатель | R16 |
| HTTP `ForumFlagResource` | flag id, message_id, reason | модератор | R19, R20 |
| Realtime `message.created` | id, body, content | канал | только при send; `PersistMessage` всегда пишет `sent` — pending при send недостижим (P2-инвариант, §7) |
| Realtime/outbox `message.updated` | id, body, content | канал / webhooks | edit withheld теперь отказан (H4) |
| Realtime/outbox `message.deleted` | id, scope | канал / webhooks | delete withheld разрешён: только id (как tombstone) — WE |
| Realtime/outbox `reaction.*`, `message.pinned/unpinned`, `extension.updated` | message_id, emoji/данные узла | канал / webhooks | цель withheld отказана (H4) |
| Realtime/outbox `message.read` | last_read_message_id | канал | цель watermark — только показанное (R8) |
| hide / restore (forum) | — | — | событий нет: тело не отправляется; клиенты/вебхуки не узнают о скрытии (P2, §7) |
| Push (`NotifyOfflineMembers`), agents (`TriggerAgents`), упоминания (`PersistMentions`) | тело/id | получатели | только при send (`sent`); упоминания withheld скрыты на чтении (R3) |
| Laravel events `MessageSent/Edited/Deleted`, webhooks | snapshot | system (код приложения, интеграторы) | следуют операциям; edit withheld отказан |
| Console (`chatom:repair`, `doctor`, `upgrade-nodes`, `forum:rerank`, `relay`, `redrive`, `prune`) | — | оператор | system; экспорта сообщений нет |

## 5. Найденные и закрытые дыры (r8)

Все проверены «красный до фикса»: `git stash` src → тест красный, с фиксом зелёный.

| # | Дыра | Фикс | Тест (красный до) |
|:--|:--|:--|:--|
| H1 | `GET forum/search` возвращал удалённый пост с оставшимся search-документом (join без `deleted_at`) | `constrain($builder, $messages)` | VM `forum.search in forum, deleted` |
| H2 | resolve flag: флаг withheld-поста отвечал не-модератору `403`, флаг удалённого — `404` (отличимо) | `forViewer()->shows` → `404` missing flag | VM `forum.flags.resolve in forum, hidden/pending` |
| H3 | очередь флагов модератора показывала флаги удалённых постов (id удалённого) | `openQueue(..., MessageVisibility)` | VM `forum.topics.flags in forum, deleted` |
| H4 | edit / reaction add/remove / pin/unpin withheld-сообщения через PHP API (и гонка hide после HTTP-гейта) проходили: тело/emoji/id уходили в realtime и outbox | отказ в `AuthorizeMessageUpdate`, `AuthorizeReaction`, `AuthorizePin` (и на lock), `NodeActions::resolve` | WE (8 из 10 кейсов красные до; node action зелёный и до — без узла в фикстуре, отказ кодом не доказан красным) |
| H0 | (предсуществующее, не утечка) `tests/Unit/Quality/MutationPlanTest` красный с `3d3ee909`: `ForumTopicWithheldPointers` не в `mutation-zones.json`; плюс тип не в type-map | добавлен в mutation-zones и target-map (D18) | MutationPlanTest |

## 6. Решение: reply_to_id / parent_id

Оставлены структурными (без маскировки). Обоснование: внутри видимого канала идентичность и место сообщения в потоке
(id, position, revision, связи reply/parent/root) — структура: recovery и так отдаёт tombstone withheld/удалённой
строки для сходимости клиентского кэша; маскировка ссылок осиротила бы видимые ответы, дала бы модератору и участнику
разные деревья тредов и не скрыла бы ничего сверх recovery. Разрешение цели — `404` отсутствующего id. Отправка ответа
на withheld/удалённое сообщение того же канала разрешена (как гонка с удалением). Не показывается только содержимое и
производные от него. Доказательство: VM «keeps reply_to_id and parent_id structural»; документация:
`docs/concepts/channels-and-messages.md` («Reply, parent and thread columns», «Who sees a message»).

## 7. Остаточный риск и P2

- Arch-тест синтаксический, по методам: метод, сужающий один запрос, может читать сырой другой (пример по протоколу —
  recovery `readSpace`); точечные lookup'и (`find`) кросс-классово не прослеживаются — их покрывает матрица на HTTP.
- Матрица дифференциальная на строках, читаемых при запросе; денормализованные при send агрегаты
  (`channels.last_message_at/last_message_id`) не пересчитываются при hide/delete — timestamp скрытого сообщения
  остаётся видимым (структура, P2).
- Матрица гоняется на sqlite в этом прогоне; pgsql/mysql — в прогоне исполнителя (промпт).
- P2 (записано в log): (a) события `message.hidden`/`restored` (или tombstone-событие) для realtime/webhooks — сейчас
  клиенты и интеграторы не узнают о скрытии; (b) минимизация tombstone recovery (sender/type/edited_at/silent
  withheld-строки) — wire-изменение `recovery.json`; (c) пересчёт channel activity при hide/restore/delete;
  (d) инвариант: стадия, способная сохранить `pending` при send, обязана вести fan-out
  (`PublishMessageCreated`, `NotifyOfflineMembers`, `TriggerAgents`) через `MessageVisibility`; (e) модераторский
  поиск по нескольким каналам (`forViewer` per channel) и модераторские core-чтения — расширение, не утечка.
