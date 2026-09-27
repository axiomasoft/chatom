---
id: D34
date: 2026-09-27
status: accepted
item: P02.6
items: [P01.4, P02.6, P02.8, P04.5, P06.2, P06.6, P07.4, P07.6]
supersedes: []
superseded_by: null
---
# D34 — Пины исполнителей, checkpoint-аудиты и ограниченный auto-fix

**Actor:** owner mandate + plan-design author `codex/gpt-5.6-sol/high`, 2026-09-27.
**Owner provenance:** «надо проставить реальные модели на выполнение плана среди gpt 5.6 и 6
с sol моделью, grok 4.6 и 4.7, и в нужных местах проставить выполнение аудитов с автофиксами,
все зафиксировать в листе исполнения. Спроектировать что ресурсы тратить оптимально».
Уточнение в той же owner-session: «Добавить gpt-6-astra для сложных аудитов».
**Route provenance:** Task `provider-thread-state` подтвердил
`gpt-5.6-sol/high`, class `frontier`, exact invocation
`$ task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish`; inventory
`packages/task/docs/reference/provider-model-roles.md` подтверждает только роли моделей.

## Решение

1. Единственное конкретное расписание 32 admissions и 47 items — `roadmap.md`
   `execution-sheet/v1`. Пул ограничен `gpt-6-sol`, `gpt-5.6-sol`, `grok-4.6`, `grok-4.7`,
   `gpt-6-astra`; автоселекторы запрещены.
2. Вся стандартная implementation-работа идёт на `gpt-6-sol` с исходным effort.
   Frontier-исполнители остаются только на B00-B, P04.2, P04.4, P06.1, P07.1.
   P02.6 поднят с `economy/high` до `implementation/high`: testkit, 253 переносимых
   теста и isolated install — реальная implementation-работа. Admission остаётся solo/manual.
3. Full-review выполняет свежий актор/контекс на модели, отличной от executor.
   Ordinary rename/tools/snapshots/split — `grok-4.6/high`; API/SPI/wire/transactions/lifecycle/repair —
   `grok-4.7/high`; исключения и пины конкретных frontier-rows — точно в sheet.
   P06.2 и required B07-C проверяет `gpt-6-astra/high` из-за transaction/irreversible migration risk.
4. Пять acceptance-checkpoints — A01, A02, A04, A06, A07. Это read-only integration reviews
   по `quality:artifact-review`/`quality:code-review`, а не `task:plan-audit`; они не создают
   `audit-admission/v2`. A06 совмещён с full-review последнего member P06.6 на `gpt-6-astra/high`, A07 —
   с full-review последнего member P07.6 на `gpt-6-astra/xhigh`; остальные — один добавленный
   checkpoint-review. В recommended B06-D/B07-D один свежий reviewer context переиспользуется
   инкрементально: producer .5 получает свой GREEN receipt до своего finalize, затем context
   resume-ится на consumer .6 delta + checkpoint seam. Это может быть несколько invocations.
   P03/P05 довольствуются уже запланированными full reviews.
5. Reviewer только находит и перепроверяет; owning executor чинит в рамках текущего
   Scope и запускает affected validation. Максимум два fix/recheck-раунда на item/checkpoint;
   затем точная эскалация с evidence. Валидацию не ослаблять и scope продукта автоматически
   не расширять. Ремонт ранее Done producer — только через owning Task re-entry/states и его
   исходный route из sheet, а не route последнего consumer.
6. Учёт ресурсов опирается на число запусков, переиспользование контекста и
   delta-evidence; цены/скорости моделей не выдумываются. Одна модель может продолжить
   следующий admission при достаточном контексте и проверенных producer outputs;
   independent review всегда имеет свежий actor/context без reasoning автора.

## Почему

- Конкретные пины в sheet устраняют разные provider-толкования одного semantic route.
- Frontier тратится на открытые решения и независимые hard-risk reviews; ordinary implementation
  остаётся на `gpt-6-sol`, а P03/P05 не получают дублирующих phase audits.
- Пять checkpoints покрывают именно межфазовые seams; reuse свежего reviewer context в
  recommended B06-D/B07-D уменьшает повторную загрузку контекста, но сохраняет
  per-item GREEN/finalize и required state inputs.

## Consequences

- Все execution-статусы остаются `⬜ Not started`; эта ревизия не запускает и не закрывает items.
- Прежний GREEN design audit остаётся историческим для своего fingerprint. После нового
  finish нужен один независимый routing-risk-delta design audit на `gpt-6-astra/xhigh`.
- Affected фазы перефинализируются перед finish; технический scope, validation и прежние captures не меняются.
