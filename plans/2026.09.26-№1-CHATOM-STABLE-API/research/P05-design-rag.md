# P05 design — синтез внешнего ресерча (2026-09-27)

Captures: `artifacts/P05-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс; вывод, меняющий контракт, подтверждён
первичным источником (`http-01` — исходники laravel/framework 12.x и 13.x, testbench-core 10.x/11.x) или worked example дизайнера
(`artifacts/P05-design/facts/compiler-worked-example.out`). Версии перепроверяются исполнителем (`composer show laravel/framework orchestra/testbench`).

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | Хук `php artisan optimize` для пакета на Laravel ^12\|^13 | `ServiceProvider::optimizes(?string $optimize, ?string $clear, ?string $key)` — protected, есть в 12.x и 13.x (строки 491–502 идентичны); `OptimizeCommand` добавляет `ServiceProvider::$optimizeCommands`, `OptimizeClearCommand` — `$optimizeClearCommands`; команды должны быть зарегистрированы как Artisan-команды | RAG:✅ pplx-01 + `http-01` §1–§2 | P05.1: `$this->optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear', key: 'chatom')` в `boot()` + `commands([...])`; тест проверяет `ServiceProvider::$optimizeCommands['chatom']`; consumer-сценарий — `php artisan optimize` создаёт `bootstrap/cache/chatom.php`, `optimize:clear` удаляет |
| E2 | Сброс состояния между jobs/requests | Queue worker: `resetScope` вызывается в `daemon()`-цикле перед каждым `getNextJob` (`forgetScopedInstances()`, `Facade::clearResolvedInstances()`, сброс лог-контекста); `runNextJob()` (`--once`) сброс **не** вызывает; Octane сбрасывает scoped на запрос (`FlushTemporaryContainerInstances`). `singleton` живёт весь процесс воркера | RAG:✅ pplx-02 + `http-01` §3 | P05.5: `ChatManager` → `scoped`; неизменяемые определения — `singleton`; queue-leakage-тест идёт через **daemon** (`queue:work --stop-when-empty --max-jobs=2`, не `--once` и не `sync`), иначе сброс не проверяется; каркасное `Queue::fake→sync + forgetScopedInstances [VERIFY API]` заменено (sync не моделирует воркер) |
| E3 | Таблица `jobs` в Testbench | `#[WithMigration('queue')]` → набор миграций скелета `laravel` (`cache`/`queue`/`session` сводятся к `laravel`), в котором у Laravel 11+ есть `create_jobs_table` | RAG:✅ ctx7-01 + `http-01` §5 | P05.5 `QueueLifecycleTest` использует `#[WithMigration('queue')]` (или `loadLaravelMigrations()`); VERIFY-AT-EXEC: `Schema::hasTable('jobs')` в тесте → при false — playbook §5 досье |
| E4 | Доказательство «работает под config/route/event cache» | В Testbench кэш-файлы пишутся в скелет в `vendor/`, перезагрузка приложения зависит от версии; надёжнее — реальное приложение: `optimize` → свежий процесс → smoke | RAG:✅ pplx-03 (+ `http-01` §4: путь кэша = `bootstrapPath('cache/...')`, `APP_CONFIG_CACHE` override только для config) | P05.5: комбинации пакетов × кэши доказываются в существующей consumer-матрице (`scripts/test-consumer-install.sh`, профили по пакетам): smoke без кэша → `optimize` → smoke → `optimize:clear`, digest совпадает; in-process Testbench покрывает только round-trip кэша определений (P05.1) |
| E5 | Путь файла кэша пакета | `normalizeCachePath` — protected; стандартные кэши лежат в `bootstrapPath('cache/…')` | RAG:✅ `http-01` §4 | `DefinitionsCache` = `$app->bootstrapPath('cache/chatom.php')`; отдельной env-переменной пути нет (не нужна для 1.0) |
| E6 | Octane: что нельзя держать в singleton | «Persist definitions; scope context»: singleton — только неизменяемое; не захватывать request/config repository/container в singleton | RAG:✅ переиспользован R-10 (`research/01-external-research.md`) | P05.5: правила биндингов и `ContainerLifecycleTest`; реальный Octane smoke — PLAN3.P14 (вне P05) |

Отклонено/уточнено:
- Каркас: `schema(): ConfigSchema` в SPI — отклонено: схема записывается самим `ConfigReader` при компиляции (одно место истины, без
  дублирования ключей); контракт `config-schema.json` генерируется из неё (D-P05-03).
- Каркас: кэш «hydrate без валидации» — уточнено: без повторной валидации, но с fingerprint входов (config roots + секции + контекст);
  несовпадение → компиляция как без кэша (D-P05-05). Причина — забытый `chatom:optimize` после правки конфига не должен давать устаревшие
  настройки (в отличие от `config:cache`, это внутренний кэш пакета, о котором хост не обязан помнить).
- Каркас: `extra` вендор-ключи в закрытых схемах — отклонено (D-P05-04): сторонний плагин объявляет свою секцию на своём config-корне.
- Внешний факт, найденный worked example (не поиском): карты с ключами-данными (`each`) нельзя помечать «прочитанными целиком», иначе
  опечатка во вложенном ключе не ловится — введено понятие container-узла (`CompileJournal::container()`).
