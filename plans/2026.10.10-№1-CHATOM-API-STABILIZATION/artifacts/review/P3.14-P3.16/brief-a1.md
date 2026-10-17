# Review brief A1 — PLAN4 P3.14 + P3.16 (read-only, без длинных прогонов)

Репозиторий: `/home/vostrikov/projects/packages/chatom`. Объём:
- P3.14: `git diff 5feeb00c..7eeb2196` (коммиты `9577ac31` fix продукта, `7eeb2196` executor).
- P3.16: `git show f221513a` (executor).
Без `plans/`. Не изменяй файлы.

## Ограничение владельца на прогоны
Разрешено: `git diff/show/log`, `rg`, `cat`, `php8.4 -l <file>`, `node scripts/js-ownership.mjs [--overlay <dir>]`, один файл Pest
не дольше ~2 минут (`vendor/bin/pest tests/Arch/ModuleProviderLifecycleTest.php`, `vendor/bin/pest tests/Arch/OwnershipNegativeControlsTest.php --filter=N1`).
Запрещено: `scripts/t`, `composer test*/check`, полные `--testsuite`, `pnpm …`, `bash scripts/test-*.sh`, docker, сетевые установки,
`ModuleBootstrapCacheTest` целиком (поднимает 30+ PHP-процессов). Если воспроизведение требует запрещённого прогона — пометь находку `PLAUSIBLE`.

## Что сделано
**P3.14 (O3.6, O3.3).**
- `tests/Support/Bootstrap/HostApplication.php` + `probe.php`: настоящий Laravel skeleton (`Application::configure()->withRouting()`, консольное ядро
  фреймворка) в `var/bootstrap-cache/<case>-<pid>`, `vendor` → симлинк на repo vendor, providers через discovery или явный `bootstrap/providers.php`
  при `dont-discover: ['*']`. Testbench не годится: его `LoadConfiguration` игнорирует `bootstrap/cache/config.php`. Probe пишет JSON: `route:list --json`,
  `list --format=json`, корни `chatom*` конфига, ключи `getBindings()` с `Chatom\`, raw listeners, пути migrator, `Plugins::registered/offered`, граф плагинов,
  fingerprint `bootstrap/cache/chatom.php`.
- `tests/Integration/Composition/ModuleBootstrapCacheTest.php`: 7 наборов (`[]`, каждый модуль, все) × {explicit, discovery} — uncached = после `optimize`,
  explicit = discovery, присутствие/отсутствие следа модуля по каталогу владельцев; сценарий all → optimize → `[]` → optimize → all → optimize → `optimize:clear`.
- Найден и исправлен дефект продукта (`9577ac31`): `OptimizeDefinitionsCommand` при уже закэшированном config компилирует в свежем приложении
  (`require bootstrapPath('app.php')`, `Kernel::bootstrap()`), как `config:cache`/`route:cache`; иначе `optimize` писал definitions по старому in-process
  config и кэш никогда не совпадал с fingerprint.
- `tests/Support/Bootstrap/ProviderLifecycleRules.php` (AST): module provider без `$bindings/$singletons` (свойства и promoted), без конструктора, не
  `DeferrableProvider`, `register()` начинается с `$this->active = Plugins::module(...)` + `if (! $this->active) { [offerInactiveSpace();] return; }`, `boot()` —
  с guard, нет `Plugins::add`. `tests/Arch/ModuleProviderLifecycleTest.php` переведён на него + 10 негативных контролей.

**P3.16 (O3.4, T11).**
- `tests/Arch/Support/OwnershipGuards.php`: сканер всех PHP файлов `src/routes/database` каталога (кроме testkit) + overlay (пути репозитория → исходник).
  Guards: `import` (core→module, module↔module), `string-fqcn`, `plugin-id`, `config-root`, `table` (+ create/alter/drop чужой таблицы в schema step через
  schema builder), `route` (имена с name-группами), `classmap` (дубликат FQCN, чужой namespace в файле владельца), `provider` (ProviderLifecycleRules),
  `planReferences()` (N12: чтение `plans/` в tests/scripts/CI/packages, инструкции «regenerate … plan»). Кэш анализа по (root, path, owner, sha1).
- `scripts/js-ownership.mjs` (без зависимостей, N8): relative escape в чужой js-путь, subpath чужого модуля, headless-импорт vue/react/echo; встроен в
  `node scripts/js-quality.mjs bundle-graph`; runtime-источники только (tests/configs исключены).
- `tests/Arch/OwnershipNegativeControlsTest.php`: live-дерево чистое по всем guard-ам + ApiSurface; N1–N12 из `tests/Arch/fixtures/ownership-violations/N*`;
  «нет скрытых пропусков»: phpunit `<source>` (root и packages/core) = src-корни каталога, phpstan paths ⊇, mutation inventory = все src-файлы, zones/suites,
  генераторы каталога без `packages/*/src` glob, пустой корень падает.
- `tests/Arch/ArchitectureGatesTest.php`: L3 и `register()`-гейт итерировали несуществующие `packages/<name>/src` (молча пусто) — теперь src-корни модулей
  каталога; тест composer-рёбер компаньонов заменён.
- `scripts/mutation.php --refresh-inventory`, `tests/Arch/mutation-zones.json` (+5 файлов команд webhooks P3.13), `tests/Unit/Quality/MutationPlanTest.php`
  (устаревшее ожидание metapackage `full`), `tests/Arch/glossary-forbidden.json` `source` (было «regenerate with the plan script»).

## На что смотреть (приоритет)
1. **Фикс продукта `OptimizeDefinitionsCommand::freshLoader`.** Побочные эффекты второго `Application` в том же процессе (`optimize` вызывает команду через
   `callSilently`): `Facade::setFacadeApplication`, статическое состояние chatom (реестры, `Plugins`, кэш DefinitionsCache/opcache), `.env`/`APP_*_CACHE`,
   `useStoragePath`, хост без `bootstrap/app.php`, хост на Testbench. Совпадает ли с тем, что делает Laravel `ConfigCacheCommand::getFreshConfiguration`?
   Может ли команда записать definitions, не совпадающие с тем, что увидит следующий boot (другой набор providers/plugins у свежего приложения)?
2. **ProviderLifecycleRules — обходы.** `$bindings` из trait, регистрация через `$this->app->booting()/afterResolving` в другом методе, вызов приватного метода
   перед решением, `Plugins::module` с чужим Plugin классом, `register()` без `return` в guard (`else`), `provides()`/`when()`.
3. **OwnershipGuards — ложные негативы/позитивы.** Алиасы `use … as`, конкатенация строк FQCN/конфига, `Config::get`, `config()->get`, таблица через константу
   (`self::LOGICAL`, `PollVote::LOGICAL`), `DB::connection()->table($var)`, schema step через другой receiver, маршруты `Route::group(['as' => …])`,
   `->names()`, `Route::resource`; классы без namespace; overlay вне путей (исключение); кэш анализа и смена каталога. Нет ли в live-дереве реальных
   нарушений, которые guard пропускает (модуль ↔ модуль через строки/плагин ids), — проверь `rg` по `packages/core/modules`.
4. **JS guard.** Регэксп спецификаторов (`import type`, `export { x } from`, многострочные импорты, `import()` с template literal, `require`), `.vue` файлы,
   классификация headless (`modules/*/js/{core,headless}`, `core/js/core`), исключение тестов не прячет ли runtime-файлы.
5. **«Нет скрытых пропусков».** Достаточны ли проверки (phpunit `<source>`, phpstan `parameters.paths`, mutation inventory, zones, packages/core testsuites);
   `--refresh-inventory`: не «отмывает» ли declarative-исключения, порядок строк, удаление строк удалённых файлов.
6. **ModuleBootstrapCacheTest/HostApplication.** Реалистичность host (env cleanup, `CHATOM_USER_MODEL` как stand-in, vendor-симлинк, discovery видит
   все пакеты vendor), что probe реально сравнивает («resolved bindings» трактованы как bound abstracts), пустые listeners — guard слепой?, параллельный запуск
   (pid в имени), очистка, `optimize` включает `view:cache`/`event:cache`.
7. Правила плана: новые production-типы/команды/опции вне type-map (нет), изменения поддерживаемой поверхности (CHANGELOG Fixed для optimize).

## Формат ответа
Первая строка — вердикт `PASS`/`FAIL`. Затем находки по убыванию серьёзности: `### N. Severity — заголовок`, `file:line`, сценарий (вход → неверный
результат), воспроизведение (команда + вывод) или `PLAUSIBLE`. В конце — что проверено и признано корректным (кратко).
