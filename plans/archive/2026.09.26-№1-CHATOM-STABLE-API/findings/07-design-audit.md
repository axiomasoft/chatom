# Независимый design audit после round2 — 2026-09-27

РЕЖИМ: `task:plan-audit design`, независимый read-only аудит.
ВХОД: round2 `finalize-design --finish`, findings/06, /05 и original /03.
СКОУП: P00–P07, 47 items, 32 admissions; fresh probes изменённого DA05/FK риска.
НЕ ТРОГАТЬ: продукт, authored design, execution statuses и historical captures.

**Вердикт: GREEN**. DA05/R1 и дополнительный DA03/FK закрыты в проверенной границе.
Material RED не воспроизведён. Это допуск finished design, не утверждение готовности реализации.

Точный fingerprint: `de75f7ad4cd21ae85bdb0af28b29904372a457cb707d9bd60641c7bc1ae7d7db`.
Matching finish: `2026-09-27T09:25:07Z`, author-round2.
Scope: P00–P07, 47 items, 32 admissions, graph, Inputs, Routing и execution-sheet.
Независимый reviewer: session `01a0e230-0ac8-77d1-8b94-61ff22e25aaa`;
официальный `task.route_evidence_codex capture`: **gpt-6-astra/xhigh**,
`provider-thread-state / codex-turn-context-v1`.
Author round2: `01a0e219-a9a0-71c2-b2b1-e10bde2f91d7`; это разные sessions.

Начальные ACTIVE/design-gate/последний finish проверены. Gate до аудита:
`PLAN_DESIGN_AUDIT_MISSING`, exact current fingerprint. Прочитаны findings/06, /05 и original /03.
Канон runtime: `/home/vostrikov/projects/packages/swissknifeman/packages/task/scripts/plan-work.py`
и его `lib/task`. Продукт и authored design не изменялись.
Evidence: [round2 audit](../artifacts/design-reaudit-2026-09-27-round2/README.md).

## DA05/R1 — exact опубликованный wrapper и preflight

Свежо выполнен именно `artifacts/P01-design/code/scripts/db-test-env.sh`, без исправления или
подмены его функций: source → db_setup → db_use → PHP84 → проверочный marker.
Имена PHP image параметризованы опубликованным способом; использован уже собранный
`chatom-remediation-20260927-php84` (image SHA `bbfd84a9a540733b4d4733ceef8e03e10b81592f48a12c8db99261f830608115`).
Новый audit bootstrap применяется только к design schema probes, не к доказательству entrypoint.

- PHP **8.4.25**, реальные PDO `sqlite,mysql,pgsql`; PostgreSQL **17.11**, MySQL **8.4.9**.
  Собственная bridge network, явно переименованные собственные DB containers, aliases postgres/mysql,
  внутренние 5432/3306, без host ports. `db_setup` определяет TEST_NETWORK и DB identity,
  `db_use` — connection/host/port. Docker env-флаги стоят до image.
- Оба exact wrapper вызова достигли `SUITE_MARKER`. Логи показывают configured `_test` DB,
  actual DB с тем же именем, driver, host, port и SELECT 1. Прямой вызов того же preflight
  также прошёл; CI YAML содержит его отдельным обязательным шагом до suites/known-red suppression.
- `DB_DATABASE=unsafe_database` и `DB_HOST=127.0.0.1` в isolated bridge дали ненулевой результат
  и `DB preflight refused`; `FORBIDDEN_MARKER` отсутствует в обоих drivers.
- P01.1/.4/.5, dossier §1/runbook, examples и P06/P07 ссылки согласованы. Не требуется
  реализация future suites, чтобы доказать достижимость их entrypoint и прерывание при провале preflight.

Команда из repo root: `bash plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/design-reaudit-2026-09-27-round2/run-proofs.sh`.
Evidence: `wrapper-*`, `ci-preflight-*`,
`preflight-negative-*`, `connection-negative-*`, `containers-before-cleanup.json`, `check-results.json`.

## DA03/FK — реальные negative controls и отказ при неполном proof

На собственных PostgreSQL 17.11/MySQL 8.4.9 свежо выполнены реальные
RecordingSchemaWriter → SchemaInspector → SchemaComparator → SchemaDoctor → SchemaRepairCommand
и MigrationJournal. Probe использует существующий небольшой author harness, независимо запущенный
на новых DB; добавлена проверка другого target schema. Future ErrorCode cases — изолированная
design fixture; production provider/application migrations не загружаются.

| Сценарий | Результат |
|:--|:--|
| Ordinary supported FK, реальные recorder и inspector | Shapes согласованы; repair пишет ровно одну правильную migration |
| Same-name ON UPDATE CASCADE вместо default NO ACTION | Оба drivers: `repair_refused`, `foreign-key-shape` |
| Same-name ON DELETE drift | Оба drivers: `repair_refused`, `foreign-key-shape` |
| PG другой target schema, MATCH FULL, delete-column subset, DEFERRABLE, INITIALLY DEFERRED, NOT VALID | `foreign-key-definition-unverified`, repair отказан |
| PG RESTRICT вместо NO ACTION | `foreign-key-shape`, repair отказан |
| Unsupported expected definition attrs; UNIQUE index вне proof | Отказ; неизвестные attrs сохраняются recorder и не исчезают из сравнения |
| Missing on_update/on_delete/definition_verified в actual fixture | Реальный comparator выдаёт unverified |
| Missing on_update/on_delete и unsupported action в driver metadata | Дополнительно настоящие inspector/doctor/command на обеих DB дают `repair_refused` |

В последнем контроле audit-only подклассы штатных Laravel processors удаляют metadata после
реального чтения каталога. Это явно fault injection, не утверждение, что штатный драйвер теряет поля.
Все negative **команды** проверяют полный массив journal rows побайтово через JSON и SHA,
включая заранее записанный unrelated sentinel; журнал неизменен.
Evidence: `fk-pgsql.log`, `fk-mysql.log`, `metadata-pgsql.log`, `metadata-mysql.log` и probes рядом.

## PostgreSQL 18 — version-sensitive enforcement

Первичные источники: [PG18 pg_constraint](https://www.postgresql.org/docs/18/catalog-pg-constraint.html)
и [PG17 pg_constraint](https://www.postgresql.org/docs/17/catalog-pg-constraint.html).
PG18 содержит отдельные `conenforced` и `conperiod`; PG17 их не содержит.
`convalidated` не подменяет enforcement. HTML captures, URL, retrieval time и SHA сохранены в evidence.

Текущий inspector явно читает enforcement через version-compatible `to_jsonb(c)` и ограничивает
**положительный** catalog proof PG17.x/MySQL8.4.x. На PG18 `definition_verified`/`modifiers_verified`
ложны независимо от прочих значений; поэтому новый PERIOD и другие недоказанные определения
не попадают в положительную equivalence. Универсальный SQL parser не требуется.

Свежая собственная PostgreSQL **18.6**: exact PHP wrapper достиг marker. Реальные обычные FK/CHECK
уже дают unverified/refused из-за версии. Затем DROP/ADD same-name/same-expression CHECK NOT ENFORCED
и ALTER same-name FK NOT ENFORCED: каталог показывает false enforcement/validation, INSERT с отсутствующим
parent и отрицательным score проходит. Несмотря на то же имя/выражение, doctor и repair command
отказывают, полный journal остаётся неизменным. `conperiod` присутствует в каталоге; temporal DDL
отдельно не генерировался, поскольку доказан общий отказ для PG18 constraint proof.
Evidence: `pg18-proof.php`, `pg18-proof.log`, `wrapper-pg18.log`, `run-pg18.sh`.
Root `/tmp` result не подменяет этот свежий независимый run.

Первый PG18 audit fixture ошибочно выбрал также новые NOT NULL catalog rows и остановился на своей
assertion. Выборка ограничена `contype in ('c','f')`, повтор прошёл; attempt1 source/log сохранены.
Это исправление audit fixture, candidate не менялся.

## Reuse и полный scope

| Область | Проверка |
|:--|:--|
| DA01 | Все relevant public SpaceId/internal string ports, реальный dual-port adapter и OperationRunner имеют прежние SHA. Reuse независимых SQLite/runner и root PG/MySQL logs из /05; новых запусков нет |
| DA02 | Actual compile/admit: required B07-C=P07.3+P07.4, оба solo → BATCH_REQUIRED, пара → ALLOW по membership. Одна full-green union Validation до любого закрытия; legacy consumers/migrations заменяются вместе. Exact fresh order core/audit 000001–000010 → attachments 000101 → webhooks 000201/202 → poll 000301/302, затем forum 000401–000415 сохранён |
| DA03 прежние protections | ColumnShape/ObjectDefinition SHA неизменны; length/precision/scale/collation, same-name CHECK, unsupported SQL/functions/triggers refusals сохранены. Текущие round2 PG/MySQL schema logs связаны с новым проверенным manifest; повтор этих probes не нужен. Defaults/comments вне исходного proof scope |
| DA04 | Exact script SHA `d480493e37b294133ca79343248896fca885a625e57067346ca9e1c6b883b829`; source и canonical root log hashes совпали. Node22.23.2/24.12.0: оба exit0, по 278 tests. npm/Node повторно не запускались |
| P00–P07 | Все 47 contracts собраны, Inputs/Required Reads/dependencies и dry bundle resolution проверены. Неизменённые области P00/P02/P03/P04/P05/P06 переиспользуют /03–05; изменённые environment/schema carriers перечитаны |
| Routing/sheet/graph | Actual compile_batch_routing + strict exact sheet: 32 admissions, все 47 items один раз, route class/effort/review=max членов. 22 state-producer edges направлены вперёд; phase graph прежний. B01-C перечисляет members .4/.5, но явно опубликованный внутренний порядок .5→.4 сохранён |
| Lint/state | plan-lint: 0 ошибок/предупреждений. Все 47 items Not started, attempt0. Исполнение не начиналось |

163/163 нового authored SHA manifest совпали. 146 entries старого source/probe manifest неизменны;
старый manifest сохраняется как historical capture, от изменённых round2 sources совпадение с ним не требуется.
1902 paths прежнего independent snapshot неизменны. Все **132 historical captures** из round2 historical
manifest совпали, включая original audit, round1 remediation и round1 reaudit. Начальный снимок этого аудита
защищает **2691** уже существовавший файл; итоговая сверка — в `final-checks.json`.

## Delivery и существенные ограничения

Записывается официальный `audit-green` exact fingerprint через `task.journal`; сохраняется runtime
design snapshot. Audit-owned status/handoff/receipt согласуются один раз; итоговый design-gate должен
быть `allowed=true / PLAN_DESIGN_AUDIT_GREEN`. Это design audit: phase close/audit-admission не
применяются, ни одна execution phase не закрывается.

Scope-complete → **continue-root / authorized-scope-complete**. Следующий B00-A по compiler:
`task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.1 P00.2`, implementation/high, review light.
Это только shared-receipt рекомендация root; данный reviewer execution не запускает и новой owner session не требует.

Автоматический receipt на весь B00-A отклонён runtime `NEXT_ITEM_NOT_READY`: Inputs P00.2
включают `artifacts/P00/env/Dockerfile`, который создаёт P00.1. Это прежняя явно последовательная
producer dependency, не новый дефект дизайна. Поэтому exact shared receipt использует `manual`
передачу root с целевым B00-A и порядком P00.1 → P00.2; отсутствующие future outputs не подделываются.
Формат Batch и запись adjacent range исправлены в рамках одной audit-owned carrier reconciliation;
отказы сохранены в evidence. Design GREEN/47 Not started не изменяются.

Composer product suites, PHPStan/Rector, actual CI, FreshMigrationOrderTest и полная матрица остаются
execution obligations. PHP8.5/MySQL9.7 здесь не запускались. PG18 проверен только для wrapper и
conservative constraint refusal; положительный PG18 schema proof/полные suites не заявлены.
P07 PK/UNIQUE и неподдержанные definitions могут консервативно отказывать; полного baseline doctor=0
дизайн не обещает. Повтор syntax checks переиспользует round2 (78 PHP / 2 shell, exit0) при совпавшем manifest.

Чужие DB/containers не использовались. Cleanup выполнялся только по созданным IDs из DB_OWN_IDS;
сохранённые container IDs и четыре собственные networks проверены отсутствующими.
Начальные audit-only ошибки проверки paths/graph устранены в evidence verifier; product findings из них не выводились.
