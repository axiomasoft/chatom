# Roadmap — 2026.09.26-№1-CHATOM-STABLE-API

**Обновлён:** 2026-09-27 · **Соответствует plan.md:** P00–P07 детализированы (D33: фазы `PLAN3.P08`–`PLAN3.P14` — в преемнике)

## Жизненный цикл плана

1. `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P00` … `P07` — ✓ (по одной фазе; досье
   `research/Pn-design.md`, `research/Pn-design-rag.md`, `artifacts/Pn-design/examples.md`, `artifacts/Pn-design-rag/*`).
2. `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish` — ✓ 2026-09-27: execution-sheet ниже (группы предложения приняты без изменений).
3. `task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design` — независимый аудит, GREEN.
4. Исполнение по execution-sheet.
5. После закрытия P07 — дизайн преемника `PLAN3.P08` (`plans/2026.09.27-№1-CHATOM-RC1`, D33).

Решения D16–D31 приняты владельцем 2026-09-26 до дизайна; D33 (2026-09-27) — катящийся дизайн и разделение.

## Карта фаз

| Фаза | Суть | Маршрут (детали и модели — `session-routing.md`) | Зависимости | Owner gate |
|:--|:--|:--|:--|:--|
| P00 | baseline, верификация, glossary, сверка D16–D31 | design fr/high · exec impl/medium–fr/high | — | решения приняты 2026-09-26 |
| P01 | страховочная сетка: анализ всех пакетов, per-package тесты, ownership gate, CI, golden | design fr/high · exec impl/medium–high | P00 | — |
| P02 | пакеты: namespace-корни, vendor, split delivery, вынос attachments, config per package, JS колокация, тесты по пакетам | design fr/xhigh · exec econ/high–impl/high | P01 | — |
| P03 | глоссарий-переименования, feature modules | design fr/high · exec impl/medium–high | P02 | — |
| P04 | `#[Api]/#[Spi]`, модульные API, DTO, ErrorCode, 0 internal-импортов | design fr/xhigh · exec impl/medium–fr/high | P03 | — |
| P05 | typed config sections, optimize-кэш, lifecycle/Octane | design fr/high · exec impl/medium–high | P04 | — |
| P06 | operation pipelines, фазы, stages DAG, инварианты | design fr/xhigh · exec impl/high–xhigh, fr/high | P05 | — |
| P07 | schema steps, baseline v1 сквош, sync/status/doctor/repair, two-space | design fr/xhigh · exec impl/high–xhigh, fr/high | P05, **P06** (DoR P07: `SpaceTransactions`, receipt store, операции на раннере) | — |

Порядок строго последовательный: P00 → P01 → … → P07 (P07 строится на коде P06; прежнее «P06 ∥ P07» снято — `findings/02-p00-p07-consistency.md` C1).
Фазы `PLAN3.P08`–`PLAN3.P14` — `plans/2026.09.27-№1-CHATOM-RC1/roadmap.md`.

## Критический путь и риски

| Риск | Где | Митигация |
|:--|:--|:--|
| Массовые переносы ломают поведение незаметно | P02, P03 | golden P01, per-package тесты, Rector-карты, check-affected |
| Сквош схемы теряет инвариант | P07 | fresh≡upgraded, doctor, существующие race-тесты |
| Frontier-items отклоняются от предложений досье | P04.2, P04.4, P06.1, P07.1 | механизмы `D-P04-X*`/`D-P06-X*`/`D-P07-X*`; дизайн PLAN3 — после P07 по фактическому коду (D33) |
| Нет docker у исполнителя | P00–P07 | окружение `artifacts/P00/env/Dockerfile` (P00.1) → `$PHP84` P01; без docker — стоп и эскалация |

## Группировка и порядок исполнения (пересчитано при finish по полному графу)

Finish 2026-09-27: граф зависимостей линеен по фазам (P00 → … → P07; §Dependencies фаз), внутрифазный порядок — D-P01 Phase Context,
D-P02-01 … D-P07-01; кросс-фазные группы канон не допускает, поэтому пересчёт по полному графу не меняет состав групп.
Проверено компилятором Routing (`task_contract.compile_batch_routing`) на текущем `plan.md` §3: группы смежны по номерам,
один Exec и одна фаза на группу; маршрут и ревью группы — максимум членов. Порядок строк = порядок исполнения.
Внутри группы команда перечисляет items по номеру; фактический порядок — колонка «Порядок» (группы `recommended:`
допускают dependency-safe порядок и ready-подмножество).

| № | Batch | Items (команда) | Порядок | Exec | Route | Review |
|--:|:--|:--|:--|:--|:--|:--|
| 1 | B00-A | P00.1 P00.2 | P00.1 → P00.2 (P00.2 использует окружение P00.1) | plan-run | implementation/high | light |
| 2 | B00-B | P00.3 P00.4 P00.5 | по номеру | plan-run | frontier/high | full |
| 3 | B01-A | P01.1 P01.2 | по номеру | plan-run | implementation/high | light |
| 4 | solo | P01.3 | — | plan-run | implementation/high | full |
| 5 | B01-C | P01.4 P01.5 | **P01.5 → P01.4** (CI-интегратор последним) | plan-run | implementation/high | light |
| 6 | B02-A | P02.1 P02.2 | по номеру | plan-exec | implementation/medium | light |
| 7 | solo | P02.5 | до B02-C (D-P02-01) | plan-exec | implementation/medium | light |
| 8 | B02-C | P02.3 P02.4 | по номеру | plan-run | implementation/high | full |
| 9 | solo | P02.6 | — | plan-run | economy/high | light |
| 10 | solo | P02.7 | — | plan-run | implementation/high | full |
| 11 | solo | P02.8 | — | plan-exec | implementation/medium | light |
| 12 | B03-A | P03.1 P03.2 | по номеру | plan-exec | implementation/medium | light |
| 13 | solo | P03.3 | — | plan-run | implementation/high | full |
| 14 | solo | P03.4 | — | plan-run | implementation/high | full |
| 15 | B03-D | P03.5 P03.6 | по номеру | plan-exec | implementation/medium | light |
| 16 | solo | P04.1 | D-P04-01 №1 | plan-run | implementation/high | full |
| 17 | solo | P04.3 | D-P04-01 №2 | plan-run | implementation/high | light |
| 18 | solo | P04.2 | D-P04-01 №3 | plan-run | frontier/high | full |
| 19 | solo | P04.6 | D-P04-01 №4 | plan-run | implementation/high | full |
| 20 | solo | P04.4 | D-P04-01 №5 | plan-run | frontier/high | full |
| 21 | solo | P04.5 | D-P04-01 №6 | plan-exec | implementation/medium | light |
| 22 | solo | P05.1 | — | plan-run | implementation/high | full |
| 23 | B05-B | P05.2 P05.3 P05.4 | по номеру | plan-run | implementation/high | light |
| 24 | solo | P05.5 | — | plan-run | implementation/high | full |
| 25 | solo | P06.1 | — | plan-run | frontier/high | full |
| 26 | solo | P06.2 | — | plan-run | implementation/xhigh | full |
| 27 | B06-C | P06.3 P06.4 | по номеру | plan-run | implementation/high | full |
| 28 | B06-D | P06.5 P06.6 | по номеру | plan-run | implementation/high | full |
| 29 | solo | P07.1 | — | plan-run | frontier/high | full |
| 30 | solo | P07.2 | — | plan-run | implementation/high | full |
| 31 | solo | P07.3 | — | plan-run | implementation/xhigh | full |
| 32 | B07-D | P07.4 P07.5 P07.6 | по номеру | plan-run | implementation/high | full |

Отклонённые объединения (канон: batch — только смежные номера одной фазы, один Exec, frontier не смешивается):
P02.5 с B02-A (номер не смежен), P04.1+P04.3 (не смежны), P01.3 с B01-A/B01-C и P03.3+P03.4, P05.1/P05.5 с B05-B
(граница контекста — Почему в §3 Routing), P07.2+P07.3 (xhigh поднял бы P07.2 и объединил необратимый сквош с исполнителем миграций).

<!-- execution-sheet/v1 -->

Итоговая группировка `finish` (2026-09-27): единственный источник команд исполнения. Строки — в порядке исполнения;
внутри группы фактический порядок — колонка «Порядок» таблицы выше. Route/Review строки — максимум членов;
провайдер выбирает одну модель на admission (`session-routing.md`).

| Admission | Command | Route | Review |
|:--|:--|:--|:--|
| 1 · B00-A | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.1 P00.2` | `implementation/high` | `light` |
| 2 · B00-B | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.3 P00.4 P00.5` | `frontier/high` | `full` |
| 3 · B01-A | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.1 P01.2` | `implementation/high` | `light` |
| 4 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.3` | `implementation/high` | `full` |
| 5 · B01-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.4 P01.5` | `implementation/high` | `light` |
| 6 · B02-A | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.1 P02.2` | `implementation/medium` | `light` |
| 7 · solo | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.5` | `implementation/medium` | `light` |
| 8 · B02-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.3 P02.4` | `implementation/high` | `full` |
| 9 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.6` | `economy/high` | `light` |
| 10 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.7` | `implementation/high` | `full` |
| 11 · solo | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.8` | `implementation/medium` | `light` |
| 12 · B03-A | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P03.1 P03.2` | `implementation/medium` | `light` |
| 13 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P03.3` | `implementation/high` | `full` |
| 14 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P03.4` | `implementation/high` | `full` |
| 15 · B03-D | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P03.5 P03.6` | `implementation/medium` | `light` |
| 16 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.1` | `implementation/high` | `full` |
| 17 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.3` | `implementation/high` | `light` |
| 18 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.2` | `frontier/high` | `full` |
| 19 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.6` | `implementation/high` | `full` |
| 20 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.4` | `frontier/high` | `full` |
| 21 · solo | `task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P04.5` | `implementation/medium` | `light` |
| 22 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.1` | `implementation/high` | `full` |
| 23 · B05-B | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.2 P05.3 P05.4` | `implementation/high` | `light` |
| 24 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.5` | `implementation/high` | `full` |
| 25 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.1` | `frontier/high` | `full` |
| 26 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.2` | `implementation/xhigh` | `full` |
| 27 · B06-C | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.3 P06.4` | `implementation/high` | `full` |
| 28 · B06-D | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.5 P06.6` | `implementation/high` | `full` |
| 29 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.1` | `frontier/high` | `full` |
| 30 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.2` | `implementation/high` | `full` |
| 31 · solo | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.3` | `implementation/xhigh` | `full` |
| 32 · B07-D | `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.4 P07.5 P07.6` | `implementation/high` | `full` |
