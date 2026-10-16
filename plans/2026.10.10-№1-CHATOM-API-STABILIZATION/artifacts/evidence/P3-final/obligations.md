# Выход P3 — obligations O3.1–O3.6 (P3.17)

Candidate: база `13cf1241` + рабочее дерево P3.17 (коммит P3.17). Логи и check-evidence — `artifacts/evidence/P3.17/` (`ev-<id>.json`: cmd, exit, sha256 лога). Все проверки — один раз на финальном дереве; красные промежуточные прогоны сохранены как `*-run*-red.log` и разобраны в `plan.py log` P3.17.

| # | Что доказать | Тест / команда | Результат | Evidence |
|:--|:--|:--|:--|:--|
| O3.1 | Код = type-map/target-structure | Одноразовый scan HEAD (`tools/scan-modules.php` = `artifacts/inventory/scan.php` + корни `packages/core/modules/*`) против `tests/Fixtures/Ownership/target-map.json` (= plan target-map, digest совпадает, + D31/D28/D34) `tools/compare.py`; `TargetMapConformanceTest`, `ClassmapOwnershipTest` (authoritative classmap: один owner на FQCN); `pending-relocation.json` = `[]` | **green**: 1104 типа = 1104 целей, 0 вне карты / не на месте / с другим marker или owner / отсутствующих / retired-ещё-живых; V1 11 passed; V2 exit 0 | `o31-scan-diff.json`, `scan-head-modules.json.gz`, V1.log, V2.log |
| O3.2 | Relocation без rewrite данных | `ModuleRelocationRehearsalTest` (6 owners + adapters) на sqlite/pgsql/mysql против снимка P3.2; снимок не перезаписан (`git log -- tests/Fixtures/Relocation` = 1) | **green**: V4 exit 0 на трёх движках; V3 exit 0 | V4.log, V3.log |
| O3.3 | Disable/re-enable над заполненной DB | Шаг 7 rehearsal (installed-inactive, journal +0, job неактивного модуля без эффекта, D13/D33) + `ModuleBootstrapCacheTest` (реальный bootstrap toggle) | **green**: V4 exit 0 (3 движка) | V4.log |
| O3.4 | Ownership guards ловят нарушения | `OwnershipNegativeControlsTest` N1–N12 (включая JS guard N8), в составе полного прогона и отдельно | **green**: V4 (3 движка; JS guard теперь исполняется и в DB-контейнерах), S-ownership 21 passed | V4.log, S-ownership.log |
| O3.5 | Поставка | Packed composer no-dev consumers: core-only (L12/L13, sqlite/pgsql, minimal без ext-curl/ext-redis), каждый модуль, all-modules (L12/L13, sqlite/pgsql), acme-badge; npm tarball (`check-js-pack`, TypeScript forum npm-pack consumer); `pnpm quality:js` (bundle graph headless без UI/module) | **green**: V7 13 строк матрицы, S-jspack, S-ts, V6 exit 0 | V7.log, S-jspack.log, S-ts.log, V6.log, `tests/Consumer/receipts/*` |
| O3.6 | Активация в реальном bootstrap | `ModuleBootstrapCacheTest` (uncached vs `config:cache`+`route:cache`, toggle без stale routes, discovery/без), `ModuleProviderLifecycleTest` (нет `$bindings/$singletons`) | **green**: V4 exit 0 (3 движка, хосты pgsql/mysql больше не делят каталог) | V4.log |

## Полные прогоны (V-list P3.17)

| V | команда | exit |
|:--|:--|:--|
| V1 | pest TargetMapConformance + ClassmapOwnership + ApiTransitionMap | 0 |
| V2 | pending-relocation пуст | 0 |
| V3 | снимок Relocation — 1 коммит | 0 |
| V4 | `scripts/t all` — sqlite 3087 passed/78 skip, pgsql 3141/24, mysql 3125/40 | 0 |
| V5 | `composer check` | 0 |
| V6 | `pnpm quality:js` | 0 |
| V7 | `bash scripts/test-consumer-install.sh` | 0 |
| V8 | `composer --working-dir=examples/acme-badge test` — 21 passed | 0 |
| доп. | `composer test:packages` (core+модули 1604, testkit 26, dependency analyser), `-p core --filter=EndpointGroup`, `check-js-pack`, TS consumer | 0 |

## Карта перехода и CHANGELOG

- `tests/Fixtures/Api/transition-map.json` воспроизводится генератором (`scripts/api-transition-map.php` синхронизирован: 16 platform-строк P3.5–P3.9/P3.13 и testkit member); 26 surface-строк, из них 14 P3 — `artifacts/evidence/P3.17/surfaces.md`.
- Машинная сверка baseline→дерево REST/config/npm (`surfaces-diff.json`): каждое изменение покрыто строкой карты; пробелы закрыты **D35**.
- CHANGELOG Unreleased содержит все строки P3 upgrade-map + D35 и порядок drain очередей.

## Дефекты, найденные итоговой сверкой (исправлены в P3.17)

1. pgsql: trigger functions и таблицы переживали тесты без RefreshDatabase → rehearsal `functions` / PopulatedBaseline падали в полном прогоне (`tests/TestCase.php`).
2. `ModuleBootstrapCacheTest`: параллельные pgsql/mysql контейнеры делили `var/bootstrap-cache/<case>-<pid>`.
3. DB runner image без node → JS guard O3.4 не исполнялся на pgsql/mysql (`tools/testing/php/Dockerfile`; локальный образ пересобран).
4. Dependency analyser core: suggested module-only зависимости (P3.12 carry-over).
5. acme-badge: ожидания realtime до P3.4 (adapter broadcasting в core).
6. Генератор transition-map отставал от fixture; upgrade-map отставал от кода (D35).

## Не закрыто / рекомендации для P4

- mysql seed 1792122856 (worker w1): однократный order-dependent fail `MessageFilesSlotTest`/`InstalledInventory…` (повтор полного mysql зелёный) — triage флейков в G11.
- Существующие образы `chatom-test-php8x` не пересобираются автоматически (`_db_image` проверяет только наличие) — у других хостов/CI-кэшей нужен rebuild для node.
- `artifacts/inventory/scan.php` не знает module roots; для P4 G2 использовать TargetMapConformanceTest (по каталогу owners), а не scan.php.
- UPGRADING (P4 T12) должен включить строки D35.

Невыполненных obligations нет; P4 может детализироваться.
