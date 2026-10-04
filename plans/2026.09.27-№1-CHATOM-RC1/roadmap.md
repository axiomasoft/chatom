# Roadmap — 2026.09.27-№1-CHATOM-RC1

**Обновлён:** 2026-10-04 · **Соответствует plan.md:** P08 детализирована (2026-10-01), P09 детализирована (2026-10-03), P10 детализирована (2026-10-04), P11–P14 — скелеты; порядок D05

## Жизненный цикл плана (катящийся дизайн, `PLAN2.D33`, D05)

0. **Гейт старта исполнения:** `PLAN2.P07` закрыта и PLAN2 архивирован (`plans/ACTIVE.md` → этот план) — D02, preflight §4.0 `research/P08-design.md`.
1. Для каждой фазы по порядку карты: `task:plan-design 2026.09.27-№1-CHATOM-RC1 <Pn>` на фактическом коде → строки execution-sheet этой фазы →
   `task:plan-close 2026.09.27-№1-CHATOM-RC1 <Pn>` (D05). P08 детализирована 2026-10-01.
2. Whole-plan `finish` — перед P14; `audit-design` не обязателен (нет `Design Audit: required`), независимая проверка — review `full` items.
3. P14.5 — только owner-gate `[OWNER-GATE:PUBLISH-1.0-RC]`.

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

| Admission | Command | Route | Review | Executor (provider/model + effort) | Independent Reviewer + effort or self-check | Auto-fix executor + effort/limit | Checkpoint | Order / short risk reason |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| 1 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.1` | `frontier/high` | `full` | `claude-code/opus/high` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/opus/high`, ≤2 rounds | — | SPI + компилятор графа; preflight §4.0 |
| 2 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.2` | `implementation/xhigh` | `full` | `claude-code/sonnet/xhigh` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/sonnet/xhigh`, ≤2 rounds | — | узлы: целостность документов |
| 3 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.3` | `implementation/high` | `full` | `claude-code/sonnet/high` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/sonnet/high`, ≤2 rounds | — | attachments + voice; residue core |
| 4 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.4` | `implementation/xhigh` | `full` | `claude-code/sonnet/xhigh` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/sonnet/xhigh`, ≤2 rounds | — | poll + forum операции; риск SPI-барьеров |
| 5 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.5` | `implementation/high` | `full` | `claude-code/sonnet/high` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/sonnet/high`, ≤2 rounds | — | остальные companions; удаление моста |
| 6 · B08-F | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.6 P08.7` | `implementation/high` | `light` | `claude-code/sonnet/high` | self-check, same executor | `claude-code/sonnet/high`, ≤2 rounds | — | recommended: frontend ∥ testkit |
| 7 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.8` | `frontier/high` | `full` | `claude-code/opus/high` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/opus/high`, ≤2 rounds | — | внешний плагин: доказательство SPI |
| 8 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.9` | `frontier/high` | `full` | `claude-code/opus/high` | `codex/gpt-6.1-sol/xhigh`, fresh | `claude-code/opus/high`, ≤2 rounds | close P08 | Agent SPI; затем plan-close P08 → design P09 |
| 9 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P09.1` | `implementation/xhigh` | `full` | `codex/gpt-6.1-sol/xhigh` | `grok/grok-4.7/high`, fresh | `codex/gpt-6.1-sol/xhigh`, ≤2 rounds | — | SSRF boundary + schema step; не одновременно с P10.2 |
| 10 · B09-B | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P09.2 P09.3 P09.4` | `implementation/high` | `none` | `grok/grok-4.7/high` | self-check, same executor | `grok/grok-4.7/high`, ≤2 rounds | — | recommended: secrets → probe/uploads → матрица (P09.4 последним) |
| 11 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P09.5` | `implementation/medium` | `none` | `grok/grok-4.7/medium` | self-check, same executor | `grok/grok-4.7/medium`, ≤2 rounds | — | fuzz + CI security + docs |
| 12 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P09.6` | `frontier/high` | `none` | `codex/gpt-6.1-sol/xhigh`, fresh (≠ executor grok P09.2–P09.5, D17) | read-only review item (verdict file) | — | close P09 | Review P09; находки → owning item; затем plan-close P09 |
| 13 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.1` | `implementation/high` | `none` | `claude-code/sonnet/high` | self-check, same executor | `claude-code/sonnet/high`, ≤2 rounds | — | CE envelope + ActorRef; основа остальных P10 |
| 14 · B10-A | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.2 P10.3` | `implementation/high` | `none` | `claude-code/sonnet/high` | self-check, same executor | `claude-code/sonnet/high`, ≤2 rounds | — | recommended: webhooks ∥ problem+OpenAPI; независимые файлы |
| 15 · B10-B | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.4 P10.5 P10.6` | `implementation/high` | `none` | `claude-code/sonnet/high` | self-check, same executor | `claude-code/sonnet/high`, ≤2 rounds | — | recommended: TS-генерация → клиенты → docs (последовательно) |
| 16 · solo | `task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.7` | `frontier/high` | `none` | `codex/gpt-6.1-sol/xhigh`, fresh (≠ executor P10.1–P10.6) | read-only review item (verdict file) | — | close P10 | Review P10; находки → owning item; затем plan-close P10 → design P11 |

Строки P11–P14 добавляются при дизайне соответствующей фазы (D05). Executor/Reviewer — рекомендуемые модели пула; класс/effort не понижаются.
