# HANDOFF — 2026-07-27 — after P2.2

**Next:** `run-items: task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.3` — событийный и
broadcast-контракт (`root/contracts/events-wire.md`), первый item фазы P2 после закрытого фасада

| Параметр | Значение |
|:--|:--|
| Model class | frontier — §3 Routing P2.3 `frontier/xhigh`, `Exec = manual`; `roadmap.md` строка 41 (`solo`, `plan-run (manual)`, `frontier/xhigh`) — расхождения с §3 нет |
| Effort | xhigh |
| Capabilities | — |
| Context | `same-session — item` — обычный item-by-item exec под предписанным маршрутом |
| Суть | Утвердить `EVT-01…EVT-19` с вердиктом, целевым payload'ом (поля + immutable DTO, НЕ Eloquent-модели), broadcast-именем и адресом по D11; канон «событие = переход состояния» с вердиктом по `MessageSending`; реестр типов событий; сопоставление 9 кейсов `WebhookEvent`; три гарантии `G-1…G-3` со способом проверки (`G-3` — через `ShouldDispatchAfterCommit`, не прозой); анти-петля агентов; флип `## 7. Contracts` `draft` → `frozen` |

```
/model frontier
/effort xhigh
/task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.3

РЕЖИМ: штатное исполнение item'а по ТЗ (артефакта ещё нет — производится с нуля).
ВХОД: plans/2026.07.26-CHATOM-API-FREEZE/phases/P2.md → item P2.3 целиком (Required Reads
  1–9 — в указанном порядке) · plan.md §2 Execution Rules (в т.ч. запрет формы Validation,
  D84), §5 D1/D2/D11/D17/D18/D50, §7 Contracts (строка `events-wire.md` — флип за этим
  item'ом) · Phase Context P2 (правило D17, tree anchor `45e14d5`, команда линтера).
СКОУП: артефакт `root/contracts/events-wire.md` по восьми пунктам Scope Included item'а;
  D-запись при необходимости; строка `## 6. Update Log`; флип `## 7. Contracts`
  `root/contracts/events-wire.md` `draft` → `frozen` (Validation п. 8а — проверка ДЕЛЬТЫ).
НЕ ТРОГАТЬ: `root/contracts/public-surface.md` (ЗАМОРОЖЕН — разделы 1–8, статус `frozen`
  в §7; правка = переоткрытие закрытых решений P2.1/P2.2) · `packages/**`, `clients/**`,
  `docs/**`, `planning/**` (кода в плане не пишем) · ТЗ соседних items фазы.
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); **P2 — 2/8 закрыто, фаза 🟡 In progress**.
Этот заход — закрывающий `plan-run P2.2` (бухгалтерия, контент не переписывался): item **закрыт
🟢 Done**. Сделано: (1) **Validation прогнана заново целиком — `9` из `9` passed**, п. 5 в новой
форме D84 (`find packages/core/src -maxdepth 1 -name Testing | wc -l` → `0`); (2) **флип
`## 7. Contracts`**: строка `root/contracts/public-surface.md` `partial: разделы 1–5` →
**`frozen`** (Validation п. 7а — дельта, `1`; владелец флипа — P2.2 по D56, артефакт завершён
разделами 6–8); (3) `## 4. Phase Index` P2 `1/8` → `2/8`; (4) статус item'а 🟡 → 🟢 в
`## Phase Status` и в теле item'а, `Last Updated` в §0; (5) строка `write-site:` переписана
ФАКТИЧЕСКИМ выводом `task_contract.evaluate` этого прогона — `pre_mutation: allow · pre_final:
allow` (`content_hash a24fdb1…`); (6) строка `## 6. Update Log`, перезапись этого файла, append
в `journal.jsonl`. Item-коммита у прогона нет: контент разделов 6–8 уже в `2302cdc` — записано в
Known Deviations как процессное отступление от топологии двух коммитов.

**Remaining:** P2–P8 — 42 items, закрыто 11 (P0 3 + P1 6 + P2.1 + P2.2). Далее по `roadmap.md`:
P2.3 → P2.4 → P2.5 → P2.6 → P2.7 → P2.8, затем P3. Батчей внутри P2 `roadmap.md` не объявляет —
все восемь items `solo`.

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta, §2 Execution Rules —
правило формы Validation D84, §3 Routing, §4 Phase Index, §5 D1–D84, §7 Contracts — **строка
`public-surface.md` теперь `frozen`**, §6 Update Log) · roadmap.md (`P2.3 — События и broadcast`:
`solo`, `plan-run (manual)`, `frontier/xhigh`) · phases/P0.md (закрыта) · phases/P1.md (закрыта) ·
phases/P2.md (**P2.1 🟢, P2.2 🟢**; P2.3–P2.8 ⬜) · phases/P3.md … P8.md · brief/ · findings/ ·
research/ · root/philosophy.md · root/glossary.md · root/core-boundary.md ·
root/layering-rules.md · root/contracts/scale-contract.md (`frozen`) ·
**root/contracts/public-surface.md (разделы 1–8, `frozen` — переоткрытие только новой D-записью)** ·
root/baseline-surface.md · index.md · open-questions.md (OQ-7 — живая запись) · journal.jsonl

**Open risks:**
- **Апстрим-дефект предиката жив (OQ-7).** Правка сделана в ФОРМЕ проверок этого плана, не в
  `task_contract`: любой другой план флота, положивший в `Validation` `2>/dev/null`, URL или
  абсолютный путь, получит `block:ACCEPTANCE_NOT_PUBLIC` на полностью выполненной работе.
  Владелец кода — план `2026.07.24-AGENT-RELIABILITY` (P2.6, swissknifeman
  `packages/task/lib/task/task_contract.py`); кросс-репо push — дело шины mAInd, не этого плана.
- **Заморозка класса `FAC-*` обусловлена тестом точки входа** (унаследовано от P2.2): вызовов
  фасада в монорепо `0`, резолвов `app('chatom')` `0`, тестов корневого менеджера `0` (на
  `45e14d5`) — снапшот охраняет поверхность, живость которой пока не доказана; адресат теста —
  **P5.1**, срок — **P8.3**.
- **`REV-05` расходится с `root/core-boundary.md` §3** (унаследовано от P2.1): строка «Уезжает»
  пакета chatom-push числит `Data/Messages/PushNotificationData` в его составе, тогда как ось
  `chatom.drivers.push` остаётся в ядре объявлением. Синхронизация — **P3.1**.
- **`13` из `21` контрактов получили `redesign`** (унаследовано): объём правок кода контролирует
  сводный реестр `WRK-*` (P7.1).
- **`CON-01`/`CON-03` (агенты) в статусе `defer` по D17** (унаследовано): адресат — P8.3; без
  реестра `NEW-01` к тегу оба обязаны получить `drop`.
- **Линтер: `0` ERROR / `6` WARN; новых от диффа item'а — `0`** (`--baseline HEAD`, на
  bookkeeping-коммите). Все шесть WARN — тот же ложноположительный класс, что принят планом на
  P0/P1: линтер считает литеральный токен-маркер незакрытых вопросов внутри текста, УТВЕРЖДАЮЩЕГО
  его отсутствие, и читает «Оркестрация не заявляется» как заявку. Владелец фикса — `plan_lint.py`
  (вне этого плана); локальная альтернатива — переформулировать DoR-строку без литерального
  токена во ВСЕХ фазах разом, владелец `plan-design`.
- Унаследованный риск фазы: `L3` нарушается — `9` из `14` обращений `packages/forum` в ядро не
  покрыты объявленной точкой расширения (`7` требуют контракта → P2.6, `2` дефекта → P7).

**Workarounds/Deferred/Open questions:**
- workarounds: правка формы Validation вместо правки предиката — сознательный местный обход
  апстрим-дефекта (D84 п. 3), цена и адресат записаны (OQ-7). Обходов в артефакте нет.
- deferred: заморозка класса `FAC-*` в снапшоте — только вместе с тестом точки входа (P5.1, срок
  P8.3); пересмотр вердикта `DX-01` (`InteractsWithChatom`) по доказанному спросу — P8.3; снятие
  док-обещания `InteractsWithChatom` — P7 (докблок `Chatable.php:9`), P8.1 (две страницы
  `docs/**/advanced/extending.md`), P8.4 (`ADR-001` → `superseded`); машинная проверка паритета
  докблок ↔ реализация — P5.2, снапшот докблока — P2.8.
- open_questions: **OQ-7** — `Decision pending (нужен владелец)`: передавать ли дефект предиката
  в план `2026.07.24-AGENT-RELIABILITY` или оставить запрет формы постоянной конвенцией флота.
  Гейтов владельца в плане по-прежнему два (P4.8, P6.5).
