# PLAN2 · DA-01–05 remediation · 2026-09-27

Явный owner request после RED; только дизайн. Маршрут: frontier/high, attested P01 invocation.
Контексты P01/P06/P07 и согласованных P02/P04 получены через canonical plan-work facade с тем же actual route.
Это не независимый audit и не GREEN. Все 47 execution items остаются Not started.
Исходный аудит и его evidence сохранены побайтово; новые доказательства — `artifacts/design-remediation-2026-09-27/`.

| DA | Решение | Изменённые носители | Проверка / предел доказательства |
|:--|:--|:--|:--|
| DA-04 | Один scripts/check-clients.sh: install → build client vue poll voice forum react widget playground → typecheck → test; вызывают local/CI. P02.7 сохраняет entrypoint при переходе на pnpm, включая playground и Node22/24. | P01.4/.5, P01 index/dossier/examples, новый code/scripts/check-clients.sh; P02.7/dossier/examples | Root scratch без dist, полный комплект fixtures: Node22/24 exit 0, по 278 тестов. Логи и exits скопированы; wrapper git-root — bash syntax check. Это текущие клиенты, не ещё не реализованный P02. |
| DA-05 | Отдельный тестовый Dockerfile P01.1: pdo_pgsql/pdo_mysql, libpq-dev/libzip-dev/libicu-dev, pcov, Composer; до suites PDO drivers + SELECT 1 + фактическая _test DB. P00 measurement image не используется для DB acceptance. | P01.1/.4/.5/index/dossier/examples, code/env/Dockerfile; env ссылки P06/P07 | Образ собран; sqlite/mysql/pgsql доступны. Реальные свои PG17.11/MySQL8.4.9, отдельная сеть, без host ports/DB binds. PHP8.5/PG18/MySQL9.7 остаются обязательствами исполнения. |
| DA-01 | Публичный afterCommit(SpaceId, Closure) сохранён; внутренний afterCommitOnConnection(string, Closure), тот же реальный dual-port adapter. | P04.4 и materialized SPI interfaces; P06.1/.2, OperationTransactions, OperationRunner, ConnectionSpaceTransactions, FakeDb example, dossiers/examples | Реальные Laravel Connection/DatabaseManager/DatabaseTransactionsManager: SQLite/PG/MySQL, оба порта, outer commit/rollback, nested rollback, space≠connection, default неизменён, callback без tx. Registry — fixture; Space использует alias реального Panel до переезда P03. |
| DA-02 | Required B07-C = P07.3+P07.4; объединённый Scope/Files/Validation готов до первого закрытия. P07.4 начинает работу от P07.2, без ожидания отдельного GREEN P07.3. Fresh paths содержат только полный V1 набор; старые миграции удаляются вместе с consumers. | P07.3/.4/index/dossier/examples; plan Execution Rules/Routing, roadmap обе таблицы, session-routing. B07-D теперь .5+.6 | compile_batch_routing и execution-sheet: 32 admissions, все 47 items ровно один раз; B07-C exact membership, max implementation/xhigh/full. FreshMigrationOrderTest — обязательство исполнения, не выполненная product migration. |
| DA-03 | Recorder сохраняет параметры колонок и определения объектов; comparator проверяет полный type, length/scale/precision/unsigned/collation, autoincrement, CHECK definition/enforcement. Недоказуемые metadata/SQL → unverified → repair_refused, journal неизменен. | P07.1/.5/.6, ColumnShape/ObjectDefinition, RecordingSchemaWriter/SchemaInspector/SchemaComparator, ExpectedSchema/SchemaFinding, harness и worked outputs, dossier/examples/runbook | Реальная цепочка до SchemaRepairCommand и MigrationJournal на PG/MySQL: positive exact + отрицательные length, collation, scale, precision, same-name CHECK, unknown definition, отсутствующая metadata; PG NOT VALID, MySQL unsigned/NOT ENFORCED. SQLite полный design harness прошёл; DDL и baseline dump не изменились. |

Полный точный перечень файлов по DA — `artifacts/design-remediation-2026-09-27/changed-files-by-da.json`;
hash-bound исходники/пробы — `authored-code-sha256.json`, его digest включён в нормативные examples.

DA-03 намеренно сужает auto-repair. Нормализация CHECK доказана только для одного обычного lowercase identifier,
оператора сравнения и integer. IN/ANY/casts/сложные выражения, trigger/function, неизвестные column modifiers и
недоказуемые SQLite length/decimal параметры дают unverified. Полный baseline может выводить doctor exit 1 с
ожидаемыми unverified; `accept-definition` тоже отказывает. Нет обещания общей SQL-эквивалентности или doctor=0 для
такой схемы. Новые DoctorCapabilitiesTest/RepairProofTest формализуют эту границу; defaults/comments остаются за
fresh≡upgraded. Нельзя превращать unverified в совпадение ради зелёного теста.

Проверены design artifacts, а не будущая реализация: полный Composer/Pest product suite, PHPStan/Rector, реальный CI
и новые migration-order acceptance тесты ещё не запускались. Ни продукт, ни execution state не изменялись.
Новый независимый whole-plan design audit должен оценить finished fingerprint; его выполняет root в отдельной
native frontier/xhigh session, как запросил владелец. Следующий шаг — `task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design`.
