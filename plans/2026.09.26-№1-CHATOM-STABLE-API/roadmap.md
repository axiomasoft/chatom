# Roadmap — 2026.09.26-№1-CHATOM-STABLE-API

**Обновлён:** 2026-09-30 · **Соответствует plan.md:** P00–P07 детализированы (D33: `PLAN3.P08`–`PLAN3.P14` — в преемнике; D34: execution routing/checkpoints; D51: уточнённый lifecycle P05)

## Жизненный цикл плана

1. `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P00` … `P07` — ✓ (досье `research/Pn-design.md`, `research/Pn-design-rag.md`, `artifacts/Pn-design/examples.md`, `artifacts/Pn-design-rag/*`).
2. `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish` — обновлён после DA13-01–03 reconciliation (D-P07-29), разрешённого владельцем в текущей сессии на текущей модели. Все P00–P07 детализированы, 32 admissions / 47 items сохранены. P00–P06: 41/41 GREEN; P07: 6 items Not started. Текущий fingerprint записывает finish.
3. **D52, owner accepted 2026-09-30:** после owning исправлений DA13-01–03 повторный whole-plan design audit не нужен. Решение разрешает исполнение текущего finished fingerprint через `PLAN_DESIGN_AUDIT_WAIVED_BY_OWNER`; audit GREEN не выдумывается. Новый material design delta инвалидирует waiver. Первый оставшийся admission — строка 29, P07.1; все item full-review/Validation и atomic B07-C сохраняются.
4. Исполнение строго по `execution-sheet/v1`; checkpoints — acceptance checks, не Task phase audits.
5. После закрытия P07 — дизайн преемника `PLAN3.P08` (`plans/2026.09.27-№1-CHATOM-RC1`, D33).

Решения D16–D31 приняты владельцем 2026-09-26; D33 (2026-09-27) — катящийся дизайн и разделение; D34 (2026-09-27) — конкретные модели, checkpoints и bounded auto-fix.

## Карта фаз

| Фаза | Суть | Маршрут (детали — execution-sheet) | Зависимости | Owner gate |
|:--|:--|:--|:--|:--|
| P00 | baseline, верификация, glossary, сверка D16–D31 | impl/medium–fr/high | — | решения приняты 2026-09-26 |
| P01 | страховочная сетка: packages, tests, ownership, CI, golden | impl/medium–high | P00 | — |
| P02 | namespace/vendor/split/config/JS/тесты по пакетам | impl/medium–high | P01 | — |
| P03 | glossary-переименования, feature modules | impl/medium–high | P02 | — |
| P04 | `#[Api]/#[Spi]`, API, DTO, ErrorCode, 0 internal-импортов | impl/medium–fr/high | P03 | — |
| P05 | typed config, optimize-кэш, lifecycle/Octane | impl/medium–high | P04 | — |
| P06 | operation pipelines, phases, stages DAG, инварианты | impl/high–xhigh, fr/high | P05 | — |
| P07 | schema steps, baseline v1, sync/status/doctor/repair, two-space | impl/high–xhigh, fr/high | P05, **P06** | — |

Порядок: P00 → P01 → … → P07. Фазы `PLAN3.P08`–`PLAN3.P14` — `plans/2026.09.27-№1-CHATOM-RC1/roadmap.md`.

## Критический путь и риски

| Риск | Где | Митигация |
|:--|:--|:--|
| Массовые переносы ломают поведение | P02, P03 | golden, per-package тесты, Rector-карты, check-affected |
| Сквош схемы теряет инвариант | P07 | required B07-C, A07 fresh≡upgraded/repair/two-space |
| API/SPI и transaction lifecycle расходятся | P04, P06 | full reviews + A04/A06 |
| Нет docker у исполнителя | P00–P07 | окружение P00.1 → `$PHP84`; без docker — стоп/эскалация |

## Порядок исполнения

Finish сохраняет 32 admissions и 47 items. P00–P06 завершены; первый оставшийся admission — строка 29, P07.1. По D52 повторный whole-plan design audit не требуется для fingerprint принятого waiver; item full-review/Validation остаются обязательными. Команда хранит канонический порядок членов; фактический порядок B01-C — P01.5 → P01.4. P04: P04.1 → P04.3 → P04.2 → P04.6 → P04.4 → P04.5. Required B07-C всегда принимается атомарно.

<!-- execution-sheet/v1 -->

Эта таблица — **единственное конкретное per-admission execution-расписание**. `Route`/`Review` — Task-поля; provider/model и actual effort — в следующих колонках. `—` в Checkpoint = нет отдельного integration audit.

| Admission | Command | Route | Review | Executor (provider/model + effort) | Independent Reviewer + effort or self-check | Auto-fix executor + effort/limit | Checkpoint | Order / short risk reason |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| 1 · B00-A | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.1 P00.2` | `implementation/high` | `light` | `codex/gpt-6-sol/high` | self-check, same executor | `codex/gpt-6-sol/high`, ≤2 rounds | — | P00.1 → P00.2; baseline feeds catalog |
| 2 · B00-B | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.3 P00.4 P00.5` | `frontier/high` | `full` | `codex/gpt-5.6-sol/high` | `cursor/grok-4.6/high`, fresh | `codex/gpt-5.6-sol/high`, ≤2 rounds | — | glossary/decisions/architecture |
| 3 · B01-A | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.1 P01.2` | `implementation/high` | `light` | `codex/gpt-6-sol/high` | self-check, same executor | `codex/gpt-6-sol/high`, ≤2 rounds | — | test platform + isolated harness |
| 4 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.3` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.6/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | ownership tool/gate |
| 5 · B01-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.4 P01.5` | `implementation/high` | `light` | `codex/gpt-6-sol/high` | self-check + A01 `codex/gpt-5.6-sol/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | A01 | **P01.5 → P01.4**; CI closes phase |
| 6 · B02-A | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.1 P02.2` | `implementation/medium` | `light` | `codex/gpt-6-sol/medium` | self-check, same executor | `codex/gpt-6-sol/medium`, ≤2 rounds | — | package names then namespace moves |
| 7 · solo | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.5` | `implementation/medium` | `light` | `codex/gpt-6-sol/medium` | self-check, same executor | `codex/gpt-6-sol/medium`, ≤2 rounds | — | config seam before split |
| 8 · B02-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.3 P02.4` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.6/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | bounded package split rows |
| 9 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.6` | `implementation/high` | `light` | `codex/gpt-6-sol/high` | self-check, same executor | `codex/gpt-6-sol/high`, ≤2 rounds | — | D34: testkit + 253 test moves |
| 10 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.7` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | npm exports/peers public API |
| 11 · solo | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.8` | `implementation/medium` | `light` | `codex/gpt-6-sol/medium` | self-check + A02 `cursor/grok-4.6/high`, fresh | `codex/gpt-6-sol/medium`, ≤2 rounds | A02 | package consumer boundary |
| 12 · B03-A | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P03.1 P03.2` | `implementation/medium` | `light` | `codex/gpt-6-sol/medium` | self-check, same executor | `codex/gpt-6-sol/medium`, ≤2 rounds | — | mechanical module relayout |
| 13 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P03.3` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.6/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | panel→space rename |
| 14 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P03.4` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.6/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | glossary rename set |
| 15 · B03-D | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P03.5 P03.6` | `implementation/medium` | `light` | `codex/gpt-6-sol/medium` | self-check, same executor | `codex/gpt-6-sol/medium`, ≤2 rounds | — | gate then reconciliation |
| 16 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.1` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | API SemVer gate |
| 17 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.3` | `implementation/high` | `light` | `codex/gpt-6-sol/high` | self-check, same executor | `codex/gpt-6-sol/high`, ≤2 rounds | — | P04 order #2; typed errors |
| 18 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.2` | `frontier/high` | `full` | `codex/gpt-5.6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-5.6-sol/high`, ≤2 rounds | — | P04 order #3; Application API |
| 19 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.6` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | P04 order #4; wire/views |
| 20 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.4` | `frontier/high` | `full` | `cursor/grok-4.7/high` | `codex/gpt-5.6-sol/high`, fresh | `cursor/grok-4.7/high`, ≤2 rounds | — | P04 order #5; SPI/0 internal imports |
| 21 · solo | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P04.5` | `implementation/medium` | `light` | `codex/gpt-6-sol/medium` | self-check + A04 `codex/gpt-5.6-sol/high`, fresh | `codex/gpt-6-sol/medium`, ≤2 rounds | A04 | P04 order #6; API/SPI seam |
| 22 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.1` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | ConfigSection SPI/compiler |
| 23 · B05-B | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.2 P05.3 P05.4` | `implementation/high` | `light` | `codex/gpt-6-sol/high` | self-check, same executor | `codex/gpt-6-sol/high`, ≤2 rounds | — | typed sections + guard |
| 24 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.5` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | lifecycle/leakage |
| 25 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.1` | `frontier/high` | `full` | `cursor/grok-4.7/high` | `codex/gpt-5.6-sol/high`, fresh | `cursor/grok-4.7/high`, ≤2 rounds | — | operation SPI/compiler |
| 26 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.2` | `implementation/xhigh` | `full` | `codex/gpt-6-sol/xhigh` | `codex/gpt-6-astra/high`, fresh | `codex/gpt-6-sol/xhigh`, ≤2 rounds | — | transactions/receipts risk |
| 27 · B06-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.3 P06.4` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `cursor/grok-4.7/high`, fresh | `codex/gpt-6-sol/high`, ≤2 rounds | — | operation auth/lifecycle |
| 28 · B06-D | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.5 P06.6` | `implementation/high` | `full` | `codex/gpt-6-sol/high` | `codex/gpt-6-astra/high`, fresh context; P06.5 receipt, resume P06.6 + A06 | `codex/gpt-6-sol/high`, ≤2 rounds/item/checkpoint | A06 | P06.5 finalize → required state → P06.6; seam on last review |
| 29 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.1` | `implementation/high` | `light` | `claude-code/sonnet-5-5/high` | self-check, same executor; independent review отложен до A07 (конец P07, D54) | `claude-code/sonnet-5-5/high`, ≤2 rounds | — | schema SPI/compiler |
| 30 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.2` | `implementation/high` | `light` | `claude-code/sonnet-5-5/high` | self-check, same executor; independent review отложен до A07 (конец P07, D54) | `claude-code/sonnet-5-5/high`, ≤2 rounds | — | migration lifecycle |
| 31 · B07-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.3 P07.4` | `implementation/xhigh` | `full` | `codex/gpt-6.1-sol/xhigh` | `claude-code/sonnet-5-5/high`, fresh | `codex/gpt-6.1-sol/xhigh`, ≤2 rounds | — | **required atomic** irreversible baseline |
| 32 · B07-D | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.5 P07.6` | `implementation/high` | `full` | `claude-code/sonnet-5-5/high` | `codex/gpt-6.1-sol/xhigh`, fresh context; P07.5 receipt, resume P07.6 + A07 (весь P07 включая отложенные .1/.2) | `claude-code/sonnet-5-5/high`, ≤2 rounds/item/checkpoint | A07 | P07.5 finalize → required state → P07.6; seam on last review |

### Checkpoint integration audits (acceptance checks; не execution admissions)

| ID | Gate / when | Independent auditor | Bounded acceptance seam | Blocking rule |
|:--|:--|:--|:--|:--|
| A01 | До finalize фактически последнего B01-C member P01.4 / close P01 | `codex/gpt-5.6-sol/high` | test isolation; топологически Node 22/24; CI consistency | Старт P02 запрещён до GREEN; P01.4 open |
| A02 | До finalize P02.8 / close P02 | `cursor/grok-4.6/high` | package consumer installs; dependency direction; wire/client exports | Старт P03 запрещён до GREEN; не гонять всю P01 без gap |
| A04 | До finalize P04.5 / close P04 | `codex/gpt-5.6-sol/high` | API/SPI; 0 internal imports; совместимость публичного afterCommit SPI contract/design (без требования к будущему P06 adapter) | Старт P05 запрещён до GREEN; не гонять всю P03 без gap |
| A06 | В full-review P06.6 до его finalize / close P06 | `codex/gpt-6-astra/high` | реальный dual-port; rollback; afterCommit; receipts; side-effect parity | После P06.5 GREEN/finalize reviewer context resume-ится на P06.6 + seam; старт P07 запрещён до GREEN |
| A07 | В full-review P07.6 до его finalize / close P07 | `codex/gpt-6.1-sol/xhigh` | phase-end review всего P07 (D54): отложенные P07.1 SPI/compiler и P07.2 migration lifecycle; fresh≡upgraded; required atomic B07-C; fail-closed repair; type/CHECK/FK; two-space PG/MySQL | После P07.5 GREEN/finalize reviewer context resume-ится на P07.6 + seam; P07.6 open до GREEN |

Checkpoint reviewer read-only: он находит и перепроверяет. Owning executor из исходной execution row применяет поправки только в current declared Scope и запускает affected Validation; ранее Done producer возвращается через owning Task re-entry/states на своём исходном route, а не route last consumer. Reviewer перепроверяет CHANGED findings. Максимум 2 fix/recheck-раунда на item/checkpoint; затем stop и эскалация с exact evidence. Нельзя ослаблять validation, расширять product scope или запускать неограниченные repeated full audits.

В recommended B06-D/B07-D один свежий reviewer actor/context переиспользуется инкрементально и может потребовать несколько invocations: review producer .5 → GREEN receipt → finalize .5 → consumer получает `.state.md` → resume reviewer на consumer .6 delta + A06/A07 seam. Required B07-C — исключение: общая atomic Validation/full-review до первого close.

Каждый full/checkpoint receipt фиксирует exact candidate/code + validation hash, provider/model/effort/thread, `findings → files → checks`, round и final GREEN. Повторяются только changed checks; неизменённые fresh hashes переиспользуются. Grok effort/cwd/model берутся из provider state; `auto` и self-attestation запрещены. При недоступном пине допустим только явный fallback из этого же pool с той же role, same-or-higher effort и моделью не executor; иначе `route-unavailable` без притворного запуска.
