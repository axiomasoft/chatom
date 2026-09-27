---
id: D33
date: 2026-09-27
status: accepted
item: P00.1
items: [P00.1, P00.2]
supersedes: []
superseded_by: null
---
# D33 — Катящийся дизайн и разделение плана: PLAN2 = P00–P07, преемник PLAN3 = P08–P14

**Actor:** owner delegation + author-choice (claude-opus-5-5/high, Claude Code, 2026-09-27).
Цитата владельца (2026-09-27), делегирование выбора метода: «я полагаюсь на тебя, если ты
считаешь, что это улучшит разработку».
**Evidence:** RAG:— `plan.md` §2 (D16: до `1.0.0-rc.1` ничего не публикуется);
`research/P04-design.md` (D-P04-24, механизм `D-P04-X*`), `research/P06-design.md` (`D-P06-X*`),
`research/P07-design.md` (`D-P07-X*`, VERIFY-AT-EXEC §3.9, R-ACTOR) — дизайн P04–P07 уже
опирается на проекции кода, которого ещё нет; `handoff.md` (после P07): P08–P14 — скелеты;
Task canon (`swissknifeman:packages/task/lib/task/plan_readiness.py::design_snapshot`):
skeleton-фаза блокирует `finish`, поэтому P08–P14 не могут оставаться в PLAN2 до finish.

## Решение

1. **Катящийся дизайн (rolling wave).** Верхний слой и необратимые решения (D16–D31) фиксируются
   заранее; детальный дизайн фазы (`task:plan-design <plan> <Pn>`) делается непосредственно перед
   её исполнением, по фактическому коду после исполнения предшественников.
2. **Разделение плана.** PLAN2 (`2026.09.26-№1-CHATOM-STABLE-API`) = P00–P07, цель — «фундамент
   1.0: пакеты, API/SPI, config, pipelines, schema»; далее `finish` → независимый design audit →
   исполнение. Фазы P08–P14 (скелеты верхнего слоя) переносятся **без изменения номеров** в план-
   преемник **PLAN3** (`plans/2026.09.27-№1-CHATOM-RC1`), цель которого — квалифицированный
   `1.0.0-rc.1` и подготовка публикации (owner-gate `PUBLISH-1.0-RC`).
3. **Механизм по канону Task.** Фазы P08–P14 удаляются из `phases/` PLAN2 и создаются в PLAN3
   (Task layout v2 не имеет статуса «перенесено»; `⛔ Skipped by decision` означает отказ от работы,
   а skeleton-фаза в PLAN2 блокирует `design_snapshot`/`finish`). Номера фаз и items сохраняются;
   таблица соответствия тождественна (`PLAN2.P08.n` верхнего слоя = `PLAN3.P08.n`).
4. **Владение фактами.** Решения D01–D33, `research/01–03`, `findings/00–01`, `brief/` остаются в
   PLAN2; PLAN3 ссылается на них квалифицированно (`PLAN2.D25`, `PLAN2.P07.3`, путь
   `plans/2026.09.26-№1-CHATOM-STABLE-API/…`). Внутри PLAN2 ссылки на перенесённые фазы — только
   квалифицированные (`PLAN3.P08.4`).
5. **Неизменяемые носители.** Append-only записи `decisions/D01–D32`, дословный `brief/`, raw
   captures (`artifacts/research-rag/`, `artifacts/Pn-design-rag/`), raw-выводы команд
   (`artifacts/Pn-design/facts/`), `journal.jsonl` и генерируемые виды не переписываются: в них
   неквалифицированные `P08`–`P14` читаются как `PLAN3.P08`–`PLAN3.P14` по этому решению.
   Исключение внутри нормативных носителей — литерал продукта `packed P12 core …`
   (`scripts/docs-claim-gate.php:556`), цитируемый в `research/P01-design.md` §4: это имя фазы
   `PLAN1.P12` в строке кода, не ссылка на PLAN2.
6. **Порядок.** Дизайн первой фазы PLAN3 (`P08`) начинается после закрытия `PLAN2.P07`
   (фазы-предшественника, на фактическом коде которой строится Plugin SPI).

## Почему

- **Дёшево переделывать.** До `1.0.0-rc.1` ничего не публикуется (D16): изменение формы, найденное
  при исполнении P04–P07, не требует алиасов; детальный дизайн P08–P14 «вперёд» пришлось бы
  перепроектировать после неизбежных отклонений frontier-items (`D-P04-X*`, `D-P06-X*`, `D-P07-X*`).
- **Меньше проекций.** Дизайн P04–P07 уже содержит VERIFY-AT-EXEC и проекции имён на непостроенный
  код (R-ACTOR); P08–P14 зависели бы от проекций второго порядка.
- **Раньше исполнение.** PLAN2 проходит `finish` + design audit и открывает исполнение фундамента,
  не дожидаясь дизайна 7 фаз, которые от него зависят.
- Альтернативы отклонены: (a) дизайн всех P00–P14 до исполнения (исходный `Execution Mode`) —
  проекции второго порядка, поздний старт; (b) оставить P08–P14 скелетами в PLAN2 со статусом
  `⛔` — искажает смысл статуса (работа не отменена) и не снимает блок skeleton в `finish`;
  (c) новые номера фаз в PLAN3 (P1…P7) — ломает все существующие ссылки дизайна P00–P07 без пользы.

## Consequences

- PLAN2: `plan.md` (Meta `Document Type`/`Execution Mode`, §1 цель, §2 правило публикации, §3
  Routing без строк P08–P14, §7 Contracts), `roadmap.md` (карта фаз P00–P07 + ссылка на PLAN3,
  предложение группировки для finish), `handoff.md` (Next = `design-finish`), `index.md`,
  `session-routing.md` (этапы P08–P14 → PLAN3), `phases/P00–P07/*` и досье `research/P0*-design*.md`
  (ссылки → `PLAN3.P08…P14`); `status.md`/decision views регенерируются.
- PLAN2 Remaining до finish: доработка P00.1/P00.2 до стандарта детализации (`research/P00-design.md`,
  `artifacts/P00-design/examples.md`) и `finalize-design --phase P00`.
- PLAN3: создаётся с фазами P08–P14 (скелеты), Routing верхнего слоя, handoff
  `waiting: PLAN2.P07 закрыта → design-phase P08`.
- `plans/ACTIVE.md` остаётся на PLAN2 (исполнимый план); PLAN3 активируется после закрытия PLAN2.
