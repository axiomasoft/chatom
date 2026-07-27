# HANDOFF — 2026-07-27 — after P4.1

**Next:** «ЗАПУСК ВРУЧНУЮ: `frontier/high`» — `P4.1` закрыт 🟢, фаза P4 открыта (`1`/`8`).
Следующий item — `P4.2` (индексы и keyset-пагинация всех лент), `Exec = manual` по §3 Routing
(`frontier/high`), поэтому Next — предписанная модель и effort плюс голая команда
`/task:plan-run` (не `/task:plan-exec`: он пинит sonnet/medium и по routing-гейту обязан такой
item отклонить). `roadmap.md` группы для `P4.2` не заводит — item одиночный, порядок items
фазы последовательный (`phases/P4.md` Phase Context).

| Параметр | Значение |
|:--|:--|
| Model class | frontier |
| Effort | high — ключ курсора уехал в wire-контракт и связывает SDK, смена ключа после релиза ломающая |
| Context | `continue (/clear) — ручной item` |
| Суть | P4.2 — индексы из фактических запросов и keyset-ключ каждой из семи лент поверх утверждённых P4.1 колонок |

```
ЗАПУСК ВРУЧНУЮ: frontier/high
```
```
/task:plan-run 2026.07.26-CHATOM-API-FREEZE P4.2
```

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); P2 терминальна (8/8); P3 закрыта и
сверена (5/5 items: P3.1🟢, P3.2🟢, P3.3🟠, P3.4🟢, P3.5🟢 — счётчик `## 4. Phase Index`
считает только 🟢, поэтому там `4/5`; фаза в целом 🟠). **P4 открыта: `P4.1` 🟢 Done**
(item-коммит `b725428`).

`P4.1` (эта сессия, `plan-run`, фактический маршрут `opus`/`xhigh`) произвёл
`root/data-model.md` разделы 1–2: шесть таблиц ядра плюс generic-форма `TBL-EXT`, вердикт из
закрытого enum на каждую из `77` колонок (`keep` `61`, `redesign` `7`, `drop` `5`, `rename`
`4`), реестры `MOV-TBL-01…04`, `NEW-COL-01…06`, `DEFER-01…04`; ID-стратегия по трём веткам с
дефолтом `uuid7` и односоставным PK; развязка ключа прямого канала и дедупликации участников
(`participants_hash`); tombstone `S8` и два перехода удаления (`NEW-04`); правила `PANEL-1` и
`PANEL-2`; вердикт по четырём self-reference колонкам тредов; форма привязки канала к сущности
хоста двумя колонками. Отклонений нет, Validation `10`/`10`.

**Remaining:** P4 (`7` items из `8`), P5–P8. Всего терминальных items — `23` из `48`, из них
🟢 — `22`. Следующий шаг — `P4.2` (см. Next).

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta, §2 Execution Rules,
§3 Routing, §4 Phase Index — **P4 `1/8` 🟡 In progress**, §5 D1–D89, §7 Contracts — девять
`frozen`, `root/data-model.md` остаётся `draft` (владелец флипа — **P4.8**, `partial` этому
артефакту не назначен по D79 п. 2), §6 Update Log — строка закрытия P4.1) · roadmap.md
(`P4.2` — следующий solo-item) · phases/P0.md · phases/P1.md · phases/P2.md · phases/P3.md
(все закрыты) · **phases/P4.md (P4.1🟢, P4.2–P4.8 ⬜; фаза детализирована до DoR)** …
phases/P8.md · brief/ · findings/ · research/ · **root/data-model.md (разделы 1–2 — вход
P4.2/P4.3/P4.4/P4.6/P4.7)** · root/philosophy.md · root/glossary.md · root/core-boundary.md ·
root/layering-rules.md · root/structure.md (разделы 1–9, `frozen`) ·
root/adr/0001-package-structure-canon.md · root/contracts/scale-contract.md ·
public-surface.md · events-wire.md · config-schema.md · rest-wire.md · extension-points.md ·
semver-policy.md · api-snapshot.md (все `frozen`) · root/baseline-surface.md · index.md ·
open-questions.md (OQ-7 — живая запись) · journal.jsonl

**Open risks:**
- **Решения P4.1, наблюдаемые на проводе, требуют фиксации перед владельцем и правки кода**
  (раздел 2.10 артефакта, семь строк): `drop` `parent_id` и `locked_at` снимают поля с
  `MessageResource`/`ChannelResource`; `rename` `user_id → actor_id` меняет поле трёх
  ресурсов; наблюдаемость `DeleteScope` меняет поведение, сегодня одинаковое для обоих
  значений; `NOT NULL` на шести `created_at` и на `last_message_at` делает лишним обход в
  `EloquentChannelRepository`. Ни один замороженный артефакт item'ом не правился — фиксация
  адресована **P4.8** (гейт владельца), правка — **P7** и трек `clients/*`.
- **Четыре строки `DEFER-01…04`** (`channels.frozen`, `channels.last_message_id`,
  `messages.thread_root_id`, `messages.reply_count`) живут с условием, сроком и адресатом;
  две из них (`DEFER-02`, `DEFER-04`) закрываются решением **P4.3** о владельце записи, две
  другие — реализацией **P7** к `1.0.0` под гейтом **P8.3**.
- **`[UNVERIFIED]`: порядок RANGE-партиционирования по колонке `ulid` зависит от коллации** —
  эмпирическая проверка адресована **P4.6** (раздел 2.2 артефакта).
- **`unique(channel_id, client_message_id)` не содержит ключа партиционирования** — вторая
  половина `S12` нарушена наравне с первой; скоуп индекса — **P4.4**, цена — **P4.6**.
- **Клауза `4` поля Validation item'а P3.3 не выполнима ни одним корректным артефактом**
  (`awk` на markdown-строке с завершающей чертой). Правка — **`plan-design`**.
- **Линтер плана: `0 ERROR / 10 WARN`** (было `8`; `2` новые — на `phases/P4.md`, появились от
  смены статуса фазы P4 с `⬜` на `🟡`, не от содержания item'а). Класс тот же известный
  ложный: `[NEEDS CLARIFICATION]` внутри строки DoR-чеклиста и внутри правила, которое этот
  токен вводит; «оркестрация» внутри строки, которая её ОТРИЦАЕТ. Новых ERROR — `0`, что и
  требует клауза `10` Validation. Правка — **`plan-design`** (затрагивает Phase Context и
  DoR-чеклист, то есть ТЗ).
- Наследуемые из предыдущего handoff и не изменённые этим item'ом: два BOOT-шага канона,
  fail-loud `PanelRegistry::register()`, `Chatom::CONFIG_TAGS_TAG` (реализация **P7**, тесты
  **P5.1**/**P5.2**); `7` строк риска `высокий` реестра P3.5 (**P7.3**); асимметрия `К-3.5`
  и утечки `Support/` (**P7** по `STEP-04`/`STEP-08`); ловушка переезда `STRUCT-1`
  (**P7.2**); завышенное число stub-шаблонов в `root/baseline-surface.md` (**P7.2**); прочие
  риски P3.4 (config-cache-safety `[UNVERIFIED]`, порядок между двумя feature-пакетами,
  publish-тег против имени файла, выключенный split, `chatom-push` без реальных драйверов).
- **Дерево репозитория грязное вне скоупа плана** (`git status --short` на закрытии P4.1, тот
  же список, что при закрытии фазы P3: `composer.json`, `.claude/agents/*`,
  `.claude/hooks/review-gate.sh`, `.claude/workflows/chatom-dev-loop.js`, `.gitignore`,
  `.mcp.json.example`, `CLAUDE.md`, `.claude/rules/*` новые/изменённые/удалённые,
  `.claude/output-styles/`, `.claude/run-report.env.ini`, `.swissknife.json`). Ни один путь не
  входит в `Files` item'а P4.1 — исполнитель их не трогает; владельцу стоит закоммитить или
  сознательно оставить.
- **Плагин `task@swissknifeman` подключён символической ссылкой**
  `packages/task → ~/.claude/plugins/cache/swissknifeman/task/0.9.0` (в `.gitignore`) —
  инфраструктурное предусловие среды, ни в один item-коммит не входит.

**Workarounds/Deferred/Open questions:**
- workarounds: не заводились при исполнении P4.1.
- deferred: `DEFER-01…04` артефакта (условие, срок и адресат у каждой строки); `NEW-COL-01…06`
  ждут формы индекса и уникальности (**P4.2**, **P4.4**); переезд цитаты в узел
  контент-документа — работа после заморозки; `mixed_participants` — `drop` на гейте **P8.3**.
- open_questions: **OQ-7** — без изменений, P4.1 её не касался. Новых записей в
  `open-questions.md` item не создал: все три нарушенных инварианта фазы (`SCHEMA-1…3`)
  разбираются вердиктом внутри items, а не трекером (D23).
