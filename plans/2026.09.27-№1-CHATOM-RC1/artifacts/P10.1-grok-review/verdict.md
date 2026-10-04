findings:5

## 1. P1 CONFIRMED — голый id актора в `event_id` схлопывает `user:N` и `bot:N`

Файлы: `packages/core/src/Members/Internal/Pipeline/MembershipMutations.php:62-66`, `packages/broadcasting/src/Internal/Services/RealtimePublisher.php:131`, `:141`; `packages/core/src/ReadState/Internal/Pipeline/AdvanceReadWatermark.php:52`, `RealtimePublisher.php:157-164`; `packages/core/src/Reactions/Internal/Pipeline/PersistReactionRemove.php:50`, `RealtimePublisher.php:79`. Сброс потребителей: `packages/core/src/Outbox/OutboxWriter.php:64-84`. Повтор доставки: `packages/webhooks/src/Internal/Services/WebhookFanout.php:124-130`.

Триггер: два `ActorRef` с одним `id` и разным `type` (сценарий D31, echo-bot `user:1` / `bot:1`) делают `member.added`, `member.removed`, `member.role_changed` с той же revision, `message.read` одного сообщения или `reaction.removed` того же emoji. Формула берёт `getChatomId()` / `memberId` / `readerId` / `actorId` без type. Уникальность outbox — `event_id` (`CreateOutbox.php:22-33`). `insertOrIgnore`, и если строка уже не `open`/`pending`, `expand()` возвращает duplicate и не вызывает consumers. `insertDelivery()` при той же паре `(event_id, destination_revision)` возвращает уже существующую доставку. Realtime публикует тот же CloudEvents `id`; дедуп по `source`+`id` отбрасывает второе событие. В `data` при этом уже лежит `{type,id}`, то есть тела различимы.

Следствие: второй актор не получает webhook, а клиент с дедупом по CE `id` не видит его realtime-факт. `ActorEventConformanceTest` это не ловит: членства вставляются напрямую, проверяется только `message.created` (id строки сообщения уникален).

Bootstrap канала расходится: outbox `member.added:{membership PK}` (`ChannelCreation.php:53`) уникален, realtime — `member.added:{channelId}:{user_id}` (`ChannelCreation.php:46`, `RealtimePublisher.php:131`) и всё равно схлопывается. `viewer.read` и `viewer.extension_state` используют тот же голый id, но сокет уже `type:id` (`RealtimePublisher.php:189-190`), поэтому общая потеря — у shared-событий.

Исправление в P10.1: один и тот же id в outbox и broadcast должен включать type. Длина обязана остаться ≤ 64: колонка уже `string(64)`, а текущие uuid7-формулы её превышают (базовый остаток ниже).

## 2. P2 CONFIRMED — realtime `extension.updated` и `chatomrevision` не различают голоса

Файлы: `packages/broadcasting/src/Internal/Services/RealtimePublisher.php:90-99` и `:105-114`; `packages/core/src/Documents/Internal/Pipeline/ApplyNodeAction.php:39-42`; версия узла — `NodeActions.php:204-206`.

Триггер: повторный vote по одному poll. `NodeMutation::$version` — version определения узла из документа (у poll остаётся 1), не номер действия. Realtime id `extension.updated:{instanceId}:{version}`, `chatomrevision` равен той же version. Outbox id `extension.updated:{operationId}` уникален, поэтому webhook жив, а канал — нет. Golden берёт первый broadcast и фиксирует id `extension.updated:poll-1:1`.

Следствие: подписчик канала, который дедупит по `id` или отбрасывает `chatomrevision` ≤ последнего, после первого голоса больше не применяет tally. `version` внутри `data` при этом остаётся версией схемы.

Исправление в P10.1: realtime `id` равен outbox id (operation id); `chatomrevision` не равен schema version узла.

## 3. P2 CONFIRMED — один presence id на все каналы space

Файл: `packages/core/src/Realtime/Internal/Services/PresenceService.php:118-134`.

Триггер: актор онлайн или офлайн и состоит больше чем в одном канале одного space. `$id = 'presence.changed:'.Str::uuid7()` создаётся до цикла каналов. `source` включает space, subject у каналов разный, payload одинаковый и без `channel_id`. Имя события зашито как `chatom.presence.changed` (для v1 совпадает с `type()`).

Следствие: пара `source`+`id` одна на несколько subject. Клиент, который вешает presence на канал и дедупит по id, применяет событие только к первому каналу. Пропуск `getForUser` для `NullBroadcastDriver` (`:122-124`) — отдельный исправленный сбой очереди, к этому id не относится. Глобальный ключ `online:{type:id}` и рассылка своего бита по своим каналам разных space — не утечка тенанта.

Исправление в P10.1: новый id на каждой итерации канала; имя брать из `type()` реестра.

## 4. P2 CONFIRMED — offline `last_seen_at` всегда null

Файлы: `PresenceService.php:77-79` и `:132`.

Триггер: `markOffline()` делает `forget($key)` и только потом `changed()`. `lastSeen()` читает уже удалённый ключ и возвращает null. Схема null разрешает; conformance и golden покрывают heartbeat `online:true`.

Следствие: событие ухода очищает last seen. Для online путь другой: `touch`, затем `changed()`, значение есть.

Исправление в P10.1: запомнить `lastSeen()` до `forget` и передать его в payload.

## 5. P3 CONFIRMED — тест всё ещё ждёт cache format 6

Файлы: `tests/Unit/Configuration/DefinitionsCacheTest.php:50`; `packages/core/src/Configuration/Internal/Services/DefinitionsCache.php:24`.

Триггер: `expect(DefinitionsCache::FORMAT)->toBe(6)` при константе `7` (в diff P10.1 было `6` → `7`). Format входит и в fingerprint (`:48`), и в проверку файла (`:106`), поэтому старый blob формата 6 отбрасывается.

Следствие: этот unit-тест красный. Для рантайма поведение корректное: кэш не декодируется старым кодом. В списке обновлённых assertion-тестов этого файла нет, в дереве ожидание `6` осталось.

Исправление в P10.1: ожидание заменить на `7`.

## Объём

Просмотрены спецификация P10.1, D19 §§1–3, D31, envelope, реестр 20 семейств, `wire.app_id` и fingerprint/`CompileContext.appName`, URN и открытые event-схемы, compiler префикса/пути/файла плагина, строгий обход producer, allowlist и viewer-аудитория, outbox/webhook body, broadcast-драйверы, actor resolution, poll aggregate/viewer overlay, соседние producer-ы. Продолжение после snapshot сверено точечно: `ForumTopicCrudTest.php:270` ждёт payload `id`; viewer/poll/extension тесты переведены на CE; `NullBroadcastDriver` больше не читает каналы; комментарий compiler и уточнение Files/D20 — документация области.

Совпадает с контрактом и дефектом не считается: порядок ключей и миллисекунды UTC в `EventSchemaContractTest`; origin только из `kindOf`, вызывающий его не передаёт; лишние ключи потребителя допускаются, лишние ключи producer режутся `assertNoUndeclared`; `dataschema` и `$id` схемы — разные URN по D19; `message.sending` удалён; Content-Type и `X-Chatom-*` остаются на P10.2; закрытые REST-схемы и `user_id` ресурсов — на P10.3; TS — на P10.4–P10.5. Приватность poll: shared data — aggregate, `viewer_state` отдельно и фильтруется по `user_type`+`user_id`.

## Пределы проверки

Зелёные завершённые прогоны: conformance 4 passed / 173 assertions, actor 1 passed / 7 assertions, schema+audience 6 passed / 198 assertions, phpstan 989 файлов без ошибок, rector OK. Видимые префиксы: regression-second 29 passed, contract-checks 10 passed; хвост второго лога целиком не подтверждался. `packages.log` устарел: падение `message_id` относится к старому assertion, текущий тест ждёт `id`, пакеты после forum в том прогоне не запускались. Предварительный `composer check` до обновления assertions дал 36 падений (34 устаревших ожидания и 2 queue/presence); presence исправлен, полный check после правок на момент отчёта не завершён и зелёным не считается. Оставшийся красный pin — finding 5, он виден в исходнике.

Базовый остаток, не введённый этим diff: на PostgreSQL `event_id` длиннее 64 символов не влезет в `string(64)` для uuid7-формул `member.added` операции, `member.removed`, `member.role_changed`, `message.read`, `reaction.removed`. SQLite длину не проверяет, golden подменяет uuid на `<id:N>`. Исправление finding 1 не должно удлинять эти строки. Golden сортирует ключи и не доказывает порядок CE; порядок зафиксирован unit-тестом при полном наборе optional-ключей.