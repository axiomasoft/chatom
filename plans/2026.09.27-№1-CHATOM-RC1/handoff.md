# HANDOFF — 2026-09-27 — after P08

**Next:** waiting: PLAN2.P07 закрыта (`plans/2026.09.26-№1-CHATOM-STABLE-API/status.md`: P07 🟢 Done или 🟠 Done with deviations) → design-phase: task:plan-design 2026.09.27-№1-CHATOM-RC1 P08

| Параметр | Значение |
|:--|:--|
| Batch | n/a |
| Model class | frontier |
| Effort | high |
| Capabilities | repository-read, perplexity-web, context7, web-search |
| Context | continue-root |
| Суть | Детализировать P08 (Plugin SPI) по фактическому коду после закрытия PLAN2.P07: `Plugin`/`PluginManifest`/`PluginRegistrar`, компилятор плагин-графа (+кэш `PLAN2.P05`), перевод швов `LegacyRegistration::{stage,configSections,schemaComponent}` (`PLAN2.P05`–`PLAN2.P07`) в registrar, `NodeDefinition` + codecs/upgraders/`UnknownNode`, companions как плагины, frontend registry, testkit, `examples/acme-badge`, Agent SPI P08.9 (`PLAN2.D31`). Входы — `PLAN2` досье §6 «Для последующих фаз» (`research/P0{4..7}-design.md`). Ресерч по `plan.md` §2 до контрактов, затем досье по стандарту детализации. |

**Provider-native command:**

```text
# НЕ раньше: PLAN2.P07 закрыта (plans/2026.09.26-№1-CHATOM-STABLE-API/status.md — P07 🟢/🟠)
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P08
```

**Done:** план создан решением `PLAN2.D33` (катящийся дизайн, 2026-09-27): фазы P08–P14 перенесены из PLAN2 без смены номеров как скелеты
верхнего слоя (цели, границы, Planned Outcomes, Phase Assurance, маршруты §3 Routing); ссылки на PLAN2 квалифицированы (`PLAN2.D25`,
`PLAN2.P07.3`, пути `plans/2026.09.26-№1-CHATOM-STABLE-API/…`).

**Remaining:** после закрытия `PLAN2.P07` — `task:plan-design … P08` … `P14` по одной фазе (по фактическому коду); `finish`; `task:plan-audit … design`;
исполнение; P14.5 — owner-gate публикации.

**Sources of truth:** `plan.md`; `phases/P*/P*.md`; решения PLAN2 `plans/2026.09.26-№1-CHATOM-STABLE-API/decisions/` (D16–D33);
`plans/2026.09.26-№1-CHATOM-STABLE-API/research/02-target-architecture.md`; досье PLAN2 `research/P0{4..7}-design.md` §6.

**Open risks:** отклонения frontier-items фундамента (`PLAN2.D-P04-X*`, `PLAN2.D-P06-X*`, `PLAN2.D-P07-X*`) меняют входы P08 — дизайн P08 читает
фактический код, не проекции; forum (11k строк) может вскрыть SPI-пробелы (P08.4); owner-only регистрации vendor/npm (`PLAN2.P00.4` → P14.5).

**Workarounds/Deferred/Open questions:**
- workarounds: —
- deferred: приняты от PLAN2 (`plans/2026.09.26-№1-CHATOM-STABLE-API/handoff.md` deferred): F-P06-02 outbox `channel.open-direct` → P10.1; forum actions на операциях → P08.4; `LegacyRegistration::{stage,configSections,schemaComponent}()` → P08.1; `EgressPolicy` → P09.1; Octane smoke → P14; хранилище узлов → P08.2; профильные индексы — новые schema steps P11; Agent registry/trigger → P08.9
- open_questions: `PLAN2.D32` (ребро forum → attachments, proposed) — решение в P08.4
