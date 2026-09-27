# Независимый аудит дизайна PLAN2 — 2026-09-27

РЕЖИМ: `task:plan-audit design`; read-only для продукта и проверяемого дизайна.
ВХОД: `finalize-design --finish` от 2026-09-27, journal event `06:24:24Z`.
СКОУП: P00–P07, 47 items, зависимости, 32 строки execution-sheet, связанные досье и примеры.
НЕ ТРОГАТЬ: продуктовый код, контракты items, принятые решения, PLAN3, статусы исполнения.

**Вердикт: RED.** Пять Major-находок требуют исправления дизайна. Исполнение не открыто.
Автор аудита: Codex `gpt-6-astra/xhigh` (provider-attested route — в evidence).
Проверенный fingerprint: `64bda0657934c25417ce06e38a29eea95bee3defdcf519908f55f5b6b609bea6`.

## DA-01 · Major · Несовместимые контракты afterCommit

**Владелец:** P06.2; согласование порта P06.1 и SPI P04.4.

[ConnectionSpaceTransactions.php](../artifacts/P06-design/code/packages/core/src/Spaces/Internal/Services/ConnectionSpaceTransactions.php),
строки 25, 37: класс реализует `SpaceTransactions, OperationTransactions`, но объявляет
`afterCommit(SpaceId $space, Closure $callback)`. Реальный
[OperationTransactions](../artifacts/P06-design/code/packages/core/src/Operations/Internal/Pipeline/Contracts/OperationTransactions.php)
требует `afterCommit(string $connection, Closure $callback)`; `OperationRunner::run()` передаёт строку соединения.
SPI из P04 (`artifacts/P04-design/examples.md:542`) требует SpaceId. Это разные идентификаторы, а не только разные PHP-типы.

**Воспроизведено:** `php artifacts/design-audit-2026-09-27/reproduce-after-commit.php` из каталога плана
завершается exit 255 с `Declaration ... must be compatible ...`. Загружаются реальные файлы дизайна;
пустая заглушка второго SPI только позволяет проверить первый без будущего дерева P04.
Рабочий пример P06 проходит, поскольку использует собственную fake-реализацию порта и не загружает этот адаптер.

**Последствие:** предписанные биндинги P06.2 не могут загрузиться; обязательная Validation невозможна.
Нарушен контракт P06.2 о единственной реализации двух портов (`examples.md:157–159`).

**Исправление дизайна:** развести имена методов/адаптеры либо задать совместимый контракт с явной
семантикой space → connection; синхронизировать вызовы и добавить проверку реальной реализации обоих интерфейсов.
**Продолжение:** `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P06`.

## DA-02 · Major · P07.3 удаляет зависимости ещё не переведённых companions

**Владелец:** P07.3/P07.4 и их граница приёмки.

[P07.3](../phases/P07/P07.3.md), строки 12–20: удаляются `ChatomSchema`, `IdStrategyResolver`,
`Schema\Contracts\IdStrategy`, старые миграции core; companion-сайты явно исключены до P07.4.
В то же время строки 64–66 требуют зелёные integration/full/per-package/golden suites до завершения P07.3.
Execution-sheet размещает P07.3 отдельно, перед admission P07.4–P07.6.

**Доказательство:** собственный `artifacts/P07-design/facts/legacy-schema-refs.tsv` относит вызовы
`IdStrategyResolver` в `PollTables`, `ForumTables`, `ForumVoteTables`, `ForumTrustTables`, `ForumSearchTables`
к P07.4. Старые миграции poll/webhooks используют `ChatomSchema`; P07.4 runbook удаляет их только своим шагом 2.
При fresh installation эти миграции сохраняются рядом с новым core baseline от `2026_10_01`,
а их исходные timestamps — 2024/2026-06. Их выполнение встретит удалённый helper и/или ещё не созданные core-таблицы.
Это статически установленный конфликт порядка; полный будущий suite не запускался.

**Последствие:** P07.3 нельзя принять по собственным критериям, не выполняя исключённую из него P07.4.
Перечисление оставшихся ссылок в Completion Notes не устраняет ошибки загрузки/миграции.
Нарушены `plan.md §2` (зелёные проверки после каждого item) и P07.3 Validation.

**Исправление дизайна:** спроектировать исполнимый переход: перенести зависимые замены в общую границу
приёмки либо сохранить старый механизм до перевода всех потребителей и удалить его после этого.
Согласовать Scope, Validation, порядок и execution-sheet; не принимать промежуточный сломанный suite как GREEN.
**Продолжение:** `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P07`.

## DA-03 · Major · Repair может записать применённый шаг при отличающейся схеме

**Владелец:** P07.5, модель сравнения из P07.1.

[RecordingSchemaWriter.php](../artifacts/P07-design/code/packages/core/src/Schema/Internal/Services/RecordingSchemaWriter.php):
`apply()` сохраняет только `type` и `nullable`, теряя длину/точность и прочие параметры типа;
`createObject()` сохраняет только имя и вид объекта.
[SchemaComparator.php](../artifacts/P07-design/code/packages/core/src/Schema/Internal/Services/SchemaComparator.php):
сравнивает только `type_name`, nullable и имя/вид CHECK/trigger/function.
[SchemaInspector.php](../artifacts/P07-design/code/packages/core/src/Schema/Internal/Services/SchemaInspector.php)
также выбирает только имена ограничений, без их выражений.

**Воспроизведено на синтетическом introspection-входе реального comparator:** для ожидаемого
`actor_id varchar(64)` фактический `varchar(1)` даёт **0 findings**; контрольная замена на integer даёт 1.
Команда: `php artifacts/design-audit-2026-09-27/reproduce-schema-comparison.php` из каталога плана.
Дополнительный статический сценарий: заменить CHECK на `CHECK (true)`, сохранив имя — recorder/inspector
представляют оба определения одинаково. Реальная БД в этой проверке не использовалась.

**Последствие:** `SchemaDoctor::repairStep()` возвращает имя миграции при пустом списке findings,
и `SchemaRepairCommand` пишет её в журнал. После ложного подтверждения дальнейший `migrate` пропустит шаг;
длинные actor ids не помещаются, а ослабленное ограничение пропускает недопустимые значения.
Это противоречит P07.5 Implementation Rules: объекты должны совпадать **точно**, иначе `repair_refused`.
Явно исключённые планом default-значения не являются основанием этой находки.

**Исправление дизайна:** сохранять и сравнивать существенную форму типов и определений ограничений;
если точное сопоставление неподдерживаемо — отказывать в repair. Добавить негативные кейсы с тем же
типом/именем, но другой длиной или выражением, на поддерживаемых СУБД.
**Продолжение:** `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P07`.

## DA-04 · Major · Чистый JS job P01 запускает проверки до сборки зависимостей

**Владелец:** P01.4; быстрый цикл P01.5 использует ту же команду.

[examples.md P01](../artifacts/P01-design/examples.md), строки 694–703: после `npm install`
предписан `typecheck && test && build`. В `clients/package.json` команды идут по workspaces
`client, forum, vue, poll, ...`; exports/types соседних пакетов указывают в `dist`.
В новом checkout `dist` ещё нет. Даже перестановка `build` первой не исправляет порядок forum до vue/poll.

**Доказательство переиспользовано:** `research/P00-design.md §3.5`, F-P00-01 уже содержит
воспроизведённые `TS2307 Cannot find module '@chatom/vue'` из чистого состояния и рабочий
топологический порядок `client vue poll voice forum react widget playground`.
Исходные manifests подтверждают зависимость forum → vue/poll и отсутствие предварительной сборки.
Повторная установка npm для этого аудита не выполнялась.

**Последствие:** новый обязательный CI job останется RED до P02.7, хотя P02 должен стартовать
с зелёной страховочной сеткой P01. Временный npm-порядок не определён, а pnpm-исправление находится позже.

**Исправление дизайна:** дать P01 конкретную сборку workspace-зависимостей в топологическом порядке
перед typecheck/test; тот же порядок использовать в локальном цикле, затем заменить его pnpm в P02.7.
Проверка исправления — новый checkout без `dist`, обе заявленные версии Node.
**Продолжение:** `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P01`.

## DA-05 · Major · Обязательные PG/MySQL проверки используют образ без PDO-драйверов

**Владелец:** окружение P01 до P01.5/P01.4; потребители P06/P07.

[P01 dossier](../research/P01-design.md), строки 27–35: все PHP-команды идут через `chatom-php84`,
построенный из P00 Dockerfile; рядом запускаются PostgreSQL/MySQL.
[Dockerfile](../artifacts/P00-design/code/P00/env/Dockerfile) устанавливает `zip intl bcmath` и pcov,
но не `pdo_pgsql`/`pdo_mysql`; производный образ или шаг установки этих драйверов в P01 не задан.

**Внешняя предпосылка проверена:** официальный
[Dockerfile PHP 8.4 CLI](https://raw.githubusercontent.com/docker-library/php/master/8.4/trixie/cli/Dockerfile)
собирает PDO SQLite, но не PDO PostgreSQL/MySQL. `mysqlnd` сам по себе не является PDO MySQL.
Сохранены источник, время получения и SHA-256 в evidence. Сборка Docker/подключение к БД в аудите не выполнялись.

**Последствие:** даже при работающем Docker daemon локальные обязательные PG/MySQL прогоны P01
не смогут открыть соединение (`could not find driver`). Прописанный в CI `setup-php pdo_mysql`
не меняет локальный контейнер. Это не зафиксированный риск доступа к Docker, а неполный рецепт окружения.

**Исправление дизайна:** добавить в P01 воспроизводимый тестовый образ с обоими PDO-драйверами
и необходимыми системными библиотеками; до suites проверять `PDO::getAvailableDrivers()` и соединения
с отдельными `_test` БД. P00 measurement-only образ можно сохранить.
**Продолжение:** `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P01`.

## Покрытие и границы доказательств

| Область | Что проверено | Результат |
|:--|:--|:--|
| Формальный дизайн | `plan-lint`; текущий finish/fingerprint; 47 item-контрактов, 8 phase carriers | lint OK, finish актуален |
| Routing / execution-sheet | фактический `task_contract.compile_batch_routing`; каждый из 32 запусков, состав, команда, max route/review; все 47 items ровно один раз | совпадают |
| Зависимости | все phase DoR/Dependencies; внутриплановый порядок P00→P07, перестановки P01/P02/P04; производители/потребители выбранных удаляемых API | DA-02; структурный граф без цикла |
| P00 | evidence-only граница, каталог, glossary, reconciliation; F-P00-01 и измеренные факты | использованы как baseline; измерительный suite не перезапускался |
| P01 | harness, quality/ownership/golden gates, CI, support matrix | DA-04/05 |
| P02/P03 | package/namespace/config seams, перенос тестов/JS, карты и glossary, граница с P04 | новых доказанных Major не выявлено; массовые переносы не выполнялись |
| P04/P05 | Api/Spi классификация, views/errors/actors, typed config, cache/lifecycle, входы P06/P07 | P05 worked example: 31 строка, точное совпадение |
| P06 | SPI/runner/transactions/receipts, compiler, side effects, матрица | 353 строки worked example совпали; DA-01 воспроизведён отдельно |
| P07 | schema/compiler/migrator/doctor/repair, baseline, переход companions | 141 строка worked example совпала; DA-02/03 |
| PLAN3 | D33: фазы вынесены, преемник ждёт PLAN2.P07; публикация отдельно | граница учтена; дизайн PLAN3 не аудировался |

Зелёные worked examples проверяют отдельные модели/фейки и не доказывают интеграцию будущего продукта.
Composer/client/DB suites не запускались: это аудит дизайна до исполнения, а не подтверждение готовой реализации.
Внешние версии из прежних research captures целиком заново не проверялись; новые выводы опираются
на код репозитория и указанный первичный источник PHP image.

## Передача результата

Сначала ремонт дизайна P01 (DA-04/05), затем P06 (DA-01), P07 (DA-02/03), обновление затронутых
execution-sheet/досье/примеров, `finalize-design --finish`, новый design audit текущего fingerprint.
В рамках этого аудита successor не исполняется, продукт и проверяемый дизайн не исправляются.
Журнал получает `audit-red` с исходным fingerprint; состояния всех items остаются `⬜ Not started`.

**Ограничение передачи через Task:** `plan_delivery` отклонил автоматический `design-phase` на P01:
`PHASE_REENTRY_UNJUSTIFIED: PLAN_DESIGN_NOT_NEEDED`. В текущем runtime
`validate_design_handoff_target()` запрещает generated Next на любую полностью детализированную
незавершённую фазу, не учитывая RED design audit; его docstring отдельно исключает явный запрос
владельца на правку плана. Переход к `plan-exec` также не подходит: design gate остаётся RED.
Поэтому handoff сохраняет `manual`: явно запросить правку дизайна P01 по DA-04/05.
Команды продолжения выше описывают необходимые следующие действия, а не допущенный автоматический запуск.
Это отдельное ограничение runtime, не шестое замечание к дизайну Chatom; Task dependency не изменялась.
Отказ и исходная рекомендация сохранены в `delivery-rejection.json`.

Evidence: `artifacts/design-audit-2026-09-27/verification.json`, `reproduce-*.php`, логи,
attested route, `continuation.json` и `handoff-receipt.json`.
