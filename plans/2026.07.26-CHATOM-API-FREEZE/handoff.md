# HANDOFF — 2026-07-27 — after P3.5

**Next:** `/task:plan-close 2026.07.26-CHATOM-API-FREEZE P3` — P3.5 закрыт 🟢, все `5`/`5` items
фазы P3 терминальны (`P3.1`🟢, `P3.2`🟢, `P3.3`🟠, `P3.4`🟢, `P3.5`🟢); формальная сверка фазы
(счётчики `Phase Status`↔`Phase Index & Status Board`, `Phase Handoff`, отсутствие расхождений)
— обязанность `plan-close`, а не `plan-run`, который закрывает ТОЛЬКО item. После неё —
`P4.1` (фаза P4 уже детализирована до DoR — `plan-design` не требуется), `Exec = manual`,
`§3 Routing` несёт `P4.1 | frontier/xhigh | manual`, `roadmap.md` строка 52 — `solo · plan-run
(manual) · frontier/xhigh` (вход шести items фазы, выбор ID-стратегии необратим — cross-фазовый
синтез, effort high+ MANDATORY).

| Параметр | Значение |
|:--|:--|
| Model class | implementation |
| Effort | low — пин команды `plan-close` |
| Context | `NEW SESSION — шаг-не-item` |
| Суть | Реконсиляция фазы P3: сверка `5`/`5` терминальных items, `Phase Status`↔`Phase Index`, `Phase Handoff`, lint |

```
/task:plan-close 2026.07.26-CHATOM-API-FREEZE P3
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); P2 терминальна (8/8); **P3 терминальна
(5/5 items: P3.1🟢, P3.2🟢, P3.3🟠, P3.4🟢, P3.5🟢 — счётчик `## 4. Phase Index` считает только
🟢, поэтому там `4/5`)**.

Произведён `root/structure.md` разделы 8–9 «Дифф «факт → цель» и порядок переезда»
(`191` добавленная строка на item-коммите `546b73a`):

- **Таблица диффа `MOV-01…MOV-55` (8.1):** `42` строки директорийного уровня (ровно
  `ls -d packages/*/src/*/`, 21 core + 13 forum + 4 poll + 4 voice) + `13` класс-/пакет-уровневых
  (публичные контракты `CON-06`/`CON-07`, доменные утечки `NullAttachmentProbe`/`OutboxMessage`,
  новые директории ядра `ChannelTypes`/`Extensions`, скелеты `6` новых пакетов, разъезд тестовых
  сьют `STRUCT-3`). Операция — строго из закрытого перечня `move`/`rename-ns`/`split`/`new`/
  `delete`/`stay` (`0` нарушений); `delete` не использована ни разу — план только переносит,
  переименовывает, дробит или заводит новое. `7` строк риска `высокий`
  (`MOV-13/17/41/43/44/46/55`).
- **FQCN-риски и UPGRADING (8.2):** из всех FQCN-несущих config-ключей (`CFG-09`, `CFG-10`,
  `CFG-19`, `CFG-05.2`) реально ломаются только два — `chatom.models.*`/`chatom.table_names.*`
  (`CFG-04`/`CFG-03`, 10 → 6 записей); публичные контракты `CON-06`/`CON-07` меняют FQCN, но не
  читаются из config. Обе строки несут содержание, обязанное появиться в `UPGRADING`.
- **Что переезд НЕ меняет (8.3):** публичные сигнатуры (`public-surface.md` §1), путь и форму
  config-ключей, имена таблиц БД, наблюдаемое поведение (сьюта донора/получателя зелёная до и
  после каждого шага).
- **Порядок переезда `STEP-01…STEP-11` (9.1):** composer/vendor rename → скелеты `6` новых
  пакетов → пять доменных переносов (M-06 вложения, M-07 presence, M-08 поиск, M-09/M-10
  outbox+broadcast, M-11 push) → внутриядровая утечка `ChannelTypes`/`Extensions` → форумная
  утечка `Models/Panel/` → разъезд тестовых сьют → сухой прогон split-репозиториев
  (`SPLIT_ENABLED=false`). Каждый шаг несёт предусловие, точку безопасности (командой) и
  обратимость; трёхфазная дисциплина `alias → use → hard rename` (`skill
  namespace-refactor-safety`) на каждый cross-package перенос.
- **Правило коммитов (9.2):** каждый `STEP-*` — минимум один коммит, изолированный от любого
  поведенческого изменения (находки P3.4 — `PanelRegistry` fail-loud, `BOOT-01`/`BOOT-02` —
  исполняются P7 отдельно).
- **Критерий отката и точка невозврата (9.3):** до первого релизного тега (`git tag | wc -l` →
  `0`) каждый шаг обратим `git revert`; точка невозврата — первый тег метапакета (`REL-2`,
  P8.3), совмещённый с первой публикацией split-репозиториев.
- **Передача в P7.2/P7.3 (9.4):** строки с операцией `move`/`rename-ns`/`split`/`new` (`43` из
  `55`) группируются по `STEP-*`; `7` строк риска `высокий` — обязательные записи реестра P7.3.
- **Флип `## 7. Contracts` плана:** `root/structure.md` `partial: разделы 1–3` → `frozen`
  (D56) — P3.5 последний производитель артефакта (разделы 8–9 поверх 1–7).

Validation `9`/`9` + `9а` passed (на `546b73a`): покрытие директорий `42`/`42`, `MOV`-строк `55`
(≥ `42`), enum-нарушений `0`, `STEP`-строк `11` (≥ `5`), `FQCN` упоминаний `45` (≥ `1`),
`UPGRADING` упоминаний `6` (≥ `1`), `public-surface.md` ссылок `6` (≥ `1`), `P7.2`/`P7.3` ссылок
`26` (≥ `1`), PHP-файлов `374`, `NEEDS CLARIFICATION` `0`, флип-дельта `1` (рабочее дерево И
`git show` после коммита). `git status --porcelain packages clients docs planning` — пусто.
Линтер `plan-lint.py --baseline HEAD` — `0` ERROR / `8` WARN (известный ложный класс
`[NEEDS CLARIFICATION]`-внутри-строки-DoR-чеклиста, тот же у P0–P3), `K = 0` новых от диффа
item'а. Отклонений нет — статус 🟢 Done.

**Remaining:** P4–P8 (`26` items из `48`, терминальных — `22`, из них 🟢 — `21`). Следующий шаг
— формальная реконсиляция фазы P3 (`plan-close`), затем `P4.1` (первый item фазы P4, solo,
`frontier/xhigh`, входной для остальных шести items фазы).

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta — `Last Updated`
2026-07-27 закрытие P3.5, §2 Execution Rules, §3 Routing, §4 Phase Index — **P3 `4/5`
🟠 Done with deviations**, §5 D1–D89 — разрывов нумерации нет, §7 Contracts — девять `frozen`
(`root/structure.md` теперь `frozen`, был `partial: разделы 1–3`), §6 Update Log — строка
закрытия P3.5) · roadmap.md (`P4.1` — следующий solo-item после реконсиляции P3) ·
phases/P0.md · phases/P1.md · phases/P2.md (все закрыты) · **phases/P3.md (P3.1🟢, P3.2🟢,
P3.3🟠, P3.4🟢, P3.5🟢 — Phase Handoff заполнен)** · phases/P4.md (детализирована до DoR,
`plan-design` не требуется) … P8.md · brief/ · findings/ · research/ · root/philosophy.md ·
root/glossary.md · root/core-boundary.md · root/layering-rules.md · **root/structure.md
(разделы 1–9 произведены, `546b73a`)** · root/adr/0001-package-structure-canon.md ·
root/contracts/scale-contract.md · public-surface.md · events-wire.md · config-schema.md ·
rest-wire.md · extension-points.md · semver-policy.md · api-snapshot.md (все `frozen`) ·
root/baseline-surface.md · index.md · open-questions.md (OQ-7 — живая запись) · journal.jsonl

**Open risks:** (наследуются из предыдущего handoff, P3.5 их не снимает — адресаты не
изменились)
- **Клауза `4` поля Validation item'а P3.3 не выполнима ни одним корректным артефактом**
  (`awk` на markdown-строке с завершающей чертой). Правка — **`plan-design`**.
- **Линтер плана: `0 ERROR / 8 WARN`**, известный ложный класс (`[NEEDS CLARIFICATION]`
  внутри строки DoR-чеклиста, «оркестрация» внутри строки отрицания). Правка — `plan-design`.
- **Два BOOT-шага канона (`BOOT-01`, `BOOT-02`), fail-loud `PanelRegistry::register()`,
  `Chatom::CONFIG_TAGS_TAG`** — целевые, реализация **P7**, тесты **P5.1**/**P5.2**.
- **`7` строк риска `высокий` реестра P3.5** (`MOV-13/17/41/43/44/46/55`) — обязательные
  записи реестра **P7.3**; критерий отката каждого `STEP-*` наследуется тем же реестром.
- **Асимметрия `К-3.5` presence (`MOV-17`) и утечки `Support/` (`MOV-21`)** закрываются
  реализацией **P7** по `STEP-04`/`STEP-08`.
- **`STRUCT-1` ловушка переезда** (`require: axioma-studio/chatom` начинает указывать на
  метапакет после переименования ядра) — адресована `STEP-01` (раздел 9.1) и **P7.2**.
- **`root/baseline-surface.md` (P0.2) завышает число stub-шаблонов** — исправление живёт в
  `api-snapshot.md`; правка самого артефакта — **P7.2**.
- Прочие open risks P3.4 (config-cache-safety `[UNVERIFIED]`, порядок между двумя
  feature-пакетами по одному `bind`-контракту, publish-тег/имя-файла расхождение,
  split выключен, `chatom-push` без реальных драйверов и т.д.) — без изменений, адресаты
  P5.1/P5.2/P7/P8.1/P8.3 не переоткрыты.
- **Дерево репозитория грязное вне скоупа плана** (`git status --short` на закрытии P3.5,
  тот же список, что при закрытии P3.4: `composer.json`, `.claude/agents/*`,
  `.claude/hooks/review-gate.sh`, `.claude/workflows/chatom-dev-loop.js`, `.gitignore`,
  `.mcp.json.example`, `CLAUDE.md`, `.claude/rules/*` новые/изменённые/удалённые,
  `.claude/output-styles/`, `.claude/run-report.env.ini`, `.swissknife.json`). Ни один путь не
  входит в `Files` ни одного item'а — исполнитель её не трогает; владельцу стоит закоммитить
  или сознательно оставить.
- **Плагин `task@swissknifeman` подключён символической ссылкой**
  `packages/task → ~/.claude/plugins/cache/swissknifeman/task/0.9.0` (в `.gitignore`) —
  инфраструктурное предусловие среды, ни в один item-коммит не входит.

**Workarounds/Deferred/Open questions:**
- workarounds: не заведено внутри P3.5.
- deferred: `43` строки `MOV-*` с операцией `move`/`rename-ns`/`split`/`new` ждут исполнения
  как items **P7.2** (порядок — `STEP-01…11`); `7` строк риска `высокий` — обязательные записи
  **P7.3**; UPGRADING-содержание двух config-ключей и двух контрактов — адресат **P8.1**/
  **P8.3** (пишется вместе со страницей установки/версионирования, не этим item'ом).
- open_questions: **OQ-7** — без изменений (см. предыдущий handoff), P3.5 её не касался.
