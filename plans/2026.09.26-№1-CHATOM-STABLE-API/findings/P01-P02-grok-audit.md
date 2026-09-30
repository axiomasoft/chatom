# P01–P02 — единый аудит

**Вердикт: ATTENTION.** Продуктовые границы P01 и P02 держатся. Один пробел доказательства: consumer receipts не описывают только текущий набор пакетов. Продуктовые файлы не менялись. Это не runtime `audit-green` и не `audit-finalization`.

Reviewer: cursor/grok-4.7/high. Дата: 2026-09-28. Вход: `artifacts/P01-P02-audit-followup.md`.

## Якоря

| Якорь | Значение |
| --- | --- |
| HEAD аудита | `8a6ab06c6448f61716b1d5c66197396a2a48f802` |
| Продукт P02 | деревья `packages/*` на HEAD байт-совпадают с `5d2b0ead` и с `7238b6e`. `git diff 5d2b0ead HEAD -- . ':!plans'` пуст |
| P02 material candidate | `e43d2257b1fe60f0c60e35b85d7ec134383ca72b79bbcbd744bacbd84692fa77` (`artifacts/P02.8-execution/phase-close-gate.json`) |
| P02 closure digest | `sha256:346a08a76d77d3e4070243fdd586dfce5d7446d65a9674212e4c2612003b6de7` — совпадает с текущим `phases/P02/P02.closed.md` и с `terminal-receipt.json` |
| P01 closure digest | `sha256:9db4aa40f14a4a3ee70e615c85877de710c7d84667d1640533fb8c06b13358c4` — совпадает с текущим `phases/P01/P01.closed.md` и с `artifacts/P01.4-execution/finalize.json` |
| P01 close | journal `plan-close` `closed-green`, run `ab57cee6abac4345aa95cce7995871a21593f9bc9c82d7b4d9cff5b9245a6640`, `2026-09-27T18:31:02Z`. Отдельного phase-candidate fingerprint у P01 нет |
| Evidence commit в archive/receipt | `5d2b0ead` не предок HEAD. Текущая история несёт сиблинг `7238b6e` с тем же родителем `49bfe49` и тем же продуктовым деревом; расхождение только в carriers плана |

Полный прогон PHP/JS/consumer не повторялся: продуктовые байты не изменились после evidence P02.8. Заново посчитаны только дешёвые сверки, перечисленные ниже.

## P01

Архитектурные, ownership, golden и consumer гейты фазы соответствуют контракту `phases/P01/P01.md` и закрытию. Негативные контроли на месте: `scripts/test-quality-sensitivity.sh` содержит `GATE-OWNERSHIP`, `GATE-RESIDUE`, `GATE-LEGACY` и golden-контроли; P02.8 `sensitivity.log` фиксирует их GREEN на том же продуктовом дереве.

Сверка с живым деревом и diff от конца P01 (`54030f0`):

- Платформа: корневой `php: ^8.4`, пакеты `php: ^8.4`, release `1.0.0-rc.1`.
- Ownership baseline P01 снят ровно там, где это требует P02.8: `tests/Arch/ownership-baseline.json` отсутствует.
- Golden-снимки REST/events/schema от `54030f0` до HEAD не менялись. Изменились только импорты в `tests/Golden/EventGoldenTest.php` и `tests/Golden/Support/GoldenWorld.php` (`Chatom\Webhooks\…` вместо старых webhook-классов). Это перенос P02.3, не смена wire.
- Четыре skip корневого SQLite-прогона в `check.log` (606 passed) — PostgreSQL-only: schema golden, SKIP LOCKED, lock wait, plan QRY-*. Это не скрытый красный продукт.

### Оформление, не продукт

`plan-lint` по-прежнему сообщает, что Completion Notes P01.1 и P01.2 не содержат строку `write-site: pre_mutation: <код> · pre_final: <код>`. В заметках есть только фрагмент `pre_final: allow`. P01.3–P01.5 эту строку печатают. Ошибки уже входят в `plan-lint-baseline.log` и не появились в этом аудите. Это не дефект гейтов и не повод переписывать продукт. Отдельной owning continuation нет.

## P02

Границы core/companions, самостоятельность Composer-пакетов и размещение JS совпадают с контрактом.

- `packages/delivery`, `packages/push`, `clients/` отсутствуют. `git grep clients/` вне plans/audits/planning/CHANGELOG пуст.
- Имена: `axiomasoft/chatom` и `axiomasoft/chatom-{attachments,broadcasting,forum,full,poll,presence,search,testkit,voice,webhooks}`. Core никого из companions не требует. Forum и voice требуют attachments. Full требует core, attachments, presence, webhooks, broadcasting.
- JS: `packages/{core,forum,poll,voice}/js`, npm `@axiomasoft/chatom`, `@axiomasoft/chatom-{forum,poll,voice}`, workspace `packages/*` и `apps/*`, `apps/playground` есть. `CLAUDE.md` содержит `packages/<name>/js`.
- `git archive HEAD packages/<p>` для 10 пакетов с `src/` не содержит `js/`, `package.json`, `tests/`, `phpunit.xml`, `testbench.yaml`. Десять `package_tree` из `archive-head.json` равны `git rev-parse HEAD:packages/<p>`.
- В `packages/core/src` нет `use` companion-namespace. Семь Legacy-интерфейсов перечислены в `docs/architecture/core-boundary.md` с владельцами удаления.
- Residue-сканер по правилам `CoreCompanionResidueTest` на текущем `packages/core/src`: 0 unlisted строк; все 15 записей `tests/Arch/core-companion-residue.json` совпали с `max`, включая три строки D37 (`CapabilityCompiler` 1, `ErrorStatus` 1, `SendMessageRequest` 2).

Повторное использование design GREEN обосновано. `artifacts/P02.8-execution/design-bookkeeping.diff` меняет только разделители ` ·` в Validation P02.8 и прозу Phase Handoff P02. Команды и ожидаемые исходы те же. Это не новый дизайн и не замена продуктового GREEN.

## Связь фаз

Гейтов P01 достаточно для переносов P02. Ownership дошёл от report-mode с baseline 37 до strict без baseline, как задаёт P02.8. Golden-байты wire не поехали. Per-package harness и archive export-ignore действуют на текущем дереве. Контракты фаз, код и closure digests согласованы. Расходится только каталог consumer receipts — finding ниже.

## Finding

### P02-RECEIPT-1 — receipts не доказывают только текущий набор пакетов

- Фаза / item: **P02 / P02.8**. Строка матрицы снята в P02.3 (`4a7c740`); файл квитанции последний раз записан в P02.1 (`838792e`).
- `tests/Consumer/matrix.json` содержит 14 строк и не содержит `cell-php84-l13-sqlite-delivery`.
- В `tests/Consumer/receipts/` лежит 15-й файл `cell-php84-l13-sqlite-delivery.json`, `observed_at` `2026-09-27T20:07:47Z`, `status: green`, ещё до разделения delivery.
- Все 14 текущих квитанций (`observed_at` `2026-09-28T09:14`–`09:20Z`) тоже содержат `axiomasoft-chatom-delivery-1.0.0-rc.1.zip` = `be3c9c50d2c4acce9279dd633f53a503f4e5e431a6b5c51b93daa484df4cc837` — тот же хеш, что в старой квитанции.
- `scripts/test-consumer-install.sh` этот zip больше не собирает. `scripts/consumer-receipt.php` хеширует каждый `*.zip` в `var/consumer-artifacts`, включая оставшийся файл.
- `source_sha256` ядра в `cell-php84-l13-sqlite-core.json` равен свежему хешу `packages/core`: `40a6049c88a36a6cb477e1f432bf1a84d4723c5a2e14e51271b00c1549ac29ce`. Статус установок текущих профилей этим не опровергнут. Опровергнут каталог артефактов: он всё ещё называет удалённый пакет.

**Owning continuation:** `exec-items: task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.8`

Исправление только этого доказательства: удалить orphan-квитанцию; писать в receipt только zip, собранные текущим `stage_package_archive`; пересобрать 14 квитанций матрицы из чистого каталога артефактов, без ключа delivery. PHP/JS/Arch/golden заново не гонять: их деревья совпадают с evidence. Существующий GREEN пунктов не заменять до этой сверки.

## Что Sol закрывает

P01: продуктового finding нет. Исторические Completion Notes не чинить. После сверки отчёта — `task:plan-close` P01.

P02: сначала continuation P02-RECEIPT-1, затронутая проверка — consumer receipts матрицы. Затем `task:plan-close` P02. После обеих фаз заново вычислить Next. Текущая продуктовая рекомендация остаётся P03.1 и этим аудитом не запускается. Тегирование, публикация и push не входят в объём.
