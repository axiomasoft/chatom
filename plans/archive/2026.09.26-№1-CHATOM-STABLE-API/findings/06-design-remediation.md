# PLAN2 · Author pass 2 · DA05/R1 и DA03/FK · 2026-09-27

Явный owner revision после independent RED. Genuine attestation: gpt-6-astra/high,
provider-thread-state / codex-turn-context-v1, session `01a0e219-a9a0-71c2-b2b1-e10bde2f91d7`.
Exact invocation: `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P01`.
Предыдущий fingerprint: `9464396afb0117723df73ee64a6e67d170ef73b95df9fc7e9c3c56f684d4e46a`.
Новый fingerprint/finish event: `artifacts/design-remediation-2026-09-27-round2/final-checks.json`.
Продукт не изменён, execution items/attempts не начинались; audit-green не выставляется.

| DA | Решение и files | Реальная проверка |
|:--|:--|:--|
| DA05/R1 | P01 `code/scripts/db-test-env.sh`, `db-preflight.php`; P01.1/.4/.5 Files/Inputs/Rules/Validation; dossier §1/P01.4 runbook; examples §23/25; consumer refs P06/P07 | Итоговый wrapper: собственная bridge network, aliases postgres/mysql, internal ports, unique `_test` DB, health, PDO drivers, configured identity → SELECT1 → actual DB. Marker достигнут на PG/MySQL; unsafe name и неверный host блокируют marker. Прямой общий preflight выполнен с теми же env. |
| DA03/FK | P07 RecordingSchemaWriter, SchemaInspector, SchemaComparator, ExpectedSchema; P07.1/.5/.6, dossier/examples, worked example/harness | Реальные recorder → inspector → comparator → doctor → repair command/journal на PG17.11/MySQL8.4.9: exact FK repair пишет одну migration; same-name ON UPDATE CASCADE и ON DELETE drift отказывают, journal неизменен. PG MATCH FULL, delete-column subset, deferrable/deferred/NOT VALID/RESTRICT также refused. |
| DA03/modifiers | Все FK/index definition attrs сохранены, unknown attrs не отбрасываются; catalog modifier proof; CHECK NO INHERIT; PK/UNIQUE unverified | Реальный command с unsupported expected attrs и UNIQUE index — refusal без изменения journal; missing on_update/on_delete/proof metadata — unverified. Исходный `/tmp/chatom-fk-update-probe.php` теперь даёт findings=1 на обоих drivers вместо 0. |
| Сохранённый DA03 scope | ColumnShape/ObjectDefinition не менялись; schema-proof скопирован в round2 с новым env bootstrap | Реально повторены length/collation/scale/precision/CHECK negatives и exact positive на обеих DB; PG NOT VALID/NO INHERIT, MySQL unsigned/NOT ENFORCED, missing full metadata. |

Diff inventory: `round2/changed-files-by-da.json`. Новый manifest: `round2/authored-code-sha256.json`.
Refs/digests обновлены в P01/P04/P06/P07 examples. P04 изменён только manifest ref; P06 — ref и имя wrapper,
DA01 behavior прежний. P02 не затронут. Finalize P01/P04/P06/P07 → finish.

## Команды, evidence и ограничения

- Из корня repo: `bash plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/design-remediation-2026-09-27-round2/run-proofs.sh`.
  Это exact итоговые PHP84 wrapper/preflight. Логи: run-proofs, wrapper-*, ci-preflight-*, preflight-negative-*,
  connection-negative-*, schema-*, fk-*. Все собственные IDs/inspect сохранены; cleanup завершён только для них.
- Образ `chatom-remediation-20260927-php84` фактически сообщает PHP **8.4.25**, не 8.4.23 из payload;
  sqlite/mysql/pgsql PDO. PG17.11/MySQL8.4.9. Образы и P00 measurement image не менялись.
- CI YAML — future design. Exact `php scripts/db-preflight.php` с job DB_* стоит до Pest вне `|| true`.
  GitHub Actions, PHP8.5/PG18/MySQL9.7 и product suites — execution commitments; images параметризованы.
- Positive catalog proof ограничен проверенными PG17/MySQL8.4 families. Обычный validated/nondeferrable
  MATCH SIMPLE FK поддержан. MySQL InnoDB NO ACTION/RESTRICT канонизируются одинаково; PostgreSQL — различаются.
  Неизвестные expected attrs, missing metadata, SQLite FK deferrability → unverified.
- PK/UNIQUE modifiers пока консервативно unverified; поддержан ordinary nonunique btree без expression/predicate/include,
  custom opclass/collation/order/prefix/invisible/invalid flags. Полный baseline doctor=0/auto-repair не обещается.
  CHECK grammar остаётся узкой; defaults/comments вне scope. Универсального SQL parser нет.
- Новый isolated SQLite `:memory:` harness: 1 test / 3 assertions, PG/MySQL pretend DDL и SQLite baseline dump
  побайтово прежние. P06 worked output прежний; P07 output обновлён для новых unverified. PHP/Bash syntax passed.
  Полные Composer/Pest product suites, PHPStan/Rector и будущие product tests не запускались.
- Начальные fixture ошибки (SpaceSchema helper/referenceable admission, nullable operatorClass, MySQL field aliases)
  исправлены; attempt logs сохранены. Safe-dirs hook отклонил shell-запись текста с cleanup-командой; файл записан
  patch tool, cleanup выполнялся по собственным IDs. Неверный absolute Pest test-directory исправлен на relative
  isolated scratch path. Это ошибки setup probes, не product failures.
- Findings/03–05, original audit, ВСЯ round1 remediation и reaudit evidence сохранены побайтово по
  `historical-sha256.json`. Старый authored-code-sha256.json не редактировался.

## Передача

После finalize → finish: plan-lint, 32 admissions / 47 items once, required B07-C = P07.3+P07.4.
Все statuses Not started / attempt 0, execution starts отсутствуют. Root продолжает разрешённый цикл.
Следующая независимая проверка: `task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design`.
Independent-review boundary не означает owner-requested-new-session и не останавливает root repair cycle.
