# R — Внешний ресерч (2026-09-26)

Инструменты: perplexity-web (search, search_deep), context7 (`/websites/laravel_13_x`,
`/websites/packages_tools_testbench`). Маркер: `RAG:✅` — подтверждено первичным источником в
ответе; `[VERIFY]` — исполнитель фазы обязан перепроверить перед опорой (версии меняются).
Сырые ответы поисковиков — провенанс, не доказательство.

## R-01 Поддержка платформ

| Версия | Bug fixes до | Security до | Статус на 2026-09 |
|:--|:--|:--|:--|
| Laravel 11 | 2025-09-03 | 2026-03-12 | **EOL** |
| Laravel 12 | 2026-08-13 | 2027-02-24 | security-only |
| Laravel 13 | Q3 2027 | 2028-03-17 | active |
| PHP 8.3 | 2025-12-31 | 2027-12-31 | security-only |
| PHP 8.4 | 2026-12-31 | 2028-12-31 | active |
| PHP 8.5 | 2027-12-31 | 2029-12-31 | active |

Источники: laravel.com/docs/releases, php.net/supported-versions. RAG:✅ [VERIFY перед P01].
Инструменты: Pest 5 требует PHP ≥8.4; Roave BC Check 8.22 требует PHP 8.4/8.5; deptrac 4.7 — PHP 8.2+.
**Вывод для Q-PLATFORM:** 1.0 целится в Laravel `^12.0|^13.0`; PHP floor `^8.4` (рекомендация:
все dev-инструменты требуют 8.4, 1.0 выйдет в период, когда 8.3 уже security-only; property
hooks / asymmetric visibility полезны для публичных DTO).

## R-02 BC-контроль: roave/backward-compatibility-check

- 8.22.0, PHP ~8.4|~8.5. Анализирует composer-autoloaded sources проекта, в котором запущен →
  в монорепо запуск **per package** из каталога пакета с явным `--from=<tag>`; CI `fetch-depth: 0`.
- `@internal` **не исключается** автоматически (issue #160); есть только baseline regex. Надёжный
  способ — держать internal вне BC-обещания через собственный классификатор + baseline, либо
  физически отделить internal namespace и игнорировать его regex-ом `#\\Internal\\#`.
- Формат `--format=github-actions`.
Источники: packagist.org/packages/roave/backward-compatibility-check, github Roave/BackwardCompatibilityCheck. RAG:✅

## R-03 Границы пакетов/слоёв

- PHPStan ≥2.1.13 + bleedingEdge: использование `@internal` запрещено только **вне top-level
  namespace** объявления (`Chatom\…`). Все наши пакеты под `Chatom\` → PHPStan межпакетную
  границу не защитит. RAG:✅ phpstan.org/writing-php-code/phpdocs-basics
- deptrac/deptrac 4.7.2 (2026-09-15, активен) — слои/коллекторы, отчёт нарушений, графы.
- shipmonk/composer-dependency-analyser — unused/shadow/misplaced composer-зависимости (не слои).
- pestphp/pest-plugin-arch — `toOnlyBeUsedIn()`, `toOnlyUse()`; Pest 5 → PHP 8.4.
**Вывод:** расширить существующий `tests/Arch/Support/ArchitectureGateScanner.php` (он уже
знает allowlists ADR-0004) до модели «FQCN → пакет → слой(api|spi|internal)», добавить
composer-dependency-analyser per package. deptrac — опция, если scanner станет неподъёмным
(решение внутри P01, не владельца).

## R-04 Laravel package mechanics (context7, Laravel 13 docs)

- `loadMigrationsFrom()` (грузить) vs `publishesMigrations()` (публиковать с обновлением
  timestamp). Миграция может задать `protected $connection`.
- `ServiceProvider::optimizes(optimize: 'pkg:optimize', clear: 'pkg:clear-optimizations')` —
  хук в `php artisan optimize`/`optimize:clear` → место для `chatom:optimize` (кэш
  скомпилированных definitions/плагинов/pipeline-графа).
- `APP_PREVIOUS_KEYS` — graceful rotation для `encrypted` cast (дешифрует предыдущими ключами).
- Testbench: `WithWorkbench` + `testbench.yaml`, `workbench_path()`, `RefreshDatabase` запускает
  миграции провайдеров пакета → основа per-package test suites.
RAG:✅ laravel.com/docs/13.x/packages, /migrations, /encryption; packages.tools/testbench.

## R-05 Миграции для множества «пространств» и плагинов

- Один канонический упорядоченный набор миграций на компонент; исполняется против каждой
  connection/schema. Laravel `migrations` — журнал; собственный журнал только если нужны
  checksum/plugin id/состояние — и тогда не держать две независимые истины.
- Плагины вносят обычные неизменяемые миграции; уникальные имена с префиксом vendor/plugin;
  детерминированный порядок (зависимости → id), не порядок файловой системы.
- Историческая миграция не должна зависеть от текущего config/флагов/mutable сервисов.
- Удаление плагина не должно молча дропать данные — отдельная reviewed-политика.
- Для PostgreSQL schemas в одной БД журнал должен быть изолирован по schema.
- Прод-восстановление — forward fix; expand–migrate–contract.
Источники: laravel.com/docs/12.x/migrations, v4.tenancyforlaravel.com/migrations, spatie multitenancy v4. RAG:✅

## R-06 Gapless per-channel position в PostgreSQL

- `UPDATE channels SET n = n + 1 … RETURNING` + INSERT в одной короткой транзакции — корректно,
  без дыр при rollback; сериализует запись **в одном канале** (потолок throughput канала).
- Sequences: дыры при rollback; advisory locks: та же сериализация; block allocation — дыры.
- Держать транзакцию минимальной: никакого I/O/сети/fan-out под локом (у нас side effects —
  `afterCommit`, ок).
- Мониторить lock waits; для «горячего» канала честные варианты — ослабить gapless или single writer.
Источник: postgresql.org/docs/current/explicit-locking.html. RAG:✅

## R-07 Standard Webhooks 1.0

- Заголовки `webhook-id`, `webhook-timestamp` (unix s), `webhook-signature` (`v1,<base64
  HMAC-SHA256>` списком через пробел; `v1a,` — Ed25519).
- Подписывается `"{id}.{timestamp}.{raw_body}"`. Ротация: несколько подписей в одном заголовке.
- Получатель: окно timestamp, constant-time compare, дедупликация по `webhook-id`.
- PHP reference: `standard-webhooks/standard-webhooks` 1.0.2. Adopters: OpenAI, Anthropic,
  Svix, Supabase, Kong, Twilio…
Источник: github.com/standard-webhooks/standard-webhooks spec. RAG:✅
**Вывод для Q-WIRE:** рекомендация — Standard Webhooks v1 как формат подписи; chatom-специфичные
поля (`destination_revision`, `key_version`) — дополнительными заголовками `chatom-*`.

## R-08 Event envelope и схемы

- CloudEvents 1.0: `specversion/id/source/type/time/datacontenttype/dataschema/data`;
  версия payload — через `dataschema` (иммутабельный URI) и/или новый `type` при breaking.
- AsyncAPI 3 — документирование каналов/операций (HTTP webhooks + WebSocket).
- JSON Schema + producer/consumer contract tests; `additionalProperties: false` ломает
  аддитивную эволюцию на стороне потребителя — не закрывать объекты в публикуемых схемах.
- SDK: typed models для стабильных версий + raw/unknown path; не рвать SDK на неизвестном типе.
Источники: cloudevents spec v1.0.2 + primer, asyncapi 3.0.0 spec, json-schema.org. RAG:✅

## R-09 OpenAPI для REST

- Scramble генерирует OpenAPI 3.1 из кода — описывает «случайное» поведение; для долгоживущего
  контракта предпочтителен contract-first spec + CI-валидация ответов.
- Spectator — assertValidRequest/Response; поддержку 3.1 проверять. [VERIFY]
**Вывод:** у нас уже есть contract-first `openapi.json` + `HttpSchemaContractTest` → развивать его,
Scramble не добавлять.

## R-10 Octane / long-lived workers

- «Persist definitions; scope context»: singleton только с immutable данными; request/job-контекст —
  `scoped()`; static mutable state запрещён; не захватывать request/config repository в
  конструкторах singleton.
- Тест: два lifecycle в одном процессе без утечки; реальный Octane smoke для релиза.
Источники: laravel.com/docs/12.x/octane, /container, /queues. RAG:✅

## R-11 Монорепо → read-only split repos

- `symplify/monorepo-builder` (синхронизация версий/зависимостей), `splitsh-lite` (subtree split),
  `danharrin/monorepo-split-github-action` v2.4.x (готовый Action; так публикует Filament).
- Split — вопрос дистрибуции, а не разработки; монорепо остаётся источником истины.
RAG:✅ github.com/symplify/monorepo-builder, github.com/danharrin/monorepo-split-github-action

## R-12 JS колоцированный с PHP-пакетом (доп. исследование по брифу №2)

- Экосистема показывает два паттерна: (а) Laravel-hosted assets внутри Composer-пакета
  (Filament/Nova/Statamic: prebuilt `dist` + регистрация ассетов хостом); (б) обычная npm-библиотека
  для импорта во фронтенд-приложение (Inertia adapters, Spatie media-library-pro: Vue/React
  компоненты как npm-пакеты).
- Колокация исходников `packages/<pkg>/js` + корневой **pnpm workspace** (один lockfile,
  `workspace:` протокол) — нормальная практика; workspace — только для разработки.
- Не импортировать из `vendor/` как из npm-пути (это не контракт резолюции JS), кроме явно
  задокументированного и протестированного Vite-сценария.
- Один npm-пакет на компонент с **headless core + подпутями адаптеров**: `@scope/voice`,
  `@scope/voice/vue`, `@scope/voice/react`; `peerDependencies` + `peerDependenciesMeta.optional`
  для vue/react; framework runtime — external, не бандлить.
- Renderer registry на стороне UI-кита: плагин регистрирует renderer по slug узла; дубликат —
  ошибка, политика замены явная.
- Проверка артефакта: `publint`, `attw --pack .` (are-the-types-wrong), `npm pack --dry-run`.
- Composer dist без JS: `.gitattributes export-ignore` для `js/`, `package.json`, lock/tsconfig.
- Версии Composer и npm: lockstep упрощает матрицу, если UI и backend меняются вместе
  (Filament-подход); иначе — явная таблица совместимости.
Источники: filamentphp.com/docs/5.x/advanced/assets, statamic.dev/addons, nova.laravel.com/docs/v5,
inertiajs.com/docs/v2, spatie.be/docs/laravel-medialibrary-pro/v6, tsup.egoist.dev, publint.dev,
docs.npmjs.com. RAG:✅
