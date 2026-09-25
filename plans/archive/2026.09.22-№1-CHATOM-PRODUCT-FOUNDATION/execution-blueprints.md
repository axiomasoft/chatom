# Контракты исполнения P00–P12

Этот документ читается **после** `plan.md`, соответствующего `phases/Pxx/Pxx.md` и
пунктов группы, **до** изменения кода. Он задаёт форму реализации и наблюдаемые
сценарии для исполнителя. Примеры ниже — псевдокод с намеренно краткими именами:
они не утверждают существование классов, не замораживают публичные сигнатуры и не
заменяют решения D19–D25. Если принятое решение расходится с примером, исполнитель
сначала записывает конкретное расхождение и его влияние на потребителей в evidence
фазы, затем реализует принятое решение. Нельзя молча сделать пример новым API.

## Общий протокол для каждой группы

1. Проверить `*.state.md` всех входов, digest/commit исходной базы и фактический
   статус пунктов. Открыть ровно их `Required Reads`, текущие исходники и тесты.
   Если upstream-артефакт отсутствует, не реконструировать его по названию пункта.
2. До редактирования выписать таблицу: invariant → владелец кода/данных →
   положительный сценарий → отрицательный/гонка → проверка → evidence path.
   Публичный символ, wire-поле, migration и dependency получают отдельную строку.
3. В одной сессии можно исполнять несколько пунктов последовательно; у каждого
   остаются отдельные state, validation и доказательство. Следующий пункт начинает
   потреблять предыдущий только после его закрытия. Нельзя закрыть группу одним
   общим «тесты зелёные».
4. Перед закрытием сравнить diff с scope группы, прогнать применимые Composer
   `lint:check`, `analyse`, `refactor:check`, `test` и client checks, записать
   точные команды, exit code, окружение и известные ограничения. Требование к
   PostgreSQL race не закрывается SQLite тестом или моками двух соединений.
5. Аудитор после контрольной границы читает diff, решения, evidence, тесты и
   негативные сценарии; проверяет доказательство, а не только наличие файлов.
   Major/Blocker возвращается владельцу пункта; после исправления повторяется
   затронутый сценарий и проверка изменённого риска. Аудит не меняет state сам.

## P00 — evidence baseline (P00.4–P00.5 ещё открыты)

Форма строки классификации: `ID | source@commit | claim | observed | confidence |
owner phase | reproducer | disposition`. `observed` различает static inspection,
runtime reproduction, внешнюю запись и неизвестное. P00.4 сопоставляет каждый
CH/A/N/C с P00.1–P00.3; P00.5 сверяет противоречия, владельцев и входы P01/P02.
Ни один registry miss не становится утверждением «потребителей нет». Проверка:
каждая строка `coverage.md` либо получила владельца и proof obligation, либо
явную причину исключения; исторический `Done` не служит новым доказательством.

## P01 — семантический канон, без продуктового кода

P01.1 фиксирует ledger `claim | repository fact | primary source + checked_at |
choice affected | confidence`. Perplexity допустим для discovery; каждая
принятая внешняя норма сверяется с первоисточником, версией и применимостью.
P01.2 задаёт glossary и матрицу `entity | identity | owner | visibility |
storage boundary | public name`; `Panel` — storage/isolation definition, а не
tenant по названию. P01.3 задаёт единственный outcome как tagged union:

```text
CommandOutcome = Created(receipt, resourceId)
               | Replayed(receipt, currentVisibleProjection)
               | Unchanged(receipt?, projection)
               | Conflict(code, currentRevision?)
```

Зафиксировать различие `in-flight`, rollback и committed replay, а также
ACL на момент повтора. P01.4 чертит четыре независимых оси: history position,
viewer read watermark, durable delivery ID и recovery snapshot/checkpoint;
таблица событий указывает producer, audience, durability, ordering, retention.
P01.5 прогоняет UX01–UX07 через PHP/HTTP/event/TS с одинаковыми IDs, null/omitted,
ошибками и отсутствующими capabilities. P01.6 проверяет, что ни один downstream
владелец не должен сам выбирать продуктовую семантику. Пример не выбирает SQL
sequence, outbox schema или новый wire format: это границы P04–P07.

## P02 — проверяемая инфраструктура

P02.1 устанавливает **упакованный** Composer artifact в чистые Laravel consumers
для каждой поддерживаемой строки; fixture хранит `PHP/Laravel/DB/package SHA`,
команду, результат и проблему платформы. P02.2 использует только disposable DB,
явный guard имени/DSN и два независимых PostgreSQL соединения с barrier:

```text
session A: begin → reach(barrier) → mutation → wait(release) → commit/rollback
session B: begin → wait(barrier) → competing mutation → observe → commit
```

Barrier должен проверять реальную межпроцессную гонку, timeout и cleanup;
деструктивный тест отказывает до подключения к неразрешённой БД. P02.3 хранит
baseline красных reproducers N01–N04/CH-001–CH-008 с ожидаемой причиной падения,
не «чинит» продукт в тестовой фазе. P02.4 снимок публичного API строится из
утверждённой P00/P01 поверхности, отдельно caller и implementer, PHP/HTTP/event/TS.
P02.5 на ограниченном отрицательном контроле доказывает, что gate падает при
нарушении, а P02.6 отдаёт точный downstream test contract. Нельзя считать зелёный
CI proof, если тест был пропущен из-за отсутствия PostgreSQL.

## P03 — compile, context, isolation

P03.1 компилирует registries один раз до runtime:

```php
$definitions = $compiler->compile($config, $providers); // pure, no DB/network
$runtime = new RuntimeDefinitions($definitions);        // deep immutable snapshot
```

Компилятор проверяет duplicate keys, schema/connection/ID strategy, SQL names,
known core IDs и namespaced extension IDs. Builder после freeze не может менять
snapshot; `config:cache` и обычный boot дают одинаковый digest без секретов.
P03.2 передаёт `OperationContext(actor, panel, connection, capabilities,
policyInputs)` явно через nested operation; обязательные validation/authorization/
persistence stages вызываются core, а extension slots имеют объявленный порядок.
После transform конечный persistable payload валидируется снова.

P03.3 делает connection параметром всех repositories, lock/readback, migrations и
transaction boundary; `DB::transaction()` без разрешённого panel connection не
подходит. Dedicated panels с пересекающимися IDs должны физически изолироваться;
shared-table режим отвергается до отдельного доказательства. P03.4 проверяет тот
же scope в relations/raw SQL/cache/queue/event/auth и повторно авторизует job при
исполнении. P03.5 возвращает типизированную `CapabilityUnavailable`, если
companion не установлен; core-only UX01 работает без Redis/queue/WebSocket.
P03.6 сверяет snapshot, scope и absence evidence перед передачей P04–P12.

## P04 — атомарная команда и receipt

P04.1 фиксирует D19: finite command families, key scope, fingerprint fields/version,
receipt state, expiry и публичные outcome/error. До D19 нельзя писать миграцию.
P04.2 держит receipt и mutation на одном named connection. Форма транзакции:

```text
begin outer transaction on context.connection
  savepoint before unique-key receipt insert
  if named receipt-key constraint conflicts:
    rollback to savepoint; read winner on primary; compare version + fingerprint
  else: execute business mutation and required durable event intent
  finalize receipt with resource identity and outcome
commit outer transaction; only then report success
```

Отдельная FK/check/unique ошибка пробрасывается; PostgreSQL `25P02` не
превращается в replay. P04.3 строит fingerprint из **нормализованного полного**
send intent, включая ordered arrays, children и target; replay не вызывает
pipeline, counters и event-intent второй раз. P04.4 применяет тот же protocol к
interactive extension action с его собственным scope/ACL. P04.5 перед выдачей
projection снова проверяет текущую видимость, deletion, TTL и mixed fingerprint
versions. P04.6 сводит таблицу `intent × failure point × rows/events/outcome`.
Негативные тесты: одинаковый ключ/другой intent; rollback победителя; crash после
commit до HTTP response; потеря ACL; два независимых PostgreSQL session.

## P05 — linearization и viewer state

P05.1 фиксирует D20 transition tables и единственный lock order. P05.2 под этим
порядком проверяет actor, membership, owner/role и frozen state **внутри** write
transaction; две конкурирующие role/membership команды не оставляют невозможный
roster. P05.3 связывает channel position с той же send transaction:

```sql
-- conceptual: named panel connection, channel row locked first
UPDATE channels SET next_position = next_position + 1 WHERE id = :channel;
INSERT INTO messages (..., position, revision) VALUES (..., :new_position, 1);
UPDATE messages SET ..., revision = revision + 1
 WHERE id = :id AND revision = :expected_revision;
```

Если affected rows = 0, сервис различает stale/absent/deleted/unchanged без
потери intent. Старые строки получают deterministic backfill, но не вымышленный
исторический commit order. P05.4 пишет reaction/pin rows и aggregate в одной
transition boundary; повтор не меняет count. P05.5 атомарно продвигает private
watermark только вперёд и проверяет видимость target: неизвестный ID не означает
«прочитать всё». P05.6 сверяет late-commit, rollback, two-device и viewer leakage
proof. `created_at`, UUIDv7 и cursor сами по себе не служат commit order.

## P06 — durable delivery и recovery

P06.1 утверждает D21 matrix по event family. P06.2 пишет event intent внутри
той же local transaction, fan-out в `(event_id, destination_id)` атомарен и
уникален. Для отключённого companion core-only mutation остаётся работоспособна.
P06.3 делает БД владельцем retry:

```text
claim due row in short transaction → assign fresh lease token + expires_at
HTTP outside row lock → UPDATE delivery WHERE id AND state=leased AND token=:mine
```

Старый worker меняет 0 строк; crash после внешнего принятия ведёт к повтору
того же delivery ID. `dead`, `suppressed` и `delivered` раздельны, один scheduler
владеет повтором. P06.4 разрешает destination audience до отправки, применяет
endpoint revision/revocation, signing/key rotation и блокирует private/loopback
адреса на каждом redirect/resolution. P06.5 выполняет `subscribe → buffer →
authoritative scoped snapshot → apply newer buffered events`; snapshot удаляет
revoked/stale state. P06.6 проверяет crash at claim/send/ack, duplicate,
revocation and gap traces. Внешняя exactly-once доставка не обещается.

## P07 — одна публичная семантика, разные представления

P07.1 фиксирует D22: владелец schema, генерация/ручной слой, версии и migration
режим. P07.2 сводит PHP callers и implementers к application operation, не к
controller; outcome — tagged type, error code — stable string, а не FQCN.
P07.3 задаёт одну schema для каждого HTTP route с input/success/error/limits,
string IDs, UTC dates, cursor scope и PATCH omitted/null. Например:

```json
{"code":"revision_conflict","resource_id":"9007199254740993","current_revision":7}
```

P07.4 различает shared resource payload и viewer projection; event envelope
содержит version, stable ID, audience scope и resource revision, но не private
viewer поля общего broadcast. P07.5 валидирует untrusted DTO на boundary, не
подменяет отсутствующие поля event значением `null` и применяет:

```ts
if (event.revision <= stored.revision) return;
if (event.revision > stored.revision + 1) return recoverScope();
mergeFieldsPresentInEventOnly(); // authoritative snapshot may replace/remove
```

Сравнение revision действует только в его declared resource scope; глобальный
event order не выводится из него. P07.6 сверяет один PHP fixture → HTTP/event
serialization → TS runtime parse/merge и публичные exports. Проверки: late thin
event после полного HTTP, delete/revoke после reconnect, incompatible schema,
unknown additive event, bigint ID roundtrip и implementer BC.

## P08 — companions и untrusted content

P08.1 фиксирует D23 `table/row owner | cross-package contract | retention |
delete/restore | threat`. Forum/poll пишут только в свои таблицы и через public
core seam; companion не создаёт обязательную core dependency. P08.2 применяет
forward migrations к populated DB, затем race tests для vote, accepted answer,
moderation и category rules с unique/check/FK constraints в owning package.
Для каждой mutation: authorization и parent state проверяются в той же named
transaction, one-winner outcome и event intent сохраняются вместе.

P08.3 валидирует structured content после transforms по whitelist schema,
кодирует/санитизирует на browser boundary, проверяет MIME по bytes, size и
ownership attachments, а storage side effects связывает с DB через явное
staging/cleanup state. Voice probe failure не делает непроверенный media valid.
Проверки используют hostile HTML/URL, malformed media, crash before/after
storage finalization, cross-panel attachment ID и retention/delete. P08.4
передаёт P09–P12 матрицу владельцев и безопасного обновления.

## P09 — installable package graph и upgrade

P09.1 фиксирует D24 `surface | old | new | release evidence | mode | consumer
test | data move`. P09.2 пакует metapackage/core/forum/poll/voice отдельно:
core-only install/boot без companion classes/providers/tables — обязательный
fixture, dependency arrows только к core public contracts. P09.3 для каждого
разрешённого rename отличает symbol compatibility от data migration:

```text
expand schema → deploy code reading old+new → backfill/check constraints
→ switch writes/readers → contract only after supported old version retires
```

Порядок конкретной миграции определяется D24; исторические migrations не
редактируются, mixed-version окно проверяется на populated data. P09.4 переносит
только Reactions pilot, сохраняя внешнее поведение, и делает architecture gate
чувствительным к намеренному нарушению boundary. P09.5 фиксирует hashes
artifact installs, fresh/upgrade parity, BC verdict и remaining risks.

## P10 — performance и безопасная эксплуатация

P10.1 утверждает D25: source of truth, projection rebuild authority, data
privacy и архивные gate dispositions. P10.2 для каждого `QRY-*` записывает
`SQL/binds | owner | cardinality | EXPLAIN | index | query count |
environment/seed | before/after`; бюджет выводится из воспроизводимого ряда,
не из одного ноутбука. N+1 проверяется по росту набора, contention — в двух
PostgreSQL sessions. P10.3 telemetry имеет bounded label cardinality и не
включает content, IDs, secrets или private viewer projection; `doctor` только
читает и разделяет config, connectivity, schema, backlog, drift.

P10.4 repair/redrive сначала строит dry-run manifest с panel, range/count и
digest, затем bounded resumable batch с audit receipt; проекция перестраивается
из authoritative rows, а не наоборот. Проверки: два оператора одновременно,
crash mid-batch, повтор после crash, не тот panel, restore на disposable DB и
negative redaction controls. Никакой silent production repair.

## P11 — доказанная документация и потребители

P11.1 сопоставляет каждое текущее docs-утверждение с owned contract ID и
исполняемым snippet/fixture; stale claim fails gate. P11.2 устанавливает packed
Composer artifacts в чистые приложения и проходит UX01, UX03, UX05 с публичными
extension points. P11.3 устанавливает npm tarballs, проходит UX02/UX04,
reconnect/revoke и проверяет exports без импорта `src/` по относительному пути.
P11.4 публикует только команды и ограничения, подтверждённые этими consumer
fixtures; ссылки, config и upgrade steps исполняются из чистого checkout.
Ошибка потребителя возвращается владельцу соответствующего контракта, а не
маскируется частным workaround в примере.

## P12 — release candidate как точный artifact set

P12.1 записывает manifest `git SHA | Composer/npm artifact digests | schema/
public contract versions | support rows | evidence IDs | rerun triggers`.
P12.2 ставит **эти** архивы в clean consumers и делает fresh/upgrade/mixed
version пути. P12.3 повторяет только candidate-sensitive security, crash,
recovery и load gates с machine-readable результатом. Любое изменение
candidate digest инвалидирует связанные receipts по явной карте; недоказанное
не становится pass. P12.4 сверяет hashes, residual risks и release notes и
выдаёт deterministic verdict `ready | blocked(reason, owner, next proof)`.
Публикация/тег/production migration — отдельные действия после этого плана.
