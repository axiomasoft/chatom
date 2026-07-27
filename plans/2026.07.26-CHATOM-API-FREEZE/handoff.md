# HANDOFF — 2026-07-27 — after P3.1

**Next:** ЗАПУСК ВРУЧНУЮ: `frontier/high` — §3 Routing плана несёт `P3.2 | frontier/high |
manual`, `roadmap.md` строка 48 — `solo · plan-run (manual) · frontier/high` (батча внутри
P3 нет: `Inputs` каждого следующего item'а ссылаются на Deliverables предыдущего).
`Exec = manual` означает, что code-block ниже несёт голый промпт item'а, а не команду
`plan-exec` (она пинит sonnet/medium и по своему Routing-гейту такой item обязана
отклонить). Альтернатива по D18: `/model opus` + `/effort high` + `/task:plan-run
2026.07.26-CHATOM-API-FREEZE P3.2`. Фаза P3 детализирована до DoR — `plan-design` не
требуется.

| Параметр | Значение |
|:--|:--|
| Model class | frontier |
| Effort | high — §3 Routing плана (`P3.2 | frontier/high | manual`) |
| Context | `continue (/clear) — ручной item` |
| Суть | P3.2 — канон раскладки `src/` и namespace-схема, ADR-0001 |

```
Реализуй item P3.2 плана 2026.07.26-CHATOM-API-FREEZE строго по его спеке в
plans/2026.07.26-CHATOM-API-FREEZE/phases/P3.md (раздел "### P3.2 — Канон раскладки src и
namespace-схема (ADR)"): прочитай Required Reads, следуй Scope Included/Excluded,
Implementation Rules и Code Guidance дословно, произведи Deliverables
(root/adr/0001-package-structure-canon.md с пятью разделами и закрытым перечнем DIR-* +
root/structure.md разделы 4–5: namespace-схема каждого пакета и вердикт на каждую из 21
директории ядра), прогони все клаузы Validation, закоммить только пути из Files item'а,
заполни Completion Notes/Pending Work/Known Deviations/Escalation Needed в phases/P3.md.
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); P2 терминальна (8/8) — закрыта.
**P3 открыта: `1/5`, P3.1 закрыт 🟢** (item-коммит `ea3c4c1`). Произведён
`root/structure.md` разделы 1–3: каркас монорепо и правило именования; таблица пакетов
`PKG-01…PKG-10` с окончательными Packagist-именами, ролями, namespace'ами и составом;
`7` вердиктных блоков полной формы (`STRUCT-1` — ядро переименовывается в
`axioma-studio/chatom-core`, голое имя `axioma-studio/chatom` отдаётся метапакету, вендор
унифицируется на `axioma-studio/`; `STRUCT-2` — split нужен, инструмент
`danharrin/monorepo-split-github-action` с гейтом `SPLIT_ENABLED` и тремя условиями
включения; `STRUCT-3` — сьюта в каждом пакете, выбор от split'а; плюс имя пакета доставки
`chatom-webhooks` → `chatom-delivery`, судьба `chatom-push`, тип метапакета, режим
path-repositories); метапакет `type: metapackage` с `require` через `self.version`; оба
пути установки командами с наблюдаемым результатом и адресатом доказательства (P5.1);
composer-граф с дословной цитатой решения P2.7 §5 (lockstep); `suggest` ядра на `8`
пакетов; таблица `УСЛ-1`/`УСЛ-5`/`L2`/`КРИТ-1`/`STRUCT-2`/`STRUCT-3` в проверяемой форме
с командами. Validation `14`/`14` passed, линтер `K = 0`.

Строка `root/structure.md` в `## 7. Contracts` переведена `draft` → `partial: разделы 1–3`
(D56/D79 — девятый из шестнадцати контрактов получил не-`draft` статус, второй
промежуточный после `public-surface.md`). Флип в `frozen` принадлежит **P3.5**.
`plans/ACTIVE.md` не тронут — план не терминален.

**Remaining:** P3 — `4` item'а (P3.2…P3.5), далее P4–P8. Закрыто `18` из `48`
(P0 `3` + P1 `6` + P2 `8` + P3 `1`). Порядок внутри P3 строго последовательный:
P3.2 (раскладка `src/` и namespace поверх утверждённого состава) → P3.3 (publishables) →
P3.4 (ServiceProvider-канон) → P3.5 (дифф «факт → цель», порядок переезда, флип
`root/structure.md` в `frozen`). Батчей внутри P3 нет — `roadmap.md` помечает все пять
`solo`.

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta — `Last Updated`
2026-07-27 закрытие P3.1, §2 Execution Rules, §3 Routing, §4 Phase Index — **P3 `1/5`
🟡 In progress**, §5 D1–D89 — разрывов нумерации нет, §7 Contracts — восемь `frozen`,
`root/structure.md` — `partial: разделы 1–3`, §6 Update Log — строка закрытия P3.1) ·
roadmap.md (`P3.2` — следующий шаг) · phases/P0.md · phases/P1.md · phases/P2.md (все
закрыты) · **phases/P3.md (P3.1 🟢, P3.2…P3.5 ⬜)** · phases/P4.md … P8.md · brief/ ·
findings/ · research/ · root/philosophy.md · root/glossary.md · root/core-boundary.md ·
root/layering-rules.md · **root/structure.md (`partial: разделы 1–3`, `ea3c4c1`)** ·
root/contracts/scale-contract.md · public-surface.md · events-wire.md · config-schema.md ·
rest-wire.md · extension-points.md · semver-policy.md · api-snapshot.md (все `frozen`) ·
root/baseline-surface.md · index.md · open-questions.md (OQ-7 — живая запись) ·
journal.jsonl

**Open risks:**
- **Линтер плана: `0 ERROR / 8 WARN`** (`K = 0` новых ERROR от диффа P3.1). Два WARN'а стали
  видны из-за перевода фазы P3 в `🟡` и относятся к известному ложному классу — маркер
  `[NEEDS CLARIFICATION]` внутри САМОЙ строки DoR-чеклиста и слово «оркестрация» внутри
  строки «Оркестрация НЕ заявляется»; те же два WARN'а линтер печатает на закрытых `🟢`
  фазах P0/P1/P2. Правка формулировок под линтер — `plan-design`, не исполнитель item'а.
- **Толкование Implementation Rules P3.1 про метапакет.** Правило item'а называет каноном
  записи `replace`; три входа (`УСЛ-1` P1.4, замороженный `semver-policy.md` §5 п. 3,
  `layering-rules.md` §6) предписывают `require` подпакетов через `self.version`. Артефакт
  разрешил в пользу трёх входов и записал разбор `replace`/`provide` явным блоком;
  закрепление формулировки правила — адресат `plan-design`.
- **`STRUCT-1` несёт ловушку переезда:** строка `require: axioma-studio/chatom` в
  `packages/{forum,poll,voice}` и в корневом `composer.json` после переименования начинает
  указывать на МЕТАПАКЕТ, а не на ядро — переезд обязан переписать её на `chatom-core`.
  Адресаты — **P3.5** (порядок переезда) и **P7.2** (срезы).
- **Режим `@dev` не доказывает собираемость опубликованной комбинации версий** — нужен
  отдельный CI-job «установка метапакета из Packagist»; адресат **P5.4**.
- **`chatom-push` — пакет с одним пайпом и одним DTO при `0` реальных драйверов.** Условие
  пересмотра записано в `root/structure.md`; гейт — **P8.3** (до первого тега слияние стоит
  один коммит, после — major breaking).
- **Split выключен: подпакеты на Packagist не видны.** До включения `SPLIT_ENABLED` ни один
  install-пример документации не воспроизводится внешним консьюмером; гейт — **P8.3**.
- **Стем-словарь как форма проверки покрытия** — снят частично P2.8; второй адресат
  **P5.2** (arch-тест-свип в CI).
- **`root/baseline-surface.md` (P0.2) завышает число stub-шаблонов** (`CMD-07` → `10`, факт
  `8`). Правка — **P7.2**.
- **`312` элементов под явную разметку `@api`/`@internal`.** Срез — **P7.2**, полнота —
  **P5.2**, гейт до `1.0.0` — **P8.3**.
- **Реестр `defer` пяти контрактов — `11` строк**; каждая обязана получить терминальный
  вердикт до `1.0.0` — гейт **P8.3**.
- **Наш мажор может быть вынужден чужим** (`illuminate/*` в публичных сигнатурах,
  `REV-02`) — коридор версий **P5.4**.
- **Имена параметров под MAJOR (`D88`)** обязаны быть объявлены на странице версионирования
  — **P8.1**.
- **`7` внутренних классов ядра стали ПУБЛИЧНЫМИ (D86)** — входят в `312` и в снапшот.
- **`3` объявленные оси несут `defer`** (`EXT-12/13/16`): реализация P7.2, тесты P5.1,
  гейт P8.3.
- **Механизма объявленных позиций пайпов сегодня нет**: дефолт несёт `14` пайпов вместо
  `9`. Реализация — P7.2, тест — P5.1/P5.2.
- **Механизма депрекации эндпоинта нет вовсе**: форма записана (`semver-policy.md` §3.3),
  реализация — P7, страница — P8.4.
- **`9` расхождений wire-контракта с фактическим потреблением `clients/*`** — трек
  `clients/*`, гейт P8.3.
- **Ключ курсора ленты каналов сегодня NULLABLE**: колонка — P4.2, правка — P7, тест —
  P5.1.
- **Код ошибки выводится из имени PHP-класса**: до реализации `REST-RULE-4` любой rename в
  `Exceptions/**` есть необъявленное ломающее изменение; порядок — раньше P3.2 в срезах
  P7.2.
- **`G-2` — записанная гарантия, которую текущий код НЕ выполняет**: тест — P5, правка — P7.
- **Четыре дефекта кода, вскрытые config-ревизией**: правки — P7, тесты — P5.1.
- **Бутстрапа «ядро в одиночестве» нет**: адресат — P5.1, включение в CI — P7.
- **`L3` остаётся «нарушается»**: порог arch-теста — P5.2, правка — P7.
- **Апстрим-дефект предиката жив (OQ-7).** Владелец кода — план
  `2026.07.24-AGENT-RELIABILITY`; кросс-репо push — дело шины mAInd.
- **Плагин `task@swissknifeman` подключён символической ссылкой** `packages/task →
  ~/.claude/plugins/cache/swissknifeman/task/0.9.0` (в `.gitignore`) — инфраструктурное
  предусловие среды, ни в один item-коммит не входит.
- **Дерево репозитория грязное вне скоупа плана** (`git status --short` на закрытии P3.1):
  модифицированы `composer.json` (`laravel/pao` в `require-dev`), `.claude/agents/*`,
  `.claude/hooks/review-gate.sh`, `.claude/workflows/chatom-dev-loop.js`, `.gitignore`,
  `.mcp.json.example`, `CLAUDE.md`, `.claude/rules/tests.md`,
  `.claude/guidelines/subagents-and-workflows.md`; удалены `.claude/rules/api-controllers.md`
  и `.claude/rules/migrations.md`; новые `.claude/rules/*`, `.claude/agents/chatom-*.md`,
  `.claude/output-styles/`, `.claude/run-report.env.ini`, `.swissknife.json`. Ни один путь
  не входит в `Files` ни одного item'а — инфраструктурная работа флота вне плана.
  Исполнитель её не трогает; владельцу стоит закоммитить или сознательно оставить.

**Workarounds/Deferred/Open questions:**
- workarounds: не заведено внутри P3.1.
- deferred: сводный реестр `defer` из `11` строк (`semver-policy.md` §6, срок — до `1.0.0`,
  гейт P8.3) — не переоткрывается и не копируется. Плюс машинный join покрытия (частично
  закрыт), объявление расхождения с Laravel-политикой имён параметров (P8.1), правка
  `clients/*` под девять расхождений enum'ов. Новое от P3.1: релизная ФОРМА split-шага
  (триггер, пин по SHA, PAT, матрица, порядок тегов, поведение при частичном провале) —
  сознательно отложена в **P8.3** решением D47, инструмент и гейт включения выбраны здесь.
- open_questions: **OQ-7** — `Decision pending (нужен владелец)`: передавать ли дефект
  предиката в план `2026.07.24-AGENT-RELIABILITY` или оставить запрет формы постоянной
  конвенцией флота. Гейтов владельца в плане по-прежнему два (P4.8, P6.5) — P3.1 новых не
  открыл.
