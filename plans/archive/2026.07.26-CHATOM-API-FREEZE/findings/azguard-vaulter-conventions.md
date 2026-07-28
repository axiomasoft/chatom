# Конвенции эталонных пакетов экосистемы: azguard и vaulter

> Read-only recon 2026-07-26. Источники: `/home/vostrikov/projects/packages/azguard/`, `/home/vostrikov/projects/packages/vaulter/`.

---

# Пакет 1: azguard

## 1. Раскладка монорепо

- Корень — `type: project`, имя `axioma-studio/azguard-monorepo` (`composer.json`). Не публикуется; publish идёт через **monorepo split** (`.github/workflows/split.yml`): на каждый тег `v*` подпакеты пушатся в standalone read-only репо (`azguard-core/-filament/-context`), Packagist смотрит на split-репо. Гейт: repo-переменная `SPLIT_ENABLED`.
- Подпакеты: `packages/core`, `packages/context`, `packages/filament` — разделение **core / opt-in feature / UI-адаптер**. Каждый — `type: library` со своим composer.json, keywords, support-блоком, `extra.laravel.providers`, `extra.branch-alias` (`dev-main: 0.2.x-dev`).
- Корневой composer: `require` собственных подпакетов через `repositories: [{type: path, url: "packages/*", options.versions: {...фиксированные версии}}]` (не symlink-опция, а versions-пин). `replace` НЕ используется.
- `autoload-dev` в корне: `AzGuard\Tests\ => tests/` — **тесты живут в корне монорепо**, не в подпакетах.
- Корневые composer scripts = полный набор гейтов: `test`, `test:pgsql`, `test:mysql`, `test:api-snapshot(:update)`, `lint(:check)`, `analyse`, `refactor(:check)`, `test:types` (type-coverage ≥98), `check:coverage`, `mutate:*`, `docs:parity`, агрегатор `check`.

## 2. Доменная раскладка src/

Namespace: `AzGuard\` → `packages/core/src/`, `AzGuard\Context\` → `packages/context/src/`, `AzGuard\Filament\` → `packages/filament/src/`.

Схема core — **layer/subdomain-first, плоская** (2 уровня почти везде):

```
core/src/
├── AzGuardManager.php, AzGuardServiceProvider.php   # корень: менеджер + провайдер
├── Abilities/  Attributes/  Auth/  Commands/{Concerns}
├── Concerns/   Configuration/ (класс Config — typed-доступ к config())
├── Contracts/          # ВСЕ публичные интерфейсы ядра
├── Database/Schema/  Events/  Exceptions/  Facades/
├── Grants/  Guard/  (Authorizer, PolicyDiscovery, Diagnostics)
├── Http/Middleware/  Models/  Panels/  Permissions/  Policies/
├── Registry/           # подсистема со СВОИМИ Contracts/Builders/Sources/Resolver/...
├── Roles/  Runtime/ (per-request state)  Testing/ (AzGuardFake)
```

Принцип: технический слой/подсистема на верхнем уровне; крупная подсистема (Registry) получает вложенное зеркало слоёв, включая собственный `Registry/Contracts` (задокументированное исключение в ArchTest).

## 3. Панели / registry

- `AzGuard\Panels\Panel` — fluent value object (`Panel::make()`, `->id()`, `->permissionEnums()`, `->basePath()`, `->namespace()`).
- `AzGuard\Panels\PanelProvider` (`packages/core/src/Panels/PanelProvider.php`) — **абстрактный Laravel ServiceProvider**: консьюмер наследует и реализует `panel(Panel $panel): Panel`. В `register()` панель регистрируется в менеджере (`AzGuard::registerPanel(closure)`), в `boot()` — рефлексией от файла провайдера идёт policy-discovery, `Gate::policy()`, и регистрация catalog-builders **через container tags** (`azguard.catalog_builders`). Extension hook: `registerCustomCatalogBuilders()`.
- Регистрация провайдеров: config `az-guard.panels` = **список FQCN** (config-cache safe, никаких closure в конфиге); `AzGuardServiceProvider::registerPanelProviders()` делает `$this->app->register($provider)` в boot.
- `PanelResolver` (тот же каталог) — статический резолвер `resolve/resolveOrFail/resolveDefault/normalizeId(string|BackedEnum)`; lenient по умолчанию, strict через `az-guard.strict_panels` (fail: `PanelNotFoundException`).
- Registry-подсистема: `CompositePermissionCatalog` собирается лениво в boot из tagged builders; `panelIds` — closure, чтобы панель, зарегистрированная после boot, была видна.

## 4. ServiceProvider (core: `AzGuardServiceProvider`, plain Illuminate SP, `final`, `#[Override]`)

**register():** `mergeConfigFrom`; биндинги с тремя lifecycle-классами и комментарием-обоснованием у каждого: `singleton` (stateless/process-safe), `scoped` (per-request state — Octane/queue-safe: PermissionCache, RequestState), `bind` (config-swappable: интерфейс → `Config::xxxClass()`). Grant-sources регистрируются как singletons + `$this->app->tag([...], AzGuardManager::GRANT_SOURCES_TAG)` (тег — **константа класса**, не строковый литерал).

**boot():** порядок: (1) fail-fast валидация конфига (`Config::morphType()`, `assertCacheConfigValid()`); (2) `registerPanelProviders()`; (3) `loadMigrationsFrom(__DIR__.'/../database/migrations')` — миграции грузятся, публикация не обязательна; (4) отложенный singleton каталога; (5) `Gate::before()` + `Gate::define()`; (6) Octane `RequestReceived` и queue `JobProcessing` листенеры для сброса per-request состояния (sync-драйвер исключён); (7) cache-invalidation через события; (8) scheduler через `callAfterResolving(Schedule::class, ...)`; (9) middleware aliases; (10) Blade directives; (11) `AboutCommand::add('AzGuard', ...)` (за `class_exists`-гардом); (12) `if ($this->app->runningInConsole())` → `publishes()` + `commands([...])`.

## 5. Публичный контракт

- Интерфейсы: `src/Contracts/` (+ `src/Registry/Contracts/`). Arch-тест: `arch('contracts are interfaces')` (`tests/ArchTest.php`).
- Публичный API = **`@api`-теговая поверхность**; `@internal` — вне SemVer даже при public-видимости. SSOT-политика: `docs/introduction/versioning.md` (EN+RU).
- Охрана: `tests/Unit/ApiBoundaryTest.php` — (1) каждый контракт обязан нести `@api`; (2) `@api`-тип не может ссылаться на `@internal` в публичной сигнатуре; (3) **снапшот поверхности** (типы + сигнатуры публичных методов, включая имена параметров) сверяется с фикстурой `tests/Fixtures/api-surface.snapshot.php`. Обновление — только осознанно: `composer test:api-snapshot:update` (env `AZ_UPDATE_API_SNAPSHOT=1`), с записью решения + version-bump.
- `UPGRADING.md` в корне — каталог breaking changes по версиям; все подпакеты бампаются lockstep.

## 6. Publishables и генераторы

Теги (все под `runningInConsole()`):
- core: `az-guard-config` → `config/az-guard.php`.
- context: `azguard-context-config`, `azguard-context-migrations` (миграции публикуемы; у core — только `loadMigrationsFrom`).
- filament: `az-guard-filament-config`, `az-guard-views`.

Стабы: `packages/core/stubs/panel/*.stub` (guardpanelprovider, permission-enum, permission, role, domain-abilities/permission/policy). Генераторы: `MakeGuardPanelCommand`, `MakeGuardPermissionCommand`, `MakeGuardPolicyCommand`, `MakeGuardAbilitiesCommand`, `MakeGuardRoleCommand` + `InstallCommand`, `DoctorCommand` (диагностика), `ExplainCommand`. Итого 22 команды в core.

## 7. Тестирование

- Единая корневая сьюта `tests/` (Pest 4 + Testbench `^9|^10|^11`): `ArchTest.php` (корень), `Unit/`, `Feature/` (~70+ файлов), `Stubs/` (тестовые User-модели, панель-провайдер), `Fixtures/` (api-снапшот), `tests/database/migrations` (host-side таблицы users).
- Несколько TestCase-классов под разные бутстрапы: `TestCase`, `ContextTestCase`, `FilamentTestCase`, `ManagerSwapTestCase`, `MorphTypeTestCase`; маппинг тесткейсов на файлы — **явный пофайловый список в `tests/Pest.php`** (`uses(...)->in(...)`).
- `TestCase::getEnvironmentSetUp()`: app.key, БД-коннект через `databaseConnectionConfig()` — `match(env('DB_CONNECTION','sqlite'))` → sqlite :memory: / pgsql `azguard_test` / mysql. Панель-стаб подсовывается в `az-guard.panels`.
- Workbench НЕ используется.
- CI (`.github/workflows/tests.yml`): матрица PHP 8.3–8.5 × Laravel 11–13 × prefer-lowest/prefer-stable с include-маппингом testbench, + отдельный `test-db-matrix` job (pgsql/mysql services). Отдельные workflows: static-analysis, code-style, mutation, docs, codeql, zizmor (actions-аудит), release-drafter, changelog, split.
- Arch-пресеты: `arch()->preset()->php()`, `->security()`, strict_types-проверка, «contracts are interfaces», «models extend Model», «no debugging calls».

## 8. Точки расширения

Два механизма, оба config-cache safe:
1. **Config-swappable FQCN**: `az-guard.manager`, `.resolver`, `.matcher`, `.abilities_resolver`, `.role_permission_validator` — интерфейс биндится на `Config::xxxClass()`; facade и concrete-key резолвятся ЧЕРЕЗ интерфейс (alias), чтобы подмена достигала всех путей.
2. **Container tags**: grant-sources (`GRANT_SOURCES_TAG`) и catalog-builders (`CATALOG_BUILDERS_TAG`) — консьюмер добавляет свой класс тем же тегом; allowlist через config `grant_sources`.
Плюс `Testing/AzGuardFake` для консьюмер-тестов и swap-тесты (`ExtensionSwapTest`, `ManagerSwapTest`) как исполняемая документация seams.

## 9. Документация

- VitePress `docs/`: `introduction/` (installation, versioning, upgrading, known-limitations), `basic-usage/`, `advanced/`, `best-practices/`, `recipes/`, полное RU-зеркало `docs/ru/**`, `docs/05_AI/` (guidelines + api-surface.md для агентов). Гейты: `composer docs:parity` (EN/RU-паритет), `docs:php`.
- Корень: README.md + README.ru.md, CHANGELOG (git-cliff `cliff.toml`), UPGRADING, RELEASING, SECURITY, CONTRIBUTING, CODE_OF_CONDUCT, DEVELOPMENT.

---

# Пакет 2: vaulter

## 1. Раскладка монорепо

- Корень `axioma-studio/vaulter-monorepo`, `type: project`. Подпакеты: `packages/{core, media, drive, documents, filament, azgard}` — **kernel + engine-пакеты поверх ядра** (media=CAS-движок, drive=файловое дерево/uploads, documents=TipTap/коллаборация, filament=UI, azgard=bridge к azguard).
- Корень требует подпакеты как `@dev` через `repositories: path packages/* {symlink:true}` (в отличие от azguard — symlink, не versions-пин).
- **Каждый подпакет — самодостаточен**: свои `require-dev` (testbench/pest/phpstan), свои `repositories: path ../core` и т.д. (`self.version` для сиблингов), свои composer scripts (`test`, `test:types --min=100`, `lint`, `analyse`, `mutate --min=95`). Bridge `azgard` ссылается даже на соседний монорепо: `../../../azguard/packages/core`.
- Зависимость направлена строго вниз: engine-пакеты require `vaulter-core: self.version`; ядро знает о них только через `suggest` (с развёрнутым текстом, что именно даёт каждый пакет) и контракты-seams (`Contracts\Cas`, `Contracts\Drive`...).
- `autoload-dev` корня указывает внутрь core: `Vaulter\Tests\ => packages/core/tests/` — тесты ядра живут В пакете, корневой `tests/Pest.php` только маппит тесткейсы.
- Split-workflow тоже есть: `.github/workflows/monorepo-split.yml`.

## 2. Доменная раскладка src/

Канон **зафиксирован ADR**: `docs/adr/0017-package-structure-canon.md` — «layer-first + domain sub-namespace»: технические слои в корне `src/`, внутри слоя классы группируются доменной поддиректорией; кросс-層 доменные сервисы — top-level domain-папка.

```
core/src/
├── VaulterManager.php, VaulterServiceProvider.php
├── Actions/{Access,Sharing,Webhooks}     # мутации
├── Contracts/{Access,Cas,Documents,Drive,Handlers,Sharing,Webhooks} + IdStrategy.php
├── Data/{Access,Activity,Sharing,Webhooks}   Enums/{...по доменам}
├── Events/{Access,Sharing}   Exceptions/{Access,Documents,Nodes,Panels,Schema,...}
├── Http/{Controllers,Requests,Resources}/{домены}, Middleware, Support
├── Models/{Access,Activity,Cas,Concerns,Drive,Sharing,Webhooks}
├── Repositories/{...}   Policies/   Rules/   Jobs/Webhooks
├── Panels/  Schema/  Facades/  Console/  Testing/  ValueObjects/{...}
├── Access/ Activity/ Cas/ Sharing/ Webhooks/ Support/   # domain-service папки
```

Namespaces: `Vaulter\`, `Vaulter\Media\`, `Vaulter\Drive\`, `Vaulter\Documents\`, `Vaulter\Filament\`, `Vaulter\Azgard\` — каждый на свой `packages/<name>/src/`.

## 3. Панели / registry

Файлы: `packages/core/src/Panels/{Panel, PanelRegistry, StoragePanelProvider, DefaultStoragePanel, PanelTableResolver, PanelMigrationGenerator}.php`.

- `StoragePanelProvider` — **абстрактный POPO (НЕ ServiceProvider)**: `abstract panel(Panel $panel): Panel`, `resolve()`, hook `booted(Panel)`. Docblock прямо фиксирует: «Providers are registered by FQCN only (`config('vaulter.panels')`), so the config stays config-cache-safe (no closures)».
- `PanelRegistry` — `final` контейнерный singleton, `PanelRegistry::fromConfig(providerClasses, defaultClass)`: default-провайдер регистрируется ПЕРВЫМ (явная панель может его переопределить). `register()` вызывает `validate()`: fail-loud на boot — проверка существования FQCN моделей/pipes/resource, `is_a()` против контракта, запрет per-panel id strategy без own tables (`InvalidPanelException`, `UnknownPanelException`).
- Ленивая singleton-регистрация в `packageRegistered()`; **принудительный `$this->app->make(PanelRegistry::class)` в `packageBooted()`** — чтобы валидация срабатывала на каждом boot (включая `config:cache`), «fails loud at boot, not at runtime» (ADR-0009). Только class_exists/is_a — без I/O, безопасно под config:cache.
- Честная маркировка недоделанных hooks: `@unimplemented` docblock на `fillNode/presentNode/pipes` с указанием plan-issue.

## 4. ServiceProvider (core: `VaulterServiceProvider`, **spatie/laravel-package-tools** `PackageServiceProvider`, `final`)

- `configurePackage(Package $package)`: `name('vaulter')`, `hasConfigFile()`, `hasTranslations()`, `discoversMigrations()->runsMigrations()`, `hasRoute('api')`, `hasCommand(...)` ×5, `hasInstallCommand()` (publishConfigFile → publishMigrations → askToRunMigrations → askToStarRepoOnGitHub).
- `packageRegistered()` (= register): singletons (`IdStrategyResolver`, `PanelRegistry` lazy, `VaulterManager` + alias `'vaulter'`, `DocumentHandlerRegistry`), scoped с обоснованием Octane (`EnumCaseAttributeResolver`, `StorageReadRepository`), bind config-swappable (`ShareTokenGenerator`, `OutboundUrlGuard`, `HostRoleDriver` через manager), tag `vaulter.handlers` для baseline-хендлеров (комментарий объясняет, почему tag, а не только config-default: shallow mergeConfigFrom + stale published config).
- `packageBooted()` (= boot), порядок: route bindings (`Route::bind` на swappable-модели из config) → `Gate::policy` (и на config-модель, и на базовую) → Event::subscribe сабскрайберы, **гейтованные feature-флагами** (`Config::featureEnabled('activity'|'reliability')`) → именованные rate limiters (идемпотентно: регистрирует только если host не занял имя) → fail-loud guards (`TenantFootgunGuard`) → форс-резолв `PanelRegistry`.
- Sub-пакеты: то же spatie-tools (`drive` → `hasRoute('drive')`, `documents` → `hasRoute('documents')`, `filament` → `hasConfigFile()`); bridge `azgard` — plain SP с ручным `publishes`.
- Повсюду typed config-фасад `Vaulter\Support\Config` вместо сырых `config()`.

## 5. Публичный контракт

- Публичная поверхность = `Vaulter\Contracts\**` + facade `Vaulter\Facades\Vaulter` (@method-докблок над `VaulterManager`, Laravel Manager идиома). Human-readable SSOT: `plans/archive/VLT-REL/root/contracts/public-api-surface.md`; справочник для пользователей: `docs/reference/{contracts,facade,events,commands,configuration,rest-api}.md`.
- Исполняемый freeze: `packages/core/tests/Arch/PublicApiSnapshotTest.php` — рефлексией сканирует `src/Contracts/**` (новый контракт замораживается автоматически), канонизирует полные сигнатуры (имена параметров — часть контракта из-за named-arguments-дисциплины), сортирует детерминированно, сравнивает с golden в `tests/Arch/__snapshots__`. `@internal` исключён. Регенерация только через `UPDATE_SNAPSHOT=1` + запись решения D# + CHANGELOG; CI никогда не ставит эту переменную.
- ADR-каталог `docs/adr/0001..0018 + index.md` — архитектурные решения, включая канон структуры (0017) и панели (0009).

## 6. Publishables и генераторы

- Через spatie-tools автоматически: `vaulter-config`, `vaulter-migrations`, `vaulter-translations`; `vaulter-filament-config`; отдельный `vaulter:install`. Bridge azgard — ручной `publishes` (config).
- Стабы: `packages/core/stubs/panel/{storage-panel-provider.stub, panel-migration.stub}`. Генераторы: `Console/MakePanelCommand`, `PanelMigrationsCommand` (генерация per-panel миграций), операционные: `RelayOutboxCommand`, `RetryWebhooksCommand`, `PruneWebhooksCommand`.

## 7. Тестирование

- Тесты ядра в пакете: `packages/core/tests/` — доменные папки (`Access/ Activity/ Drive/ Sharing/ Webhooks/ Feature/ Unit/ Arch/ Panels/ Schema/...`) + **вариантные бутстрапы как отдельные top-level папки со своим TestCase**: `Spatie/` (spatie-permission драйвер), `ActivityGate/` (feature OFF), `PanelBoot/` (сломанная панель до boot), `Ulid/`, `TablePrefix/`, `IdStrategy/{Bigint,Ulid,Uuid7}` — потому что «Pest forbids two test cases for one path». Маппинг — корневой `tests/Pest.php`.
- `TestCase` (Testbench): `getPackageProviders()` возвращает core+media+drive провайдеры; `defineEnvironment()` — sqlite :memory: по умолчанию (быстрая лента), cache=array (чтобы rate limiter не 500-ил), фейковый DNS-резолвер singleton в setUp (никакой тест не ходит в сеть), пин драйверов/id-strategy для базовой сьюты.
- Каждый engine-пакет гоняет собственную Pest-сьюту (`packages/*/tests`), с гейтами `test:types --min=100` и `mutate --min=95`.
- Workbench как отдельный e2e-стенд: `testbench.yaml` в корне (`vendor/bin/testbench serve` + E2eServiceProvider, Hocuspocus, docker pgsql) — «НЕ участвует в обычных тестах».
- CI `tests.yml`: include-матрица PHP 8.4 × Laravel 12/13 (+testbench pin); пакетные workflows по одному на подпакет (`media.yml`, `drive.yml`, `documents.yml`, `filament.yml`, `azgard.yml`), mutation.yml, static-analysis.yml, code-style.yml, monorepo-split.yml.

## 8. Точки расширения

- **Contract seams между пакетами**: core объявляет `Contracts\Cas\*`, `Contracts\Drive\DriveHandleFactory`, `Contracts\Handlers\*`; engine-пакет их биндит; `Vaulter::for()` fail-loud при отсутствии пакета.
- **Driver/Manager**: `Access\HostRoleDriverManager` (драйвер по ключу из config, null-driver запрещён в production — fail-loud), контракт `HostRoleDriver` биндится на активный драйвер менеджера. Дополнительно config-swappable FQCN: `share.token_generator`, `webhooks.delivery.url_guard`, `models.node`/`models.storage` (swappable модели + Gate::policy на обе).
- **Registry + tag**: `DocumentHandlerRegistry` мержит config `handlers` + container tag `vaulter.handlers`, дедуп по FQCN; `Vaulter::registerHandler()/registerExporter()` — runtime-API.
- Feature-флаги `vaulter.features.{activity,reliability}` отключают целые подсистемы на уровне подписки событий.

## 9. Документация

- VitePress `docs/`: `guide/` (30 страниц: installation, quick-start, configuration, per-domain страницы, troubleshooting, writing-an-engine), `reference/` (contracts/facade/events/commands/configuration/rest-api — зеркало публичного API), `adr/` (18 ADR + index), `ru/` зеркало, `plan/`.
- Корень: README, CHANGELOG, UPGRADE.md, ROADMAP.md, CONTRIBUTING, спека `vaulter-spec.md`.

---

## Сводные конвенции для chatom

1. **Монорепо-каркас**: корень `type: project` `axioma-studio/chatom-monorepo` + `packages/*` (`type: library`), корневой `repositories: path packages/*`; для стабильных версий — versions-пин (azguard/composer.json), для активной разработки — `symlink:true` + `@dev` (vaulter/composer.json). Publish через monorepo-split workflow на тег (azguard `.github/workflows/split.yml`).
2. **Разделение пакетов**: тонкое ядро (contracts + kernel) и opt-in engine/UI-пакеты, зависимость строго вниз (`chatom-x` require `chatom-core: self.version`); ядро знает о фичах только через `suggest` с содержательным текстом и contract-seams (vaulter/packages/core/composer.json).
3. **Структура src/ — «layer-first + domain sub-namespace»** по канону ADR-0017 (vaulter/docs/adr/0017-package-structure-canon.md): слои `Actions/ Contracts/ Data/ Enums/ Events/ Exceptions/ Http/ Models/ Repositories/ Policies/ Console|Commands/ Facades/ Support/ Testing/` в корне, внутри — доменные подпапки; кросс-слойные доменные сервисы — top-level domain-папка. Канон закрепить собственным ADR.
4. **Panel/registry-паттерн**: абстрактный provider с `abstract panel(Panel): Panel` + fluent `Panel` value object; регистрация **только FQCN-списком в config** (config-cache safe, no closures); центральный `final` Registry-singleton с `validate()` fail-loud на boot и принудительным резолвом в `packageBooted()` (vaulter/packages/core/src/Panels/{StoragePanelProvider,PanelRegistry}.php). Если провайдеру нужен полный SP-lifecycle — вариант azguard `Panels/PanelProvider.php` (extends ServiceProvider + discovery + tagged builders).
5. **ServiceProvider**: для нового пакета — spatie/laravel-package-tools `PackageServiceProvider` (`configurePackage` + `packageRegistered`/`packageBooted`) как у vaulter (packages/core/src/VaulterServiceProvider.php), включая `hasInstallCommand`. Дисциплина биндингов из azguard: `singleton` = stateless, `scoped` = per-request state (Octane/queue-safe), `bind` = config-swappable FQCN; у каждого нетривиального биндинга — комментарий-обоснование lifecycle.
6. **Порядок boot**: fail-fast config-валидация → route bindings → policies (на config-модель И базовую) → event subscribers, гейтованные feature-флагами → идемпотентные именованные rate limiters (host всегда побеждает) → About-интеграция → `runningInConsole()`: publishes + commands (azguard/packages/core/src/AzGuardServiceProvider.php, vaulter VaulterServiceProvider.php).
7. **Публичный контракт**: всё публичное — интерфейсы в `src/Contracts/**` + facade над Manager (@method-докблок); `@api`/`@internal`-разметка; SemVer-политика зафиксирована в docs (azguard/docs/introduction/versioning.md).
8. **Исполняемый API-freeze**: reflection-снапшот-тест публичной поверхности с детерминированной канонизацией (имена параметров — часть контракта), golden в репо, регенерация только через env-переменную + запись решения; CI переменную не ставит (vaulter/packages/core/tests/Arch/PublicApiSnapshotTest.php; azguard/tests/Unit/ApiBoundaryTest.php + `composer test:api-snapshot:update`).
9. **Arch-тесты**: pest `arch()->preset()->php()/->security()`, strict_types везде, «contracts are interfaces», «models extend Model», «no dd/dump» (azguard/tests/ArchTest.php).
10. **Config-дисциплина**: typed static Config-класс поверх `config()` (azguard/packages/core/src/Configuration/Config.php, vaulter/packages/core/src/Support/Config.php); никаких closures в публикуемом конфиге; swappable-классы и панели — FQCN-строки.
11. **Точки расширения**: (а) config-swappable интерфейс→FQCN; (б) container tags с тегом-константой класса для мультиреализаций (azguard GRANT_SOURCES_TAG); (в) Manager/driver по ключу с fail-loud null-driver в production (vaulter/packages/core/src/Access/HostRoleDriverManager.php); (г) `Testing/`-фейки для консьюмеров + swap-тесты как гарантия seam.
12. **Publish-теги**: `<package>-config`, `<package>-migrations`, `<package>-views`, `<package>-translations` (kebab, префикс имени пакета); собственные миграции ядра — `loadMigrationsFrom`/`discoversMigrations`, публикация опциональна; стабы генераторов в `packages/*/stubs/<домен>/*.stub` + make-команды (azguard MakeGuardPanelCommand, vaulter MakePanelCommand).
13. **Тесты**: Pest 4 + Testbench, sqlite :memory: — базовая лента; вариантные бутстрапы (фича OFF, другой драйвер, id-strategy, broken-boot) — отдельные top-level папки со своим TestCase, маппинг в `tests/Pest.php` (vaulter/packages/core/tests, vaulter/tests/Pest.php); сетевые seams фейкуются в setUp. DB-матрица pgsql/mysql отдельным CI-job (azguard/.github/workflows/tests.yml).
14. **CI-гейты**: tests (матрица PHP×Laravel×stability + testbench include-пин), static-analysis (phpstan/larastan 2.x), code-style (pint), type-coverage (`--type-coverage --min=98..100`), mutation (`pest --mutate --min=95`), split; агрегатор `composer check` для локального прогона всех гейтов (azguard/composer.json scripts).
15. **Документация**: VitePress `docs/` с `guide/` (installation, quick-start, per-domain), `reference/` — зеркало публичного API (contracts/facade/events/commands/configuration), `adr/` с index, RU-зеркало + parity-гейт (azguard `composer docs:parity`); корневые README / CHANGELOG (git-cliff) / UPGRADING / RELEASING / SECURITY / CONTRIBUTING.
16. **Честность недоделок**: незавершённые hooks помечаются `@unimplemented` с ссылкой на план вместо тихого no-op (vaulter StoragePanelProvider.php).
