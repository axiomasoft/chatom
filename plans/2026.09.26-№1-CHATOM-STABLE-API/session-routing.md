# Session routing — модели и effort по фазам

**Зафиксирован:** 2026-09-26 (верхний слой). Нормативный семантический маршрут каждого item —
`plan.md` §3 Routing (`class/effort` + Review). Этот файл переводит его в **конкретные модели**
провайдеров и задаёт маршрут для дизайна фаз и аудитов, которых нет в Routing. Фаза при своём
`task:plan-design` может поднять маршрут item (не понизить без записи D#).

## Пины классов (источник: swissknifeman `packages/task/docs/reference/provider-model-roles.md`)

| Класс | claude-code (основной) | codex | cursor |
|:--|:--|:--|:--|
| economy | `haiku` (Haiku 4.5) | `gpt-5.6-luna` | `composer-2.5-fast` |
| implementation | `sonnet` (Sonnet 5) | `gpt-6-sol` | `composer-2.5` |
| frontier | `opus` (Opus 5.5) | `gpt-6-astra` | `claude-opus-5-thinking-high` (alt: `grok-4.7`) |

Effort — `low < medium < high < xhigh`, передаётся нативным параметром провайдера
(claude-code `/effort`, codex `reasoning_effort`, cursor — через effort selector модели).
`auto` в cursor запрещён для implementation/frontier (fail-closed).

**Основной провайдер — claude-code** (в нём авторинг плана). Codex/cursor — равноправные
замены по той же строке класса, без понижения класса/effort.

## Запуск на другой машине (codex/cursor)

Команды не содержат путей машины автора: codex-строки используют `-C "$(git rev-parse --show-toplevel)"`
и запускаются **из клона chatom**. Перед запуском:

```bash
git clone https://github.com/axiomasoft/chatom.git   # или: git pull --ff-only в существующем клоне
cd chatom                                           # корень репо: Task сверяет cwd (иначе ROUTE_LAUNCH_MISMATCH)
git log -1 --oneline                                # коммит с актуальным handoff/roadmap этого плана
```

Task-пакет (swissknifeman `packages/task`) должен быть установлен у провайдера на этой машине
(команды `task:plan-*` доступны в codex как `$ task:…`). Итог аудита/исполнения — коммит и push
в `origin/main`, чтобы следующая сессия (на любой машине) начинала с `git pull`.

## Эстафета (любой агент → любой агент)

Норма — `plan.md` §2 «Эстафета между агентами». Здесь — как превратить Next в запуск у любого провайдера.
Пин модели — таблица «Пины классов» по `Model class` из handoff; effort — `Effort` из handoff.
Запуск — из корня клона после `git pull` (§«Запуск на другой машине»).

```text
# claude-code
/model <пин claude>
/effort <effort>
/task:<команда> <аргументы>
```

```bash
# codex
codex -C "$(git rev-parse --show-toplevel)" -m <пин codex> -c 'model_reasoning_effort="<effort>"' -a never -s danger-full-access '$ task:<команда> <аргументы>'
# cursor (effort задаёт селектор модели; implementation = composer-2.5, frontier = grok-4.7 / claude-opus-5-thinking-high)
agent --workspace "$(git rev-parse --show-toplevel)" --model <пин cursor> --force --sandbox disabled --trust --approve-mcps 'task:<команда> <аргументы>'
```

- `<команда> <аргументы>` — ровно Next из handoff (`run-items: task:plan-run <ID> P…` → `task:plan-run <ID> P…`).
- `plan-exec` (implementation/medium) у codex/cursor запускается той же формой с пином implementation и effort `medium`.
- Независимое ревью `full`: исполнитель claude → ревьюер codex `gpt-6-astra`; исполнитель codex → claude `opus`
  или cursor `grok-4.7`; исполнитель cursor → codex `gpt-6-astra` или claude `opus`.
- Handoff, который пишет агент, содержит launch-block (таблица + команды трёх провайдеров) для **своего** Next;
  блоки `E##` ниже — справочные эквиваленты строк execution-sheet для claude-code.

### Переход PLAN2 → PLAN3 (выполняет агент `task:plan-close archive` PLAN2, одним шагом)

1. `task:plan-close archive 2026.09.26-№1-CHATOM-STABLE-API` (план переезжает в `plans/archive/`).
2. Пути PLAN3 на PLAN2 → архивные:
   `grep -rl 'plans/2026.09.26-№1-CHATOM-STABLE-API/' plans/2026.09.27-№1-CHATOM-RC1 | xargs sed -i 's|plans/2026.09.26-№1-CHATOM-STABLE-API/|plans/archive/2026.09.26-№1-CHATOM-STABLE-API/|g'`
   → ожидание: `grep -rn 'plans/2026.09.26-№1' plans/2026.09.27-№1-CHATOM-RC1` пуст.
3. `plans/ACTIVE.md`: `**Active:** 2026.09.27-№1-CHATOM-RC1`.
4. Handoff PLAN3: `waiting: …` → `design-phase: task:plan-design 2026.09.27-№1-CHATOM-RC1 P08` (frontier/high, claude `opus`),
   `Context: continue-root`; финальный handoff PLAN2 — `Remaining`: «продолжение — `plans/2026.09.27-№1-CHATOM-RC1/handoff.md`».
5. `plan-lint` обоих планов — 0 ошибок.

## Правила

1. **Батч = максимум членов.** Сессия, закрывающая несколько items, берёт max class, max effort
   и max review своих членов. Любой `frontier` член поднимает всю сессию на frontier.
2. **`implementation/xhigh`** — остаётся на implementation-модели (Sonnet 5 / gpt-6-sol /
   composer-2.5) с effort xhigh; если исполнитель дважды упирается в эскалацию на таком item —
   item переводится на frontier/high через `design-item` (с записью в state, не молча).
3. **Независимость аудитов.** Аудит выполняет **другой провайдер**, чем автор проверяемого
   дизайна/кода: автор верхнего слоя — claude-code `opus` ⇒ whole-plan design audit — codex
   `gpt-6-astra`/xhigh. Запасной — cursor `grok-4.7`/high (не `claude-opus-5-thinking-high`:
   это та же модельная линия, что у автора).
4. **Review `full`** item-а исполняет frontier-модель (reviewer ≠ executor по модели);
   `light` — self-check + affected tests той же сессией.
5. **Ресерч-обязательство** (plan.md §2): при дизайне — perplexity/context7 обязательны,
   captures в `artifacts/<Pn>-design-rag/`.
6. Модель недоступна → ближайшая по той же строке класса у другого провайдера; понижение
   класса запрещено.

**D33 (2026-09-27):** катящийся дизайн — фазы PLAN3.P08–PLAN3.P14 и их запуски (A08–A14, E33–E58, аудиты `PLAN3.P08`/`PLAN3.P09`/`PLAN3.P14`)
перенесены в `plans/2026.09.27-№1-CHATOM-RC1/session-routing.md`. Дизайн по канону Task — frontier/**high**; xhigh — только по явному
выбору владельца (`design-context --owner-accepts-overshoot`).

## Порядок запусков — команды для вставки в чат (claude-code)

Каждый блок — одна **новая** сессия Claude Code (чистый контекст): вставить строки по очереди.
Следующий блок — только после того, как предыдущий закончился GREEN (или handoff говорит иное).
Codex/cursor: та же строка класса из таблицы пинов, та же команда в нативной форме.

### Этап A — дизайн фаз (frontier = opus)

**A00** · opus · high · решения D16–D30 уже приняты (2026-09-26) — дизайн P00 опирается на них
```text
/model opus
/effort high
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P00
```
**A01** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P01
```
**A02** · opus · xhigh
```text
/model opus
/effort xhigh
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P02
```
**A03** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P03
```
**A04** · opus · xhigh
```text
/model opus
/effort xhigh
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P04
```
**A05** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P05
```
**A06** · opus · xhigh
```text
/model opus
/effort xhigh
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P06
```
**A07** · opus · xhigh
```text
/model opus
/effort xhigh
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P07
```
**A15 finish** · opus · high — сверка всех фаз, execution-sheet в `roadmap.md`
```text
/model opus
/effort high
/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish
```

### Этап B — независимый аудит дизайна (другой провайдер)

**B01** · codex `gpt-6-astra` · xhigh (запасной: cursor `grok-4.7` · high). Не claude/opus — автор дизайна opus.
```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="xhigh"' -a never -s danger-full-access '$ task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design'
```
Non-GREEN → точечная починка: `/model opus` · `/effort high` · `/task:plan-design 2026.09.26-№1-CHATOM-STABLE-API <Pn>` → повтор B01 (не более 2 раундов).

### Этап C — исполнение (после GREEN аудита)

Предварительная группировка верхнего слоя; **после A15 finish авторитетна execution-sheet в `roadmap.md`** (если finish перегруппирует — брать оттуда). Модель/effort каждого блока = максимум его items.

**E01** · B00-A · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.1 P00.2
```

**E02** · B00-B · opus · high · независимое ревью другой моделью: P00.3, P00.4, P00.5
```text
/model opus
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P00.3 P00.4 P00.5
```

**E03** · B01-A · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.1 P01.2
```

**E04** · solo · sonnet · high · независимое ревью другой моделью: P01.3
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.3
```

**E05** · B01-C · sonnet · high · ревью light · порядок: P01.5 → P01.4 (CI-интегратор последним)
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P01.5 P01.4
```

**E06** · B02-A · sonnet · medium (задаёт сама команда) · ревью light · порядок: P02.1 → P02.2
```text
/task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.1 P02.2
```

**E06a** · solo · sonnet · medium (задаёт сама команда) · ревью light · **до E07** (порядок D-P02-01)
```text
/task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.5
```

**E07** · B02-C · sonnet · high · независимое ревью другой моделью: P02.3, P02.4 · порядок: P02.3 → P02.4
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.3 P02.4
```

**E08** · solo · haiku · high · ревью light
```text
/model haiku
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.6
```

**E09** · solo · sonnet · high · независимое ревью другой моделью: P02.7
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P02.7
```

**E10** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P02.8
```

E11–E12 — не используются (перенумерация при дизайне P02); нумерация дальше сохранена.

**E13** · B03-A · sonnet · medium (задаёт сама команда) · ревью light · порядок: P03.1 → P03.2
```text
/task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P03.1 P03.2
```

**E14** · solo · sonnet · high · независимое ревью другой моделью: P03.3 (повышено при дизайне P03)
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P03.3
```

**E15** · solo · sonnet · high · независимое ревью другой моделью: P03.4
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P03.4
```

**E16** · B03-D · sonnet · medium (задаёт сама команда) · ревью light · порядок: P03.5 → P03.6
```text
/task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P03.5 P03.6
```

Порядок P04 — D-P04-01: P04.1 → P04.3 → P04.2 → P04.6 → P04.4 → P04.5 (блоки ниже в этом порядке).

**E17** · solo · sonnet · high · независимое ревью другой моделью: P04.1
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.1
```

**E18** · solo · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.3
```

**E19** · solo · opus · high · независимое ревью другой моделью: P04.2
```text
/model opus
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.2
```

**E19a** · solo · sonnet · high · независимое ревью другой моделью: P04.6 (добавлен при дизайне P04)
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.6
```

**E20** · solo · opus · high · независимое ревью другой моделью: P04.4
```text
/model opus
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P04.4
```

**E21** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.26-№1-CHATOM-STABLE-API P04.5
```

**E22** · solo · sonnet · high · независимое ревью другой моделью: P05.1
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.1
```

**E23** · B05-B · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.2 P05.3 P05.4
```

**E24** · solo · sonnet · high · независимое ревью другой моделью: P05.5
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P05.5
```

**E25** · solo · opus · high · независимое ревью другой моделью: P06.1
```text
/model opus
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.1
```

**E26** · solo · sonnet · xhigh · независимое ревью другой моделью: P06.2
```text
/model sonnet
/effort xhigh
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.2
```

**E27** · B06-C · sonnet · high · независимое ревью другой моделью: P06.3, P06.4
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.3 P06.4
```

**E28** · B06-D · sonnet · high · независимое ревью другой моделью: P06.5, P06.6
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.5 P06.6
```

**E29** · solo · opus · high · независимое ревью другой моделью: P07.1
```text
/model opus
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.1
```

**E30** · solo · sonnet · high · независимое ревью другой моделью: P07.2
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.2
```

**E31** · solo · sonnet · xhigh · независимое ревью другой моделью: P07.3
```text
/model sonnet
/effort xhigh
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.3
```

**E32** · B07-D · sonnet · high · независимое ревью другой моделью: P07.4, P07.5, P07.6
```text
/model sonnet
/effort high
/task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P07.4 P07.5 P07.6
```

### Аудиты фаз (по решению владельца, рекомендуются после P02, P04, P06, P07)

```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="high"' -a never -s danger-full-access '$ task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API <Pn>'
```
