# HANDOFF — 2026-09-27 — after P07

**Next:** audit-design: task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design

| Параметр | Значение |
|:--|:--|
| Batch | n/a |
| Model class | frontier |
| Effort | xhigh |
| Capabilities | repository-read |
| Context | cold-start-root: whole-plan-independent-audit |
| Суть | Независимый whole-plan design audit PLAN2 (P00–P07) против fingerprint `finalize-design --finish`; вердикт GREEN открывает исполнение по execution-sheet `roadmap.md` (строка 1: `task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.1 P00.2`). |

**Provider-native command** (`session-routing.md` B01; автор дизайна — opus, поэтому не claude). Codex — на другой
машине: из корня клона chatom (`session-routing.md` §«Запуск на другой машине»):

```bash
git pull --ff-only
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="xhigh"' -a never -s danger-full-access '$ task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design'
```

Запасной (cursor, `session-routing.md` B01):

```bash
agent --workspace "$(git rev-parse --show-toplevel)" --model grok-4.7 --force --sandbox disabled --trust --approve-mcps 'task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design'
```

GREEN → аудитор пишет Next = строка 1 execution-sheet (`run-items: task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.1 P00.2`,
implementation/high) с launch-block трёх провайдеров (`plan.md` §2 «Эстафета между агентами», `session-routing.md` §«Эстафета»).

Non-GREEN → точечная починка `task:plan-design 2026.09.26-№1-CHATOM-STABLE-API <Pn>` (opus/high) → повтор аудита (≤2 раундов).

**Done:**
- **Finish** (2026-09-27): группировка пересчитана по полному графу (фазы линейны P00 → … → P07, внутрифазный порядок D-Pxx-01;
  кросс-фазных групп канон не допускает) — состав 32 admissions не изменился; `execution-sheet/v1` записан в `roadmap.md`
  (одна строка на admission: команда, route = максимум членов, review); `finalize-design --finish` ✓.
- **D33** (accepted, 2026-09-27; owner delegation + author-choice): катящийся дизайн; PLAN2 = P00–P07 «фундамент 1.0: пакеты, API/SPI, config,
  pipelines, schema»; фазы PLAN3.P08–PLAN3.P14 перенесены без смены номеров в преемник **PLAN3** `plans/2026.09.27-№1-CHATOM-RC1` (цель `1.0.0-rc.1`,
  публикация — owner-gate PLAN3). Все ссылки PLAN2 на перенесённые фазы квалифицированы (`PLAN3.P08.4`); неизменяемые носители — D33 п.5.
- `plan.md`: Meta/Context/Rules/Routing/Contracts под новую цель; Routing — только P00–P07, строки в порядке исполнения, «Почему» solo-строк
  называет конкретную границу; составы групп не менялись (канон Task: batch — только смежные номера; P02.5 и P04.1+P04.3 объединить нельзя);
  `roadmap.md` — карта P00–P07 и «Предложение группировки для finish» (32 группы, компилятор Routing); `session-routing.md` — только P00–P07.
- **P00.1/P00.2 доведены до стандарта детализации**: досье `research/P00-design.md` (карта кода, предвычисленные факты на `18fdea8`, runbooks,
  failure playbook, §Self-check), `artifacts/P00-design/examples.md` (Dockerfile, `baseline.sh`, neon, `surface-catalog.php`, `ts-imports.mjs`,
  эталоны), точные Validation; `finalize-design --phase P00` ✓.
- Согласованность P00–P07 проверена (`findings/02-p00-p07-consistency.md` C1–C9): зависимость P07 → P06 (было «P06 ∥ P07»), P00.1 → P00.2,
  session-routing без P04.6 и не в порядке D-P04-01, ссылки фаз на досье/captures и Inputs items (finish `self-contained-design/v1`),
  **входы bundle всех 47 items**: якоря `§N` в заголовках досье P00/P01, glob-пути, позиции без пути, `$A/…` — упали бы при исполнении.

**Remaining:** `task:plan-audit … design` (codex `gpt-6-astra`/xhigh, GREEN против текущего fingerprint); исполнение по
execution-sheet `roadmap.md` (строки 1–32 по порядку). Дизайн `PLAN3.P08` — после закрытия P07 (handoff PLAN3).

**Sources of truth:** `plan.md` (§2 «Эстафета между агентами» — порядок Next после каждой команды); `phases/P0*/P0*.md`; `decisions/` (D16–D33); `research/02-target-architecture.md`; досье
`research/P0{0..7}-design.md`; `findings/02-p00-p07-consistency.md`; `roadmap.md`; преемник `plans/2026.09.27-№1-CHATOM-RC1/plan.md`.

**Open risks:** docker-доступ владельца (P00/P01 §1) — блокирует исполнение; frontier-items P04.2/P04.4/P06.1/P07.1 могут отклониться от
предложений досье — механизмы `D-P04-X*`/`D-P06-X*`/`D-P07-X*`; VERIFY-AT-EXEC (P04.1 playbook, P07 §3.9: TypeMap/FK/CHECK на PG и MySQL);
имена акторных колонок зависят от glossary P03.4 (R-ACTOR); P06 Validation требует PostgreSQL job, P07.3–P07.6 — PG **и MySQL**; JS не прогонялся
при дизайне P03 (pnpm 12/Node), MySQL known-red, owner-only регистрации vendor/npm (`PLAN3.P14.5`).

**Workarounds/Deferred/Open questions:**
- workarounds: —
- deferred: F-P02-01 prune outbox → P06.5 (спроектировано); F-P06-02 outbox для `channel.open-direct` → `PLAN3.P10.1`; forum actions на операциях → `PLAN3.P08.4`; `LegacyRegistration::{stage,configSections,schemaComponent}()` → `PluginRegistrar::{stage,config,schema}()` `PLAN3.P08.1`; `EgressPolicy` → `PLAN3.P09.1`; Octane smoke → `PLAN3.P14`; хранилище узлов (`poll_extensions` → механизм узлов) → `PLAN3.P08.2`; профильные индексы — новые шаги `PLAN3.P11`; Agent registry/trigger → `PLAN3.P08.9`
- open_questions: D32 (forum → attachments) → решение в `PLAN3.P08.4`; до него действует промежуточное объявление ребра (D-P02-09)
