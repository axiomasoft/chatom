FAIL

### 1. High — `$bindings` / `$singletons` из trait и базового класса проходят гейт

`tests/Support/Bootstrap/ProviderLifecycleRules.php:55`, `vendor/laravel/framework/src/Illuminate/Foundation/Application.php:904`

Сценарий: module-провайдер с легальным `register()` (`Plugins::module` + ранний `return`) и `use HasBindings;`, где в trait объявлено `public array $bindings = [Foreign::class => Foreign::class]`. `violations()` смотрит только `$class->getProperties()` (тело класса; то же для родителя). `Application::register()` вызывает `register()`, затем `property_exists($provider, 'bindings')` и биндит свойства trait и предка. Выключенный модуль всё равно регистрирует сервисы. N11 кладёт свойство в тело класса, этот обход не закрыт. То же для `$singletons`.

Воспроизведение: чтение этих двух мест. Pest не запускался.

### 2. High — тело `offerInactiveSpace()` может регистрировать что угодно

`tests/Support/Bootstrap/ProviderLifecycleRules.php:36`, `tests/Support/Bootstrap/ProviderLifecycleRules.php:146`

Сценарий: `register()` ровно в форме, которую правило считает правильной, а `offerInactiveSpace()` делает `$this->app->bind(...)`, `$this->app->booting(...)` или `afterResolving`. `isGuard()` проверяет только имя вызова. Комментарий правила говорит, что до `return` ничего не биндится. `violations()` возвращает `[]`, неактивный модуль регистрирует сервисы. Живой `ForumServiceProvider::offerInactiveSpace()` (`packages/core/modules/forum/src/ForumServiceProvider.php:78`) только дописывает имя спейса в `chatom.modules.offered-spaces`.

Воспроизведение: чтение `isGuard()`. Тело метода правилами не обходится.

### 3. High — второй аргумент `Plugins::module` не участвует в решении

`tests/Support/Bootstrap/ProviderLifecycleRules.php:101`, `packages/core/src/Plugins/Plugins.php:64`

Сценарий: forum выключен, poll включён. В `ForumServiceProvider::register()` стоит `$this->active = Plugins::module($this->app, PollPlugin::class);` и обычный guard. Правило проверяет только форму присваивания и `count(args) === 2`. `Plugins::module` возвращает `true`, если id переданного плагина есть в `chatom.modules` (`Plugins.php:76-81`). Guard не выходит, и выключенный forum выполняет `mergeConfigFrom` и `bind`. Побочный вызов в аргументе (`Plugins::module($this->app, $this->leak(ForumPlugin::class))`) выполняется до решения и тоже не виден. Живые провайдеры передают свой класс.

Воспроизведение: чтение правила и `Plugins::module`. Pest не запускался.

### 4. Medium — `Plugins::add` через алиас и отложенный провайдер через родителя

`tests/Support/Bootstrap/ProviderLifecycleRules.php:83`, `tests/Support/Bootstrap/ProviderLifecycleRules.php:159`, `tests/Support/Bootstrap/ProviderLifecycleRules.php:75`

Сценарий: `use Chatom\Plugins\Plugins as P; P::add(...)` — `Name::getLast()` даёт `P`, NameResolver не запускается, запрет `Plugins::add` молчит. `class Provider extends DeferredBase`, где база реализует `DeferrableProvider`: смотрится только собственный `implements`, `provides()` / `when()` не читаются. Провайдер откладывается и регистрируется после решения об активации. `else` у guard и вызов метода отдельным оператором до присваивания правило отвергает.

Воспроизведение: чтение `isStaticCall` и цикла `implements`.

### 5. Medium — JS-гейт не видит живой импорт forum → poll

`scripts/js-ownership.mjs:22`, `packages/core/modules/forum/js/vue/__tests__/components.test.ts:13`

Сценарий: `components.test.ts` импортирует `pollExtensions` из `@axiomasoft/chatom/poll/vue`. Комментарий сканера относит такой тест к корневому Composition suite (правило 8). `tooling()` выкидывает любой путь с `__tests__/`, и файл не попадает в обход. Сканер сообщает чистое дерево. Это тестовый файл, не runtime-бандл. Других module → module спецификаторов в `packages/core` нет. `require()`, `import(\`...\`)` и `.vue` в рантайме этим импортом не прикрыты: рантайм-файлов за фильтром тестов не нашлось.

```
node scripts/js-ownership.mjs
OK JS source imports
exit:0
```

### 6. Medium — имена маршрутов из `['as' => …]`, `names()`, `resource()`

`tests/Arch/Support/OwnershipGuards.php:383`

Сценарий: в файле attachments `Route::group(['as' => 'forum.'], fn () => Route::post(...)->name('channels.attachments'))` внутри группы `chatom.`. Реальное имя — `chatom.forum.channels.attachments`. Коллектор читает только цепочку `->name('prefix.')->group` и `->name('литерал')` без хвостовой точки, дописывает `chatom.` и получает `chatom.channels.attachments`, точное имя владельца attachments. Срабатывания нет. `->names()` и `Route::resource()` не разбираются. Живые маршруты — `Route::name()->group` и `->name()`, их коллектор видит.

Воспроизведение: чтение `routes()`. Живых `['as' =>]`, `names()`, `resource()` в `packages/core` нет.

### 7. Low — чужая таблица через константу, переменную или `Schema::connection()`

`tests/Arch/Support/OwnershipGuards.php:296`, `tests/Arch/Support/OwnershipGuards.php:325`

Сценарий: в schema step `Schema::connection('sqlite')->create('messages', …)` или `$schema->create(self::LOGICAL, …)`, где константа — таблица другого модуля. В разбор попадает только первый аргумент-литерал. Для `Schema::connection()->create` получатель метода — `connection`, `isSchemaBuilder` ложен, а без флага alter таблица ядра не считается нарушением. `DB::connection()->table($var)` и `PollVote::LOGICAL` тоже не видны. Живые шаги пишут литералы своих таблиц (`$schema->create('polls', …)`); `self::LOGICAL` у poll — своя таблица.

Воспроизведение: чтение `tables()` / `isSchemaBuilder()`.

### 8. Low — `freshLoader` оставляет Container и Facade на втором приложении

`packages/core/src/Configuration/Internal/Console/OptimizeDefinitionsCommand.php:52`

Сценарий: процесс загрузился с уже закэшированным config, затем `php artisan optimize` или `chatom:optimize`. `freshLoader` делает то же, что `ConfigCacheCommand::getFreshConfiguration` (`vendor/laravel/framework/src/Illuminate/Foundation/Console/ConfigCacheCommand.php:92`): `require bootstrap/app.php`, `useStoragePath`, `Kernel::bootstrap()`. Конструктор `Application` вызывает `Container::setInstance`, `RegisterFacades` переназначает фасады. Обратного переключения нет. После команды тот же процесс резолвит сервисы из свежего приложения. Файл `bootstrap/cache/chatom.php` при этом пишется из конфига, который увидит следующий boot: свежее приложение читает тот же config cache, `DefinitionsLoader::optimize()` граф заново не подставляет. На Testbench защёлка `configurationIsCached()` остаётся false (`mergeConfigFrom` во время boot), и `freshLoader` не входит. Хост без `bootstrap/app.php` откатывается к in-process loader.

Воспроизведение: чтение `freshLoader`. Прогон `optimize` не делался.

Проверено и признано корректным:

- Совпадение кэша definitions со следующим boot в ветке «config уже закэширован»: провайдеры из закэшированного `app.providers` и `PackageManifest`, `mergeConfigFrom` при кэше не выполняется, модульные провайдеры не deferred. Отличие от следующего boot потребовало бы статического реестра плагинов. `Plugins` хранится на контейнере приложения.
- `CHANGELOG.md:327` фиксирует смену поведения `optimize`. Новых команд и опций нет: сигнатура `chatom:optimize`.
- `register()` с `else` без `return` и оператор до присваивания `Plugins::module` правило отвергает. `use X as Y` в import-гейте ловится по имени в `use` и по resolved name.
- В `packages/core/src` и `modules/*/src` нет `use` между модулями и нет импорта классов модулей из core. Строки plugin id в src — собственные константы модулей.
- `--refresh-inventory` не пересчитывает zone и sha256 существующих строк (`scripts/mutation.php:112`). `MutationPlan::inventory()` (`scripts/quality/MutationPlan.php:163`) падает, если zone или declarative-хеш разошлись с файлом, и выкидывает строки удалённых путей. Порядок — package, затем path.
- «Нет скрытых пропусков»: `<source>` корневого и `packages/core` phpunit — ровно src-корни каталога, узлов `<exclude>` нет. `phpstan.strict.neon` `parameters.paths` покрывает эти корни, `excludePaths` нет. Кэш анализа (`OwnershipGuards.php:149`) не включает содержимое каталога: повторный разбор того же файла при другой карте владельцев в том же процессе вернёт старые hits. Негативные контроли меняют исходник, хеш другой.
- `planReferences`: JSON читается только на фразу «regenerate … plan» (`OwnershipGuards.php:474`). Путь `plans/…` в JSON без этой фразы не виден. Фикстура N12 попадает в инструкцию.
- След модуля в `ModuleBootstrapCacheTest` для активного набора не требует непустых bindings и listeners (`expectModulesActive`, строка 127). Неактивный след слеп к abstract вне namespace модуля. Хост в discovery читает весь `vendor/composer/installed.json` по симлинку. Совпадёт ли probe explicit и discovery, не прогонялось — `PLAUSIBLE`. `ModuleBootstrapCacheTest` и Pest не запускались.