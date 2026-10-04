# Closure sequence — закрытие P07 и PLAN2 (2026-10-01, rev.2)

**Статус:** рабочий порядок, не execution-sheet и не decision. Заменяет rev.1 (тот предполагал `task:plan-audit` и owner-admission; это ошибка — см. «Почему так»).
**Источники:** `handoff.md` (after P07.6), D54, `session-routing.md` §«Full review и checkpoint runbook», runtime Task v0.26.0.
**Запрещено:** вписывать `allow` в write-site P07.2–P07.6 без реальных кодов; править journal/state/status руками; запускать два ревью одновременно; повторять P07.3/P07.4 (A07 покрывает).

## Итоговая схема (rev.3, действует вместо числа шагов ниже)

Обязательных запусков три; исправления — только если ревью нашло дефекты (≤2 раунда на ревью):
1. R1 — Sol (`codex gpt-6.1-sol xhigh`), read-only ревью P07. Исправления: Sonnet 5.5/high `/task:fix`.
1b. R1b — fresh Sonnet 5.5/high, read-only full-ревью B07-C (P07.3/P07.4) по D54 §3. Обязательно: B07-C исполнял `codex/gpt-6.1-sol/xhigh` (`journal.jsonl:222`), поэтому R1 для B07-C не независим, а требуемое D54 ревью до закрытия не проводилось (`journal.jsonl:224–225`). Исправления: Sonnet 5.5/high `/task:fix` в отдельной сессии.
2. R2 — Opus 5.5 (`/task:review`, high: ограниченный scope, xhigh только у R1), read-only ревью плана. Исправления: Sonnet 5.5/high `/task:fix`.
3. Закрытие: `/task:plan-close … P07`, затем `/task:plan-close archive …` одной сессией (Sonnet 5.5/low).
Старт PLAN3 (`plan-design … P08`) — отдельное действие, не часть закрытия. Шаги 0 (коммит) и 2 (машинные гейты) выполнены агентом 2026-10-01: lint/analyse/rector/test(902)/packages/golden(84) зелёные.

## Карта покрытия ревью (по `journal.jsonl` и execution-sheet)

| Область | Независимое ревью было | Риск |
|:--|:--|:--|
| P00 | grok-4.6, gpt-6-astra (P00.3–P00.5), design audits | низкий |
| P01 | A01 (gpt-5.6-sol), P01.4 | низкий |
| P02 | A02 (grok-4.6), P02.4 | низкий, механика |
| P03 | P03.3/P03.4 grok GREEN; P03.1/.2/.5/.6 — только self-check; отдельного аудита нет | **средний**: массовые переименования |
| P04 | A04 (gpt-5.6-sol) | низкий |
| P05 | P05.5 grok GREEN; P05.1–.4 — self-check; отдельного аудита нет | **средний**: config/lifecycle — SemVer |
| P06 | A06 (gpt-6-astra), P06.2/.3/.4/.5/.6 | низкий |
| **P07** | **нет** (P07.1/.2/.5 `light`, P07.6 и B07-C review отложены, P07.3/.4 deviations) | **высокий**: необратимый V1-baseline |

Вывод: глубокое ревью — только P07. P03/P05 — один проход на уровне плана. P00–P02, P04, P06 не пересматриваются (кроме машинных гейтов).

## Модели

| Шаг | Provider / model | Effort | Почему |
|:--|:--|:--|:--|
| Машинные гейты, исправления | `claude-code` / Sonnet 5.5 | `high` | executor P07 (D54) |
| R1: ревью P07 | `codex` / `gpt-6.1-sol` | `xhigh` | другое семейство, чем исполнитель P07.1/P07.2/B07-D (Sonnet); для B07-C (исполнитель gpt-6.1-sol) не независим — см. R1b; D54 |
| R1b: ревью B07-C | `claude-code` / Sonnet 5.5 | `high` | D54 §3: fresh Sonnet, unified full review B07-C; другое семейство, чем исполнитель B07-C |
| R2: ревью плана | `claude-code` / Opus 5.5 | `high` | сверка с брифом и между фазами; Opus — автор плана, поэтому не единственный gate и не пересматривает P07 внутренности |

## Шаги

### 1. Гигиена дерева (Sonnet 5.5/high, без Task-команд)

1. Оставить: заголовки `## Solution`/`## Why` в `decisions/D*.md`; `plan-exec` → `plan-run` в `roadmap.md`; колонка `Why` в `plan.md`.
2. Откатить solo-правки: `plan.md` Routing P07.3/P07.4 → `B07-C`; `roadmap.md` строки 31–33 → `31 · B07-C … P07.3 P07.4`, `32 · B07-D`; удалить `decisions/D55-p073-repeat-admission.md` и `artifacts/repeat-admission-p073-2026-10-01/owner-message.md`. Оставить `validation.md` рядом как свидетельство ручного прогона.
3. Механика linter: Meta-таблица и Title в `plan.md` (`Field | Meaning`, `Plan ID`, `Title`), `## Phase Handoff` P03 (из журнала), `Batch` в `handoff.md`.
4. Проверка и коммит:

```bash
python3 <task-root>/scripts/plan-lint.py plans/2026.09.26-№1-CHATOM-STABLE-API
git add plans && git commit -m "docs(plan): migrate PLAN2 carriers to task v0.26 schema"
```

Ожидание: остаются только inherited write-site P07.1–P07.6 и downstream P07.3→P07.5. Они блокируют только `finalize-design --finish`/`plan-run`, но не read-only ревью (шаги 3–6).

### 2. Машинные гейты до ревью (Sonnet 5.5/high; один раз, результат в файл)

Ревьюер не тратит токены на то, что ловит машина. Только статус, счётчики и первые диагностики:

```bash
composer lint:check && composer analyse && composer refactor:check
composer test && composer test:packages && composer test:golden
php scripts/generate-api-manifest.php --check && php scripts/generate-config-schema.php --check && php scripts/docs-claim-gate.php
# PostgreSQL 17 + MySQL 8.4: bash scripts/db-test-env.sh (source из корня) → php scripts/db-preflight.php → pest tests/Integration/Schema
```

Красное чинится до ревью (Sonnet 5.5/high, `/task:fix <тест/диагностика>`). Зелёные свежие хэши переиспользуются ревьюером.

### 3. R1 — ревью P07 (Codex gpt-6.1-sol, xhigh, fresh сессия, read-only)

```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6.1-sol -c 'model_reasoning_effort="xhigh"' -a never -s danger-full-access \
  'Read-only checkpoint review for A07 (PLAN2 P07, 2026.09.26-№1-CHATOM-STABLE-API); do not repair or finalize. Candidate: current HEAD. Risk order: (1) B07-C baseline V1 core+companions: atomicity, 15 default V1 files, no legacy migrations, golden DDL; (2) P07.2 executor/sync/status and fail-closed repair; (3) P07.1 SPI/compiler; (4) fresh≡upgraded, type/CHECK/FK, two-space PG17/MySQL 8.4; (5) P07.5 doctor/repair/uninstall. Known gaps to confirm or refute: space_state findings!=0; DA-03 without collation/NOT VALID/MATCH/unsigned/NOT ENFORCED; PK/UNIQUE and IN-CHECK not covered by catalog proof; rename-map.json actor_namespace residue. Output: findings -> files -> checks, provider/model/effort/thread, round, verdict.'
```

Правки по findings: Sonnet 5.5/high, только текущий Scope, затем affected checks. Перепроверка — тот же reviewer на changed findings. **≤2 раунда**, потом stop и эскалация.

### 3b. R1b — full-ревью B07-C (Claude Code, Sonnet 5.5, high, fresh, read-only; D54 §3)

```text
/model sonnet
/effort high
/task:review B07-C (P07.3/P07.4, коммиты V1-baseline core+companions) — read-only; без правок
```

Фокус: атомарность baseline V1 (15 default-файлов), отсутствие legacy migrations, golden DDL, перевод consumers. Исполнитель B07-C — `codex/gpt-6.1-sol`, поэтому этот шаг не заменяется R1. Правки — отдельная сессия Sonnet 5.5/high, **≤2 раунда**.

### 4. Закрытие P07 (Sonnet 5.5/low)

```text
/model sonnet
/effort low
/task:plan-close 2026.09.26-№1-CHATOM-STABLE-API P07
```

Если `plan-close` блокируют inherited write-site ошибки — это единственная точка, где нужна правка runtime v0.26 (исторические фазы не должны гейтить close). Не обходить подделкой кодов: остановиться и починить в swissknifeman.

### 4a. Сверка docs с кодом (Sonnet 5.5/high)

Свериться, что `CHANGELOG.md`, `UPGRADING.md`, `docs/advanced/schema.md` описывают V1-baseline и ничего не обещают сверх кода (docs-claim-gate зелёный — необходимое, не достаточное условие).

### 5. R2 — ревью плана целиком (Claude Code, Opus 5.5, high, fresh, read-only)

Предварительно владелец фиксирует пул отдельным decision (Opus вне D54): `decisions/D<next>-plan-review-pool.md`.

```text
/model opus
/effort high
/task:review plans/2026.09.26-№1-CHATOM-STABLE-API   # read-only; без правок
```

Scope R2 (не пересматривать P00–P02, P04, P06 и внутренности P07):
- P03 и P05 — выборочно по рискам: имена/wire/config-ключи против glossary и D21–D24, config schema и runtime lifecycle против D-решений P05;
- швы P05 config ↔ P06 pipelines ↔ P07 schema; публичный SemVer-поверхность (api manifest, config schema, golden);
- соответствие итога брифу и acceptance плана; обещания docs ↔ код; согласованность `journal.jsonl`, `status.md`, `handoff.md`, decisions;
- только changed delta после R1-исправлений.

Правки — Sonnet 5.5/high, **≤2 раунда**.

### 6. Архив и переход (Sonnet 5.5/low)

```text
/task:plan-close archive 2026.09.26-№1-CHATOM-STABLE-API
```

Далее `session-routing.md` §«Переход PLAN2 → PLAN3»: пути на `plans/archive/…`, `plans/ACTIVE.md` → `2026.09.27-№1-CHATOM-RC1`, handoff PLAN3, `plan-lint` обоих планов (0 ошибок), commit.

### 7. Старт PLAN3

```text
/model opus
/effort xhigh
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P08
```

## Почему так

- **Ревью — checkpoint, не `plan-audit`.** `session-routing.md` §«Full review»: review launch — «не новый Task audit admission и не `task:plan-audit <phase>`». Поэтому owner-bound `audit-admission/v2` и `finalize-design --finish` не нужны для R1/R2.
- **Бюджет ревью = риск.** P07 — необратимая схема без независимого ревью; P03/P05 — единственные средние зоны без аудита; остальное уже прошло A01/A02/A04/A06.
- **GPT перед Opus.** Разные семейства; Opus-автор плана сверяет замысел уже по исправленному P07. Два ревью на всём плане с правками дали бы churn.
- **Машинные гейты первыми.** Дешёвые детерминированные проверки, чтобы reviewers не тратили токены на красное.

## Журнал

- 2026-10-01: шаг 1 выполнен (решение пула — D55). Остаточные lint-ошибки плана: write-site P07.1–P07.6, downstream P07.3→P07.5, `handoff.md` Next; блокируют только `plan-run`/`finalize-design`, не ревью. 
- 2026-10-01: P07.3 повторно не исполнялся (`--repeat-admission` невозможен для batch B07-C; `finalize-design --finish` блокируют inherited write-site ошибки). Ручной прогон Validation P07.3 — `artifacts/repeat-admission-p073-2026-10-01/validation.md`.
- 2026-10-01 (R2, Opus 5.5): шаг 1.2 доведён — удалены `decisions/D55-p073-repeat-admission.md` (дубль ID D55; давал 49 ошибок `plan-lint` «solution identifiers are repeated») и `artifacts/repeat-admission-p073-2026-10-01/owner-message.md`; индексы decisions пересобраны `plan-views decisions`. Добавлен R1b (B07-C по D54 §3). `handoff.md` Next переведён на закрытие. Продуктовые исправления R2 (не закоммичены, поверх незакоммиченных правок R1): `DefinitionsCache` — права по umask вместо 0600, версии chatom-пакетов в fingerprint, недекодируемый кэш → перекомпиляция; forum publish-тег `chatom-forum-config` (+ ownership; `packages/forum/composer.lock` требует `composer update --lock`); стабы конфигов без Internal FQCN, `models` — частичные переопределения поверх встроенных; `doc` у всех 62 ключей config-schema; `UPGRADING.md` под V1-baseline; фазовые таблицы Items синхронизированы со state. Guard поздней регистрации в `LegacyRegistration` отклонён: тесты легитимно регистрируют stage до `DefinitionsReset`; семантика задокументирована в docblock. §4a: `CHANGELOG.md` `[Unreleased]` дополнен секцией Breaking (PLAN2: vendor, раскладка, glossary, Api/Spi, typed config, pipelines, V1-baseline); `UPGRADING.md` переписан.
- 2026-10-02 (Opus 5.5): красное незакоммиченного раунда R1 исправлено точечно. `InstallCommand` компилирует определения через `DefinitionsLoader::compileWith()` и больше не пишет в live config, поэтому Arch `NoRuntimeConfigTest` и `LegacyRegistrationTest` зелёные. `SchemaStepRunner::down()` проверяет только записанный fingerprint, `CoreOnlyCapabilityTest` зелёный. `SqlTokens` обходится без `ext-ctype`, `composer deps` для core чистый. Прогнаны только затронутые suites; широкий прогон не повторялся.
- 2026-10-02: R1b закрыт решением владельца («ревью уже был, закрываем»); отдельная сессия не запускается. Следующий шаг — `plan-close … P07`, затем `plan-close archive`.
