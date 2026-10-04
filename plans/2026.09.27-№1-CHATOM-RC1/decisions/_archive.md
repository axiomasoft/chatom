<!-- plan-projection
projection: decision-archive
projection_version: v1
source_scope: decisions/
through: 2026-10-03/D18
inputs_sha256: 69587b1121f32e466cea80cf8e662e318fbbce2f1b73f2db18c71772ebe7c533
generated_by: task plan-views decisions
-->

# Solutions archive

> Do not manipulate by hand: this is a generated view.

| ID | Date | Status | Items | Solution |
|:--|:--|:--|:--|:--|
| D01 | 2026-09-27 | superseded | P08, P09, P10, P11, P12, P13, P14 | 1. После закрытия `PLAN2.P07` (и архивации PLAN2) фазы P08 → P09 → P10 → P11 → P12 → P13 → P14 проектируются **подряд**, каждая — на фактическом коде фундамента PLAN2 и на спроектированных контрактах предыдущих фаз PLAN3; затем `design-finish` → `audit-design` (другой провайдер) → исполнение по execution-sheet. 2. Формулировка «по фактическому коду после закрытия фаз-предшественников» (`plan.md` §0/§2, `roadmap.md`) заменяется п.1: катящаяся граница `PLAN2.D33` проходит между планами, не внутри PLAN3. 3. Отклонение исполнения от спроектированного контракта P08 — механизм `D-P08-X*` (как `D-P04-X*` в PLAN2); поправка дизайна зависимых фаз — `task:plan-design <ID> <Pn>` до их исполнения с повторным `finish` и аудитом. 4. Поэтапный finish/audit по отдельным фазам не используется (канон Task его не поддерживает). |
| D16 | 2026-10-03 | superseded | P09.1, P09.2, P09.3, P09.4, P09.5, P09.6 | Execution-sheet rows 9–11 (P09.1–P09.5) recommend executor and auto-fix `grok/grok-4.7` at the row effort (xhigh / high / medium). Row 12 (P09.6 Review P09) recommends `codex/gpt-6.1-sol/xhigh` in a fresh session. Routing classes, efforts and Review shape in `plan.md` §3 are unchanged; only the advisory model cells change. |
