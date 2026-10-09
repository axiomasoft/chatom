# P15.5 — Конвергенция: BC prepare всех пакетов, финальный composer check

commit: `ff893b0cf47ed82a13ed94b133ae1a71d9f27676`

Mutation-прогоны (`--check-reports`, зоны D29) вынесены в фазу P16 решением D41; в этом item не выполнялись и не проверялись.

## Инструменты / окружение на момент прогона

- PHP: `8.4.26` (var/bin/php shim → `/usr/bin/php8.4`), Composer `2.8.2`.
- Node: `22.23.3` (через nvm) — исходный системный `22.11.0` ниже пола D29 (`Node>=22.12`) и
  вызывал `ERR_REQUIRE_ESM` в `oxc-parser@0.150.0` (транзитивная зависимость Knip `6.40.0`),
  ронявший `GATE-P12 ... Knip` в `test-quality-sensitivity.sh`. Переключение на LTS-версию,
  удовлетворяющую порогу D29, устранило сбой; никаких изменений кода/конфигурации не требовалось.
- `rg` (ripgrep) `14.1.1` — отсутствовал в системе (`golden-sensitivity.sh` падал
  `command not found`, exit 127). Установлен локально как user-space бинарь в `var/bin/rg`
  (официальный релиз, без sudo/системных изменений).
- Roave `roave/backward-compatibility-check` `8.23.0` (изолированный `tools/bc-check`).

## V1 — `bc-check --mode=prepare --package=all --from=HEAD --to=HEAD`

Exit 0. Все 10 source-пакетов: `comparison.exit=0`, `errors=[]` (same-revision, без расхождений).
`full` — `N/A: metapackage has no source autoload` (ожидаемо, см. P12.13 guidance п.2).
Отчёт: `artifacts/P15.5/v1-same-rev.json/` (per-package raw stdout/stderr + install-логи).

## V2 — `bc-check --mode=prepare --package=all --from=HEAD^ --to=HEAD`

Exit 0. Все 10 source-пакетов: `rawExit=0`, `nativeExit=0`, `exit=0`, `errors=[]` — публичных
breaking changes между последними двумя коммитами нет. `full` — N/A, как в V1.
Preparation-инвентарь, не подтверждение BC против опубликованного релиза (см. item rules).
Отчёт: `artifacts/P15.5/v2-head1-head.json/`.

## V3 — `composer check` + `test-quality-sensitivity.sh`

Первый прогон вскрыл реальный дефект изоляции теста (не окружения): `vendor/bin/pest
--parallel --processes=8` (root `composer test`) провалился на
`Tests\Unit\Testkit\TestDatabaseGuardWorkersTest`. Причина: `beforeEach`/`afterEach` чистили
только `$_SERVER`, а `TestDatabaseGuard::envValue()` при отсутствии `$_SERVER[key]` падает через
`Env::get()/getenv()` — то есть читает реальный `TEST_TOKEN`, который ParaTest реально
экспортирует в окружение каждого воркера. `unset($_SERVER['TEST_TOKEN'])` не стирает этот
процессный env, поэтому под настоящими параллельными воркерами (не под сериализованным прогоном)
тест-кейс «no token» сценария получал настоящий numeric `TEST_TOKEN` воркера и гвард закономерно
бросал `UnsafeTestDatabaseException`. Исправлено в
`tests/Unit/Testkit/TestDatabaseGuardWorkersTest.php`: `beforeEach`/`afterEach` теперь
сохраняют и очищают/восстанавливают также реальный `getenv()` для всех ключей сценария (через
`putenv()`), а не только `$_SERVER`. Поведение продукта (`TestDatabaseGuard`) не менялось —
дефект был только в тестовой изоляции. Pint после фикса: `passed`.

После фикса и двух окружающих блокеров (Node-пол, `rg`) — зелёно:

- `composer check` (lint/analyse/refactor/contracts/error-codes/generators/docs/perf-envelope/test):
  exit 0; `Tests: 68 skipped, 2698 passed (9192 assertions)`, Duration 606.68s, 8 параллельных
  процессов.
- `scripts/test-quality-sensitivity.sh`: exit 0. Все контролируемые gate (PHPSTAN-BASELINE,
  P12 strict/public/traits/history/MSI/missing-reports/Knip/public-any/BC controls, OWNERSHIP,
  RESIDUE ×5, PLUGIN, API, FIXTURE, GOLDEN-MAP ×2, GATE-GOLDEN, GATE-DB-KNOWN-RED, REGRESSION,
  CONSUMER, GLOSSARY, BOUNDARY, DOCS) — зелёные; `GATE-DB-GUARD skipped
  (TestDatabaseGuardTest absent or env blocked)` — отдельный, не затронутый этим item, гейт.
  Receipt: `var/gate-sensitivity/` + `plans finding gate-sensitivity.md`.

## Итог

V1/V2/V3 зелёные на `ff893b0c`. Mutation-пороги D29 не проверялись — явно отложены в P16 (D41).
Найден и исправлен один реальный дефект (изоляция `TestDatabaseGuardWorkersTest` от реального
`TEST_TOKEN` под настоящим параллельным запуском); два блокера были чисто окружения (Node-версия
ниже заданного D29 пола, отсутствующий `rg`) и устранены без изменения продукта/конфигурации.
