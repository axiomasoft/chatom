# P07 — examples (скелеты, before/after, worked examples)

Имена — после P03–P06 (`Space`, `SpaceRegistry`, `chatom.spaces`, `chatom-forum`, `LegacyRegistration`, `RuntimeDefinitions`, `CompileContext`).
Готовый код новых файлов — `code/packages/**` (копируется 1:1); здесь — связки с существующим кодом, тесты и правила замен.
`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P07-design`.

## §P07.1-integration — компиляция схемы в definitions

**Файлы ядра из `code/`** (P07.1): `Schema/{Contracts/*,Data/SchemaSpace,Enums/IdStrategy,SpaceSchema,Exceptions/*}`,
`Schema/Internal/{Contracts/SchemaWriter,Data/{CompiledSchema,PlannedStep,SchemaObject,ExpectedSchema},Services/{SchemaNames,ConnectionIdentity,
StorageCollisionDetector,SchemaCompiler,SchemaSpaces,LiveSchemaWriter,RecordingSchemaWriter,TypeMap,ColumnShape,ObjectDefinition}}`.

`CompileContext` (P05) — два новых promoted-поля, заполняются loader-ом из `config('database.connections')` (compile stage читает config — разрешено):

```php
// before (P05)
public function __construct(public string $environment, public string $defaultConnection, public array $connections,
    public ?string $userModelFallback, public bool $allowUnsafe, public array $providedFeatures = []) {}
// after (P07.1)
/**
 * @param  array<string, string>  $connectionIdentities  name => ConnectionIdentity::of()
 * @param  array<string, string>  $connectionPrefixes  name => connection `prefix` ('' when unset)
 */
public function __construct(public string $environment, public string $defaultConnection, public array $connections,
    public ?string $userModelFallback, public bool $allowUnsafe, public array $providedFeatures = [],
    public array $connectionIdentities = [], public array $connectionPrefixes = []) {}
```
```php
// DefinitionsLoader (P05) — where CompileContext is built
$configs = (array) $config->get('database.connections', []);
$identities = $prefixes = [];
foreach ($configs as $name => $connection) {
    $identities[$name] = ConnectionIdentity::of((string) $name, (array) $connection);
    $prefixes[$name] = (string) ($connection['prefix'] ?? '');
}
// …new CompileContext(…, connectionIdentities: $identities, connectionPrefixes: $prefixes)
```
Fingerprint кэша definitions (P05) уже включает `CompileContext::toArray()` → смена соединения инвалидирует кэш.

`ConfigurationCompiler::build()` (после spaces и pipelines):

```php
[$schemaSpaces, $problems] = SchemaSpaces::from($spaces->all(), $context->connectionPrefixes);
if ($problems !== []) {
    throw InvalidSchemaException::fromProblems($problems);
}
$components = array_map(fn (string $class): SchemaComponent => $this->container->make($class), $this->registration->schemaComponents());
$schema = (new SchemaCompiler)->compile($components, $schemaSpaces, $context->connectionIdentities);
// RuntimeDefinitions gets a promoted `public CompiledSchema $schema` (codec round-trip: VERIFY — DefinitionsCodec test decode(encode()) == original)
```

`assertStorageIsolation()` (0.5 `ConfigurationCompiler:296`): **оставить** две проверки alias («aliases unknown space», «does not share its storage identity»);
удалить ветку `owners[$fingerprint]` → её заменяет `StorageCollisionDetector` по всем таблицам всех компонентов (строка ошибки меняется — тесты ищут
`is claimed by`).

`LegacyRegistration` (P02.5): `public function schemaComponent(string $class): void` (накопление class-string, дубль — игнор) и
`public function schemaComponents(): array` (в порядке регистрации). В `ChatomServiceProvider::register()`: регистрация core-компонентов — P07.3.

`Space` (P05): `public function tableOverrides(): array` — frozen-карта `tables([...])` (для default space — `StorageSettings->tables` overrides; §P07.3-keys).

`ErrorCode` (P04.3): `case InvalidSchema = 'invalid_schema'` (Invalid), `case SchemaConflict = 'schema_conflict'` (Conflict),
`case SpaceDefinitionDrift = 'space_definition_drift'` (Conflict); `RepairRefused` уже есть.

## §P07.1-tests — unit без контейнера (G-07)

Одна `it()` на секцию worked example; ожидаемые строки — из `facts/schema-worked-example.out` (скопировать литералы). Образец:

```php
<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;

it('orders components by dependency then id and plans migrations by name', function (): void {
    $compiled = (new SchemaCompiler)->compile(
        [new FixtureComponent('poll', ['poll_votes'], ['2026_10_01_000301_create_poll_votes' => FixtureStep::class], ['core']), new CoreSchemaComponent],
        [new SchemaSpace('default', true, 'app', '', IdStrategy::Uuid7, 'chatom')],
        ['app' => 'sqlite::memory:@app'],
    );

    expect(array_keys($compiled->components))->toBe(['core', 'poll'])
        ->and($compiled->plan('default')[0]->migration)->toBe('2026_10_01_000001_chatom_default_core_create_space_state');
});

it('reports every problem at once', function (): void {
    expect(fn () => (new SchemaCompiler)->compile([/* the §5 set of the worked example */], [/* its spaces */], [/* identities */]))
        ->toThrow(InvalidSchemaException::class, 'invalid chatom schema');   // then assert problems() === the 38 lines of .out §5
});
```
Файлы: `tests/Unit/Schema/SchemaNamesTest.php` (§1), `ConnectionIdentityTest.php` (§2), `SchemaCompilerTest.php` (§3–§6), `StorageCollisionDetectorTest.php` (§7),
`SchemaStatusTest.php` (§8), `SchemaComparatorTest.php` (§9). Фикстуры — `tests/Fixtures/Schema/{FixtureComponent,FixtureStep}.php` (FixtureComponent = анонимный
класс `component()` из worked example, вынесенный в файл; FixtureStep — `up()` создаёт `fixture` таблицу через `SpaceSchema`).

`tests/Integration/Schema/SpaceSchemaRulesTest.php` (Testbench, SQLite; `SpaceSchema` над `LiveSchemaWriter`):

| Кейс | Шаг-фикстура | Ожидание |
|:--|:--|:--|
| fluent index | `$t->string('a')->index()` | `LogicException` «uses fluent ->index()» |
| безымянный индекс | `$t->index(['a'])` | `LogicException` «must be declared through SpaceSchema::index()» |
| FK без покрытия | `$s->foreign($t, 'channel_id', 'channels', 'x_fk')` без индекса по `channel_id` | `LogicException` «lead no index» |
| чужая таблица | `create('messages')` из компонента `fixture` | `LogicException` «does not own table» |
| FK вне dependsOn | `foreign(..., 'poll_votes', ...)` из core | `LogicException` «cannot use table» |
| литерал CHECK | `checkIn($t, 'state', ['A B'])` | `LogicException` «CHECK literal» |
| длинное имя | prefix из 55 символов | имя индекса 63 байта, суффикс — 8 hex |

## §P07.2-provider — биндинги ядра схемы (`ChatomServiceProvider::register()`)

```php
$this->app->bind(CompiledSchema::class, static fn (Application $app): CompiledSchema => $app->make(RuntimeDefinitions::class)->schema);
$this->app->bind(SchemaStepRunner::class, static fn (Application $app): SchemaStepRunner => new SchemaStepRunner($app->make(CompiledSchema::class), $app->make('db')));
$this->app->bind(SchemaPaths::class, static fn (Application $app): SchemaPaths => new SchemaPaths(
    $app->make(MigrationSettings::class)->path ?? $app->databasePath('migrations/chatom'),
));
$this->app->bind(MigrationJournal::class, static fn (Application $app): MigrationJournal => new MigrationJournal(
    $app->make('migrator'), $app->make('migration.repository'), $app->databasePath('migrations'),
));
// P07.5 adds: SchemaInspector, SchemaComparator (no deps), SchemaDoctor (autowired).
```
`boot()`:
```php
$this->loadMigrationsFrom(__DIR__.'/../database/migrations');                 // default-space files of core (P07.3 generates them)
$spaceMigrations = $this->app->make(SchemaPaths::class)->spaceMigrations;
if (is_dir($spaceMigrations)) {
    $this->loadMigrationsFrom($spaceMigrations);                              // files written by chatom:schema:sync
}
// commands: SchemaSyncCommand, SchemaStatusCommand (P07.5: Doctor, Repair, Uninstall)
// delete: $this->publishes([__DIR__.'/../database/migrations' => …], 'chatom-migrations') — and the same in every companion provider
```
Регистрация биндингов — `bind`, не singleton (D-P05-12: definitions уже singleton).

## §P07.2-install — `chatom:install`

```php
// before
$this->publishTag(tag: 'chatom-config', force: $force);
$this->publishTag(tag: 'chatom-migrations', force: $force);
$strategy = $this->askIdStrategy();
$this->persistIdStrategy(strategy: $strategy);
if ($this->confirm('Run migrations now?', default: true)) { $this->call('migrate'); }
// after
$this->publishTag(tag: 'chatom-config', force: $force);
$strategy = $this->askIdStrategy();
$this->persistIdStrategy(strategy: $strategy);
$this->call('chatom:schema:sync');                // files of non-default spaces (forum-space and application spaces)
if ($this->confirm('Run migrations now?', default: true)) { $this->call('migrate'); }
```
`printNextSteps()`: строка «After adding a space or a chatom package: `php artisan chatom:schema:sync && php artisan migrate`».

## §P07.2-generator — `scripts/generate-schema-migrations.php`

Код — `scripts/generate-schema-migrations.php` этого каталога (копия в `scripts/`). Ожидаемый вывод:
P07.2 (компонентов нет): `core: 0 files (ok)` … `total: 0 files`, exit 0.
В общей B07-C генератор даёт `core: 10 files (ok)`, `attachments: 1`, `webhooks: 2`, `poll: 2`, `total: 15 files`; все эти строки проверяются до закрытия P07.3/P07.4.
CI: добавить `php scripts/generate-schema-migrations.php --check` в `composer check` (рядом с `generate-api-manifest.php --check`).

## §P07.2-testcase — миграции spaces в тестах

```php
// tests/TestCase.php
protected function defineDatabaseMigrations(): void
{
    $dir = sys_get_temp_dir().'/chatom-schema-'.getmypid();
    (new Filesystem)->deleteDirectory($dir);
    $this->app->instance(SchemaPaths::class, new SchemaPaths($dir));
    Artisan::call('chatom:schema:sync');
    $this->loadMigrationsFrom($dir);
}
```
Тесты, создающие свои spaces в рантайме (`SpaceConnectionIsolationTest` и т.п.), создают таблицы runner-ом:
`foreach (app(CompiledSchema::class)->plan('alpha') as $s) app(SchemaStepRunner::class)->up($s->space, $s->component, $s->step);` — вместо
`(new SpaceTablesBuilder)->createAll($space)` (CompiledSchema строится из реестра теста: helper `tests/Support/Schema/CompilesTestSpaces.php`,
вызывающий `SchemaSpaces::from()` + `SchemaCompiler` над зарегистрированными компонентами).

## §P07.2-tests — исполнитель

`tests/Integration/Schema/StepMigrationTest.php` — сценарии = `facts/harness.out` §7 (space `sales`, ulid, prefix `sales`):

| it | Действие | Ожидание (из harness.out) |
|:--|:--|:--|
| writes thin files | `SchemaMigrationFiles::sync(..., 'sales')` | `{"written":14}`; содержимое файла `…000002_chatom_sales_core_create_channels.php` = блок sample file |
| check after write | sync dry-run | `{"present":14}` |
| migrates in name order | `migrate --path=<dir> --realpath` | 14 строк журнала; первая `2026_10_01_000001_chatom_sales_core_create_space_state`, последняя `…000302_chatom_sales_poll_create_poll_votes` |
| idempotent | повторный migrate | `Nothing to migrate` |
| lost journal row | удалить строку `…000005…reactions`, migrate | `SchemaStateException`, `errorCode() === 'schema_conflict'` |
| rollback | `migrate:rollback --path` | таблиц `sales_*` нет |

`SchemaSyncCommandTest`: `chatom:schema:sync --check` exit 1 и строка `would-write`, после `chatom:schema:sync` — exit 0; изменённый файл → `conflict`, exit 1,
файл не перезаписан. `SchemaStatusCommandTest`: `--json` строки состояний (как `schema-worked-example.out` §8 + `missing-object`: применён, но таблица удалена
вручную; `unexpected-object`: pending, но таблица создана вручную), exit 1 при любом состоянии кроме applied/pending.

## §P07.3-keys — id strategy enum

```php
// Support/Models/Concerns/HasChatomKey.php — before: string keys 'uuid7'|'ulid'|'bigint' from IdStrategySettings->default
protected function newChatomKey(): string
{
    return match ($this->chatomIdStrategy()) {
        IdStrategy::Ulid => (string) Str::ulid(),
        default => (string) Str::uuid7(),
    };
}
protected function usesGeneratedStringKey(): bool
{
    return $this->chatomIdStrategy() !== IdStrategy::Bigint;
}
/** Default models: the default space's strategy; HasChatomSpace overrides with its space. */
protected function chatomIdStrategy(): IdStrategy
{
    return static::chatomSettings(IdStrategySettings::class)->default;   // IdStrategySettings->default is now IdStrategy
}
/** Id of the space whose tables hold this row: the model's declared space, else 'default' (D-P07-02). */
public function chatomSpaceId(): string
{
    return method_exists($this, 'chatomSpaceName') && $this->chatomSpaceName() !== '' ? $this->chatomSpaceName() : 'default';
}
```
`IdsSection` (P05): `strategies` удалить; `default` ← `oneOf('default', 'uuid7', ['uuid7','ulid','bigint'])` → `IdStrategy::from(...)`.
`StorageSection`: `table_names` default `[]` (только overrides; ключи проверяются компилятором схемы — «names no logical table»); `Space::table()` —
`SchemaSpace::table()`-логика (map → `{prefix}_{logical}`), prefix default space `chatom`.

## §P07.3-space — дискриминатор

```php
// before (26 sites, e.g. Channels/Policies/ChannelPolicy.php)
$space = $channel->getAttribute('space');
// after
$space = $channel->chatomSpaceId();
```
```php
// before (ExtensionChildWriter::reconcile, ExtensionActionService:440, MessageExtensionResolver:212)
->where('message_id', $messageId)->where('space', $space)
// after — node-state tables are per space; the space picks the table (§P07.4-poll)
->where('message_id', $messageId)
```
Записи `'space' => …` (55): удалить, если целевая таблица — channels, messages, members, reactions, pins, mentions, receipts, attachments, poll_*, forum_*;
**оставить**, если outbox, webhook_endpoints, `EventEnvelope`/wire, audit `target`, config/DTO/массив настроек. `HasChatomSpace`: удалить
`initializeHasChatomSpace()` и `SPACE_DISCRIMINATOR_ENTITIES`; `chatomSpaceName()` остаётся (источник `chatomSpaceId()`).

## §P07.3-actors — пары колонок

| kind | before | after |
|:--|:--|:--|
| array-key (запись) | `'user_id' => $actor->id` | `'user_type' => $actor->type, 'user_id' => $actor->id` (`$actor` — `ActorRef`) |
| query | `->where('user_id', $userId)` | `->where('user_type', $actor->type)->where('user_id', $actor->id)` |
| query (unique/upsert) | `upsert([...], ['message_id', 'user_id', 'emoji'])` | `upsert([...], ['message_id', 'user_type', 'user_id', 'emoji'])` |
| property (чтение) | `ActorRefs::fromStoredId($row->user_id)` / `$row->user_id` | `ActorRef::of($row->user_type, $row->user_id)` |
| receipts/attachments/audit | `'actor_namespace' => $ns, 'actor_id' => $id` | `'actor_type' => $ref->type, 'actor_id' => $ref->id` |
| модели `$casts`/`$fillable` | `'user_id'` | + `'user_type'` |

Сигнатуры с `string\|int $userId` в repositories (P04 оставил interim) → `ActorRef $actor` там, где вызывающий уже держит `ActorRef` (P04.2 API);
иначе — оба параметра. Строка без типа актора при записи — ошибка программиста (нет default type).

## §P07.3-receipts — имя unique

```php
// ConnectionIdempotencyReceiptStore
private const KEY_COLUMNS = ['actor_type', 'actor_id', 'operation', 'target_key', 'client_key'];

private function isReceiptKey(SchemaSpace $space, UniqueConstraintViolationException $exception): bool
{
    [$index, $columns] = $this->uniqueIdentity($exception);

    return $index === SchemaNames::identifier($space->databaseTable('receipts'), 'receipt_key')
        || ($index === null && $columns === self::KEY_COLUMNS);   // SQLite reports columns, not names
}
```
`SchemaSpace` — `app(CompiledSchema::class)->space($space->getId())` (alias → owner: `SpaceRegistry::owner($space)`, P05).

## §P07.3-audit — recorder

```php
$this->app->when(DatabaseAuditRecorder::class)->needs(ConnectionInterface::class)
    ->give(static fn (Application $app) => $app->make('db')->connection($app->make(CompiledSchema::class)->space('default')->connection));
$this->app->when(DatabaseAuditRecorder::class)->needs('$table')
    ->give(static fn (Application $app): string => $app->make(CompiledSchema::class)->space('default')->table('audit_records'));
// insert: 'actor_type' => $record->actor->type, 'actor_id' => $record->actor->id (AuditRecord carries ActorRef — P04.2)
```

## §P07.3-golden-ddl — неизменность выпущенных шагов

```php
// tests/Integration/Schema/BaselineDdlTest.php
it('produces the frozen baseline DDL', function (string $driver): void {
    $sql = SchemaDdl::pretend($driver);            // tests/Support/Schema/SchemaDdl.php: harness §8 (pretend on a server-less connection,
                                                   // spaces default uuid7 'chatom', forum uuid7 'chatom_forum', crm bigint 'crm_chat', backfill skipped)
    $golden = base_path("tests/Golden/schema/ddl-{$driver}.sql");
    if (getenv('CHATOM_GOLDEN_UPDATE') === '1') { file_put_contents($golden, $sql); }
    expect($sql)->toBe(file_get_contents($golden));
})->with(['sqlite', 'pgsql', 'mysql']);
```
Эталон P07.3 — строки `facts/ddl-{pgsql,mysql}.sql`, относящиеся к core/audit (P07.4 перегенерирует полный набор = файлы `facts/` целиком).
Изменение golden после релиза запрещено (новый шаг вместо правки) — комментарий в тесте.

## §P07.4-forum

```php
// ForumServiceProvider::register()
$this->app->bind(ForumSchemaComponent::class, static fn (Application $app) => new ForumSchemaComponent(
    $app->make(ForumSettings::class)->space,          // actual settings class/property: VERIFY research/P07-design.md §3.9
));
LegacyRegistration::for($this->app)->schemaComponent(ForumSchemaComponent::class);

// ForumSpaceProvider::space(): before ->tables(['channels' => "{$name}_channels", …]) ; after:
$forum = $space->id($name)->channelType(...)->idStrategy(...)->tablePrefix("chatom_{$name}")->models([...])->features([...]);

// every forum model (15): before `public const TABLE = 'chatom_forum_topics'; getTable(): self::TABLE`
use UsesForumSpace;                                     // existing trait: connection + id strategy of the forum space
protected string $forumTable = 'topics';               // logical name
public function getTable(): string
{
    return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;   // null only outside a booted app
}
```
Сайты `::TABLE` вне удаляемых Schema-классов (19, `facts/table-constant-sites.tsv`): `ForumCompanionContext` (3), `ForumSearchReadRepository` (10),
`ForumRankingReadRepository` (2), `ForumTopicReadRepository` (1), модели (3) → `(new ForumTopic)->getTable()`.

## §P07.4-poll

```php
// PollExtension / PollVote: no TABLE constant; the table follows the space of the operation
public static function forSpace(SchemaSpace $space): static
{
    $model = new static;
    $model->setConnection($space->connection);
    $model->setTable($space->table(static::LOGICAL));   // 'poll_extensions' | 'poll_votes'

    return $model;
}
// PollHandler (before: $votesTable = PollVote::TABLE; $instancesTable = PollExtension::TABLE)
$space = app(CompiledSchema::class)->space($context->space->value);   // owner space of the operation
$votes = PollVote::forSpace($space); $instances = PollExtension::forSpace($space);
$rows = $votes->newQuery()->getQuery()->join($instances->getTable(), …)
```
Ограничение (docs, P07.4): модели poll не сериализуются в jobs (таблица задаётся на экземпляре) — `tests/Arch` правило: классы `Chatom\Poll\**\Models\*`
не встречаются в конструкторах `ShouldQueue`.
`ExtensionChildWriter`: модель узла — `$definition->model::forSpace($schemaSpace)` вместо `new $modelClass`.

## §P07.4-dump — baseline = дамп

`tests/Integration/Schema/BaselineDumpTest.php`: spaces как в харнессе §1 (default/crm/forum/eu), runner-миграция, дамп (функция `p07Dump` харнесса →
`tests/Support/Schema/SchemaDump.php`), сравнение с `tests/Golden/schema/baseline-sqlite.txt` (= `facts/baseline-sqlite.txt`, скопированный в P07.4).

## §P07.6-matrix — two-space матрица

| # | Конфигурация | Проверка |
|:--|:--|:--|
| M1 | shared DB, spaces `a` (prefix `a`) и `b` (prefix `b`) | миграция обоих; doctor: только ожидаемые unverified DA-03 в обоих spaces; сообщение в `a` не видно в `b` |
| M2 | разные connections, одинаковый prefix | коллизии нет; таблицы на своих соединениях |
| M3 | одинаковые/разные модели: prefixed space с per-space моделями + alias default space с default-моделями | канал с `title` создаётся в prefixed space (F-P07-01); строка alias лежит в таблицах владельца, `chatomSpaceId()` = владелец |
| M4 | uuid7 vs bigint | типы ключей по `TypeMap`; FK работают; `chatomSpaceId()` верен |
| M5 | разные features (reactions off в `b`) | схема `b` = схема `a` (D-P07-03) |
| M6 | плагин добавлен позже | core-only → migrate → регистрация poll → sync → migrate → дамп = fresh |
| M7 | queue job сохраняет space | job с моделью prefixed space → после десериализации `chatomSpaceId()` и таблица верны |
| M8 | падение миграции space B | фикстурный шаг B бросает → таблицы и журнал A целы; повтор после исправления |

## §P07.6-dump — нормализованный дамп (fresh≡upgraded)

`SchemaDump::normalize(Connection)`: таблицы (без `migrations`) → колонки `name:type_name:nullable:default(нормализованный: снять `::тип`, кавычки, скобки)`
→ индексы `name(columns)[unique]` (PK — `(primary)`, имя PG `_pkey` скрыто) → FK `(cols)->table(cols) on_delete` → объекты (CHECK/trigger/function по имени);
сортировка по имени на каждом уровне; результат — строка. Fresh vs upgraded: `expect($upgraded)->toBe($fresh)` на SQLite, PG job, MySQL job.

## §P07.6-json — allowlist JSON-колонок

| Таблица.колонка | Причина (не order/filter/unique/authorization/retention) |
|:--|:--|
| channels.settings, channels.extra_data, messages.extra_data | непрозрачные данные приложения |
| messages.content, messages.reaction_summary | документ/проекция для чтения целиком |
| attachments.meta, poll_extensions.data | метаданные/состояние узла, читаются целиком |
| outbox.payload, webhook_deliveries.payload | тело события |
| webhook_endpoints.events, data_allowlist, scope_allowlist | фильтруются в PHP после загрузки endpoints space (не SQL) |
| space_state.table_map | диагностика drift |
| audit_records.target | тело записи аудита |
| forum categories.config, topics.seo_meta | настройки/SEO, читаются целиком |

Тест: множество JSON-колонок baseline (`RecordingSchemaWriter`, type `json`) == таблица; негативная фикстура — шаг с `json('status')` → тест падает.

## §P07.6-queries — запрос → индекс-владелец (G-03, `docs/reference/data-model.md`)

| Запрос | Таблица | Индекс |
|:--|:--|:--|
| история канала по позиции (`QRY-HISTORY-FIRST`) | messages | `channel_position_unique` |
| история по времени | messages | `channel_created_at_idx` |
| идемпотентность send | messages | `channel_sender_client_unique` |
| каналы пользователя (`QRY-CHANNEL-LIST`) | members | `user_left_at_idx` |
| состав канала (`QRY-MEMBERSHIP`) | members | `roster_idx`, `channel_user_unique` |
| реакции сообщения (`QRY-REACTION`) | reactions | `message_user_emoji_unique` |
| пины канала (`QRY-PIN`) | pins | `channel_message_unique` |
| упоминания пользователя | mentions | `user_idx` |
| outbox к отправке (`QRY-OUTBOX-DUE`) | outbox | `status_available_at_idx` |
| доставки к повтору / lease | webhook_deliveries | `status_next_retry_idx`, `status_lease_idx` |
| staging GC вложений | attachments | `state_created_at_idx` |
| лента форума hot/top | topics | `hot_key_idx`, `top_key_idx` |
| поиск форума | search_document | `recent_idx`, `search_vector_idx` (PG) |

## DA-02: общая граница baseline

DA-02: P07.3 + P07.4 — обязательная группа B07-C с общей атомарной приёмкой. До первого закрытия обоих items
выполнить объединение Scope/Files и Validation .3/.4. Разделение ниже обозначает владельцев файлов, а не допустимый промежуточный продукт.
P07.4 implementation начинается от принятого P07.2 совместно с P07.3, без ожидания GREEN P07.3; оба состояния остаются незакрытыми
до общего зелёного diff и full review. Закрытие .3, затем .4 допускается только с одной общей evidence-ссылкой; принимать сломанный suite запрещено.

Fresh order проверяется по объединению реальных Laravel migrator paths: core/audit 2026_10_01_000001–000010;
attachments 000101; webhooks 000201/202; poll 000301/302; forum sync 000401–000415.
Все старые 2024/2026-06 migrations удалены до свежего migrate; legacy-schema-refs.tsv — карта удаления, не allowlist.
FreshMigrationOrderTest сверяет порядок и выполняет migrate на собственных PG/MySQL `_test` БД.

## DA-03: границы доказательства doctor/repair (нормативно)

RecordingSchemaWriter сохраняет все атрибуты Blueprint колонок и `{kind, definition}` объектов.
ColumnShape сравнивает полный physical type: varchar/char length, numeric precision/scale, temporal precision/timezone,
MySQL unsigned и effective collation (PG schema-qualified identity / MySQL collation name); auto_increment сравнивается отдельно. Неизвестный тип/модификатор, generated column или отсутствующая
полная metadata даёт `column-definition-unverified`, а не совпадение. Defaults/comments исключены явно (проверяет fresh≡upgraded).
SchemaInspector получает полный `type` Laravel introspection, PG pg_get_expr/pg_get_triggerdef/pg_get_functiondef,
MySQL check_clause + enforced и action_statement. Только CHECK с одним lowercase identifier, оператором сравнения и integer
имеет доказанную нормализацию (внешние скобки/кавычки identifier); другая SQL-форма, IN/ANY/casts, trigger/function
возвращает `object-definition-unverified`, даже при одинаковом имени/тексте. Это намеренное сужение auto-repair;
неподдерживаемая эквивалентность не предполагается. CHECK NOT ENFORCED/NOT VALID тоже не совпадает.
SQLite не доказывает varchar/decimal limits: такие колонки дают unverified. Пробелы/скобки внутри произвольного SQL не стираются.

Каждый finding, включая unverified, блокирует repairStep и acceptDefinition (`repair_refused`); journal не меняется.
На полностью доказуемой fixture doctor = 0, repair пишет ровно один migration row. На полном V1 baseline возможны
unverified findings (IN checks, cycle guard, SQLite lengths); doctor сообщает их и exit 1. Это не повод переписать DDL
или пометить их как совпадающие: оператору доступна диагностика/ручная проверка, автоматическое принятие запрещено.
Контракт DoctorCleanTest теперь означает: 0 на доказуемой fixture; на V1 — точный ожидаемый список unverified без других
расхождений. DoctorCapabilitiesTest отдельно фиксирует эти границы; fresh≡upgraded остаётся обязательным независимым DDL-тестом.
Текущий harness.out перегенерирован на SQLite с unverified/refusal; прежний вывод сохранён как artifacts/design-remediation-2026-09-27/harness-before-da03.out и больше не является эталоном.

PG/MySQL acceptance: RepairProofTest содержит positive exact schema; varchar(64)→varchar(1), decimal scale, timestamp precision, collation,
same-name CHECK(true), same-name CHECK(score >= -1), missing metadata, unsupported identical definition; дополнительно
MySQL unsigned и NOT ENFORCED, PG NOT VALID. Каждый negative — repair_refused и неизменный migrations journal.
Дизайн-проба: `php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/design-remediation-2026-09-27/schema-proof.php pgsql` (или mysql)
в тестовом PHP-образе P01, на собственных БД по README evidence. Не заменяет full product suite.

Remediation code/probe bundle: `artifacts/design-remediation-2026-09-27-round2/authored-code-sha256.json`, SHA-256 `cfd57bb6d71595ac9ff9c399c7472902990d13b6f9c29cda76574e97700c1d36`. Проверить hashes перед использованием; digest связывает code/ и worked examples с finished design fingerprint.

## DA03 round2 — FK actions и граница constraint proof

Recorder сохраняет полные FK `definition` attrs и обе actions (неявная action = NO ACTION только в expected Blueprint,
никогда не подставлять default вместо отсутствующей actual metadata). Inspector читает обе actions через Laravel,
дополняет catalog metadata: schema target, MATCH, deferrability/deferred, validation/enforcement, inheritance и
PG delete-column subset. Comparator: mismatch → foreign-key-shape; missing/unsupported → foreign-key-definition-unverified;
оба пути → repair_refused до записи MigrationJournal. MySQL InnoDB RESTRICT ≡ NO ACTION (немедленные constraints);
для PostgreSQL эквивалентность не заявляется. Обычный validated/nondeferrable MATCH SIMPLE FK поддержан;
expected deferrable/notValid/любые неизвестные attrs (даже если грамматика их проигнорировала) консервативно refused.
SQLite pragma не доказывает deferrability: FK unverified. Defaults/comments остаются вне proof scope.

Иные modifiers не теряются: recorder хранит index_definitions. Ordinary nonunique btree индекс доказуем только с catalog
проверкой отсутствия predicate/expression/INCLUDE/custom opclass/collation/order/prefix/invisible/invalid flags.
PK/UNIQUE modifiers (включая deferrable и NULLS NOT DISTINCT) пока не имеют полного proof: **все PK/UNIQUE unverified**,
даже при совпадении имени/колонок. Это сознательное сужение repair; ordinary FK positive fixture имеет только nonunique
индекс, referenced parent — уже существующая fixture dependency. Полный baseline doctor=0 / auto-repair не обещается.
CHECK сохраняет прежнюю узкую grammar + enforcement и теперь отказывает для PG NO INHERIT/inherited metadata.
Functions/triggers и недоказуемые catalog definitions также refused, общего SQL parser нет.

Future `tests/Integration/Schema/RepairProofTest.php` и `DoctorCapabilitiesTest.php` обязаны покрывать PG/MySQL:
положительный ordinary FK, same-name ON UPDATE CASCADE vs expected NO ACTION, ON DELETE drift, отсутствующие action/proof
metadata, неизвестные expected attrs; PG deferrable/deferred/NOT VALID/MATCH FULL/delete-column subset и NO INHERIT CHECK;
PK/UNIQUE unsupported modifiers; journal до/после каждого отказа идентичен. Идти через настоящий
RecordingSchemaWriter → SchemaInspector → SchemaComparator → SchemaDoctor → SchemaRepairCommand → MigrationJournal.
Сохраняются length/precision/scale/collation/CHECK regression proofs. Local env — P01 dossier §1, exact PHP84/PHP85 wrapper;
CI — `php scripts/db-preflight.php` с теми же DB_* перед suites.

Исполнимые design proofs и точные логи — `artifacts/design-remediation-2026-09-27-round2/`; прежние evidence исторические,
их hashes не перезаписываются. PHP8.5/PG18/MySQL9.7 и future product suites остаются execution commitments.

Catalog positive proof ограничен проверенными server families PG17 / MySQL8.4. PG18/MySQL9.7 остаются matrix targets; пока их metadata proof не подтверждён в P07.6, inspector возвращает unverified для constraints, а не молча переносит equivalence.
