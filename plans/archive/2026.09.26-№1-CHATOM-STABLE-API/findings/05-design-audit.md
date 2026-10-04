# Независимый повторный design audit — 2026-09-27

**Вердикт: RED**. Осталась одна Major-находка DA-05/R1: исполнимый запуск DB suites и обязательный preflight в P01. DA-01–DA-04 исправлены в проверенной границе дизайна. Исполнение плана не открыто.

План: `2026.09.26-№1-CHATOM-STABLE-API`. Точный finished fingerprint:
`9464396afb0117723df73ee64a6e67d170ef73b95df9fc7e9c3c56f684d4e46a`.
Scope: P00–P07, все 47 items, граф зависимостей, Inputs, 32 admissions execution-sheet, фактический `compile_batch_routing`, изменения после исходного RED.
Автор проверки: независимая native Codex session `01a0e209-7181-7cc1-91e6-4e93db5841fc`, `gpt-6-astra/xhigh`.
Официальный `task.route_evidence_codex capture` подтвердил `provider-thread-state / codex-turn-context-v1`; [route](../artifacts/design-reaudit-2026-09-27/route-evidence.json).
Author session remediation: `01a0e1e7-d82b-7ab2-b623-6da3222c7084`.

Это один ограниченный read-only аудит. Продукт, authored design, execution statuses и исходные материалы RED не исправлялись.
Новые материалы: [verification.json](../artifacts/design-reaudit-2026-09-27/verification.json), [README](../artifacts/design-reaudit-2026-09-27/README.md).
Канон: `/home/vostrikov/projects/packages/swissknifeman/packages/task/scripts/plan-work.py` и `lib/task`; использован `python3`.

## DA-05/R1 · Major · DB wrapper не достигает suites; preflight остаётся прозой

**Exact owning item: P01.4**; согласованные носители окружения P01.1/P01.5 и потребители P06/P07. Это остаток исходной DA-05, не требование реализовать будущие product suites во время дизайна.

В [research/P01-design.md:25](../research/P01-design.md#1-окружение-исполнения) `$PHP84` уже заканчивается Docker image `chatom-test-php84`.
Runbook P01.4, строка 263, дописывает к нему:

```bash
$PHP84 -e DB_CONNECTION=mysql -e DB_HOST=127.0.0.1 -e DB_PORT=3306 -e DB_DATABASE=chatom_test -e DB_USERNAME=chatom -e DB_PASSWORD=secret vendor/bin/pest --log-junit=var/mysql84.xml
```

1. `-e` после image — аргумент контейнерного процесса, а не Docker env. Независимо выполнен **точный post-image suffix** на образе фактической remediation-сборки, в собственном контейнере без сети и mounts. Exit **1**, вывод: `Could not open input file: DB_CONNECTION=mysql`. Entry point добавляет `php`, поэтому Pest вообще не вызывается. [Лог](../artifacts/design-reaudit-2026-09-27/da05-docker.log), [Config.Cmd / exit / isolation](../artifacts/design-reaudit-2026-09-27/da05-container-inspect.json), [check-results](../artifacts/design-reaudit-2026-09-27/check-results.json).
2. Даже после перестановки env-флагов этот runbook использует `127.0.0.1`/3307, тогда как §1 предписывает private network, aliases `postgres`/`mysql`, без published ports. Внутри PHP-контейнера loopback не является DB-контейнером. `TEST_NETWORK` нигде не присваивается исполнимой командой; `chatom_<run>_test` из §1 и фиксированный `chatom_test` из runbook не связаны одним набором параметров.
3. В §1, строки 30–33, preflight сформулирован требованиями; готового скрипта/вызова нет. В [CI examples](../artifacts/P01-design/examples.md), строки 667 и 684–691, PostgreSQL содержит комментарий «PDO preflight research §1 до suite», а MySQL после Composer сразу запускает Pest. Ни проверка доступных PDO drivers, ни SELECT 1, ни проверка фактического имени `_test` БД перед suites не вызваны. Поиск по нормативному P01 code/dossier/examples сохранён в `da05-source-evidence.log`.

**Последствие:** штатный локальный DB runbook завершается до suites; CI не исполняет предписанный защитный preflight. Remediation-пробы работали с другими корректными командами и своим bootstrap, поэтому их GREEN не доказывает исполнимость опубликованного wrapper.

**Что исправлено и не оспаривается:** новый P01 Dockerfile действительно содержит `libpq-dev`, оба PDO extensions и Composer. Его SHA совпадает с `authored-code-sha256.json`; фактический build log заканчивается успешным export образа `sha256:bbfd84a9a540733b4d4733ceef8e03e10b81592f48a12c8db99261f830608115`. Независимый no-network запуск того же image показал PHP 8.4.25 и `["sqlite","mysql","pgsql"]`, exit 0. Реальные отдельные PG17.11/MySQL8.4.9 connection/SELECT 1 evidence автора проверены и переиспользованы. Build/driver/connection evidence не утверждает, что future suites исполнены.

**Точная граница ремонта для отдельной author session:** дать один исполнимый рецепт/скрипт с определёнными `TEST_NETWORK` и всеми `DB_*`; env-флаги должны предшествовать image, host должен соответствовать собственной сети/alias, имя БД — выбранной `_test` БД. Реализовать и вызвать общий preflight до DB suites локально и в CI; выход preflight ≠ 0 прекращает запуск. Синхронизировать P01.1/P01.4/P01.5, dossier и examples, не менять unrelated design. Достаточны запуск exact wrapper до проверочного suite-marker и негативный контроль, что marker не достигается при провале preflight, плюс реальные driver/connection checks. Реализация future product suites для закрытия этой design-находки не требуется.

**Owning design continuation:** `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P01` с payload «только DA-05/R1, owning P01.4, согласованные environment carriers; затем finish». Это рекомендация root для уже авторизованной отдельной author session; аудитор её не выполняет. После изменения fingerprint потребуется новый независимый audit по исходному owner authorization. У текущего run нет второго прохода.

## Вердикт по каждому исходному DA

| DA | Вердикт в этом run | Независимая проверка и существенные пределы |
|:--|:--|:--|
| DA-01 | GREEN / resolved | Реальные P04 `SpaceTransactions`, `SpaceDefinitions`, P06 `OperationTransactions`, `ConnectionSpaceTransactions` и `OperationRunner` совместимы. Public `afterCommit(SpaceId, Closure)` разрешает space через definitions; internal `afterCommitOnConnection(string, Closure)` принимает connection. Fresh `dual-port-runner.php sqlite`, exit 0: space ≠ connection, default connection неизменен, оба порта, outer commit/rollback, nested savepoint rollback, callback без tx; дополнительно реальный runner проходит outer commit/rollback, persist exception и standalone commit. Registry/stages — fixtures, future Space использует alias существующего Panel; adapter, runner и Laravel transactions настоящие. Независимые root PG/MySQL dual-port logs скопированы, повтор чужих DB/containers не выполнялся. |
| DA-02 | GREEN / resolved | B07-C теперь required, exact P07.3+P07.4, route max implementation/xhigh/full. Реальный `admit_batch([P07.3])` и `[P07.4]` → `BATCH_REQUIRED`; пара → `ALLOW` только по membership. Scope/Excluded/Files/Validation обоих items, phase dependencies, runbooks, Routing и sheet требуют всего diff/union Validation до первого закрытия. Inputs обоих читают общий P07.2.state и peer spec, а не already-closed peer state. Удаление legacy consumers входит в общую группу, grep без исключений, fresh paths: core/audit 000001–000010 → attachments 000101 → webhooks 000201/202 → poll 000301/302; forum sync 000401–000415. PG/MySQL FreshMigrationOrderTest и единая зелёная граница остаются execution obligations. Product migration не выполнялась. |
| DA-03 | GREEN / resolved | Независимо прочитана вся цепочка recorder → inspector → comparator → doctor → repair command/journal. Recorder сохраняет параметры Blueprint; full type и CHECK definition/enforcement читаются inspector и сравниваются. Fresh SQLite `schema-independent.php`, exit 0: реальная inspection, positive integer repair пишет ровно одну миграцию; unprovable varchar length → `repair_refused`, command exit 1, журнал неизменен. Fresh synthetic PG/MySQL full-type fixtures на реальном recorder/comparator ловят same-type length, decimal scale, datetime precision, unsigned, same-name CHECK literal/operator drift. Узкая CHECK grammar отказывает для strings/casts/boolean expressions; functions/triggers отказывают даже при одинаковом тексте. Реальные server-side PG/MySQL length/CHECK/command/journal прогоны автора переиспользованы после проверки 154 source/probe hashes; свежие серверные прогоны аудитор не делал. Conservative refusal принят; defaults вне контракта. |
| DA-04 | GREEN / resolved | SHA exact `check-clients.sh` = `d480493e37b294133ca79343248896fca885a625e57067346ca9e1c6b883b829`, совпадает с root canonical-results. Оба canonical root scratch Git checkout без dist, с shared fixtures: Node22.23.2 и Node24.12.0, exit 0, по 278 tests (число перепроверено по логам). Проверен dependency graph manifests: client/vue/poll/voice/forum/react/widget/playground перед typecheck/test; local и CI вызывают один скрипт. P02.7 сохраняет entrypoint и topo build/playground после pnpm-переезда. npm не переустанавливался. Первый clients-only прогон без fixtures — исправленная setup ошибка, не product failure. |
| DA-05 | RED / partially repaired | Build recipe и actual drivers/isolated connection доказаны; остаточная Major DA-05/R1 выше. Полные suites не требовались и не заявлены исполненными. |

## Весь план и сохранность

- `plan-work.py design-gate` до аудита: `PLAN_DESIGN_AUDIT_MISSING` с точным текущим fingerprint; найден matching последний `finalize-design --finish` journal event. Это ожидаемое состояние после ремонта.
- `plan-lint`: **OK, 0 ошибок, 0 предупреждений**. Все 47 контрактов собраны canonical runtime. `compile_batch_routing` против exact one-row-per-admission sheet: **32 rows, 47 items ровно один раз**, class/effort/review = максимум членов. [routing-verification](../artifacts/design-reaudit-2026-09-27/routing-verification.json).
- Phase graph P00 → … → P07 согласован; сохранён специальный порядок P01.5 → P01.4, P02.5 перед P02.3/4, P04.1 → .3 → .2 → .6 → .4 → .5. Все 22 state-producer edges направлены вперёд; atomic P07.3/P07.4 не требует закрытия внутреннего producer. [dependency-graph](../artifacts/design-reaudit-2026-09-27/dependency-graph.json), [Inputs](../artifacts/design-reaudit-2026-09-27/inputs-and-dependencies.json).
- Dry bundle model проверен для всех 47; отсутствующие future outputs сохранены как readiness limits, без фиктивных файлов или GREEN producers. Dry model success сам по себе не допускает execution. Все **47 statuses = Not started**, attempt 0. Ни один item не закрыт.
- Неизменный исходный аудит и проверенные ранее unaffected design-факты переиспользованы; fresh probes направлены на DA01–05 и changed risk. P06/P07 worked examples свежо выполнены, exit 0 и byte-match их текущим `.out`; P05 неизменный evidence исходного аудита переиспользован.
- `original-sha256.json`: **14/14 byte-identical** — findings/03 и весь original audit artifact tree. Продукт и весь ранее существовавший authored design сравниваются с начальным снимком (1932 paths); разрешены только новый findings/evidence, audit journal/status/handoff. [final-checks](../artifacts/design-reaudit-2026-09-27/final-checks.json).

## Delivery и ограничения

В journal через `task.journal` записывается `audit-red`, action `return-owning-continuation`, scope_class `P01.4`, recovered=false, terminal=false, exact текущий fingerprint. GREEN не записывается. После записи design gate должен возвращать `PLAN_DESIGN_AUDIT_NOT_GREEN`.

Runtime запрещает **автоматический** design-phase handoff к уже детализированной unfinished фазе (`PLAN_DESIGN_NOT_NEEDED`); его функция прямо исключает explicit owner revision из этого запрета. Поэтому shared receipt сохраняет `manual` передачу root → author в рамках **уже данного** owner authorization, без нового запроса согласия и без запуска product execution. Exact design command и ремонт указаны выше. Ложное `owner-requested-new-session` в прежнем handoff заменяется одним audit-owned continuity reconciliation на `continue-root / authorized-scope-complete`; authored remediation report и старые evidence не редактируются.

Composer product suites, PHPStan/Rector, новые migration-order tests и реальный CI не запускались: implementation ещё Not started. PHP8.5/PG18/MySQL9.7 — execution matrix obligations. PG/MySQL schema negative evidence повторно прочитано и hash-validated, но это reuse авторских реальных прогонов, не fresh независимый server run; свежая независимая реальная DB проверка — SQLite. Arbitrary SQL equivalence не заявлена. Два созданных аудитором Docker probe containers завершены, без сети/volumes; чужие контейнеры/БД не запускались. Initial `--rm` probe был отклонён local safe-dirs hook до запуска, заменён на безопасный запуск без удаления; остановленные собственные containers сохранены как evidence. Ошибка конструкции SchemaObject в первом audit-only synthetic probe исправлена в самом probe; authored design не менялся.
