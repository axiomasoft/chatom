# HANDOFF — 2026-07-27 — after P2.1

**Next:** ЗАПУСК ВРУЧНУЮ: `frontier/high`

| Параметр | Значение |
|:--|:--|
| Model | frontier/high (§3 Routing строка P2.2) |
| Thinking | high — фасад как главная точка входа консьюмера, открытое решение о составе и docblock-паритете |
| Context | continue (/clear) — ручной item |
| Суть | P2.2: разделы 6–8 того же артефакта `root/contracts/public-surface.md` — состав фасада `FAC-01…FAC-10` с вердиктом и поведением при отсутствующем feature-пакете, судьба DX-обёрток (`InteractsWithChatom`, `Testing/`-фейк), правило паритета «докблок ↔ реализация»; флип §7 `partial → frozen` принадлежит ЭТОМУ item'у (D56) |

`Exec = manual` (§3 Routing): голый промпт item'а — `/model` + `/effort` затем
`/task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.2`.
```
/model frontier
/effort high
/task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.2
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); **P2 открыта — 1/8**. Этим прогоном
закрыт **P2.1** (item-коммит `8194618`, bookkeeping — следующий за ним): произведены
разделы 1–5 `root/contracts/public-surface.md` — вердикт на каждый из `21` контракта
(`keep` 6 / `redesign` 13 / `move` 2) плюс `12` строк уровня метода (там же `drop`
`UserResolver::resolveById` и `PresenceStore::keys`, `rename` `findDirectChannel` →
`findDirect` и `$url` → `$locator`); три блокирующие находки D18 закрыты вердиктом с
записанной ценой (D83): `BLOCK-1` — скоуп-индекс присутствия вместо `keys(pattern)`,
`BLOCK-2` — роль `bot` в `MemberRole` НЕ вводится (машинность — свойство актора, не роли),
`BLOCK-3` — ранг роли и класс направленных действий вместо трёхмерной матрицы грантов;
`NEW-01…06` (отсутствующее нужное), `REV-01…07` (сквозные оси сигнатур). Строка §7
`root/contracts/public-surface.md` переведена `draft → partial: разделы 1–5`; флип в
`frozen` не выставлялся — владелец P2.2. Known Deviations пусты, эскалации не было;
write-site: `pre_mutation: allow · pre_final: allow`.

**Remaining:** P2–P8 — 42 items, закрыто 10 (P0 3 + P1 6 + P2.1). Ближайший шаг — P2.2
(`frontier/high`, `Exec = manual`). Вход P2.2 — разделы 1–5 этого же файла: утверждённый
набор контрактов и их адреса; прокси `typing()` (`FAC-06`) и `presence()` (`FAC-07`)
описывают сервисы, уезжающие с M-07, а `pins()` (`FAC-04`) не задокументирован в
`@method`-блоке (`GAP-02`). Судьба трейта `InteractsWithChatom` (`NEW-02`) передана P2.2
явно — P2.1 зафиксировал пробел, вердикт не выносил.

`roadmap.md` строка `P2.2 — Фасад`: `solo`, `plan-run (manual)`, `frontier/high` — batch/
workflow-группы нет, расхождения с §3 Routing нет.

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta, §2 Execution Rules, §3 Routing, §4 Phase Index, §5 D1–D83, §7 Contracts, §6 Update Log) · roadmap.md · phases/P0.md (закрыта) · phases/P1.md (закрыта) · phases/P2.md (P2.1 🟢, Completion Notes; P2.2–P2.8 ⬜) … P8.md · brief/ · findings/ · research/03-planning-verdicts.md · research/04-gap-list.md · research/05-p1-premortem.md · research/06-model-stress-test.md · root/philosophy.md (P1.1) · root/glossary.md (P1.2) · root/core-boundary.md (P1.4) · root/layering-rules.md (P1.5) · root/contracts/scale-contract.md (P1.6 — `frozen`) · **root/contracts/public-surface.md (P2.1 — разделы 1–5, `partial`; разделы 6–8 производит P2.2)** · root/baseline-surface.md · index.md · open-questions.md (пуст) · journal.jsonl

**Open risks:**
- **`REV-05` расходится с `root/core-boundary.md` §3.** Строка «Уезжает» пакета chatom-push
  числит `Data/Messages/PushNotificationData` в его составе, тогда как ось
  `chatom.drivers.push` (`CON-10`) остаётся в ядре объявлением — значит её параметрический
  тип обязан остаться с ней, иначе ядро получает `use` из неймспейса feature-пакета и
  ломает инвариант `L1` и direction-тест УСЛ-5 (сегодня оба дают `0`). Решение принято в
  P2.1 (`REV-05`), сам файл `root/core-boundary.md` НЕ правился (вне `Files` item'а).
  Синхронизация строки — **P3.1** (финализация состава пакетов). Это не переоткрытие D11:
  D11 назначает адрес МОДУЛЮ, а не форме параметра объявленной оси.
- **`13` из `21` контрактов получили `redesign`** — то есть заморозке предшествует заметный
  объём правок кода. Правки планирует P7.2 и исполняет отдельный план; риск — что часть
  вердиктов до кода не доедет и снапшот P2.8 закрепит фактическую, а не утверждённую
  поверхность. Носитель контроля — сводный реестр работ `WRK-*` (P7.1).
- **`CON-01`/`CON-03` (агенты) закрыты со статусом `defer` по D17** — точка чтения
  (`NEW-01 AgentRegistry`) не существует; срок — до объявления `1.0.0`, адресат решения
  «вошло или `drop`» — **P8.3**. Если реестр к тегу не появится, оба контракта обязаны
  получить `drop`, а не просочиться в снапшот молча.
- **Линтер: `0` ERROR / `6` WARN, новых от диффа P2.1 — `2` (оба WARN).** Обе строки — на
  `phases/P2.md`, появились от перевода фазы `⬜ → 🟡` и являются ложными срабатываниями того
  же класса, что уже несут закрытые P0 и P1: литеральный токен `[NEEDS CLARIFICATION]`
  засчитывается внутри DoR-строки, которая утверждает его отсутствие, а «заявляет
  оркестрацию» — на Phase Context, который дословно говорит обратное. Фикс — сужение двух
  проверок `plan_lint.py` (владелец вне этого плана) либо переформулировка DoR-строки во всех
  фазах разом (`plan-design`). Исполнителем item'а текст фазы не правится.
- Унаследованный риск фазы: `L3` нарушается — `9` из `14` обращений `packages/forum` в ядро
  не покрыты объявленной точкой расширения (`7` требуют контракта → P2.6, `2` дефекта → P7).

**Workarounds/Deferred/Open questions:**
- workarounds: — (обходных решений в артефакте нет).
- deferred: вердикт по трейту `InteractsWithChatom` (`NEW-02`) — P2.2; статус `defer` у
  `CON-01`/`CON-03` — срок P8.3; поле-уровневая гранулярность прав (`REV-07`) сознательно
  не вводится, механизм замены — переопределение политики панели (`EXT-11`).
- open_questions: — (`open-questions.md` пуст; P2.1 новых развилок владельца не открыл —
  гейтов в плане по-прежнему два, P4.8 и P6.5).
