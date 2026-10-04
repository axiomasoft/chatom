# Session routing — модели и effort по фазам (PLAN3)

**Зафиксирован:** 2026-09-26 (верхний слой PLAN2), перенесён 2026-09-27 по `PLAN2.D33`. Нормативный семантический маршрут каждого item —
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

## Правила

1. **Батч = максимум членов.** Сессия, закрывающая несколько items, берёт max class, max effort
   и max review своих членов. Любой `frontier` член поднимает всю сессию на frontier.
2. **`implementation/xhigh`** — остаётся на implementation-модели (Sonnet 5 / gpt-6-sol /
   composer-2.5) с effort xhigh; если исполнитель дважды упирается в эскалацию на таком item —
   item переводится на frontier/high через `design-item` (с записью в state, не молча).
3. **Независимость аудитов.** Аудит выполняет **другой провайдер**, чем автор проверяемого
   дизайна/кода: автор верхнего слоя и дизайна фаз — claude-code `opus` ⇒ whole-plan design audit — codex
   `gpt-6-astra`/xhigh. Запасной — cursor `grok-4.7`/high (не `claude-opus-5-thinking-high`:
   это та же модельная линия, что у автора).
4. **Review `full`** item-а исполняет frontier-модель (reviewer ≠ executor по модели);
   `light` — self-check + affected tests той же сессией.
5. **Ресерч-обязательство** (plan.md §2): при дизайне — perplexity/context7 обязательны,
   captures в `artifacts/<Pn>-design-rag/`.
6. Модель недоступна → ближайшая по той же строке класса у другого провайдера; понижение
   класса запрещено.

**Гейт старта этапа A:** `PLAN2.P07` закрыта (`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/status.md`). Дизайн по канону Task — frontier/**high**
(исходные xhigh/medium верхнего слоя PLAN2 приведены к канону; xhigh — только по явному выбору владельца,
`design-context --owner-accepts-overshoot`).

## Порядок запусков — команды для вставки в чат (claude-code)

Каждый блок — одна **новая** сессия Claude Code (чистый контекст): вставить строки по очереди.
Следующий блок — только после того, как предыдущий закончился GREEN (или handoff говорит иное).
Codex/cursor: та же строка класса из таблицы пинов, та же команда в нативной форме.

### Этап A — дизайн фаз (frontier = opus)

**A08** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P08
```
**A09** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P09
```
**A10** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P10
```
**A11** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P11
```
**A12** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P12
```
**A13** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P13
```
**A14** · opus · high
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 P14
```
**A15 finish** · opus · high — сверка всех фаз, execution-sheet в `roadmap.md`
```text
/model opus
/effort high
/task:plan-design 2026.09.27-№1-CHATOM-RC1 finish
```

### Этап B — независимый аудит дизайна (другой провайдер)

**B01** · codex `gpt-6-astra` · xhigh (запасной: cursor `grok-4.7` · high). Не claude/opus — автор дизайна opus.
```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="xhigh"' -a never -s danger-full-access '$ task:plan-audit 2026.09.27-№1-CHATOM-RC1 design'
```
Non-GREEN → точечная починка: `/model opus` · `/effort high` · `/task:plan-design 2026.09.27-№1-CHATOM-RC1 <Pn>` → повтор B01 (не более 2 раундов).

### Этап C — исполнение (после GREEN аудита)

Предварительная группировка верхнего слоя; **после A15 finish авторитетна execution-sheet в `roadmap.md`** (если finish перегруппирует — брать оттуда). Модель/effort каждого блока = максимум его items.

**E33** · solo · opus · high · независимое ревью другой моделью: P08.1
```text
/model opus
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.1
```

**E34** · solo · sonnet · xhigh · независимое ревью другой моделью: P08.2
```text
/model sonnet
/effort xhigh
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.2
```

**E35** · solo · sonnet · high · независимое ревью другой моделью: P08.3
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.3
```

**E36** · solo · sonnet · xhigh · независимое ревью другой моделью: P08.4
```text
/model sonnet
/effort xhigh
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.4
```

**E37** · solo · sonnet · high · независимое ревью другой моделью: P08.5
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.5
```

**E38** · B08-F · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.6 P08.7
```

**E39** · solo · opus · high · независимое ревью другой моделью: P08.8
```text
/model opus
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.8
```

**E40** · solo · sonnet · xhigh · независимое ревью другой моделью: P09.1
```text
/model sonnet
/effort xhigh
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P09.1
```

**E41** · B09-B · sonnet · high · независимое ревью другой моделью: P09.2, P09.3, P09.4
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P09.2 P09.3 P09.4
```

**E42** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.27-№1-CHATOM-RC1 P09.5
```

**E43** · B10-A · sonnet · high · независимое ревью другой моделью: P10.1, P10.2, P10.3
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.1 P10.2 P10.3
```

**E44** · B10-B · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.4 P10.5 P10.6
```

**E45** · B11-A · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P11.1 P11.2 P11.3
```

**E46** · solo · opus · high · независимое ревью другой моделью: P11.4
```text
/model opus
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P11.4
```

**E47** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.27-№1-CHATOM-RC1 P11.5
```

**E48** · solo · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P12.1
```

**E49** · solo · haiku · high · ревью light
```text
/model haiku
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P12.2
```

**E50** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.27-№1-CHATOM-RC1 P12.3
```

**E51** · solo · haiku · high · ревью light
```text
/model haiku
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P12.4
```

**E52** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.27-№1-CHATOM-RC1 P12.5
```

**E53** · B13-A · sonnet · high · ревью light
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P13.1 P13.2 P13.3
```

**E54** · solo · haiku · high · ревью light
```text
/model haiku
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P13.4
```

**E55** · solo · sonnet · medium (задаёт сама команда) · ревью light
```text
/task:plan-exec 2026.09.27-№1-CHATOM-RC1 P13.5
```

**E56** · B14-A · sonnet · high · независимое ревью другой моделью: P14.2, P14.3
```text
/model sonnet
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P14.1 P14.2 P14.3
```

**E57** · solo · opus · high · независимое ревью другой моделью: P14.4
```text
/model opus
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P14.4
```

**E58** · solo · opus · high · ТОЛЬКО по явному решению владельца · независимое ревью другой моделью: P14.5
```text
/model opus
/effort high
/task:plan-run 2026.09.27-№1-CHATOM-RC1 P14.5
```

### Аудиты фаз (по решению владельца, рекомендуются после P08, P09)

```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="high"' -a never -s danger-full-access '$ task:plan-audit 2026.09.27-№1-CHATOM-RC1 <Pn>'
```
Перед E58 (публикация) — обязательный:
```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="xhigh"' -a never -s danger-full-access '$ task:plan-audit 2026.09.27-№1-CHATOM-RC1 P14'
```
