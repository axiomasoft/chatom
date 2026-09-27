# Session routing — пять моделей, native launch и review runbook

**Зафиксирован:** 2026-09-27, D34. Единственное конкретное расписание 32 admissions и пяти checkpoint-аудитов — [`roadmap.md`](roadmap.md) `execution-sheet/v1`. Этот файл описывает только pool, mapping и runbooks и не дублирует 32 строки.

## Пул и нормативные роли

Источник ролей — локальный Task inventory `packages/task/docs/reference/provider-model-roles.md` и `configs/command-routing.json`; он не является benchmark цены или скорости.

| Provider | Model | Role в PLAN2 | Effort |
|:--|:--|:--|:--|
| codex | `gpt-6-sol` | вся стандартная implementation и owning auto-fix | исходный `medium/high/xhigh` из sheet |
| codex | `gpt-5.6-sol` | frontier execution/review, где явно прикреплён | `high` |
| cursor | `grok-4.6` | bounded ordinary rename/tools/snapshots/split reviews, A02 | `high` |
| cursor | `grok-4.7` | frontier execution и API/SPI/wire/transactions/lifecycle/repair reviews | `high` |
| codex | `gpt-6-astra` | только сложные аудиты/reviews: P06.2, B07-C, A06/B06-D, A07/B07-D, routing-delta design audit | `high`/`xhigh` по sheet |

`auto` и модели вне этого пула запрещены. Frontier не исполняет ordinary work. `xhigh` есть только на текущем риске: implementation P06.2/B07-C, A07/B07-D и один post-finish routing-delta design audit.

## Native launch

Бери exact `Command`, executor model и effort из одной строки execution-sheet. Для Codex нативный запуск явно пинит cwd/model/effort/policy/sandbox (пример для implementation/high):

```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-sol -c 'model_reasoning_effort="high"' -a never -s danger-full-access '$ task:plan-run 2026.09.26-№1-CHATOM-STABLE-API <exact-items-from-sheet>'
```

`plan-exec` не превращать в `plan-run`: вставить exact command из sheet после `$ `. Провайдерное Task route evidence обязано подтвердить exact invocation, cwd, model и effort.

Для Cursor/Grok effort выбирается нативным effort selector провайдера **до** запуска и подтверждается provider state. У CLI нет выдуманного `--effort`:

```bash
agent --workspace "$(git rev-parse --show-toplevel)" --model grok-4.7 --force --sandbox disabled --trust --approve-mcps 'task:plan-run 2026.09.26-№1-CHATOM-STABLE-API <exact-items-from-sheet>'
```

## Full review и checkpoint runbook

1. После зелёной item Validation, но до finalize, открыть **свежий actor/context** на reviewer model/effort из той же sheet-row. Reviewer не получает reasoning исполнителя.
2. Передать exact candidate/code hash, item-spec, diff, validation hashes/output и checkpoint seam, если он указан. Full/checkpoint review read-only; для checkpoint активируются `quality:artifact-review` и `quality:code-review` как acceptance checks, а не `task:plan-audit`.
3. Записать `findings → files → checks`, provider/model/effort/thread, round и verdict. Reviewer не чинит. Owning executor из sheet чинит только current Scope и запускает affected checks; reviewer перепроверяет changed findings. Неизменённые fresh hashes переиспользуются.
4. Не более двух fix/recheck-раундов на item/checkpoint. Затем stop и exact escalation; нельзя ослаблять validation, расширять product design scope или запускать бесконечные full audits.
5. В recommended B06-D/B07-D producer .5 получает свой GREEN receipt до finalize; затем его state становится input consumer .6. Тот же fresh independent reviewer context resume-ится на .6 delta, и A06/A07 добавляется к review последнего member. Экония — reuse одного context и отсутствие duplicate checkpoint invocation; invocations может быть несколько. Required B07-C исключительно имеет unified Validation/full-review до first close. A01/A02/A04 добавляют ровно один checkpoint context. P03/P05 не получают отдельных фазовых аудитов.

Review launch использует ту же native shell-form и reviewer model; prompt явно говорит `read-only full/checkpoint review for <admission/checkpoint>; do not repair or finalize`. Это не новый Task audit admission и не `task:plan-audit <phase>`.

## Оптимизация ресурсов и fallback

- Одна и та же executor model может продолжить следующий ready admission, если контекст ещё достаточен и producer outputs проверены. Новая сессия не требуется для каждого item. Автофикс ранее Done producer всегда возвращается к его строке, owning Task re-entry/state и исходному route; last consumer route его не подменяет.
- Independent review всегда свежий. Одновременные dual reviews не запускаются.
- Ресурсы считаются по числу launches, переиспользованию context и delta evidence. Непроверенные цены/скорости моделей не сравниваются.
- Если selector недоступен, явный fallback возможен только среди этих пяти моделей, с той же role и same-or-higher effort; reviewer model всё равно отличается от executor. Иначе `route-unavailable`, без подмены route evidence.

## Эстафета: Next после каждой команды

Любой агент (codex, cursor, claude-code; любая машина, запуск из корня клона после `git pull --ff-only`) завершает
свою команду переписанным `handoff.md` с ровно одним semantic Next и launch-block (model/effort и native-команда — из
строки execution-sheet по §«Native launch»). Следующий агент стартует только по этому Next.

1. Исполнение — первая незакрытая строка execution-sheet `roadmap.md` (порядок строк = порядок исполнения);
   группировку не придумывать, ready-подмножество — только внутри своей строки `recommended:`.
2. Закрыт последний item фазы → `close: task:plan-close 2026.09.26-№1-CHATOM-STABLE-API Pn`, затем следующая строка.
   Checkpoint-ревью — только те, что стоят в sheet (§«Full review и checkpoint runbook»); сверх них Next аудит не называет.
3. Не-GREEN или блок → Next = владеющее продолжение (repair того же item, `design-item`), не пропуск строки;
   `waiting:` — только внешний/owner-гейт с проверяемым условием.
4. Закрыта P07 → `archive: task:plan-close archive 2026.09.26-№1-CHATOM-STABLE-API` и в том же шаге переход ниже.

### Переход PLAN2 → PLAN3 (выполняет агент `plan-close archive`, одним шагом)

1. `task:plan-close archive 2026.09.26-№1-CHATOM-STABLE-API` (план переезжает в `plans/archive/`).
2. Пути PLAN3 на PLAN2 → архивные:
   `grep -rl 'plans/2026.09.26-№1-CHATOM-STABLE-API/' plans/2026.09.27-№1-CHATOM-RC1 | xargs sed -i 's|plans/2026.09.26-№1-CHATOM-STABLE-API/|plans/archive/2026.09.26-№1-CHATOM-STABLE-API/|g'`
   → ожидание: `grep -rn 'plans/2026.09.26-№1' plans/2026.09.27-№1-CHATOM-RC1` пуст.
3. `plans/ACTIVE.md`: `**Active:** 2026.09.27-№1-CHATOM-RC1`.
4. Handoff PLAN3: `waiting: …` → `design-phase: task:plan-design 2026.09.27-№1-CHATOM-RC1 P08` (frontier/high,
   claude-code `opus`: дизайн PLAN3 — `PLAN3.D01`, `plans/2026.09.27-№1-CHATOM-RC1/session-routing.md` этап A);
   `Context: continue-root`. Финальный handoff PLAN2 — `Remaining`: «продолжение — `plans/2026.09.27-№1-CHATOM-RC1/handoff.md`».
5. `plan-lint` обоих планов — 0 ошибок; commit + push.

## Post-finish independent design audit

Исторический GREEN относится к прежнему fingerprint. После текущего finish root запускает один узкий design audit routing-risk delta, без product tests:

```bash
codex -C "$(git rev-parse --show-toplevel)" -m gpt-6-astra -c 'model_reasoning_effort="xhigh"' -a never -s danger-full-access '$ task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design'
```
