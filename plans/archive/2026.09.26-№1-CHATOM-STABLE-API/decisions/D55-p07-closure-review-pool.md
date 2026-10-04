---
id: D55
date: 2026-10-01
status: accepted
item: ""
items: []
supersedes: []
superseded_by: null
---
# D55 — порядок закрытия P07/PLAN2 и пул ревью

**Owner provenance:** сообщения владельца 2026-10-01: «у меня есть модель GPT-6.1 Sol … и есть Opus 5.5. … сделать сначала GPT, чтобы прошёл весь ревью … с исправлениями, а потом ещё Opus 5.5»; «выстрой до конца … список полных команд».

## Solution

Закрытие P07 и PLAN2 идёт по `closure-sequence.md` (rev.2): машинные гейты → R1 (`codex/gpt-6.1-sol/xhigh`, read-only checkpoint review P07) → исправления Sonnet 5.5/high (≤2 раунда) → `plan-close P07` → R2 (`claude-code/opus 5.5/xhigh`, read-only ревью плана: P03/P05 выборочно, швы, SemVer-поверхность, бриф/acceptance, docs) → исправления Sonnet 5.5/high (≤2 раунда) → `plan-close archive` → PLAN3. Пул D54 расширяется одним использованием: Opus 5.5 как reviewer R2. Executor правок остаётся Sonnet 5.5; reviewer всегда отличается от executor. Повтор P07.3/P07.4 не выполняется.

## Why

P07 — необратимый V1-baseline без независимого ревью (P07.1/.2/.5 `light`, P07.6 и B07-C review отложены, P07.3/.4 с deviations); P03/P05 — единственные средние зоны без фазового аудита. Остальные фазы прошли A01/A02/A04/A06. Разные семейства моделей снижают коррелированные слепые зоны; Opus — автор плана, поэтому R2 — сверка с требованиями, а не единственный gate.
