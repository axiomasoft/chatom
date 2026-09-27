# P06 — implementation dossier (дизайн 2026-09-27)

Нормативное приложение к `phases/P06/P06.md` и `P06.1`–`P06.6` по стандарту детализации (`plan.md` §Rules). Исполнитель читает:
свой item → §1 → §2 → нужные подразделы §3 → свою секцию §4 → §5 → `artifacts/P06-design/examples.md` (свой раздел) и `artifacts/P06-design/code/`.
Факты получены на коммите `18fdea8` (до P02) скриптом `artifacts/P06-design/scripts/p06-facts.php` и **спроецированы на имена после P04**
(`artifacts/P04-design/facts/inventory-final.tsv`). Числа §3 — эталон формы; после P05 исполнитель перегенерирует (`--tree=final`) и работает по свежим строкам.

`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P06-design`, `A=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P06` (каталог исполнения,
создаётся в P06.1). Команды — от корня репозитория.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Точки транзакций/afterCommit/savepoint — `$D/facts/tx-sites.tsv` (126 строк: 43 `connection`, 33 `run`, 17 `assertSame`, 7 `schema`, 2 `assertDeclared`, 4 `DB::…->transaction`, 6 `afterCommit`, 14 raw `SAVEPOINT`) с итоговым FQCN и item; outbox-интенты по операциям — `outbox-sites.tsv` (15); доменные события по операциям — `event-sites.tsv` (23, из них 4 presence/typing — вне P06); пайпы send → стадии — `send-pipes.tsv` (17); каталог 20 операций со стадиями, классами, источниками — `examples.md §P06.3-send`, `§P06.4-catalog`; тесты, которые меняются/должны остаться зелёными — §3.5; готовое ядро — `$D/code/**` (прогнан worked example, эталон `pipeline-worked-example.out`, 353 строки, детерминирован). |
| Какие решения остаются исполнителю? | P06.1 (frontier) — финальная форма SPI в пределах §4 P06.1 (варианты/критерии; отклонение — `D-P06-X<nn>`). P06.2–P06.6 — нет (§5 D-P06-01…18); зависящее от фактического результата P02–P05 (имена после `D-P04-X*`, форма `Space` после P05.2) — командой §3.0/§3.9 и правилом «имя — фактическое, форма — из examples». |
| Чем доказывается готовность? | Validation items: worked example `diff` пусто; `vendor/bin/pest tests/Unit/Operations/Pipeline` (без контейнера); `tests/Feature/Operations/*` (включая регрессию F-P06-01 и матрицу M1–M14); существующие `tests/Feature/Evidence/Postgres*` и `MessagePipelineAtomicityTest` на PostgreSQL job; `tests/Arch/{NoRawSavepointTest,NoFirstPartyListenersTest}.php` с негативными фикстурами; golden `chatom:pipelines message.send`; `composer check`, `composer test:packages`, `composer test:golden` (REST/events без семантических изменений); `scripts/generate-api-manifest.php --check`; `scripts/generate-pipelines-doc.php --check`; docs claim gate. |

## 1 Окружение исполнения

- Как P05 (`research/P05-design.md §1`): `PHP84` (Bash function из P01 dossier §1, source/setup/db_use до вызова), свой `vendor/` на worktree, тесты последовательно.
  Хост PHP 8.3 годится для read-only скриптов плана (`p06-facts.php`, worked example).
- PostgreSQL job (P01) обязателен для Validation P06.2, P06.3, P06.4, P06.6: race-доказательства `tests/Feature/Evidence/Postgres*` не
  исполняются на sqlite. Локально — `docker compose` сервис postgres P01 (`DB_CONNECTION=pgsql`); недоступен → CI-прогон ветки, ссылка на
  прогон в Completion Notes (без этого item не GREEN).
- Порядок items (D-P06-01): **P06.1 → P06.2 → P06.3 → P06.4 → P06.5 → P06.6**; серия коммитов на item; после каждого — Validation item целиком.
- Рабочий каталог — `var/p06/` (игнорируется); каталог исполнения `$A/` — факты `--tree=final`, решения frontier (`$A/decisions-P06.md`).

## 2 Карта кода (что меняется и кем; имена после P05)

| Файл/каталог | Что сейчас (после P05) | Item |
|:--|:--|:--|
| `packages/core/src/Operations/{Pipeline,Exceptions,Internal/Pipeline,Internal/Console}/` | нет (кроме `Operations\Internal\Pipeline\OperationContext` — старый D07 value object, 26 строк) | P06.1 (ядро из `$D/code`), P06.3 (удаление старого `OperationContext`) |
| `Messages/Internal/Pipeline/SendMessagePipeline.php` (286 строк до P02) | FQCN-список (`Space::pipelineOverride() ?? PipelineSettings` + `extraPipes` типа канала + space), `assertMandatoryStages` на каждый send, две транзакционные обёртки (`DB::connection()->transaction` без ключа, `SpaceTransaction::run` + receipts с ключом), разбор `ReceiptResult` | P06.3 (удаляется; логика → стадии + `SendMessageReceipts` + `StoreReceiptGate`) |
| `Messages/Pipeline/{MessagePipe,SendContext,ApplyContentFilters,AttachExtensions,AuthorizeSender,BroadcastMessage,EnforceRateLimit,NormalizeContent,NotifyOfflineMembers,ParseMentions,PersistMentions,PersistMessage,RecordOutboxEvent,ValidateContent}.php` | пайпы `handle(SendMessageInput, Closure $next)`; `BroadcastMessage`/`NotifyOfflineMembers` регистрируют `DB::connection()->afterCommit` внутри tx | P06.3 → `Messages/Internal/Pipeline/*` стадии (§P06.3-send); P06.5 (`BroadcastMessage` → broadcasting) |
| `Messages/Exceptions/InvalidPipelineException.php` | `public`, код `invalid_pipeline` | P06.1 → `Operations/Exceptions/InvalidPipelineException.php` |
| `Messages/Events/MessageSending.php` | `#[Api]` вето-событие | P06.3 (удаляется, D-P06-07) |
| `Messages/Internal/Services/MessageService.php` (421 строка до P02) | `send` (вето + pipeline + `MessageSent`), `edit`/`delete` (tx + `OutboundIntent::stage` + событие после tx), `purge` | P06.3 (`send`), P06.4 (`edit`/`delete`); `purge` — без изменений (D-P06-12) |
| `Channels/Internal/Services/ChannelService.php` (791) | 11 команд: `create`, `direct`, `update/archive/unarchive/delete` (`channelMutation`), `addMember/removeMember/updateRole/mute/unmute` | P06.4 |
| `Reactions/Internal/Services/ReactionService.php` (315), `Pins/Internal/Services/PinService.php` (319) | `add/remove`, `pin/unpin`: tx + `lock*Transition` + `authorizeAtLinearization` + outbox + событие после tx | P06.4 |
| `ReadState/ReadReceiptService.php` (209) | `markRead`: tx + `lockMemberForReadMark` + outbox + событие | P06.4 |
| `Documents/Internal/Services/ExtensionActionService.php` (534) | `act`: authorize → resolve → (без ключа) `SpaceTransaction::run(apply)` / (с ключом) `receipts->execute`; `ExtensionUpdated` диспатчится **внутри** tx (F-P06-03) | P06.4 (+ `NodeActionReceipts`) |
| `Operations/Internal/Persistence/ConnectionIdempotencyReceiptStore.php` (577) | сырые `SAVEPOINT chatom_receipt` и `chatom_receipt_work` (F-P06-01) | P06.2 (savepoint работы → фреймворковый) |
| `Spaces/SpaceTransaction.php` (81, static) + реализация `Spaces\Contracts\SpaceTransactions` P04.4 | static `run/afterCommit/connection/schema/assertDeclared/assertSame`; 110 статических вызовов в src | P06.2 (одна реализация `ConnectionSpaceTransactions`, static удалён) |
| `Spaces/Space.php`, `Spaces/ChatSpaceProvider.php`, `Channels/Data/ChannelTypeDefinition.php`, секции P05.2 `Pipeline`/`ChannelTypes` | `pipes()/pipeline()/extraPipes()/pipelineOverride()`, `extra_pipes`, `chatom.pipeline.send_message` | P06.1 (`Space::stage()`), P06.3 (удаление старого) |
| `Configuration/Internal/Services/{ConfigurationCompiler,RuntimeDefinitions,DefinitionsLoader}.php`, `Configuration/Data/CompileContext.php` | P05: stage 2 `build()`, codec/кэш, fingerprint | P06.1 (`pipelines` в definitions, стадии в контексте) |
| `Plugins/LegacyRegistration.php` | `insertSendPipe()` (P02.4) | P06.1 (`stage()/stages()`), P06.3 (удаление `insertSendPipe`) |
| `Outbox/Data/OutboundIntent.php`, `Outbox/Internal/Services/OutboxWriter.php` (P02.3) | `OutboundIntent::stage(...)` пишет intent + консюмеры в той же tx | P06.4 (вызывается только из `core.record-outbox`); P06.5 (prune F-P02-01) |
| `packages/attachments/src/Internal/Pipeline/{ValidateAttachments,PersistAttachments}.php` | `MessagePipe` + `LegacyRegistration::insertSendPipe` | P06.3 (стадии) |
| `packages/forum/src/Internal/Pipeline/{ContentLimitsPipe,GatesForumPosts}.php`, `ForumServiceProvider` (`extra_pipes`, `Event::listen` ×4) | пайп через `extra_pipes` типа `forum_topic`; слушатели `MarkTopicNeedsRerank`, `ProjectSearchDocument` | P06.3 (стадия), P06.5 (слушатели → стадии) |
| `packages/broadcasting/src/Internal/Services/BroadcastDomainEvents.php` (460), провайдер (`Event::subscribe`) | 8 обработчиков доменных событий, `afterCommit` | P06.5 (9 стадий) |
| `packages/webhooks/src/**/WebhookFanout.php` (P02.3 `OutboxConsumer`) | `$connection->afterCommit(Bus::dispatch(new DeliverWebhook))` | P06.2 (через `SpaceTransactions::afterCommit`) |
| `Internal/Console/PruneCommand.php` | outbox prune только `dispatched` (F-P02-01) | P06.5 |
| `Telemetry/Signals.php`, `Telemetry/Enums/SignalName.php`, `Errors/Enums/ErrorCode.php` | — | P06.1 (`SIG-AFTER-COMMIT-FAIL`, `pipeline_violation`) |
| `examples/laravel-comments/app/Chatom/{SiteAPanelProvider,Pipes/RejectBlankComment}.php` (после P03 — `Site…SpaceProvider`) | `->pipes([RejectBlankComment::class])` | P06.3 (`->stage(...)`) |
| `docs/advanced/pipelines.md` (новый), `docs/concepts/channels-and-messages.md`, `docs/advanced/extending.md`, `docs/reference/{extension-points,events-and-commands,config-schema}.md`, `docs/guide/configuration.md`, `docs/features/forum.md` | упоминания `pipeline.send_message`, `MessagePipe`, `MessageSending`, `extra_pipes`, `pipes()` | P06.3 (удаления), P06.6 (новая страница) |

## 3 Предвычисленные факты

### 3.0 Воспроизведение

```bash
php $D/scripts/p06-facts.php --out=var/p06/facts            # design-time (pre-P02, projected): tx_sites 126, outbox_sites 15, event_sites 23, send_pipes 17
php $D/scripts/p06-facts.php --tree=final --out=$A/facts    # execution time, after P05 (files already final)
php $D/facts/pipeline-worked-example.php | diff - $D/facts/pipeline-worked-example.out   # пусто
```
`unprojected_files: 6` на дизайне — строки `EventIntentFanout.php` (файл-сплит P02.3 → `Outbox\Internal\Services\OutboxWriter` + webhooks
`WebhookFanout`, нет строки в инвентаре); на `--tree=final` их нет.

### 3.1 Точки транзакций (`tx-sites.tsv`)

| Вид | Строк | Где | Действие |
|:--|--:|:--|:--|
| `static:connection` | 43 | ребилдеры `Repair/*`, doctor, prune, recovery reader, receipt store/retention, forum/attachments репозитории, relay | P06.2: `SpaceTransactions::connection()` |
| `static:run` | 33 | сервисы команд (16 → P06.4 через раннер), forum actions (11), attachments (3), repair/backfill (3) | P06.2: `SpaceTransactions::run()` (сервисы команд — временно; P06.3/P06.4 переводят их на раннер) |
| `static:assertSame` | 17 | репозитории (core 11, attachments 3, forum 2, extension service 1) | P06.2: `assertSameConnection()` |
| `static:schema` | 7 | `SpaceTablesBuilder`, doctor, forum schema | P06.2: `schema()` |
| `static:assertDeclared` | 2 | doctor, send pipeline | P06.2 doctor — удалить (P05 компилирует соединения); send — P06.3 |
| `transaction` (DB/connection) | 4 | send pipeline (без ключа), recovery reader, relay, fanout | P06.2 (кроме send → P06.3) |
| `afterCommit` | 6 | `BroadcastMessage`, `NotifyOfflineMembers`, `BroadcastDomainEvents` ×2, fanout, `SpaceTransaction::afterCommit` | P06.3/P06.5 удаляют пайповые; fanout → P06.2 |
| raw `SAVEPOINT` | 14 | `ConnectionIdempotencyReceiptStore` | P06.2: `WORK` → фреймворковый; `chatom_receipt` остаётся |

### 3.2 Пайпы send → стадии (`send-pipes.tsv`, нормативно `examples.md §P06.3-send`)

17 строк: 13 core-пайпов/точек + 2 attachments + 1 forum + 1 событие. Сохраняемый порядок — §P06.3-golden; изменения порядка: (1) авторизация до
валидации контента (D-P06-06); (2) rate-limit — терминальная стадия Validate (незаякоренные стадии плагинов — до неё).

### 3.3 Операции (20) — outbox и события (`outbox-sites.tsv`, `event-sites.tsv`)

| Операция | Outbox (`OutboxEvent`) | Событие (`#[Api]`) | Receipts | Lock сейчас |
|:--|:--|:--|:--|:--|
| `message.send` | `MessageCreated` | `MessageSent` | да (`clientMessageId`) | `lockChannelForSend` |
| `message.edit` / `message.delete` | `MessageUpdated` / `MessageDeleted` | `MessageEdited` / `MessageDeleted` | нет | `lockMessageTransition` (канал → сообщение) |
| `reaction.add` / `.remove` | `ReactionAdded` / `ReactionRemoved` | те же | нет | `lockReactionTransition` (канал → …) |
| `pin.add` / `.remove` | `MessagePinned` / `MessageUnpinned` | те же | нет | `lockPinTransition` (канал → …) |
| `node.act` | `ExtensionUpdated` | `ExtensionUpdated` (сейчас внутри tx) | да (`idempotencyKey`) | **нет** (F-P06-04) |
| `channel.create` | `ChannelCreated` + `MemberAdded`×n | `ChannelCreated` + `MemberAdded`×n | нет | — |
| `channel.open-direct` | **нет** (F-P06-02) | `ChannelCreated` + `MemberAdded`×2 | нет | — (unique id + повторный find) |
| `channel.update` / `.archive` / `.unarchive` / `.delete` | `ChannelUpdated` / `ChannelArchived` ×3 | `ChannelUpdated` / `ChannelArchived(true)` / `ChannelArchived(false)` / — | нет | `lockChannelTransition` |
| `member.add` / `.remove` / `.change-role` / `.mute` / `.unmute` | `MemberAdded` / `MemberRemoved` / `MemberRoleChanged` / — / — | `MemberAdded` / `MemberRemoved` / `MemberRoleChanged` / — / — | нет | `lockMembershipTransition` (канал → участник) |
| `read.mark` | `MessageRead` | `MessagesRead` | нет | `lockMemberForReadMark` |

Вне P06 (не операции): `message.purge` (обслуживание), typing/presence (эфемерные, без tx), forum actions (PLAN3.P08.4), repair/backfill/prune/relay.

### 3.4 Находки дизайна

| ID | Находка | Доказательство | Решение |
|:--|:--|:--|:--|
| F-P06-01 | afterCommit-callbacks внутри receipt-work переживают откат work: `SAVEPOINT chatom_receipt_work` — сырой; при падении стадии после `BroadcastMessage` (send с ключом) коммитится `rolled_back`-receipt и уходит broadcast/push несуществующего сообщения; то же — `DeliverWebhook` консюмера outbox | `http-01` §2, §5 (менеджер не видит сырые savepoint); код `ConnectionOperationReceiptStore::attempt` :183–229 | P06.2 фреймворковый savepoint работы + регрессионный тест; P06.1 after-commit стадии регистрируются только после tx |
| F-P06-02 | `channel.open-direct` не пишет outbox (`ChannelCreated`/`MemberAdded`), а `channel.create` пишет | `outbox-sites.tsv` | P06 сохраняет поведение (golden); владелец — PLAN3.P10.1 (wire events) — строка в `§6` |
| F-P06-03 | `ExtensionUpdated` диспатчится внутри tx `node.act` | `ExtensionActionService::apply` :314 | P06.4: событие через `PendingEvents` → AfterCommit |
| F-P06-04 | `node.act` не берёт лок канала: исключение участника параллельно с действием не линеаризуется | `ExtensionActionService::act` | P06.4: `core.lock-channel` + `core.reauthorize-interaction` (D-P06-09) |
| F-P06-05 | незаякоренная стадия плагина после `core.rate-limit` «тратит» slow mode при собственном отказе | worked example (до правки) | терминальные core-стадии (`OperationDefinition::$terminal`) |

### 3.5 Тесты: меняются / должны остаться зелёными

| Файл (до P02.6; после — в `packages/*/tests` по таблице P02.6) | Item | Действие |
|:--|:--|:--|
| `tests/Feature/MessagePipelineTest.php`, `MessageOperationContextTest.php`, `PanelPipelineOverrideTest.php` (→ `SpacePipelineOverrideTest`) | P06.3 | переписать на стадии: порядок — через golden `chatom:pipelines`; override пространства → `Space::stage()`; «context не в контейнере» → `OperationContext` не резолвится из контейнера (`app()->bound(OperationContext::class) === false`) |
| `tests/Feature/MessagePipelineAtomicityTest.php`, `MessageIdempotencyOutcomeTest.php`, `EditMessageContentTest.php`, `ChannelServiceTest.php`, `ExtensionActionIdempotencyTest.php`, `HttpConcurrencyContractTest.php` | P06.3/P06.4 | ожидания **не** меняются (коды, тексты, строки БД); допустимы правки только способа вмешательства (бросающий пайп → бросающая стадия через `LegacyRegistration::stage` в тесте) |
| `tests/Feature/Evidence/Postgres*` (11 файлов), `PanelTransactionConnectionTest` (→ `SpaceTransactionConnectionTest`) | P06.2–P06.4 | без изменений ожиданий; PostgreSQL job зелёный |
| `tests/Feature/BroadcastDomainEventsTest.php`, `BroadcastViewer*Test.php` | P06.5 | тот же payload/канал/драйвер; способ — через операции, не `event(new …)` вручную (если тест диспатчит событие руками — переписать на вызов операции) |
| `tests/Feature/Forum/ForumPublishGateTest.php`, `ForumTopicCrudTest.php` | P06.3/P06.5 | ожидания прежние |
| `tests/Unit/ConfigurationCompilerTest.php` (кейсы `assertPipes`) | P06.3 | удалить кейсы пайпов; кейсы стадий — в `PipelineCompilerTest` |
| golden REST/events (`composer test:golden`) | P06.3–P06.5 | без diff |

### 3.9 VERIFY-AT-EXEC

| Факт | Команда | Реакция |
|:--|:--|:--|
| Имена после P04/P05 (`D-P04-X*`, `D-P05-*`) | `cat plans/…/artifacts/P04/decisions-P04.md`; `php $D/scripts/p06-facts.php --tree=final --out=$A/facts` | брать фактические имена; форма — из examples |
| Реализация `SpaceTransactions` после P04.4 | `git grep -n "implements SpaceTransactions" packages/core/src` | одна строка → переименовать в `ConnectionSpaceTransactions` и заменить тело кодом `$D/code`; ноль → создать; >1 → стоп, эскалация |
| `Space` иммутабелен (P05.2 codec)? | `grep -n "readonly\|function with" packages/core/src/Spaces/Space.php` | promoted/иммутабельный → `stage()` возвращает копию (`new self(...)` как соседние with-методы) и `$stages` — promoted-параметр; мутабельный fluent → код §P06.1-integration как есть |
| Уровень транзакции в тестах | в `PipelineSafetyMatrixTest` `beforeEach`: `$this->baseline = DB::connection()->transactionLevel()` | ожидается 1 (RefreshDatabase, E3); сетевой фейк сравнивает с `$baseline`, не с 0 |
| Сигнатура `OutboundIntent::stage()` после P02.3/P03 | `grep -n "public static function stage" -A10 packages/core/src/Outbox/Data/OutboundIntent.php` | `RecordOutboxIntents` вызывает с фактическими именами параметров (набор полей тот же: space, event, eventId, payload, topic, resourceRevision, channelPosition) |
| Форма конструкторов событий P04.6 (`MessageEdited`, `MemberAdded`, …) | `sed -n '/function __construct/,/)/p' packages/core/src/*/Events/*.php` | фабрики `PendingEvents` строят события фактической формы (view-мапперы P04.6) |
| M12 (PostgreSQL race под локом) | образец — `tests/Feature/Evidence/PostgresMembershipTransitionRaceTest.php` (харнесс `ConcurrencyHarnessTest`) | тот же харнесс (два соединения/процесса); невозможно детерминировать порядок → барьер через `pg_advisory_lock` как в образце; иначе стоп, эскалация |

## 4 P06.1 (frontier) — варианты, критерии, acceptance; P06.2–P06.6 — runbooks и playbook

### P06.1 — модель фаз, SPI стадий, компилятор, раннер (frontier/high, review full)

Предложение — готовый код `$D/code` (worked example зелёный). Frontier-исполнитель принимает его или отклоняется по критериям, записывая
`D-P06-X<nn>` в Completion Notes и `$A/decisions-P06.md`.

| Развилка | Варианты | Критерии | Предложение |
|:--|:--|:--|:--|
| Контракт стадии | A: `handle(OperationContext): void`, раннер вызывает все; B: middleware `handle($ctx, $next)` | неудаляемость core-стадий (B позволяет не вызвать `$next`), простота для авторов, трассировка | **A** (D-P06-03) |
| Контекст | A: интерфейс SPI + внутренняя реализация; B: final class с `@internal`-методами | гейт API (R-правила P04: публичные методы Spi-класса = поверхность), тестируемость | **A** |
| Факты | A: blackboard по классу, write-once (+ коллекторы через `::of()`); B: свободный массив ключей | типобезопасность, отсутствие гонок ключей между стадиями | **A** |
| Эффекты | A: `None/Db/External` × разрешённые фазы; B: `None/Db/AfterCommit` (каркас) | ortогональность фазы и эффекта (voice probe = External в Validate) | **A** (D-P06-04) |
| Размещение без якорей | A: после последней нетерминальной core-стадии фазы; B: по id среди всех | предсказуемость для автора, безопасность (стадия плагина не раньше core-проверок) | **A** + терминальные стадии (F-P06-05) |
| After-commit | A: раннер регистрирует один callback после tx, стадии в try/catch; B: каждая стадия — свой `afterCommit` | E1/E2: B теряет остальные стадии при исключении и живёт внутри savepoint | **A** |
| Операции | A: строковые id `<area>.<verb>` + `OperationDefinition`; B: enum | PLAN3.P08: плагины будут объявлять операции (forum) — enum закрыт | **A** |
| Хранение графа | A: `CompiledPipelines` promoted-поле `RuntimeDefinitions` (codec/кэш P05); B: отдельный кэш-файл | один механизм кэша/fingerprint (D-P05-05) | **A** |

Acceptance (все обязательны): worked example `diff` пусто; `tests/Unit/Operations/Pipeline/*` зелёные без Laravel-контейнера; `InvalidPipelineException`
при boot для каждой проблемы §3 `.out`; `chatom:optimize` → `bootstrap/cache/chatom.php` содержит граф и гидратируется без перекомпиляции (тест по образцу
P05.1 round-trip); `chatom:pipelines` печатает граф; манифест API содержит `Phase`, `Effects`, `Stage`, `StageDefinition`, `OperationContext` (Spi),
`InvalidPipelineException`, `PipelineViolationException` (Api); независимое ревью.

### P06.2 — `SpaceTransactions` + receipts (implementation/xhigh, review full)

1. `php $D/scripts/p06-facts.php --tree=final --out=$A/facts` → `tx_by_kind` как §3.1 (±, числа — фактические); строки `item=P06.2` — рабочий список.
2. Реализация (§3.9 строка 2) → `Spaces/Internal/Services/ConnectionSpaceTransactions.php` из `$D/code`; биндинги `SpaceTransactions`,
   `OperationTransactions` → она (`examples §P06.2-transactions`). `Space::spaceId()` при отсутствии.
3. Заменить все `static:*` строки `$A/facts/tx-sites.tsv` по таблице `§P06.2-transactions` (сервисы команд — тоже, временно `run()`);
   `git grep -n "SpaceTransaction::" -- packages tests` → пусто; удалить `Spaces/SpaceTransaction.php`; тесты `PanelTransactionConnectionTest` →
   `SpaceTransactionConnectionTest` на сервисе.
4. Receipt store — `§P06.2-receipts` (только `WORK`); `tests/Arch/NoRawSavepointTest.php` + фикстура.
5. `StoreReceiptGate` из `$D/code`, бинд `ReceiptGate`.
6. Тесты `§P06.2-tests` (регрессия F-P06-01 — сначала написать и увидеть красным на старом store, затем фикс; вывод «до/после» — в Completion Notes).
7. `vendor/bin/pest tests/Feature/Evidence` на PostgreSQL → зелёный; Validation item.

### P06.3 — send на модели (implementation/high, review full)

1. `CoreOperations::definitions()` += `message.send` (§P06.3-send; `receipts: SendMessageReceipts::class`, `terminal: ['core.rate-limit']`).
2. Каждый пайп → стадия в `Messages/Internal/Pipeline/` по правилам перевода §P06.3-send (одна стадия — один файл, `git mv` + правка тела);
   `ResolveDocument`/`ValidateContent` — разделение прежнего `ValidateContent`; `LockChannel`, `SentMessage`, `SendMessageReceipts` — новые.
3. Attachments/forum/example — вклады §P06.3-send; `LegacyRegistration::insertSendPipe` удалить.
4. `MessageService::sendWithReceipt/send` — §P06.3-service; `OperationStarts` — новый.
5. Удаления §P06.3-removals; config: `chatom.pipeline` из `config/chatom.php`, `PipelineSection`/`PipelineSettings`, `CONFIG_SECTIONS`;
   `php scripts/generate-config-schema.php` → перегенерирован.
6. Тесты §3.5 (P06.3) + golden `tests/Integration/Pipelines/SendPipelineGraphTest.php` (§P06.3-golden).
7. `composer test:golden` → без diff; PostgreSQL job (`PostgresMessageIdempotencyRaceTest`, `PostgresMessageOrderRaceTest`) зелёный; Validation.

### P06.4 — остальные 19 операций (implementation/high, review full)

1. Строка за строкой `§P06.4-catalog` (порядок: `message.edit` → `message.delete` → reactions → pins → `read.mark` → channel → members → `node.act`);
   каждая операция — отдельный коммит: вход `*Input` (`implements OperationCommand`), стадии, `OperationDefinition` в `CoreOperations`, сервис → `runner->run()` +
   прежний finisher. Образец — §P06.4-example.
2. `node.act`: `NodeActionReceipts` (intent — прежний `ExtensionActionService::intent()`, completion — прежний `ReceiptCompletion` из work, replay — прежняя
   ветка после `receipts->execute` (authorize + findWithTrashed + `replayProjection`) → факт `NodeActionOutcome`).
3. После каждой операции: её тесты (§3.5) + `tests/Feature/Evidence/Postgres<соответствующий>RaceTest.php`.
4. `git grep -n "SpaceTransactions\|->run(" packages/core/src/*/Internal/Services/{Message,Channel,Reaction,Pin,ExtensionAction}Service.php packages/core/src/ReadState/ReadReceiptService.php`
   → только `purge()` (D-P06-12); `git grep -n "OutboundIntent::stage" packages/core/src` → только `RecordOutboxIntents`.
5. Агент (§P06.4-agent); Validation.

### P06.5 — side effects в after-commit стадиях пакетов (implementation/high, review full)

1. Broadcasting: 9 стадий §P06.5-aftercommit (из `core.broadcast-message` и 8 обработчиков `BroadcastDomainEvents`); удалить класс, `Event::subscribe`,
   `core.broadcast-message` из цепочки `message.send`.
2. Forum: `forum.mark-rerank`, `forum.project-search` (×3 операции); удалить 4 `Event::listen`.
3. Webhooks: `WebhookFanout` — `SpaceTransactions::afterCommit` (если P06.2 уже сделал — проверить).
4. `PruneCommand` — F-P02-01 + тест.
5. Гейт `tests/Arch/NoFirstPartyListenersTest.php` + фикстура.
6. `tests/Feature/BroadcastDomainEventsTest.php` и др. §3.5 (P06.5) → зелёные; golden events → без diff; Validation.

### P06.6 — негативная матрица, docs, reconciliation (implementation/high, review full)

1. `tests/Feature/Operations/PipelineSafetyMatrixTest.php` — M1–M14 (§P06.6-matrix); M12 — PostgreSQL.
2. `docs/advanced/pipelines.md` (§P06.6-docs) + `scripts/generate-pipelines-doc.php` (`--check` в `composer check`; вывод `chatom:pipelines` core-only
   Testbench-приложения между маркерами) + правки прочих docs; `php scripts/docs-claim-gate.php` → OK.
3. Reconciliation: `php $D/scripts/p06-facts.php --tree=final --out=$A/facts-final` → `tx_by_kind` без `static:*`, `raw-savepoint` = только `chatom_receipt`
   (≤ 7 строк), `afterCommit` = только `ConnectionSpaceTransactions` и `WebhookFanout`; `git grep -nE "MessagePipe|SendContext|MessageSending|insertSendPipe|extra_pipes|pipelineOverride|pipeline\.send_message|BroadcastDomainEvents" -- packages tests docs examples` → пусто.
4. Манифест API и phase-level Validation целиком.

### Failure playbook (все items)

| Симптом | Причина | Реакция |
|:--|:--|:--|
| Boot: `InvalidPipelineException` `anchor [core.x] does not exist in operation [op]` | стадия плагина ссылается на core-id, которого нет в каталоге (опечатка или стадия другой операции) | сверить id с `examples §P06.3-send`/`§P06.4-catalog`; каталог — источник правды; новый id в каталоге без этого досье — стоп, эскалация |
| `ordering cycle` при boot после добавления вклада | `after`/`before` противоречат core-цепочке | переставить якорь по таблице; изменение порядка core-цепочки — только D# |
| Тест ждёт порядок пайпов P02.4 | порядок сменился (D-P06-06) | заменить проверку на golden §P06.3-golden |
| Тест ждёт `ValidationException`/422 для не-участника с невалидным контентом | авторизация теперь до валидации (D-P06-06) | ожидание → `NotAMemberException`/403; строка в Completion Notes |
| `PipelineViolationException … overwrote the fact` | две стадии кладут один факт | коллекторы — только через `::of()`; одиночные факты кладёт ровно одна стадия (каталог) |
| `… read the absent fact [SentMessage]` в AfterCommit/Project | стадия исполняется при `markUnchanged` или replay — нет | проверить, что Project/Record/AfterCommit не зовутся при unchanged (раннер) — если зовутся, это баг ядра → стоп, эскалация |
| Evidence-тест PostgreSQL красный после P06.2 | порядок lock/receipt нарушен | Lock-фаза до receipt (раннер) — не менять; сравнить SQL-трассу (`DB::listen`) с прежней: `FOR UPDATE` канала раньше `SAVEPOINT chatom_receipt` |
| `transactionLevel` не вернулся после исключения | утечка уровня мимо `ConnectionSpaceTransactions::transaction` | весь код команд — через раннер/`SpaceTransactions::run`; прямой `DB::transaction` — запрещён (grep) |
| golden REST/events diff | изменилась семантика (payload, код, порядок событий) | стоп: найти отличие от источника в каталоге и вернуть прежнее; намеренных wire-изменений в P06 нет |
| Broadcast/push ушли при откате | callback зарегистрирован внутри tx | все внешние эффекты — только AfterCommit-стадии/`SpaceTransactions::afterCommit` после P06.2 |
| `chatom:optimize` падает codec-ошибкой на `CompiledPipelines` | непромотированное свойство/не-backed enum | все классы ядра — promoted, enum backed (как в `$D/code`); не менять форму |
| Любое изменение публичного типа не из этого досье | — | стоп и эскалация (SemVer-поверхность) |

## 5 Решения дизайна

| ID | Развилка | Решение |
|:--|:--|:--|
| D-P06-01 | Порядок | P06.1 → P06.2 → P06.3 → P06.4 → P06.5 → P06.6 (ядро → транзакции/receipts → send → остальные → side effects → матрица/docs). |
| D-P06-02 | Скелет фаз | `Prepare → Authorize → Validate → [tx] Lock → [receipt] Reauthorize → Persist → Project → Record [/receipt][/tx] → AfterCommit`; Persist — ровно одна core-стадия, плагинам закрыт. |
| D-P06-03 | Контракт стадии | `Stage::handle(OperationContext): void`, последовательный вызов раннером; остановка — только исключением (без `$next`). |
| D-P06-04 | Эффекты | `Effects::None` (везде), `Db` (Lock, Persist, Project, Record), `External` (Prepare, Authorize, Validate, AfterCommit); проверка — компилятором. |
| D-P06-05 | Семантика отказов | throw до Lock — ничего не записано; throw в Lock..Record — откат (с ключом: receipt `rolled_back` коммитится, причина — после commit); throw в AfterCommit — `report()` + `SIG-AFTER-COMMIT-FAIL`, операция остаётся; unchanged/replay — без Project/Record/AfterCommit. |
| D-P06-06 | Порядок send | авторизация до валидации контента (нет «оракула валидации» для не-участников); остальной порядок P02.4 сохранён; rate-limit — терминальная стадия Validate. |
| D-P06-07 | `MessageSending` | удаляется (D16): отказ до записи — стадия Validate; `MessageSent` и прочие события — `core.dispatch-events` после commit. |
| D-P06-08 | Receipts | одна реализация `StoreReceiptGate` + `ReceiptPolicy` на операцию (`message.send`, `node.act`); без ключа — тот же путь без receipt; savepoint работы — фреймворковый (F-P06-01). |
| D-P06-09 | Лок `node.act` | `core.lock-channel` + reauthorize под локом (F-P06-04), как у остальных операций над каналом. |
| D-P06-10 | Webhooks | диспатч доставок остаётся в outbox-консюмере (`WebhookFanout`, transactional outbox + relay как путь восстановления), не стадия; `afterCommit` — через `SpaceTransactions`. |
| D-P06-11 | Аудит | `audits->record` остаётся в сервисе вокруг `run()` (фиксирует и отклонённые попытки, как сейчас); стадии фиксируют эффекты закоммиченной операции. |
| D-P06-12 | Не операции | `message.purge`, repair/backfill/prune/relay, typing/presence, forum actions — на `SpaceTransactions::run()` без раннера; forum actions — PLAN3.P08.4. |
| D-P06-13 | Регистрация стадий до PLAN3.P08 | компаньоны — `LegacyRegistration::stage()`; приложения — `Space::stage()` (компилятор фиксирует `onlyFor(space)`); `extra_pipes` типа канала → `onlyFor(channelType:)`. |
| D-P06-14 | Unsafe | `UnsafePipelineOverrides` (internal, только тесты; не из config; отключает кэш); удаление/перестановка core-стадий невозможны ни одним API. |
| D-P06-15 | Транзакции | одна реализация `ConnectionSpaceTransactions` (`SpaceTransactions` SPI + `OperationTransactions` порт); static `SpaceTransaction` удалён; при исключении откатываются все уровни, открытые с начала вызова. |
| D-P06-16 | Первые пакеты и события | broadcasting/forum — стадии, не слушатели доменных событий (гейт); доменные события — для приложений. |
| D-P06-17 | Результат операций | сервисы сохраняют сигнатуры (Application API P04.2 не меняется); результат — из фактов (`SentMessage`, `TransitionOutcome`, `NodeActionOutcome`, `ReceiptVerdict`) + прежние finisher'ы. |
| D-P06-18 | Маршруты | без изменений §3 Routing: P06.1 solo frontier/high full; P06.2 solo implementation/xhigh full; B06-C = P06.3 → P06.4 (implementation/high, full); B06-D = P06.5 → P06.6 (implementation/high, full). |

## 6 Для последующих фаз

- P07: `ConnectionSpaceTransactions::schema()` — вход `SpaceSchema`; `NoRawSavepointTest` распространяется на schema steps (DDL-транзакции PG).
- PLAN3.P08.1: `LegacyRegistration::stage()` → `PluginRegistrar::stage(StageDefinition)`; плагины объявляют собственные операции (`OperationDefinition` из манифеста) —
  компилятор уже принимает строковые id; `Capability`-проверка `requires()` — по графу capabilities PLAN3.P08.1.
- PLAN3.P08.4: forum actions (`CreateTopic`, модерация, голоса) → операции с каталогом стадий.
- PLAN3.P08.9: `agents.trigger` — AfterCommit `->for('message.send')->after('core.dispatch-events')`, `origin()` уже в контексте.
- PLAN3.P09.4: матрица авторизации — по каталогу Authorize/Reauthorize стадий (`chatom:pipelines`).
- PLAN3.P10.1: `origin` в envelope = `OperationContext::origin()`; F-P06-02 (outbox для `channel.open-direct`) — решение wire-событий.
- PLAN3.P11: лишнее чтение канала для `channelType` в `OperationStarts` и pre-authorize вне tx — кандидаты профилирования.
- PLAN3.P13: `docs/advanced/pipelines.md` — часть plugin author guide; `chatom:pipelines` — reference.


## DA-01: два строго типизированных порта

Нормативные SPI declarations: `artifacts/P04-design/code/packages/core/src/Spaces/Contracts/{SpaceTransactions,SpaceDefinitions}.php`.
Публичный `afterCommit(SpaceId, Closure)` сохраняет space semantics; внутренний
`OperationTransactions::afterCommitOnConnection(string, Closure)` принимает уже разрешённый connection name.
ConnectionSpaceTransactions::afterCommit делегирует после `SpaceDefinitions::get($space)->connectionName()`;
OperationRunner вызывает afterCommitOnConnection. Все companions/outbox callers остаются на публичном afterCommit.
FakeDb worked example согласован, но acceptance дополнен загрузкой реального dual-port adapter с Laravel connection
и DatabaseTransactionsManager (outer commit, nested rollback, два соединения, space id отличается от connection name).


Окружение DB acceptance: тестовый Dockerfile P01 (`artifacts/P01-design/code/env/Dockerfile`), оба PDO драйвера и preflight research/P01-design.md §1 обязательны. P00 measurement image не подходит для DB suites.
