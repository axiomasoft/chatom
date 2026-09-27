# Roadmap — 2026.09.27-№1-CHATOM-RC1

**Обновлён:** 2026-09-27 · **Соответствует plan.md:** top layer (фазы не детализированы; перенесены из PLAN2 по `PLAN2.D33`)

## Жизненный цикл плана (катящийся дизайн, `PLAN2.D33`)

0. **Гейт старта:** `PLAN2.P07` закрыта (`plans/2026.09.26-№1-CHATOM-STABLE-API/status.md`: P07 🟢/🟠). До этого
   фазы плана не детализируются — дизайн строится на фактическом коде фундамента, не на проекциях.
1. `task:plan-design 2026.09.27-№1-CHATOM-RC1 P08` … `P14` — подряд, по порядку карты ниже, на фактическом коде
   фундамента PLAN2 и спроектированных контрактах предыдущих фаз (D01: исполнение Task допускает только после
   finish по всем фазам). Каждая фаза: 11-польные item-контракты, Routing Batch,
   Required Reads, Validation, dossier (`research/Pn-design.md`, `research/Pn-design-rag.md`,
   `artifacts/Pn-design/examples.md`, `artifacts/Pn-design-rag/*`) по стандарту детализации (`plan.md` §2).
2. `task:plan-design 2026.09.27-№1-CHATOM-RC1 finish` — execution-sheet.
3. `task:plan-audit 2026.09.27-№1-CHATOM-RC1 design` — независимый аудит, GREEN.
4. Исполнение по execution-sheet; P14.5 — только owner-gate `[OWNER-GATE:PUBLISH-1.0-RC]`.

Решения `PLAN2.D16`–`PLAN2.D33` приняты — все фазы проектируются на них.

## Карта фаз

| Фаза | Суть | Маршрут (детали и модели — `session-routing.md`) | Зависимости | Owner gate |
|:--|:--|:--|:--|:--|
| P08 | Plugin SPI, nodes/codecs, перевод companions, frontend registry, testkit, acme-badge, Agent SPI | design fr/high · exec impl/high–xhigh, fr/high | `PLAN2.P06`, `PLAN2.P07` (закрыт PLAN2 фундамент) | — |
| P09 | security hardening | design fr/high · exec impl/medium–xhigh | P08 | — |
| P10 | wire: CloudEvents, Standard Webhooks, problem+json, TS из схем, клиенты | design fr/high · exec impl/medium–high | P08 | — |
| P11 | performance envelope | design fr/high · exec impl/medium–high, fr/high | `PLAN2.P07`, P10 | SLO-пороги (D в дизайне) |
| P12 | PHPStan max+strict, mutation, гигиена, Roave prep | design fr/high · exec econ/high–impl/high | P09, P10, P11 | — |
| P13 | docs & DX | design fr/high · exec econ/high–impl/high | P12 | — |
| P14 | RC квалификация, dry-run публикации | design fr/high · exec impl/high, fr/high | P13 | `[OWNER-GATE:PUBLISH-1.0-RC]` |

Параллелизм: P09 ‖ P10 (обе после P08).

## Критический путь и риски

| Риск | Где | Митигация |
|:--|:--|:--|
| SPI-пробелы всплывают поздно | P08 (forum) | инвентарь SPI `PLAN2.P04.4` заранее; forum — отдельный item; acme-badge как внешний тест |
| Отклонения frontier-items фундамента (`PLAN2.D-P04-X*`, `D-P06-X*`, `D-P07-X*`) меняют входы | P08–P10 | дизайн фаз только после закрытия `PLAN2.P07`, по фактическому коду (`PLAN2.D33`) |
| Wire-стандарты ломают клиентов | P10 | общие фикстуры PHP↔TS, генерация типов |
| Объём P12 (level max на 40k+ строк) | P12 | по пакетам, от малых к большим; раньше — нет (двойная работа) |
| npm scope/vendor занят третьей стороной | P14 | owner регистрирует рано (не публикация кода; статус — `PLAN2.P00.4`) |

<!-- execution-sheet/v1 -->

| Admission | Command | Route | Review |
|:--|:--|:--|:--|
| — | заполняется при `task:plan-design … finish` | — | — |
