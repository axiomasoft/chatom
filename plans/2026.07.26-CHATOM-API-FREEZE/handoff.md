# HANDOFF — 2026-07-27 — after P2

**Next:** ЗАПУСК ВРУЧНУЮ: `frontier/high` — §3 Routing плана несёт `P3.1 | frontier/high |
manual`; `Exec = manual` означает, что launch-block ниже несёт голый промпт item'а, а не
команду `plan-exec`/`plan-run` (D18). Фаза P3 уже детализирована до DoR (`plan-design` не
требуется); P2 закрыта без Known Deviations и без незакрытых эскалаций по её items — прямой
переход к первому item следующей фазы.

| Параметр | Значение |
|:--|:--|
| Model class | frontier |
| Effort | high — §3 Routing плана (`P3.1 | frontier/high | manual`) |
| Context | `continue (/clear) — ручной item` |
| Суть | P3.1 — целевая раскладка монорепо, метапакет, composer-граф, split |

```
Реализуй item P3.1 плана 2026.07.26-CHATOM-API-FREEZE строго по его спеке в
plans/2026.07.26-CHATOM-API-FREEZE/phases/P3.md (раздел "### P3.1 — Целевая раскладка
монорепо, метапакет, composer-граф, split"): прочитай Required Reads, следуй Scope
Included/Excluded, Implementation Rules и Code Guidance дословно, произведи Deliverables
(root/structure.md разделы 1–3 + флип статуса `draft` → `partial: разделы 1–3` в
`## 7. Contracts` plan.md + строка в `## 6. Update Log`), прогони все клаузы Validation,
закоммить только пути из Files item'а, заполни Completion Notes/Pending Work/Known
Deviations/Escalation Needed в phases/P3.md.
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); **P2 терминальна (8/8) — закрыта.**
Все семь замороженных контрактов (`public-surface.md`, `events-wire.md`, `config-schema.md`,
`rest-wire.md`, `extension-points.md`, `semver-policy.md`, `api-snapshot.md`) плюс спека
исполняемого api-freeze произведены и сверены построчно с `Phase Status`/`Phase Index &
Status Board` — расхождений нет. `Phase Handoff` фазы P2 (`phases/P2.md`) дополнен строкой
Docs-sync: «не требуется» — сдача фазы состоит из плановых артефактов `root/contracts/*.md`
(долгоживущий материал плана, не проектная документация); миграция в `docs/` — адресат
конвейера `plan-close archive` при закрытии плана целиком.

`## 6. Update Log` плана несёт закрывающую строку `plan-close/sonnet-low`. `Last Updated`
`## 0. Meta` обновлён на факт закрытия фазы. `plans/ACTIVE.md` не тронут — план не терминален
целиком (P3–P8 ещё не начаты).

**Remaining:** P3–P8 — 40 items, закрыто `17` из `48` (P0 `3` + P1 `6` + P2 `8`). Далее по
`roadmap.md`: `plan-exec P3.1` (фаза P3 уже детализирована до DoR). Батчей внутри P3 — по
`roadmap.md`.

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta — `Last Updated`
2026-07-27 закрытие фазы P2, §2 Execution Rules, §3 Routing, §4 Phase Index — **P2 `8/8` 🟢
Done**, §5 D1–D89 — разрывов нумерации нет, §7 Contracts — строки `public-surface.md`,
`events-wire.md`, `config-schema.md`, `rest-wire.md`, `extension-points.md`,
`semver-policy.md`, `api-snapshot.md` — все `frozen`; §6 Update Log — закрывающая строка
фазы P2) · roadmap.md (`P3.1` — следующий шаг) · phases/P0.md (закрыта) · phases/P1.md
(закрыта) · **phases/P2.md (закрыта — P2.1…P2.8 всё 🟢, `Phase Handoff` заполнен + строка
Docs-sync)** · phases/P3.md … P8.md · brief/ · findings/ · research/ · root/philosophy.md ·
root/glossary.md · root/core-boundary.md · root/layering-rules.md ·
root/contracts/scale-contract.md (`frozen`) · root/contracts/public-surface.md (`frozen`) ·
root/contracts/events-wire.md (`frozen`) · root/contracts/config-schema.md (`frozen`) ·
root/contracts/rest-wire.md (`frozen`) · root/contracts/extension-points.md (`frozen`) ·
root/contracts/semver-policy.md (`frozen`, `8330a10`, `595` строк) ·
root/contracts/api-snapshot.md (`frozen`, `362e922`, `380`+ строк) · root/baseline-surface.md ·
index.md · open-questions.md (OQ-7 — живая запись) · journal.jsonl

**Open risks (перенесены из закрытия P2.8, ФАЗОЙ не переоткрываются):**
- **Стем-словарь как форма проверки покрытия — снят частично P2.8, но не везде.**
  `api-snapshot.md` §1.1 даёт машинный join к обязательному минимуму `semver-policy.md` §1;
  `semver-policy.md` сам (заморожен) продолжает нести прозу как ПЕРВИЧНУЮ форму. Второй
  адресат — **P5.2** (arch-тест-свип, реализующий эту же проверку в CI).
- **`root/baseline-surface.md` (P0.2) завышает число stub-шаблонов** (`CMD-07` → `10`,
  факт `8`; `api-snapshot.md` SNAP-08 перечисляет их поимённо). Правка самого
  `baseline-surface.md` — адресат **P7.2**.
- **`312` элементов под явную разметку `@api`/`@internal`.** Срез — **P7.2**, полноту
  охраняет arch-тест — **P5.2**, гейт «разметка завершена до `1.0.0`» — **P8.3**.
- **Реестр `defer` пяти контрактов — `11` строк.** `api-snapshot.md` §5 ссылается на него по
  номеру; каждая строка обязана получить терминальный вердикт до `1.0.0` — гейт **P8.3**.
- **Наш мажор может быть вынужден чужим**: публичные сигнатуры ссылаются на `illuminate/*`
  поимённо (`REV-02`). Коридор версий — **P5.4**.
- **Имена параметров под MAJOR (`D88`)** обязаны быть объявлены на странице документации о
  версионировании — адресат **P8.1**.
- **`7` внутренних классов ядра стали ПУБЛИЧНЫМИ (D86)** — входят в `312` элементов разметки
  и в снапшот (SNAP-09).
- **`3` объявленные оси несут `defer`** (`EXT-12/13/16`): реализация P7.2, тесты P5.1, гейт
  P8.3.
- **Механизма объявленных позиций пайпов сегодня нет**: дефолт несёт `14` пайпов вместо `9`.
  Реализация — P7.2, тест — P5.1/P5.2.
- **Механизма депрекации эндпоинта нет вовсе**: форма объявления записана
  (`semver-policy.md` §3.3), реализация — P7, страница — P8.4.
- **`9` расхождений wire-контракта с фактическим потреблением `clients/*`**: адресат — трек
  `clients/*`, гейт — P8.3.
- **Ключ курсора ленты каналов сегодня NULLABLE**: колонка — P4.2, правка — P7, тест — P5.1.
- **Код ошибки выводится из имени PHP-класса**: до реализации `REST-RULE-4` любой rename в
  `Exceptions/**` есть необъявленное ломающее изменение; правка — P7, охрана уже
  спроектирована в SNAP-06, порядок — раньше P3.2 в срезах P7.2.
- **`G-2` — записанная гарантия, которую текущий код НЕ выполняет**: тест — P5, правка — P7.
- **Четыре дефекта кода, вскрытые config-ревизией**: правки — P7, тесты — P5.1.
- **Бутстрапа «ядро в одиночестве» нет**: адресат — P5.1, включение в CI — P7.
- **`L3` остаётся «нарушается»**: порог arch-теста — P5.2, правка — P7.
- **Апстрим-дефект предиката жив (OQ-7).** Владелец кода — план
  `2026.07.24-AGENT-RELIABILITY` (swissknifeman `packages/task/lib/task/task_contract.py`);
  кросс-репо push — дело шины mAInd. К закрытию фазы P2 отношения не имеет.
- **Плагин `task@swissknifeman` был недоступен из проекта chatom в начале P2.8**: владелец
  установил плагин на уровне проекта и создал символическую ссылку
  `packages/task → ~/.claude/plugins/cache/swissknifeman/task/0.9.0`, добавленную в
  `.gitignore` — правка НЕ входит ни в один item-коммит P2, инфраструктурное предусловие
  среды. Владельцу стоит явно закоммитить/зафиксировать `.gitignore`-строку отдельно, если
  решение постоянное.
- **Дерево репозитория дирижёрски грязное вне скоупа плана** (обнаружено при закрытии
  фазы P2, `git status --short`): модифицированы/добавлены `.claude/agents/*`,
  `.claude/hooks/review-gate.sh`, `.claude/workflows/chatom-dev-loop.js`, `.gitignore`,
  `.mcp.json.example`, `CLAUDE.md`, `composer.json`, удалены `.claude/rules/api-controllers.md`
  и `.claude/rules/migrations.md`, плюс новые `.claude/rules/*`, `.claude/output-styles/`,
  `.swissknife.json`, `.claude/run-report.env.ini`. Ни один из этих путей не входит в `Files`
  ни одного item'а фазы P2 — это инфраструктурная работа флота (agent-pack) вне плана, не
  регресс закрытия. Владельцу стоит закоммитить или сознательно оставить как рабочее
  состояние; plan-close это не коммитит и не трогает.

**Workarounds/Deferred/Open questions:**
- workarounds: не заведено внутри фазы P2.
- deferred: сводный реестр `defer` из `11` строк (`semver-policy.md` §6, срок всем — до
  `1.0.0`, гейт P8.3) — не переоткрывается и не копируется. Плюс машинный join (частично
  закрыт — см. Open risks выше), плюс объявление расхождения с Laravel-политикой имён
  параметров (P8.1), плюс правка `clients/*` под девять расхождений enum'ов.
- open_questions: **OQ-7** — `Decision pending (нужен владелец)`: передавать ли дефект
  предиката в план `2026.07.24-AGENT-RELIABILITY` или оставить запрет формы постоянной
  конвенцией флота. Гейтов владельца в плане по-прежнему два (P4.8, P6.5).
