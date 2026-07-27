# HANDOFF — 2026-07-27 — after P2

**Next:** `run-items: task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.2` — закрывающий
бухгалтерский прогон P2.2 (контент разделов 6–8 уже в `2302cdc`, переписывать нечего)

| Параметр | Значение |
|:--|:--|
| Model class | frontier — §3 Routing P2.2 `frontier/high`, `Exec = manual`; `plan-run` инвертирует routing-гейт и сверяет ФАКТИЧЕСКУЮ сессию с предписанием |
| Effort | high |
| Capabilities | — |
| Context | `same-session — item` — обычный item-by-item exec под предписанным маршрутом |
| Суть | Блокер снят (D84): токен `2>/dev/null` убран из Validation, `pre_final` P2.2 на текущем дереве — `allow`. Прогон обязан: заново прогнать все 9 Validation, выставить флип `## 7. Contracts` `partial: разделы 1–5` → `frozen`, счётчик P2 `1/8` → `2/8`, статус item'а 🟡 → 🟢, строку `write-site:` — фактическим выводом `task_contract.evaluate` собственного прогона, строку `## 6. Update Log` |

```
/model frontier
/effort high
/task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.2

РЕЖИМ: закрытие уже произведённой работы (не re-design и не переписывание артефакта):
  разделы 6–8 `root/contracts/public-surface.md` закоммичены в `2302cdc`, спека item'а
  исправлена `plan-design` (D84) — остаётся бухгалтерия закрытия по §8 протокола.
ВХОД: plans/2026.07.26-CHATOM-API-FREEZE/phases/P2.md → item P2.2 (блок ✅ ESCALATION,
  Completion Notes, Pending Work — там перечислены пять обязанностей закрывающего прогона) ·
  plan.md §5 D84 (почему форма Validation изменилась), §2 Execution Rules (запрет формы),
  §7 Contracts (строка, которую предстоит перевести в `frozen`) · open-questions.md OQ-7
  (апстрим-часть, этому прогону НЕ принадлежит).
СКОУП: 1) прогнать все 9 пунктов Validation P2.2 заново, п. 5 — в новой форме
  `find packages/core/src -maxdepth 1 -name Testing | wc -l` → `0`; 2) флип строки
  `root/contracts/public-surface.md` в `## 7. Contracts` `partial: разделы 1–5` → `frozen`
  (Validation п. 7а — проверка ДЕЛЬТЫ); 3) `## 4. Phase Index` P2 `1/8` → `2/8`;
  4) статус P2.2 🟡 → 🟢 в `## Phase Status` и `Last Updated` в §0; 5) строка `write-site:`
  — фактическим выводом `task_contract.evaluate` СВОЕГО прогона; 6) строка `## 6. Update Log`,
  перезапись `handoff.md`, append в `journal.jsonl`; 7) бухгалтерский коммит (item-коммит
  контента уже есть — `2302cdc`, повторного не будет: сказать это в отчёте как отступление
  от штатной топологии двух коммитов).
НЕ ТРОГАТЬ: содержимое разделов 1–8 `root/contracts/public-surface.md` (артефакт готов;
  правка = переоткрытие закрытых решений P2.1/P2.2) · Validation/ТЗ items P3.1, P3.2, P5.5
  (их форма уже исправлена этим же заходом, повторно не править) · `packages/**`,
  `clients/**`, `docs/**`, `planning/**` (кода в плане не пишем) ·
  `packages/task/**` в swissknifeman (апстрим-дефект — OQ-7, не этот прогон).
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); **P2 — 1/8 закрыто, фаза 🟡 In progress**.
Этот заход — `plan-design P2.2` (design-item, ни один item не закрыт): **снят блокер эскалации,
из-за которого полностью выполненный P2.2 не мог закрыться**. Диагноз перепроверен НЕ на копии
каталога, а на рабочем дереве прямым вызовом компилятора (`task_contract.build` +
`task_contract.pre_final`): до правки `P2.2 → ACCEPTANCE_NOT_PUBLIC`, после — `None` (`allow`),
контроль `P2.1 → None` в обеих точках. Причина: предикат режет `Validation` на клаузы по
разделителю ` · `, у items плана этого разделителя нет (одна клауза), и клауза метится
`internal` от любого токена, который `PORTABILITY_PATH_RE` + `is_external_path` числят внешним
путём, — `2>/dev/null` даёт `/dev/null`. Сделано: (1) **свип по ВСЕМ 48 items** — заражённых
ровно `4` (P2.2 п. 5, P3.1 п. 8, P3.2 п. 7, P5.5 п. 7; ни один не закрыт), все переведены на
форму `find … -maxdepth … -name … | wc -l` с тождественным выводом (`0` в каждом из четырёх),
после правки items с нулём публичных клауз — `0`; (2) запрет абсолютных путей и перенаправлений
в поле `Validation` внесён в **§2 Execution Rules** — правило на все будущие items, включая
недетализированные; (3) **D84** в §5 с провенансом, тремя рассмотренными вариантами и записанной
причиной отказа от двух; (4) развилка 7 в `## Обсуждение` (`Resolved → D84`); (5) **OQ-7** в
`open-questions.md` — апстрим-дефект предиката со статусом `Decision pending (нужен владелец)`;
(6) P2.2 разблокирован: ESCALATION-блок помечен снятым (провенанс сохранён), `Escalation Needed`
→ `no`, статус item'а 🔴 → 🟡, статус фазы P2 🔴 → 🟡 синхронно в §4 и `## Phase Status`,
Version `0.15.0` → `0.16.0`.

**Remaining:** P2–P8 — 42 items, закрыто 10 (P0 3 + P1 6 + P2.1); P2.2 исполнен, но не закрыт —
следующий шаг именно он. Далее по `roadmap.md`: P2.3 → P2.4 → … → P2.8, затем P3.

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta, §2 Execution Rules —
**новое правило формы Validation**, §3 Routing, §4 Phase Index, §5 D1–D84, §7 Contracts, §6 Update
Log, `## Обсуждение` развилка 7) · roadmap.md (`P2.2 — Фасад`: `solo`, `plan-run (manual)`,
`frontier/high` — расхождения с §3 нет) · phases/P0.md (закрыта) · phases/P1.md (закрыта) ·
phases/P2.md (P2.1 🟢; **P2.2 🟡 — блок ✅ ESCALATION, Completion Notes, Pending Work**; P2.3–P2.8
⬜) · phases/P3.md (**Validation P3.1 п. 8 и P3.2 п. 7 исправлены**) · phases/P5.md (**Validation
P5.5 п. 7 исправлена**) … P8.md · brief/ · findings/ · research/ · root/philosophy.md ·
root/glossary.md · root/core-boundary.md · root/layering-rules.md · root/contracts/scale-contract.md
(`frozen`) · **root/contracts/public-surface.md (разделы 1–8 — контент полон; §7 по-прежнему
`partial: разделы 1–5`, флип за закрывающим прогоном)** · root/baseline-surface.md · index.md ·
**open-questions.md (OQ-7 — живая запись)** · journal.jsonl

**Open risks:**
- **Апстрим-дефект предиката жив (OQ-7).** Правка сделана в ФОРМЕ проверок этого плана, не в
  `task_contract`: любой другой план флота, положивший в `Validation` `2>/dev/null`, URL или
  абсолютный путь, получит тот же `block:ACCEPTANCE_NOT_PUBLIC` на полностью выполненной работе.
  Владелец кода — план `2026.07.24-AGENT-RELIABILITY` (P2.6, swissknifeman
  `packages/task/lib/task/task_contract.py`); кросс-репо push — дело шины mAInd (`plan-protocol`
  §11), не этого плана.
- **§7 Contracts занижает готовность до закрывающего прогона** (унаследовано): строка
  `root/contracts/public-surface.md` несёт `partial: разделы 1–5` при фактически готовых 1–8.
  По D79 п. 1 `partial` — НИЖНЯЯ граница и ложным утверждением не становится, но потребитель
  (`clients/*`, план работ по коду) не увидит готовности фасада, пока флип не выставит `plan-run`.
- **`REV-05` расходится с `root/core-boundary.md` §3** (унаследовано от P2.1): строка «Уезжает»
  пакета chatom-push числит `Data/Messages/PushNotificationData` в его составе, тогда как ось
  `chatom.drivers.push` остаётся в ядре объявлением. Синхронизация — **P3.1**.
- **`13` из `21` контрактов получили `redesign`** (унаследовано): объём правок кода контролирует
  сводный реестр `WRK-*` (P7.1).
- **`CON-01`/`CON-03` (агенты) в статусе `defer` по D17** (унаследовано): адресат — P8.3; без
  реестра `NEW-01` к тегу оба обязаны получить `drop`.
- **Линтер: `0` ERROR / `6` WARN; дельта к `HEAD` — ERROR `Δ 0`, WARN `Δ 0`** (одна строка
  переформулирована: маркеров `[NEEDS CLARIFICATION]` в `phases/P2.md` стало `4` вместо `5` —
  снялась цитата токена в ESCALATION-блоке, — и статус фазы в тексте WARN сменился с 🔴 на 🟡).
  Класс WARN тот же ложноположительный, что уже принят планом на P0/P1: линтер считает литеральный
  токен внутри текста, УТВЕРЖДАЮЩЕГО его отсутствие, и читает «оркестрация не заявляется» как
  заявку. Команда — `plan-lint.py … --baseline HEAD`; сравнение множеств прогнано на копии дерева
  `HEAD` (`git archive`), а не на абсолютных счётчиках.
- Унаследованный риск фазы: `L3` нарушается — `9` из `14` обращений `packages/forum` в ядро не
  покрыты объявленной точкой расширения (`7` требуют контракта → P2.6, `2` дефекта → P7).

**Workarounds/Deferred/Open questions:**
- workarounds: правка формы Validation вместо правки предиката — сознательный местный обход
  апстрим-дефекта (D84 п. 3), цена и адресат записаны (OQ-7). Обходов в артефакте нет.
- deferred: заморозка класса `FAC-*` в снапшоте — только вместе с тестом точки входа (P5.1, срок
  P8.3); пересмотр вердикта `DX-01` по доказанному спросу — P8.3; снятие док-обещания
  `InteractsWithChatom` — P7 (докблок), P8.1 (две страницы docs), P8.4 (`ADR-001`).
- open_questions: **OQ-7** — `Decision pending (нужен владелец)`: передавать ли дефект предиката
  в план `2026.07.24-AGENT-RELIABILITY` или оставить запрет формы постоянной конвенцией флота.
  Гейтов владельца в плане по-прежнему два (P4.8, P6.5).
