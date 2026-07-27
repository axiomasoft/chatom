# HANDOFF — 2026-07-27 — after P2.2

**Next:** `/task:plan-design 2026.07.26-CHATOM-API-FREEZE P2.2` — снять блокер формы Validation

| Параметр | Значение |
|:--|:--|
| Model | opus (frontier) — правка ТЗ item'а и D-запись, §3 Routing P2.2 `frontier/high` |
| Thinking | high — решение о том, чей это дефект: спеки item'а или компилятора `task_contract` |
| Context | NEW SESSION — шаг-не-item (`plan-design` читает план с диска заново) |
| Суть | Убрать из Validation п. 5 P2.2 токен `2>/dev/null` (либо завести D-запись о дефекте предиката в плане-владельце `2026.07.24-AGENT-RELIABILITY`), после чего P2.2 закрывается бухгалтерией — контент готов и закоммичен |

```
/task:plan-design 2026.07.26-CHATOM-API-FREEZE P2.2
```

После этого — закрывающий прогон (артефакт уже в `2302cdc`, контент не переписывается):

```
/model frontier
/effort high
/task:plan-run 2026.07.26-CHATOM-API-FREEZE P2.2
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); **P2 — 1/8 закрыто, фаза 🔴 Blocked**.
Этим прогоном **работа P2.2 произведена полностью, но item НЕ закрыт**: разделы 6–8
`root/contracts/public-surface.md` написаны и закоммичены (item-коммит `2302cdc`, `417`
строк в файле). Состав фасада `FAC-01…FAC-10`: `keep` `7` (`channels`, `messages`,
`reactions`, `pins`, `readReceipts`, `panel`, `panels`), `move` `2` (`typing`, `presence` —
уезжают с M-07: прокси, оставленный в ядре, нёс бы возвратный тип из неймспейса
feature-пакета и ломал `L1`/`УСЛ-5`), `drop` `1` (`registerPanel` — `0` вызовов вне самого
менеджера, D17; рантайм-путь регистрации остаётся один — реестр). Поведение без пакета —
`fail-loud: MissingChatomPackageException` у двух вынесенных (варианты `Macroable`-макроса и
нетипизированного прокси отвергнуты с записанной причиной), `не применимо (ядро)` у восьми.
`DX-01` (`InteractsWithChatom`) и `DX-02` (`Testing/`) — оба **«не вводим»** с записанной
ценой и тремя адресатами снятия док-обещания (P7 · P8.1 · P8.4). Правило паритета — тождество
множеств с тремя уровнями машинной проверки (числовой гейт, тест рефлексией P5.2, снапшот
P2.8); список исключений пуст. Validation: `8` из `9` passed, п. 7а сознательно не выполнен
(см. ниже). Линтер `0` ERROR / `6` WARN, новых `1` (WARN, ложноположительный класс).

**Remaining:** P2–P8 — 42 items, закрыто 10 (P0 3 + P1 6 + P2.1). **Блокер P2.2:** pre-final
предикат `task_contract` собирает всю Validation item'а в ОДНУ acceptance-клаузу и метит её
`internal` из-за токена `2>/dev/null` в п. 5 → `block:ACCEPTANCE_NOT_PUBLIC`. Диагноз доказан
мутацией на копии каталога плана: замена команды на `ls packages/core/src/Testing | wc -l`
даёт `pre_final: 'allow'` при неизменном выводе самой команды (`0`). Закрытие 🟢/🟠 на
не-`allow` запрещено D76 (линтер даёт ERROR), правка текста Validation принадлежит
`plan-design` — отсюда эскалация вместо тихого закрытия.

`roadmap.md` строка `P2.2 — Фасад`: `solo`, `plan-run (manual)`, `frontier/high` — batch/
workflow-группы нет, расхождения с §3 Routing нет.

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta, §2 Execution Rules, §3 Routing, §4 Phase Index, §5 D1–D83, §7 Contracts, §6 Update Log) · roadmap.md · phases/P0.md (закрыта) · phases/P1.md (закрыта) · phases/P2.md (P2.1 🟢; **P2.2 🔴 Blocked — ESCALATION-блок, Completion Notes, Pending Work**; P2.3–P2.8 ⬜) … P8.md · brief/ · findings/ · research/ · root/philosophy.md (P1.1) · root/glossary.md (P1.2) · root/core-boundary.md (P1.4) · root/layering-rules.md (P1.5) · root/contracts/scale-contract.md (P1.6 — `frozen`) · **root/contracts/public-surface.md (разделы 1–5 P2.1 + разделы 6–8 P2.2 — контент полон, §7 по-прежнему `partial: разделы 1–5`)** · root/baseline-surface.md · index.md · open-questions.md (пуст) · journal.jsonl

**Open risks:**
- **§7 Contracts занижает готовность до закрывающего прогона.** Строка
  `root/contracts/public-surface.md` несёт `partial: разделы 1–5`, тогда как фактически
  готовы разделы 1–8. По D79 п. 1 `partial` есть НИЖНЯЯ граница и ложным утверждением не
  становится, но потребитель (`clients/*`, план работ по коду) не увидит готовности фасада,
  пока флип не выставит закрывающий прогон.
- **Блокер класса «форма Validation» может повториться на других items.** Предикат метит
  клаузу `internal` от любого абсолютного пути в тексте Validation. Проверка на items с
  `2>/dev/null` и подобными токенами — дешёвый свип, владелец решения — `plan-design`
  (этого плана) либо владелец `task_contract` (план `2026.07.24-AGENT-RELIABILITY`, P2.6).
- **`REV-05` расходится с `root/core-boundary.md` §3** (унаследовано от P2.1): строка
  «Уезжает» пакета chatom-push числит `Data/Messages/PushNotificationData` в его составе,
  тогда как ось `chatom.drivers.push` остаётся в ядре объявлением. Синхронизация — **P3.1**.
- **`13` из `21` контрактов получили `redesign`** (унаследовано): объём правок кода
  контролирует сводный реестр `WRK-*` (P7.1).
- **`CON-01`/`CON-03` (агенты) в статусе `defer` по D17** (унаследовано): адресат — P8.3;
  без реестра `NEW-01` к тегу оба обязаны получить `drop`.
- **Линтер: `0` ERROR / `6` WARN, новых от диффа P2.2 — `1` (WARN).** Строка на
  `phases/P2.md`: счётчик литеральных токенов `[NEEDS CLARIFICATION]` вырос с `4` до `5` за
  счёт цитаты токена в ESCALATION-блоке. Тот же ложноположительный класс, что уже несут
  закрытые P0/P1: линтер считает токен внутри текста, который утверждает его отсутствие.
- Унаследованный риск фазы: `L3` нарушается — `9` из `14` обращений `packages/forum` в ядро
  не покрыты объявленной точкой расширения (`7` требуют контракта → P2.6, `2` дефекта → P7).

**Workarounds/Deferred/Open questions:**
- workarounds: — (обходных решений в артефакте нет; блокер НЕ обойдён, а эскалирован).
- deferred: заморозка класса `FAC-*` в снапшоте — только вместе с тестом точки входа (P5.1,
  срок P8.3); пересмотр вердикта `DX-01` по доказанному спросу — P8.3; снятие док-обещания
  `InteractsWithChatom` — P7 (докблок), P8.1 (две страницы docs), P8.4 (`ADR-001`).
- open_questions: — (`open-questions.md` пуст; P2.2 новых развилок владельца не открыл —
  гейтов в плане по-прежнему два, P4.8 и P6.5).
