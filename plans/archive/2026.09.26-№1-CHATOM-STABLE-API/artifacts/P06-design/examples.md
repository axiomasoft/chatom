# P06 — examples (готовые к вставке скелеты, before/after, worked examples)

Имена — после P05 (`Space`, `SpaceId`, `ActorRef`, `Chatom\Outbox\*`, `Chatom\Operations\*`, `RuntimeDefinitions` из P05.1).
`$D = plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P06-design`. Готовый код — `$D/code/packages/core/src/**` (копируется как есть;
адаптируются только имена, фактически отличающиеся после P04/P05 — §3.9 досье). Эталон поведения ядра — `$D/facts/pipeline-worked-example.out`.

---

## §P06.1-files — ядро (копировать из `$D/code`)

| Файл (target = тот же путь в `packages/core/src/`) | Классификация (P04) | Примечание |
|:--|:--|:--|
| `Operations/Pipeline/{Phase,Effects}.php` | `#[Spi(CALL)]` | backed enums (codec P05) |
| `Operations/Pipeline/StageDefinition.php` | `#[Spi(CALL)]` | promoted-конструктор (codec) |
| `Operations/Pipeline/Stage.php` | `#[Spi(IMPLEMENT)]` | без `$next` (D-P06-03) |
| `Operations/Pipeline/OperationContext.php` | `#[Spi(CALL)]` | интерфейс; реализация — `RunningOperation` |
| `Operations/Exceptions/InvalidPipelineException.php` | `#[Api]` | **заменяет** `Messages\Exceptions\InvalidPipelineException` (перенос + правка ссылок, D16) |
| `Operations/Exceptions/PipelineViolationException.php` | `#[Api]` | новый код ошибки |
| `Operations/Internal/Pipeline/{OperationDefinition,CompiledStage,CompiledPipeline,CompiledPipelines,PipelineCompiler,RunningOperation,OperationRunner,OperationStart,ReceiptOutcome,ReceiptVerdict,UnsafePipelineOverrides,ContainerStageResolver,SignalsOperationObserver}.php` | internal | — |
| `Operations/Internal/Pipeline/Contracts/{OperationCommand,OperationObserver,OperationTransactions,ReceiptGate,ReceiptPolicy,StageResolver}.php` | internal | порты раннера |
| `Operations/Internal/Pipeline/Facts/{OutboxIntents,PendingEvents}.php`, `Stages/{RecordOutboxIntents,DispatchDomainEvents}.php` | internal | общие core-стадии (подключаются в P06.3/P06.4) |
| `Operations/Internal/Console/PipelinesCommand.php` | internal | `chatom:pipelines [operation]` |
| `Operations/Internal/Pipeline/StoreReceiptGate.php` | internal | **P06.2** (в P06.1 не копировать) |
| `Spaces/Internal/Services/ConnectionSpaceTransactions.php` | internal | **P06.2** |

`Errors/Enums/ErrorCode.php` (P04.3): `InvalidPipeline = 'invalid_pipeline'` уже есть (категория оставить как есть, если `Internal`; иначе — `Internal`);
добавить `case PipelineViolation = 'pipeline_violation';` → `ErrorCategory::Internal` в `category()`.
`Telemetry/Signals.php` += метод (сигнал `SignalName::AfterCommitFail = 'SIG-AFTER-COMMIT-FAIL'`, unit `count`, `allowedLabels(): ['operation']`):
```php
public function afterCommitFailure(string $operation, string $stage): void
{
    // stage id is not a label (bounded cardinality); it is in the reported exception context.
    $this->recorder->count(signal: SignalName::AfterCommitFail, value: 1, labels: ['operation' => $operation]);
}
```

## §P06.1-integration — компиляция при boot/optimize, регистрация, команда

**`RuntimeDefinitions`** (P05.1 форма) += promoted-поле последним параметром: `public CompiledPipelines $pipelines`.
**Каталог core-операций** — `Operations/Internal/Pipeline/CoreOperations.php`:
```php
final class CoreOperations
{
    /** @return list<OperationDefinition> — P06.1: []; P06.3 добавляет message.send; P06.4 — остальные 19 (§P06.4-catalog). */
    public static function definitions(): array
    {
        return [];
    }

    /** Terminal core stages per operation live in OperationDefinition::$terminal. */
}
```
**Сбор вкладов** — `Plugins/LegacyRegistration.php` (+ 2 метода, тот же шаблон `$app->instance`, что `telemetryLabelValues`):
```php
/** Temporary seam until PluginRegistrar::stage() (PLAN3.P08). */
public static function stage(Application $app, StageDefinition $stage): void
{
    $stages = $app->bound('chatom.legacy.stages') ? $app->make('chatom.legacy.stages') : [];
    $stages[] = $stage;
    $app->instance('chatom.legacy.stages', $stages);
}

/** @return list<StageDefinition> */
public static function stages(Application $app): array
{
    return $app->bound('chatom.legacy.stages') ? $app->make('chatom.legacy.stages') : [];
}
```
**Стадии приложения на пространстве** — `Spaces/Space.php`: удалить `pipes()`, `pipeline()`, `extraPipes()`, `pipelineOverride()` и параметры
`$extraPipes`/`$pipelineOverride`; добавить:
```php
/** @var list<StageDefinition> */
private array $stages = [];

/** Add a stage that runs only in this space (the compiler pins ->onlyFor(space: <this id>)). */
public function stage(StageDefinition $stage): self
{
    $this->stages[] = $stage->onlyFor(space: $this->getId());

    return $this;
}

/** @return list<StageDefinition> */
public function stages(): array
{
    return $this->stages;
}
```
(`$stages` — promoted-параметр конструктора, если `Space` после P05.2 целиком на promoted-конструкторе для codec; тогда `stage()` возвращает копию —
по образцу соседних with-методов `Space`, которые P05.2 уже сделал иммутабельными: **VERIFY-AT-EXEC** §3.9 досье.)
`ChannelTypeDefinition`: удалить `$extraPipes` (+ ключ `extra_pipes` в `fromArray`/секции `ChannelTypes` P05.2 и в `config-schema.json`).

**Шаг компиляции** — в `ConfigurationCompiler::build()` (P05.1 stage 2), после сборки spaces:
```php
$contributed = [...$context->stages];                        // LegacyRegistration::stages() — передаётся loader'ом через CompileContext
foreach ($spaces as $space) { array_push($contributed, ...$space->stages()); }
$pipelines = (new PipelineCompiler)->compile(
    operations: CoreOperations::definitions(),
    contributed: $contributed,
    capabilities: array_map(static fn (Capability $c): string => $c->value, Capability::cases()),
    unsafeReplacements: $context->unsafePipelineReplacements,   // [] вне тестов
);
```
`CompileContext` (P05 SPI) += `public array $stages = []` (list<StageDefinition>) и `public array $unsafePipelineReplacements = []` (promoted, последними);
`DefinitionsLoader` заполняет их: `LegacyRegistration::stages($app)` и `$app->bound(UnsafePipelineOverrides::class) ? $app->make(...)->replacements() : []`.
Fingerprint кэша (D-P05-05) включает `CompileContext` → стадии входят автоматически (serialize StageDefinition); при непустых
`unsafePipelineReplacements` loader **не пишет и не читает** кэш (одна ветка `if` в `load()`).
`InvalidPipelineException` из компилятора не оборачивается в `InvalidConfigurationException` — летит как есть (у неё свой код `invalid_pipeline`).

**Провайдер** (`ChatomServiceProvider::register()`):
```php
$this->app->bind(OperationRunner::class, static fn (Application $app): OperationRunner => new OperationRunner(
    pipelines: $app->make(RuntimeDefinitions::class)->pipelines,
    resolver: new ContainerStageResolver($app),
    transactions: $app->make(OperationTransactions::class),
    receipts: $app->make(ReceiptGate::class),
    observer: $app->make(SignalsOperationObserver::class),
));
```
P06.1 биндит временно `OperationTransactions` → адаптер над существующим `SpaceTransactions`-сервисом P04.4 **только если** он уже реализует
`transaction/afterCommitOnConnection/level`; иначе — P06.1 добавляет эти три метода в существующую реализацию (код методов — из
`$D/code/…/ConnectionSpaceTransactions.php`), P06.2 переименовывает/сводит реализацию. `ReceiptGate` в P06.1 — `StoreReceiptGate` не нужен
(каталог пуст); бинд появляется в P06.2. `commands([PipelinesCommand::class])` в `boot()` под `runningInConsole()`.

## §P06.1-tests — перенос worked example в Pest

`tests/Unit/Operations/Pipeline/Support/{FakeTransactions,ScriptedStage,FakeReceipts,RecordingObserver}.php` — классы `FakeDb`, `ScriptedStage`,
`FakeReceipts`, `Observer` из `$D/facts/pipeline-worked-example.php` (namespace `Chatom\Tests\Unit\Operations\Pipeline\Support`; `eval`-генерацию
классов стадий заменить явными классами `Stages\*` в том же каталоге — по одному `final class X extends ScriptedStage {}` на id из примера).
Тесты без контейнера (`G-07`: `uses()` без `TestCase`):

| Файл | Кейс (эталон — раздел `.out`) | Ожидание |
|:--|:--|:--|
| `PipelineCompilerTest.php` | compiles message.send (§1) | `describe()` = 21 строка §1 (без префикса класса) |
| | deterministic (§2) | reversed/shuffled вход → тот же `describe()` |
| | reports every problem (§3) | `problems()` = 19 строк §3 дословно (порядок сортировки) |
| | terminal stage closes phase | `x.after-rate-limit` → 2 строки (cycle + closes phase) |
| | unsafe replacement (§14) | строка 2 `describe()` = `… core.authorize-sender  …AllowAll` |
| | core chain needs exactly one Persist | `OperationDefinition` без persist → `needs exactly one core Persist stage, has 0` |
| `OperationRunnerTest.php` | happy path (§4) | трасса фаз; after-commit после `commit`; rows = 3 |
| | throw in validate (§5) | rows пусто; after-commit не вызван |
| | throw in project (§6) / с ключом (§7) | rows пусто; §7: receipt `rolled_back`, исключение после commit |
| | replay (§8) | вторая попытка: нет persist/after-commit |
| | after-commit failure (§9) | observer получил 1 отказ; следующая after-commit стадия исполнена |
| | unchanged (§10) | project/record/after-commit не вызваны |
| | conditions (§11) | forum-стадия только для `forum_topic`; app-стадия только в `site-a` |
| | violations (§12) | 3 × `PipelineViolationException`, тексты §12 |
| | outer transaction (§13) | after-commit только после внешнего commit; внешний rollback → не исполнен |

Негативный контроль гейта-компилятора: удалить строку `$this->problems[] = "{$id}: the \"core.\" prefix is reserved…"` → тест §3 красный (проверить
локально, откатить; строка в Completion Notes).

---

## §P06.2-transactions — одна реализация транзакций

Код — `$D/code/…/Spaces/Internal/Services/ConnectionSpaceTransactions.php`. Биндинги:
`SpaceTransactions::class` и `OperationTransactions::class` → `ConnectionSpaceTransactions::class` (`bind`, без состояния, D-P05-12).
Существующая реализация `SpaceTransactions` P04.4 (`git grep -l "implements SpaceTransactions" packages/core/src`) удаляется/переименовывается в эту.
Статический `Chatom\Spaces\SpaceTransaction` **удаляется**; замены (все строки `$A/facts/tx-sites.tsv` с `kind=static:*`):

| Было | Стало |
|:--|:--|
| `SpaceTransaction::run($space, fn …)` | `$this->transactions->run($space->spaceId(), fn …)` (`SpaceTransactions $transactions` в конструктор) |
| `SpaceTransaction::afterCommit($space, fn …)` | `$this->transactions->afterCommit($space->spaceId(), fn …)` |
| `SpaceTransaction::connection($space)` | `$this->transactions->connection($space->spaceId())` |
| `SpaceTransaction::schema($space)` | `$this->transactions->schema($space->spaceId())` |
| `SpaceTransaction::assertSame($space, $model)` | `$this->transactions->assertSameConnection($space->spaceId(), $model)` |
| `SpaceTransaction::assertDeclared($name)` (2: doctor, send pipeline) | doctor: удалить (P05 проверяет соединения при компиляции); send pipeline — удаляется в P06.3 |
| `DB::connection($name)->transaction(…)` (4, `kind=transaction`) | `$this->transactions->run($spaceId, …)` |
| `DB::connection($c)->afterCommit(…)` в `BroadcastMessage`/`NotifyOfflineMembers`/`BroadcastDomainEvents` | удаляются вместе с классами в P06.3/P06.5 (стадии AfterCommit) |
| `$connection->afterCommit(…)` в outbox-консюмерах (`WebhookFanout`) | `$this->transactions->afterCommit($spaceId, …)` (остаётся консюмеру, D-P06-10) |

`Space::spaceId(): SpaceId` — если после P04 у `Space` нет метода, возвращающего `SpaceId`, добавить: `return SpaceId::from($this->getId());`.
Статические контексты (модели, `static` фабрики), где инъекция невозможна: `Container::getInstance()->make(SpaceTransactions::class)` (как D-P05-13).

## §P06.2-receipts — `IdempotencyReceiptStore`: savepoint работы — фреймворковый (F-P06-01)

Файл после P03/P04: `Operations/Internal/Persistence/ConnectionIdempotencyReceiptStore.php` (до P02 — `Operations/ConnectionOperationReceiptStore.php`).
Меняется **только** savepoint `WORK` (`chatom_receipt_work`); `chatom_receipt` (строка receipt, без пользовательского кода) остаётся сырым.
```php
// BEFORE (attempt(), ~:183–229)
$connection->statement('SAVEPOINT '.self::WORK);
try {
    $completion = $work(...);
    $this->markCommitted(...);
    $connection->statement('RELEASE SAVEPOINT '.self::WORK);
    $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);
    return new ReceiptResult(...);
} catch (QueryException $exception) {
    $this->undoAttempt(connection: $connection);
    throw $this->exposeDriver(exception: $exception);
} catch (Throwable $exception) {
    $connection->statement('ROLLBACK TO SAVEPOINT '.self::WORK);
    $connection->statement('RELEASE SAVEPOINT '.self::WORK);
    $this->markRolledBack(...);
    $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);
    return new ReceiptResult(code: ReceiptCode::RolledBack, ..., cause: $exception);
}

// AFTER
// The work runs in a framework savepoint (beginTransaction at level >= 1): afterCommit callbacks the work
// registers — outbox consumers, stages — are discarded with it when it rolls back.
$connection->beginTransaction();
$workLevel = $connection->transactionLevel();
try {
    $completion = $work(...);
    $this->markCommitted(...);
    $connection->commit();
    $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);
    return new ReceiptResult(...);
} catch (QueryException $exception) {
    $this->rollBackWork(connection: $connection, level: $workLevel);
    $this->undoAttempt(connection: $connection);
    throw $this->exposeDriver(exception: $exception);
} catch (Throwable $exception) {
    $this->rollBackWork(connection: $connection, level: $workLevel);
    $this->markRolledBack(...);
    $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);
    return new ReceiptResult(code: ReceiptCode::RolledBack, ..., cause: $exception);
}

private function rollBackWork(Connection $connection, int $level): void
{
    // Also closes any level the work leaked above its own savepoint.
    if ($connection->transactionLevel() >= $level) {
        $connection->rollBack($level - 1);
    }
}
```
Константа `WORK` удаляется. Гейт `tests/Arch/NoRawSavepointTest.php`: в `packages/*/src` нет `SAVEPOINT` вне
`ConnectionIdempotencyReceiptStore.php`, а в нём — только с `self::SAVEPOINT` (регэксп `/SAVEPOINT '\.self::(?!SAVEPOINT\b)/` → 0 совпадений);
фикстура-нарушитель `tests/Arch/fixtures/savepoint/RawSavepoint.php` → ровно 1 строка.

## §P06.2-gate — `StoreReceiptGate` и политики

Код гейта — `$D/code/…/Operations/Internal/Pipeline/StoreReceiptGate.php`; бинд `ReceiptGate::class → StoreReceiptGate::class`.
Политики (P06.3 — send, P06.4 — node.act) реализуют `ReceiptPolicy`; скелет send — §P06.3-receipts.

## §P06.2-tests

| Файл | Кейс | Ожидание |
|:--|:--|:--|
| `tests/Feature/Operations/SpaceTransactionsTest.php` | run() на именованном соединении | `DB::getDefaultConnection()` не меняется; строка на соединении space |
| | leaked level | callback открывает `beginTransaction()` и бросает → после исключения `transactionLevel()` = уровень до вызова |
| | afterCommit в откатанном вложенном run() | callback не исполнен; во внешнем — исполнен после commit |
| `tests/Feature/Operations/ReceiptWorkSavepointTest.php` (**регрессия F-P06-01**) | work регистрирует `afterCommit` и затем бросает | receipt `rolled_back`, callback **не** исполнен (до фикса — исполнялся) |
| | work успешен | callback исполнен ровно 1 раз после commit |
| существующие `tests/Feature/Evidence/*`, `MessagePipelineAtomicityTest`, receipt-тесты | без изменений | зелёные (sqlite + PostgreSQL job) |

---

## §P06.3-send — каталог стадий `message.send` (нормативно)

| Фаза | Stage id | Класс (`Chatom\Messages\Internal\Pipeline\…`) | Effects | Источник (до P02 → после P04) |
|:--|:--|:--|:--|:--|
| prepare | `core.resolve-document` | `ResolveDocument` | none | `ValidateContent::resolveDocument()` |
| authorize | `core.authorize-sender` | `AuthorizeSender` | none | `Pipes/AuthorizeSender` (весь `handle`) |
| validate | `core.validate-content` | `ValidateContent` | none | `ValidateContent::handle` минус resolve (validate + render + empty) |
| validate | `core.validate-length` | `ValidateLength` | none | `NormalizeContent` (лимит — `MessageLimits` P05.2) |
| validate | `core.parse-mentions` | `ParseMentions` | none | `ParseMentions` |
| validate | `core.content-filters` | `ApplyContentFilters` | none | `ApplyContentFilters` (blocklist из settings P05.2) |
| validate | `core.rate-limit` (**terminal**) | `EnforceRateLimit` | external | `EnforceRateLimit` |
| lock | `core.lock-channel` | `LockChannel` | db | `SendMessagePipeline::send` `lockChannelForSend` |
| reauthorize | `core.reauthorize-sender` | `AuthorizeSender` | none | повтор под локом (как сейчас) |
| persist | `core.persist-message` | `PersistMessage` | db | `PersistMessage` + outbox-intent `MessageCreated` (payload `RecordOutboxEvent`) + `PendingEvents` `MessageSent` |
| project | `core.persist-mentions` | `PersistMentions` | db | `PersistMentions` |
| project | `core.attach-nodes` | `AttachNodes` | db | `AttachExtensions` |
| record | `core.record-outbox` | `Operations\Internal\Pipeline\Stages\RecordOutboxIntents` | db | `RecordOutboxEvent` (удаляется) |
| after_commit | `core.broadcast-message` | `BroadcastMessage` | external | `BroadcastMessage` без `afterCommit`-обёртки (P06.5 переносит в broadcasting) |
| after_commit | `core.notify-offline` | `NotifyOfflineMembers` | external | `NotifyOfflineMembers` без `afterCommit`-обёртки |
| after_commit | `core.dispatch-events` | `…\Stages\DispatchDomainEvents` | none | `MessageService::send` `events->dispatch(new MessageSent…)` |

Порядок AfterCommit = фактический порядок сегодня (callbacks broadcast → push в порядке регистрации, затем `MessageSent` после возврата пайплайна).
P06.3 переносит send **целиком**: `core.broadcast-message` — временная core-стадия (класс в `Messages\Internal\Pipeline\`, тело `BroadcastMessage`
без `DB::connection()->afterCommit` — стадия уже исполняется после commit); P06.5 переносит её в пакет broadcasting
(`broadcasting.publish-message-created`, `before('core.notify-offline')`) и удаляет core-версию из цепочки. `OperationDefinition('message.send', …, receipts: SendMessageReceipts::class, terminal: ['core.rate-limit'])`.

Вклады пакетов (P06.3):
```php
// packages/attachments — AttachmentsServiceProvider::register() (вместо LegacyRegistration::insertSendPipe ×2)
LegacyRegistration::stage($this->app, StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)
    ->after('core.parse-mentions')->before('core.content-filters')->handledBy(ValidateAttachments::class));
LegacyRegistration::stage($this->app, StageDefinition::make('attachments.persist')->for('message.send')->in(Phase::Project)->effects(Effects::Db)
    ->after('core.persist-mentions')->before('core.attach-nodes')->requires('attachments')->handledBy(PersistAttachments::class));

// packages/forum — ForumServiceProvider::register(); 'extra_pipes' из definition() удалить
LegacyRegistration::stage($this->app, StageDefinition::make('forum.content-limits')->for('message.send')->in(Phase::Validate)
    ->onlyFor(channelType: ForumServiceProvider::TYPE)->handledBy(ContentLimitsStage::class));

// examples/laravel-comments — SiteAPanelProvider (space provider): ->pipes([RejectBlankComment::class]) →
->stage(StageDefinition::make('comments.reject-blank')->for('message.send')->in(Phase::Validate)->handledBy(RejectBlankComment::class))
```
`attachments.validate` — **без** `requires`: при выключенной capability стадия обязана отказать (`attachments_disabled`), а не быть пропущенной;
проверка `allowsWrite(Capability::Attachments)` внутри неё остаётся. `attachments.persist` — с `requires('attachments')` (при выключенной capability
до Persist не доходит: validate уже отказал; внутренняя проверка capability в persist удаляется).

Стадия — before/after (образец для всех пайпов):
```php
// BEFORE: Messages\Pipeline\ParseMentions implements MessagePipe
public function handle(SendMessageInput $data, Closure $next): mixed
{
    $parsed = $data->content instanceof MessageDocument ? $data->content->mentionUserIds() : $this->fromBody(body: $data->body);
    $mentions = array_values(array_unique([...$data->mentions, ...$parsed]));
    return $next($data->with(mentions: $mentions));
}

// AFTER: Messages\Internal\Pipeline\ParseMentions implements Stage
public function handle(OperationContext $context): void
{
    $data = $context->command();
    assert($data instanceof SendMessageInput);
    $parsed = $data->content instanceof MessageDocument ? $data->content->mentionUserIds() : $this->fromBody(body: $data->body);
    $context->replaceCommand($data->with(mentions: array_values(array_unique([...$data->mentions, ...$parsed]))));
}
```
Правила перевода пайпа в стадию: `$next($data)` → конец метода; `$next($data->with(...))` → `$context->replaceCommand($data->with(...))`
(только prepare/validate); `SendContext::setMessage($m)` → `$context->put(new SentMessage($m))`; `SendContext::message()`/`hasMessage()` →
`$context->get(SentMessage::class)` (в Project/Record/AfterCommit факт всегда есть — проверка `hasMessage()` удаляется); `$data->panel ?? 'default'` →
`$context->space()`; `DB::connection(...)->afterCommit(fn …)` → тело вызывается напрямую (стадия AfterCommit); `SendContext::setDeliveryIntentId` → не нужен
(policy вычисляет `'message.created:'.$id`). `SendMessageInput implements OperationCommand` (`targetSpace(): ?string { return $this->space; }`).

Факт `Messages\Internal\Pipeline\SentMessage`:
```php
final readonly class SentMessage
{
    public function __construct(public Message $message) {}
}
```

## §P06.3-receipts — `SendMessageReceipts`

```php
namespace Chatom\Messages\Internal\Pipeline;

final readonly class SendMessageReceipts implements ReceiptPolicy
{
    public function __construct(
        private MessageRepository $messages,
        private MessageReplayGuard $replays,
        private SpaceDefinitions $spaces,
        private ActorDirectory $actors,
    ) {}

    public function intent(OperationContext $context): ?ReceiptIntent
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->clientMessageId === null || $data->clientMessageId === '') {
            return null;
        }

        $actor = ActorIdentity::from($data->sender);            // same key columns as before (golden receipts unchanged)

        return new ReceiptIntent(
            actorNamespace: $actor->namespace,
            actorId: $actor->id,
            operation: 'message.send',
            targetKey: 'channel:'.$data->channelId,
            clientKey: $data->clientMessageId,
            fingerprint: MessageSendFingerprint::version1($data, $context->space()->value),
        );
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $id = (string) $context->get(SentMessage::class)->message->getKey();

        return new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: $id,
            deliveryIntentId: 'message.created:'.$id,
        );
    }

    public function replay(OperationContext $context, ReceiptResult $result): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $receipt = $result->receipt ?? throw new ReceiptIntentException('Committed send receipt has no message.');
        $space = $this->spaces->get($context->space());
        $resourceId = $receipt->resource_id;
        $message = is_string($resourceId) && $resourceId !== '' ? $this->messages->findWithTrashed(id: $resourceId, space: $space->getId()) : null;

        $context->put(new SentMessage($this->replays->message(
            space: $space, actor: $data->sender, channelId: $data->channelId, message: $message, receipt: $receipt,
        )));
    }
}
```
(`ActorIdentity`/`MessageSendFingerprint`/`MessageReplayGuard` — фактические имена после P04; тела перенесены из `SendMessagePipeline::intent()` и ветки replay.)

## §P06.3-service — `MessageService::send` после

```php
public function sendWithReceipt(SendMessageInput $data): SendMessageResult
{
    $operation = $this->runner->run($this->starts->for(
        operation: 'message.send',
        space: $this->spaces->get(SpaceId::from($data->space ?? 'default')),
        actor: $data->sender,
        command: $data,
        channelType: $this->channels->find(id: $data->channelId, space: $data->space)?->type,
    ));
    $verdict = $operation->get(ReceiptVerdict::class);
    $this->signals->sendOutcome(operation: 'message.send', outcome: $verdict->code->value);

    return new SendMessageResult(message: $operation->get(SentMessage::class)->message, code: $verdict->code, data: $operation->command());
}
```
`try/catch ReceiptConflictException` с сигналом `conflict` и `rejected` для отказов — как сейчас (вокруг `run`). Вето `MessageSending` удаляется
(событие `Messages\Events\MessageSending` удаляется из API — D16; `docs` и манифест): отказ до записи — стадия Validate.
`Operations\Internal\Pipeline\OperationStarts` (новый, internal):
```php
final readonly class OperationStarts
{
    public function __construct(private ActorDirectory $actors, private CapabilityRegistry $capabilities) {}

    public function for(string $operation, Space $space, Actor $actor, OperationCommand $command, ?string $channelType = null): OperationStart
    {
        $ref = $this->actors->refOf($actor);
        $state = $this->capabilities->forSpace($space->getId());

        return new OperationStart(
            operation: $operation,
            operationId: (string) Str::uuid7(),
            space: $space->spaceId(),
            connection: $space->connectionName(),
            actor: $ref,
            origin: $this->actors->kindOf($ref),
            command: $command,
            channelType: $channelType,
            capabilities: array_values(array_map(
                static fn (Capability $c): string => $c->value,
                array_filter(Capability::cases(), static fn (Capability $c): bool => $state->allowsWrite($c)),
            )),
        );
    }
}
```

## §P06.3-removals — удаляется в P06.3 (`git grep` каждого имени → пусто в `packages tests docs examples`)

`Messages\Internal\Pipeline\SendMessagePipeline`, `Messages\Pipeline\{SendContext,MessagePipe}` + все `Messages\Pipeline\*` пайпы (перенесены в
`Messages\Internal\Pipeline\*` стадиями), `Operations\Internal\Pipeline\OperationContext` (старый класс D07 — заменён интерфейсом SPI; **конфликт имён**:
старый файл удалить до копирования нового `Operations/Pipeline/OperationContext.php` — они в разных namespace, но старый больше не нужен),
`LegacyRegistration::insertSendPipe`, секция config `chatom.pipeline` + `PipelineSection`/`PipelineSettings` (P05.2) + их строки в `config-schema.json`,
`Space::{pipes,pipeline,extraPipes,pipelineOverride}`, `ChatSpaceProvider::pipes()`, `ChannelTypeDefinition::$extraPipes`/`extra_pipes`,
`ConfigurationCompiler::assertPipes`, `Messages\Events\MessageSending`, attachments `Internal\Pipeline\{ValidateAttachments,PersistAttachments}` как
`MessagePipe` (становятся `Stage`), forum `Internal\Pipeline\ContentLimitsPipe` → `ContentLimitsStage` (+ трейт `GatesForumPosts` принимает
`SendMessageInput` из `$context->command()`), тест-регрессия порядка пайпов P02.4 (заменяется golden `chatom:pipelines message.send`, §P06.3-golden).

## §P06.3-golden — эталон графа send (после P06.3, core + attachments + forum установлены)

`tests/Integration/Pipelines/SendPipelineGraphTest.php`: `Artisan::call('chatom:pipelines', ['operation' => 'message.send'])` → вывод = файл
`tests/Integration/Pipelines/message.send.txt` (создаётся первым прогоном с `UPDATE_PIPELINE_GOLDEN=1`, затем сверяется). Ожидаемые id по порядку:
`core.resolve-document, core.authorize-sender, core.validate-content, core.validate-length, core.parse-mentions, attachments.validate,
core.content-filters, forum.content-limits, core.rate-limit, core.lock-channel, core.reauthorize-sender, core.persist-message, core.persist-mentions,
attachments.persist, core.attach-nodes, core.record-outbox, core.broadcast-message, core.notify-offline, core.dispatch-events`
(после P06.5: `core.broadcast-message` → `broadcasting.publish-message-created` на том же месте). Прежний порядок пайпов P02.4 сохранён
для всех пар, кроме: авторизация теперь до валидации контента (D-P06-06), `core.lock-channel` — явная стадия.

---

## §P06.4-catalog — остальные 19 операций (нормативно)

Общий шаблон «transition»-операции: **Authorize** (вне tx, по незалоченному чтению; бросает то же исключение, что бросил бы finisher) →
**Lock** (`lock*Transition` → факт `Locked*`) → **Reauthorize** (та же проверка по залоченному контексту; при отказе — как сейчас под локом:
`reaction.*`, `pin.*`, `member.*` кладут `TransitionOutcome(rejected(Unauthorized))` и не бросают; `message.edit/delete`, `channel.update/archive/unarchive/delete`,
`node.act` бросают прежнее исключение) → **Persist** (если `TransitionOutcome` уже есть — `markUnchanged()` и выход; иначе
`transition*` → `put(new TransitionOutcome($result))`; при коде ≠ `Created` → `markUnchanged()`; при `Created` — `OutboxIntents::of()->add(...)` и
`PendingEvents::of()->add(fn () => new …Event(...))`) → **Project** (если есть) → **Record** `core.record-outbox` → **AfterCommit** `core.dispatch-events`.
Сервис после `run()` берёт `TransitionOutcome` и вызывает **существующий** finisher (`finishMessageMutation`, `assertReactionOutcome`,
`finishMembershipMutation`, …) без изменений → коды/исключения/тексты прежние. Аудит (`audits->record`) остаётся в сервисе вокруг `run()` (D-P06-11).

Факт `Operations\Internal\Pipeline\Facts\TransitionOutcome { public function __construct(public object $result) {} }`.

| Операция | Вход (`…\Internal\Data\`) | Authorize | Validate | Lock | Reauthorize | Persist (+outbox / +event) | Project | Источник |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| `message.edit` | `Messages\EditMessageInput` (+`messageId`, `actor`) | `core.authorize-edit` `AuthorizeMessageUpdate` (policy `update`) | `core.validate-edit` `ValidateEdit` (expectedRevision!=null, validate+render → replaceCommand) ; prepare `core.resolve-document` `ResolveEditDocument` | `core.lock-message` `LockMessage` | `core.reauthorize-edit` = `AuthorizeMessageUpdate` | `core.persist-edit` `PersistMessageEdit` (`transitionMessageUpdate`; `MessageUpdated` / `MessageEdited`) | `core.reconcile-nodes` `ReconcileNodes` | `MessageService::edit` |
| `message.delete` | `Messages\DeleteMessageInput{messageId, channelId, space, actor, scope, expectedRevision}` | `core.authorize-delete` `AuthorizeMessageDelete` | — | `core.lock-message` `LockMessage` | `core.reauthorize-delete` = `AuthorizeMessageDelete` | `core.persist-delete` `PersistMessageDelete` (`MessageDeleted` / `MessageDeleted`) | `core.mark-retention` `MarkDeletedRetention` | `MessageService::delete` |
| `reaction.add` / `reaction.remove` | `Reactions\ReactionInput{messageId, channelId, space, actor, emoji}` | `core.authorize-reaction` `AuthorizeReaction` | — | `core.lock-reaction` `LockReaction` | `core.reauthorize-reaction` = `AuthorizeReaction` (`authorizeAtLinearization`) | `core.persist-reaction` `PersistReactionAdd` / `PersistReactionRemove` (`ReactionAdded`/`ReactionRemoved`) | — | `ReactionService::add/remove` |
| `pin.add` / `pin.remove` | `Pins\PinInput{messageId, channelId, space, actor}` | `core.authorize-pin` `AuthorizePin` | — | `core.lock-pin` `LockPin` | `core.reauthorize-pin` = `AuthorizePin` | `core.persist-pin` `PersistPin` / `PersistUnpin` (`MessagePinned`/`MessageUnpinned`) | — | `PinService::pin/unpin` |
| `node.act` | `Documents\NodeActionInput{messageId, space, instanceId, actionId, value, actor, idempotencyKey}` | `core.authorize-interaction` `AuthorizeInteraction` (uniform 403) | `core.resolve-node` `ResolveNode` (node, interactive definition, child row, handler, version → факт `ResolvedNode`) | `core.lock-channel` `LockMessageChannel` (**новое**, D-P06-09) | `core.reauthorize-interaction` = `AuthorizeInteraction` (бросает) | `core.apply-node-action` `ApplyNodeAction` (`handler->handle`; unchanged → `markUnchanged`; `ExtensionUpdated` outbox; событие `ExtensionUpdated` — **из tx в AfterCommit**) → факт `NodeActionOutcome{state}` | — | `ExtensionActionService::act/apply`; receipts `NodeActionReceipts` |
| `channel.create` | `Channels\CreateChannelInput` | — | `core.validate-channel-type` `ValidateChannelType` | — | — | `core.persist-channel` `PersistNewChannel` (create + seat; `ChannelCreated` + `MemberAdded`×n / те же события) | — | `ChannelService::create` |
| `channel.open-direct` | `Channels\OpenDirectInput{first, second, space}` | — | `core.validate-direct` `ValidateDirectSupported` | — | — | `core.persist-direct` `PersistDirectChannel` (повторный find под tx: есть → факт + `markUnchanged`; иначе create + seat 2; **без outbox** (как сейчас); события `ChannelCreated`+`MemberAdded`×2) | — | `ChannelService::direct` (быстрый find до `run()` и catch `UniqueConstraintViolationException` → повторный find — **в сервисе**, как сейчас) |
| `channel.update` / `.archive` / `.unarchive` / `.delete` | `Channels\ChannelTransitionInput{channelId, space, actor, expectedRevision, attributes}` | `core.authorize-channel` `AuthorizeChannelMutation` (policy `update` для update, `delete` для прочих) | — | `core.lock-channel-transition` `LockChannelTransition` | `core.reauthorize-channel` = `AuthorizeChannelMutation` (бросает `ActionNotAllowedException`, как сейчас) | `core.persist-channel-<verb>` `PersistChannelUpdate`/`…Archive`/`…Unarchive`/`…Delete` (ветки `channelMutation`; outbox прежний; события `ChannelUpdated`/`ChannelArchived(true|false)`/— ) | — | `ChannelService::channelMutation` |
| `member.add` / `.remove` / `.change-role` / `.mute` / `.unmute` | `Members\MembershipInput{channelId, space, member, caller, role?, until?, expectedRevision?}` | `core.authorize-membership` `AuthorizeMembershipChange` (policy `addMember`/`removeMember`/`updateRole`/`muteMember` по незалоченному каналу) | — | `core.lock-membership` `LockMembership` | `core.reauthorize-membership` = `AuthorizeMembershipChange` (отказ → `TransitionOutcome(rejected(Unauthorized))`) | `core.persist-membership-<verb>` (`transitionMembership*`; outbox `MemberAdded`/`MemberRemoved`/`MemberRoleChanged`/—; события те же) | — | `ChannelService::addMember/removeMember/updateRole/mute` |
| `read.mark` | `ReadState\MarkReadInput{channelId, space, reader, upToMessageId?}` | — | — | `core.lock-reader` `LockReader` (факт `LockedReader{?member}`) | — | `core.advance-watermark` `AdvanceReadWatermark` (member/target нет или `!emitsFact()` → `markUnchanged`; outbox `MessageRead`; событие `MessagesRead`) | — | `ReadReceiptService::markRead` (ранний `return` при `requestedMessageId` без модели — в сервисе, до `run()`) |

Во всех строках: Record = `core.record-outbox`, AfterCommit = `core.dispatch-events`; Authorize-классы с «=» в Reauthorize — **один класс**, который берёт цель
из факта `Locked*`, если он есть, иначе читает без лока. Receipts — только `message.send` и `node.act`. `node.act` без ключа — `ReceiptGate` сразу
исполняет work (единый путь, D-P06-08). Классы — `Chatom\<Module>\Internal\Pipeline\*` (модуль = колонка «Вход»).

## §P06.4-example — `message.edit` целиком (образец для строк таблицы)

```php
final readonly class LockMessage implements Stage             // core.lock-message (Lock, Db); reused by message.delete
{
    public function __construct(private MessageRepository $messages) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput || $input instanceof DeleteMessageInput);
        $context->put(new LockedMessage($this->messages->lockMessageTransition(
            channelId: $input->channelId, messageId: $input->messageId, space: $context->space()->value,
        )));
    }
}

final readonly class AuthorizeMessageUpdate implements Stage  // core.authorize-edit + core.reauthorize-edit
{
    public function __construct(private MessageRepository $messages, private SpacePolicyResolver $policies, private ActorDirectory $actors) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput);
        $message = $context->has(LockedMessage::class)
            ? $context->get(LockedMessage::class)->context->message
            : $this->messages->find(id: $input->messageId, space: $context->space()->value);

        if (! $message instanceof Message || ! $this->policies->forMessage($message)->update($input->actor, $message)) {
            throw new ActionNotAllowedException("Actor may not edit message [{$input->messageId}].");
        }
    }
}

final readonly class PersistMessageEdit implements Stage      // core.persist-edit (Persist, Db)
{
    public function __construct(private MessageRepository $messages, private MessageViews $views) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput);
        $locked = $context->get(LockedMessage::class)->context;
        $result = $this->messages->transitionMessageUpdate(context: $locked, attributes: $input->attributes(), expectedRevision: (int) $input->expectedRevision);
        $context->put(new TransitionOutcome($result));

        if ($result->code !== MessageTransitionCode::Created || ! $result->message instanceof Message) {
            $context->markUnchanged();

            return;
        }

        $message = $result->message;
        OutboxIntents::of($context)->add(
            event: OutboxEvent::MessageUpdated,
            eventId: 'message.updated:'.$input->messageId.':'.$message->revision,
            payload: ['message_id' => $input->messageId, 'channel_id' => $input->channelId],
            topic: $input->channelId,
            resourceRevision: (int) $message->revision,
            channelPosition: (int) $message->position,
        );
        $space = $context->space();
        PendingEvents::of($context)->add(fn (): MessageEdited => new MessageEdited(space: $space, message: $this->views->message($message->fresh() ?? $message, $space)));
    }
}
```
`EditMessageInput::attributes()` — массив `content/body/edited_at(/extra_data)` из прежнего `MessageService::edit` (строится в `ValidateEdit` → replaceCommand).
Конструктор события — фактическая форма P04.6 (`MessageEdited`). `MessageService::edit` после:
```php
$operation = $this->runner->run($this->starts->for('message.edit', $space, $actor, $input, channelType: $channelType));
$message = $this->finishMessageMutation($message, $operation->get(TransitionOutcome::class)->result);
return $message;   // событие уже отправлено стадией core.dispatch-events
```

## §P06.4-agent — актор-агент (D31)

`tests/Feature/Operations/AgentSenderTest.php`: зарегистрировать тестовый `ActorProvider` типа `bot` (`kind() = ActorKind::Agent`), сделать его
участником канала, `Messages::send(new SendMessage(sender: ActorRef::of('bot', 'echo'), …))` → сообщение сохранено; стадия-шпион
`test.capture-origin` (AfterCommit, через `UnsafePipelineOverrides` не нужно — обычный вклад `LegacyRegistration::stage` в тесте с `ChatomConfig::reset()`)
видит `$context->origin() === ActorKind::Agent`; не-участник-агент → `NotAMemberException`. Якорь PLAN3.P08.9: стадия `agents.trigger` будет
`->for('message.send')->in(Phase::AfterCommit)->after('core.dispatch-events')` — P06 её не создаёт.

---

## §P06.5-aftercommit — side effects пакетов

| Было | Стало | Пакет |
|:--|:--|:--|
| core `core.broadcast-message` (P06.3, из `BroadcastMessage`) | `broadcasting.publish-message-created` `PublishMessageCreated` (AfterCommit, External, `before('core.notify-offline')`, `->for('message.send')`) | broadcasting |
| `BroadcastDomainEvents` (Event::subscribe, 8 обработчиков) | 8 стадий `broadcasting.publish-<event>` (AfterCommit, External), по одной на операцию: `message.edit`→`message.updated`, `message.delete`→`message.deleted`, `reaction.add/remove`, `node.act`→`extension.updated`, `member.add`, `member.remove`, `read.mark`→`messages.read`; payload/driver/`EventEnvelope::wrap` — дословно из соответствующего `handle*`, источник данных — факты (`TransitionOutcome`, `SentMessage`, `NodeActionOutcome`) вместо события; `Event::subscribe(BroadcastDomainEvents::class)` и класс удаляются | broadcasting |
| core `NotifyOfflineMembers` пайп | `core.notify-offline` (AfterCommit, External; push-контракт core, D20) — остаётся в core (P06.3 уже перенёс) | core |
| forum `Event::listen(MessageSent, MarkTopicNeedsRerank)` | `forum.mark-rerank` (`->for('message.send')->in(Phase::AfterCommit)->onlyFor(channelType: 'forum_topic')`) | forum |
| forum `ProjectSearchDocument::onSent/onEdited/onDeleted` | `forum.project-search` для `message.send`, `message.edit`, `message.delete` (AfterCommit; тот же код; `onlyFor(channelType: 'forum_topic')`, если слушатель сейчас фильтрует forum-каналы — **сверить тело**, иначе без условия) | forum |
| webhooks: `WebhookFanout` (OutboxConsumer) регистрирует `$connection->afterCommit(Bus::dispatch…)` | без изменений логики; `afterCommit` через `SpaceTransactions::afterCommit()` (D-P06-10); после P06.2 он savepoint-корректен | webhooks |
| `PruneCommand::pruneOutbox` — только `status = 'dispatched'` (F-P02-01) | `whereIn('status', ['settled', 'fanned', 'dispatched'])` + прежний фильтр по времени; строка теста «prunes settled and fanned outbox rows past retention» | core |

Доменные события (`#[Api]`, `ShouldDispatchAfterCommit` P04.6) **остаются** — их отправляет `core.dispatch-events` для приложений; первые
пакеты больше не слушают события chatom (гейт `tests/Arch/NoFirstPartyListenersTest.php`: в `packages/*/src` нет `Event::listen`/`Event::subscribe`/
`$events->listen` на классы `Chatom\*\Events\*`; фикстура-нарушитель → 1 строка).

Скелет стадии broadcasting (образец для 9 стадий):
```php
namespace Chatom\Broadcasting\Internal\Pipeline;

final readonly class PublishMessageCreated implements Stage
{
    public function __construct(private ChatManager $manager, private SpaceDefinitions $spaces) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->silent) {
            return;
        }

        $message = $context->get(SentMessage::class)->message;
        $space = $this->spaces->get($context->space());
        // body of BroadcastMessage::broadcast() verbatim, without DB::connection()->afterCommit(...)
        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toChannel(/* … same event, payload, envelope … */);
    }
}
```
Регистрация — `BroadcastingServiceProvider::register()`: `foreach (self::STAGES as $stage) LegacyRegistration::stage($this->app, $stage);`
(`STAGES` — константа-метод `stages(): list<StageDefinition>` провайдера; её же читает docs-генератор PLAN3.P13).

---

## §P06.6-matrix — негативная матрица (`tests/Feature/Operations/PipelineSafetyMatrixTest.php`, RefreshDatabase, sqlite + PostgreSQL job)

| # | Сценарий | Как | Ожидание |
|:--|:--|:--|:--|
| M1 | удалить core-стадию | `UnsafePipelineOverrides` не умеет удалять; вклад `StageDefinition::make('core.persist-message')…` | boot → `InvalidPipelineException`, проблема `core.persist-message: the "core." prefix is reserved…` |
| M2 | переставить core-стадию | вклад `x.early` `->in(Phase::Validate)->before('core.validate-content')->after('core.rate-limit')` | `ordering cycle` + `cannot run after [core.rate-limit]` |
| M3 | External в tx | `->in(Phase::Record)->effects(Effects::External)` | `effects [external] are not allowed in phase [record]` |
| M4 | плагин бросает в Validate | стадия `test.refuse` (Validate) + send с client key | исключение; 0 строк messages; 0 строк receipts (до tx) ; outbox 0 |
| M5 | плагин бросает в Project | `test.refuse` (Project) + send без ключа / с ключом | 0 messages, 0 outbox; с ключом — receipt `rolled_back`; `Bus::fake()` — `DeliverWebhook` не отправлен; broadcast-фейк пуст |
| M6 | плагин бросает в Record после outbox (webhooks установлен) | `test.refuse` `->in(Phase::Record)->after('core.record-outbox')`, send с ключом | receipt `rolled_back`; outbox 0; deliveries 0; `DeliverWebhook` **не** отправлен (F-P06-01) |
| M7 | after-commit падает | `test.explode` AfterCommit | send вернул результат; сообщение и outbox есть; `SIG-AFTER-COMMIT-FAIL` = 1; следующая AfterCommit-стадия исполнена; исключение зарепорчено (`Exceptions::fake()`) |
| M8 | повтор с тем же client key | 2 × send с `clientMessageId` | 1 сообщение; broadcast-фейк — 1 событие; push-фейк — 1; outbox 1; второй результат `replayed` |
| M9 | стадия меняет target | Validate-стадия `replaceCommand($input->with(space: 'other'))` | `PipelineViolationException` «changed the target space» |
| M10 | стадия оставляет транзакцию | Project-стадия `DB::connection($c)->beginTransaction()` без commit | `PipelineViolationException` «left the transaction level»; после — `transactionLevel()` = уровень до send (1 под RefreshDatabase) |
| M11 | сетевой вызов внутри tx | фейк-драйвер broadcast бросает, если `transactionLevel() > $baseline` (`$baseline` = уровень в начале теста) | send зелёный (публикация идёт после commit) |
| M12 | авторизация под локом видит исключение участника | PostgreSQL: процесс A — send, стадия `test.pause` (Lock, после `core.lock-channel`) ждёт барьер; процесс B — `members()->remove(...)` (ждёт лок канала); отпустить A → B коммитит после A **или** A видит удаление (зависит от того, кто взял лок): кейс строится так, что B берёт лок первым (B стартует раньше, A блокируется на `lockChannelForSend`) → A: `core.reauthorize-sender` бросает `NotAMemberException`, 0 сообщений | по образцу существующих `tests/Feature/Evidence/*` (форк/два соединения) — **VERIFY-AT-EXEC** §3.9 |
| M13 | агент как отправитель | §P06.4-agent | origin `agent`, та же авторизация |
| M14 | каждая из 20 операций: throw в Project → rollback | датапровайдер по операциям с Project/Persist: `test.refuse` в Project (или `UnsafePipelineOverrides` на Persist-стадию, бросающую после вызова оригинала) | 0 изменений доменных таблиц, outbox 0, `PendingEvents` не отправлены (`Event::fake()` пуст) |

## §P06.6-docs — `docs/advanced/pipelines.md` (новый) — оглавление (нормативно)

1. Model: phases table (Phase | inside transaction | may throw → effect | allowed effects) — из `Phase::allows()`/`transactional()`.
2. Operations: список 20 id (генерируемый блок `<!-- chatom:pipelines -->` — вывод `chatom:pipelines` на core-only приложении; `scripts/generate-pipelines-doc.php --check` в `composer check`).
3. Adding a stage: `StageDefinition` (пример voice probe), anchors, default placement, terminal `core.rate-limit`, `onlyFor`, `requires`, `effects`.
4. OperationContext: facts, `replaceCommand`, `markUnchanged`, write-once.
5. Failure semantics: таблица M4–M8; after-commit — at-most-once best effort; надёжная доставка — outbox.
6. Space-scoped stages (`Space::stage`), migration from `pipes()`/`pipeline()`/`extra_pipes` (раздел upgrade — ссылки на удалённые API).
7. Testing: `UnsafePipelineOverrides` (tests of chatom only), `chatom:pipelines`.
Прочие docs: `docs/guide/channels-and-messages.md` (упоминания `pipeline.send_message`, `MessageSending`), `docs/reference/config-schema.md`
(генерируется), `docs/architecture/*` (раздел operations), `examples/laravel-comments/README`. `php scripts/docs-claim-gate.php` → OK.


## DA-01: два строго типизированных порта

Нормативные SPI declarations: `artifacts/P04-design/code/packages/core/src/Spaces/Contracts/{SpaceTransactions,SpaceDefinitions}.php`.
Публичный `afterCommit(SpaceId, Closure)` сохраняет space semantics; внутренний
`OperationTransactions::afterCommitOnConnection(string, Closure)` принимает уже разрешённый connection name.
ConnectionSpaceTransactions::afterCommit делегирует после `SpaceDefinitions::get($space)->connectionName()`;
OperationRunner вызывает afterCommitOnConnection. Все companions/outbox callers остаются на публичном afterCommit.
FakeDb worked example согласован, но acceptance дополнен загрузкой реального dual-port adapter с Laravel connection
и DatabaseTransactionsManager (outer commit, nested rollback, два соединения, space id отличается от connection name).

Remediation code/probe bundle: `artifacts/design-remediation-2026-09-27-round2/authored-code-sha256.json`, SHA-256 `cfd57bb6d71595ac9ff9c399c7472902990d13b6f9c29cda76574e97700c1d36`. Проверить hashes перед использованием; digest связывает code/ и worked examples с finished design fingerprint.
