# Проверка аудита и дополнительные находки

Дата: 2026-09-22. База: `00302acc3f5f19472789d2eaec13101b48d28e87`.
Метод: чтение кода, схемы, тестов, CI и существующих решений. Тесты и миграции в этой сессии не запускались. «Подтверждено статически» означает наличие описанного пути в коде, а не воспроизведение инцидента на работающей системе.

## Поправки к исходному аудиту

| ID | Уточнение | Следствие для плана |
|---|---|---|
| C01 | [CI](../../../.github/workflows/ci.yml) уже содержит `test-postgres` с PostgreSQL 16. | CH-303 означает довести реальные конкурентные проверки и фактическую матрицу, а не создать второй такой job. Наличие job не доказывает успешный прогон. |
| C02 | Уже существуют [SemVer policy](../../../docs/reference/semver-policy.md), [описание snapshot](../../../docs/reference/api-snapshot.md) и архив API-freeze. | Различать спецификацию, генератор snapshot, фактический baseline и CI enforcement. Переиспользовать решения, проверить реализацию. |
| C03 | [Core boundary](../../../docs/architecture/core-boundary.md) уже описывает вынос attachments, delivery, presence/search в companions; сейчас соответствующий код находится в core. | Сверка принятой архитектуры с фактом обязательна. Не считать весь сегодняшний core целевой границей продукта. |
| C04 | [Installation](../../../docs/guide/installation.md) заявляет PostgreSQL-first и SQLite. | MySQL из рекомендаций аудита не становится новым обещанием поддержки автоматически. Отдельно определить его статус и цену тестирования. |
| C05 | Локальный `git tag --list` пуст. Архивный бриф говорит об отсутствии внешних потребителей в июле. | Это не доказательство отсутствия сентябрьских установок или удалённых релизов. Zero-legacy и migration policy уточняются по фактическому распространению в P00. |
| C06 | Изоляция через отдельные таблицы/модели и shared-table tenancy — разные контракты. | Отсутствие `where(panel)` само по себе не доказывает утечку при dedicated tables. Сначала установить поддерживаемые режимы и проверить реальные paths. |
| C07 | `scoped` binding из предложенной альтернативы CH-001 ограничен request/job lifecycle. | Он не изолирует вложенные send в одном lifecycle. Для операции нужен явный контекст, передаваемый по вызову. |
| C08 | Ровно один доменный переход не равен ровно одной сетевой доставке. | Формулировку аудита «broadcast/push выполняются ровно один раз» заменить на отсутствие повторного создания намерения доставки и документированный retry/dedup protocol. |

## Дополнительные находки

### N01 — PostgreSQL: SELECT после unique violation в прерванной транзакции

- Статус: путь подтверждён статически; поведение PostgreSQL подтверждено первичным источником S01.
- Риск: P0, конкурентный send превращается в ошибку вместо корректного replay.
- Код: [SendMessagePipeline](../../../packages/core/src/Pipeline/SendMessagePipeline.php), [PersistMessage](../../../packages/core/src/Pipeline/Pipes/PersistMessage.php), [EloquentMessageRepository](../../../packages/core/src/Repositories/Messages/EloquentMessageRepository.php).
- Pipeline открывает транзакцию; repository делает обычный `save()`. Catch в `PersistMessage` выполняет повторный SELECT без rollback к savepoint. При PostgreSQL unique violation внешний transaction остаётся aborted.
- Пример Laravel `createOrFirst` использует savepoint и чтение write PDO; это ориентир, не готовая замена всего протокола идемпотентности.
- Приёмное доказательство P04: две реальные соединённые через barrier транзакции, один ключ, один durable result; loser не получает `25P02`. Отдельно rollback победителя, иной unique constraint, read replica и повышенный isolation level.

### N02 — Outbox: безвозвратное окно между claim и fan-out

- Статус: подтверждено статически.
- Риск: P0 для заявленной надёжной webhook-доставки.
- Код: [OutboxRelay](../../../packages/core/src/Services/Webhooks/OutboxRelay.php), методы `process`, `claimPending`, `fanOut`.
- `claimPending` коммитит `status=dispatched`; `fanOut` создаёт delivery rows и вызывает очередь уже после этого. Crash или exception между шагами оставляет событие вне выборки pending, хотя доставка не подготовлена. Crash посреди нескольких endpoints создаёт частичный fan-out.
- Приёмное доказательство P06: crash после claim, после первой delivery и до/после enqueue; восстановление без потерянного endpoint и без повторной domain mutation. Delivery identity должна быть уникальной в scope event × destination; wake-up очереди не должен быть единственным способом найти работу.
- Уточнение после чтения [RelayCommand](../../../packages/core/src/Console/Commands/RelayCommand.php): sweep уже повторно ставит существующие pending/failed deliveries в очередь. Это частично закрывает loss после создания delivery, но не восстанавливает delivery, которую fan-out ещё не успел создать. Sweep не имеет собственного bounded batch/claim; concurrent job execution и рост очереди требуют отдельных проверок.

### N03 — Extension actions: cache claim не является transactional idempotency

- Статус: подтверждено статически.
- Риск: P0/P1 в зависимости от side effects конкретного handler.
- Код: [ExtensionActionService](../../../packages/core/src/Services/Extensions/ExtensionActionService.php), `act`, `claim`, `projectedState`, `idempotencyKey`.
- Cache claim делается до `DB::transaction`; при exception он не откатывается с доменными изменениями. Повтор до TTL может вернуть state, хотя действие не выполнилось. In-flight duplicate также неотличим от завершённой команды.
- Replay возвращает aggregate `data`, тогда как первый вызов возвращает результат handler, потенциально viewer-specific. Ключ включает panel/instance/actor/key, но не message и action; без доказанной глобальной уникальности instance это дополнительная коллизия scope. Fingerprint отсутствует.
- Приёмное доказательство P04/P08: exception и retry; crash до/после commit; два сообщения с одинаковым instance ID; тот же ключ с другим action/value; replay с корректным viewer result; истечение TTL не создаёт ложного обещания бессрочной дедупликации.

### N04 — Read-state: откат курсора, ложный readBy и неправильный target

- Статус: подтверждено статически; выходит за пределы одной поправки tuple comparison CH-008.
- Код: [ReadReceiptService](../../../packages/core/src/Services/Members/ReadReceiptService.php), [EloquentChannelRepository](../../../packages/core/src/Repositories/Channels/EloquentChannelRepository.php), [ReadReceiptController](../../../packages/core/src/Http/Controllers/ReadReceiptController.php).
- `advanced` означает только «ID отличается»; старый target может отодвинуть cursor назад даже последовательно. Repository безусловно сохраняет target.
- `readBy` сравнивает время вызова mark-read с временем создания сообщения. Прочтение старого сообщения сегодня ошибочно может означать прочтение более нового вчерашнего сообщения.
- Controller ищет `up_to` в panel без связи с channel; неизвестный явно переданный ID превращается в `null`, после чего service выбирает latest. «Не указан» и «указан несуществующий» оказываются одной операцией.
- Приёмное доказательство P05: два устройства в обратном порядке; чужой channel; неизвестный ID; удалённая boundary row; readBy для старого target; повтор не создаёт event; приватность receipt.

### N05 — CI: заявленная матрица содержит несовместимые зависимости

- Статус: подтверждено по manifests; успешность/неуспешность CI в этой сессии не проверялась.
- Код: [composer.json](../../../composer.json), [CI](../../../.github/workflows/ci.yml); установленный `vendor/pestphp/pest/composer.json` требует PHP `^8.3.0`.
- CI включает PHP 8.2, а monorepo требует Pest `^4.0`. Корректность поддержки PHP 8.2 нельзя доказать этой комбинацией. Для Laravel/Testbench/PHP нужна матрица допустимых сочетаний, не декартово произведение.
- PostgreSQL job называется Laravel 12, но делает `composer install` из общего lock без отдельного ограничения версии: label не является доказательством реально проверенной версии.
- В текущем `composer.lock` зафиксирован `laravel/framework v13.32.0`, то есть расхождение label с locked version подтверждено.
- Приёмное доказательство P02: разрешение lowest/highest supported dependency sets, запись фактических версий, standalone install каждого пакета; решение о test harness не должно случайно повышать runtime floor библиотеки.

### N06 — Документы описывают целевое состояние как уже существующее

- Статус: подтверждено для границ пакетов; наличие полного snapshot enforcement требует инвентаризации.
- Свидетельства: C02/C03; core содержит `Jobs/DeliverWebhook.php`, `Services/Webhooks`, attachments и presence, при этом docs описывают их вынос.
- Приёмное доказательство P00/P09/P11: таблица «принято / реализовано / проверено / опубликовано»; runnable examples на опубликованном package artifact; отсутствие будущих гарантий в документации текущего релиза.

### N07 — Global webhook routing и custom connections требуют явной модели

- Статус: риск требует проверки intended scope.
- Код: [OutboxRelay](../../../packages/core/src/Services/Webhooks/OutboxRelay.php) выбирает endpoints по event/is_active, без panel-фильтра; [PanelTablesBuilder](../../../packages/core/src/Schema/PanelTablesBuilder.php) явно называет outbox/webhooks глобальными.
- Global integration endpoint может быть сознательным контрактом. Его нельзя молча считать panel-isolated или молча запретить. При разных panel connections глобальный outbox также не обеспечивает общую ACID-транзакцию.
- Приёмное доказательство P03/P06: named delivery scope, доверенные получатели, same-connection outbox либо явно другая гарантия; schema/model/job routing совпадают.

### N08 — TS consumer: поздний thin event стирает полные поля

- Статус: merge path подтверждён статически; runtime regression proof требуется в P07/P11.
- Код: [realtime.ts](../../../clients/client/src/realtime.ts), [store.ts](../../../clients/client/src/store.ts), `reconcileMessage` → `insertMessage`.
- `message.created` превращает тонкий payload в Message со значениями `null`/`false` для отсутствующих полей. Store выполняет `{ ...existing, ...message }`: позднее событие перезаписывает известные timestamp/silent/reply/reaction поля заглушками. Reaction events применяются как add/remove, что требует дедупликации или authoritative versioned state.
- Подписка принимает channel ID; panel isolation имени канала, кэша, optimistic IDs и transport authorization должна быть доказана сквозным тестом.
- Приёмное доказательство: HTTP/event inversion, duplicate/delayed event, update после delete, reconnect с пропущенными edit/delete/membership changes; неизвестный event вызывает безопасную обработку/диагностику, а не вечное тихое расхождение.

### N09 — JSON/JSONB: неверное обещание в installation guide

- Статус: подтверждено статически по guide и installed Laravel grammar.
- Код: [installation.md](../../../docs/guide/installation.md), [PanelTablesBuilder](../../../packages/core/src/Schema/PanelTablesBuilder.php); `PostgresGrammar::typeJson` возвращает `json`, `typeJsonb` — `jsonb`.
- Документация утверждает, что `$table->json()` отображается в PostgreSQL `jsonb`. Решение по типу должно опираться на query patterns и migration cost; исправление текста не требует автоматически мигрировать все JSON-колонки.

### N10 — Timeline order не является commit/replay order

- Статус: дополнительное архитектурное ограничение, не объявление конкретного runtime bug.
- Основание: S02/S12/S13, реализация сортировки history и proposed unread tuple.
- `(created_at,id)` устраняет ties, но поздний commit с меньшей tuple может оказаться ниже уже прочитанного watermark. UUIDv7/ULID/bigint этого не исправляют сами по себе. Ranking и channel activity дополнительно изменяемы.
- Приёмное решение P01/P05/P07: отдельно определить history order, read position и delivery/recovery checkpoint; выбрать exact read guarantee или честное ограничение + reconciliation. Нельзя называть обычный seek cursor lossless sync cursor.

### N11 — Optional attachments: schema toggle и read path могут расходиться

- Статус: путь подтверждён статически; необходим небольшой integration reproducer.
- Код: [EloquentMessageRepository::getHistory](../../../packages/core/src/Repositories/Messages/EloquentMessageRepository.php) всегда добавляет `with('attachments')`; [PanelTablesBuilder::createAll](../../../packages/core/src/Schema/PanelTablesBuilder.php) создаёт таблицу условно.
- Для непустой истории панели без attachment table eager load может запросить отсутствующую таблицу. Это шире настройки features: проверяет возможность физически установить минимальный core без optional storage.
- Приёмное доказательство P03/P08/P09: core-only fresh schema, непустая история, feature disabled, companion absent; HTTP/PHP/serialization не обращаются к несуществующей capability.

## Ограничения этой проверки

Не выполнен полный security audit и не установлена exploitability каждого пути. Не проверялись внешние установки, удалённые release artifacts, реальные нагрузки и результаты CI. В P00/P02 находки получают reproducer или мотивированное опровержение. Высокий риск не является разрешением на массовую смену архитектуры без проверки.
