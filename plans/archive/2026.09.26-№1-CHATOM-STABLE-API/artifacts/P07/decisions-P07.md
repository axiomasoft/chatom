# P07 — execution decisions

| Id | Item | Развилка | Выбор | Критерий |
|:--|:--|:--|:--|:--|
| D-P07-X01 | P07.1 | `SpaceSchema::__construct` принимает internal `SchemaWriter` | constructor `private`; единственная фабрика — `Internal\Services\SpaceSchemaFactory::make()` (`Closure::bind` в scope класса). P07.2 runner и тесты вызывают фабрику вместо `new SpaceSchema(...)` | `tests/Arch/ApiClassificationTest` R5: public signature SPI-типа не ссылается на internal тип; шаг получает `SpaceSchema`, не создаёт |
| D-P07-X02 | P07.1 | `SpaceSchema::FUNCTION/TRIGGER = SchemaObject::FUNCTION/TRIGGER` | typed string-литералы `'function'`/`'trigger'` (значения те же) | Pint 1.32 ломает keyword-named константу, алиасящую class-константу (Parse error), `lint:check` красный |
| D-P07-X03 | P07.1 | duplicate short name `IdStrategy` (legacy interface + новый enum) валит D21 `moduleLayout` | `ArchitectureGateScanner::TRANSITIONAL_DUPLICATES` с точной парой путей; запись и интерфейс удаляются в P07.3 | design rule «`Enums\IdStrategy` сосуществует с интерфейсом до P07.3» |
| D-P07-X04 | P07.1 | doc-comment `SchemaComponent::id()` перечислял companion-имена в core | пример заменён на `'core'` | `CoreCompanionResidueTest` «unlisted residue» |
| D-P07-X05 | P07.2 | `StepMigration` — `#[Api]` (design code, spec «Api») | `#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]` | `ApiClassificationTest` R4/R5: `#[Api]` класс обязан быть final и не ссылаться на внешний тип; generated-файлы наследуют `StepMigration` (Migration), т.е. это implement-поверхность |
| D-P07-X06 | P07.2 | `TestCase::defineDatabaseMigrations()` = `Artisan::call('chatom:schema:sync')` + безусловный `loadMigrationsFrom` | прямой вызов `SchemaMigrationFiles::sync()`; `loadMigrationsFrom` только если каталог создан | `Artisan::call` в хуке инстанцирует все команды до `ChatomConfig::set` (MakeExtensionCommand писал миграции в skeleton Testbench); Testbench откатывает путь на teardown на текущем default connection — падают тесты, меняющие `database.default` (SpaceTransactionsTest, ConfigurationCompilerTest). P07.3: при непустом плане такие тесты обязаны вернуть connection до teardown |

`.out` worked example не менялся: X01–X06 не затрагивают код, который он исполняет (`diff` пуст).
