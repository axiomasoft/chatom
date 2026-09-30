---
id: D54
date: 2026-09-30
status: accepted
item: P07.1
items: [P07.1, P07.2, P07.3, P07.4, P07.5, P07.6]
supersedes: [D53]
superseded_by: null
---
# D54 — Пул моделей до конца плана: Sonnet 5.5 + codex gpt-6.1-sol; review P07.1/P07.2 в конце фазы

**Owner provenance:** `artifacts/design-audit-owner-waiver-2026-09-30-d54/owner-message.md` содержит точное сообщение владельца: «ревью будет в конце фазы, а сейчас поправь, чтобы до конца плана было зафиксировано использование SONnet 5.5, gpt (5.5 или 6.1)-sol ОТ codex (ASTRA модели больше нет)».

## Решение

1. Для оставшихся admissions (строки 29–32, P07) пул — `claude-code/sonnet` (Sonnet 5.5) и `codex/gpt-6.1-sol`. `gpt-6-astra`, `gpt-6-sol`, `gpt-5.6-sol` и cursor/grok в оставшихся строках не используются; закрытые строки 1–28 сохраняются как история. Из пары «gpt 5.5 или 6.1» выбран `gpt-6.1-sol`: только он присутствует в журнале плана.
2. Маршрут P07.1 `implementation/high`, executor Sonnet 5.5 (D53) сохраняется. P07.2 и B07-D — Sonnet 5.5/high; B07-C — `codex/gpt-6.1-sol/xhigh`.
3. Independent review P07.1, P07.2 и P07.5 переносится на phase-end: A07 (`codex/gpt-6.1-sol/xhigh`, fresh) покрывает весь P07, включая отложенные SPI/compiler и migration lifecycle. Эти items получают Review `light` (self-check, same executor). Review B07-C остаётся unified `full` до первого закрытия (irreversible baseline) у fresh Sonnet 5.5/high; review P07.6 — A07. Reviewer всегда отличается от executor.
4. Бюджет обязательного чтения (`read-budget-v1` D2(a)) отключён для этого плана: порог в `root/contracts/read-budget-v1.md` 100000 → 100000000; D2(b) (разрешимость входов, лимит одного файла) не менялся. Остальные препятствия запуску до конца плана владелец поручил чинить вручную.
5. Waiver повторного whole-plan design audit перепривязан к новому fingerprint; остальные gates (Validation, атомарность B07-C, A07) сохраняются.

## Почему

Владелец явно ограничил пул двумя моделями и сообщил, что `gpt-6-astra` больше нет. Независимый reviewer `gpt-5.6-sol` недоступен в сессии Sonnet 5.5, поэтому per-item review P07.1/P07.2 блокировал бы фазу; владелец выбрал один phase-end review. Риск: публичный SPI и migration lifecycle проверяются позже — компенсируется A07 на `gpt-6.1-sol/xhigh` и сохранённым full-review atomic B07-C.

## Consequences

D53 получает `superseded_by: D54`; `plan.md` → `**Design Audit Waiver:** D54`. Обновлены `plan.md` §3, `roadmap.md` (строки 29–32, A07), `session-routing.md` (пул, launch, post-finish audit), carriers `P07.md`, `P07.1/2/5.md`. Прежний GREEN P07.1 (локальная Validation, без independent review) остаётся валидным; его независимая проверка — в A07. Любое дальнейшее изменение design inputs делает waiver stale.

## Машинный контракт

```design-audit-waiver/v1
{
  "schema_version": "design-audit-waiver/v1",
  "plan_id": "2026.09.26-№1-CHATOM-STABLE-API",
  "decision_id": "D54",
  "scope": "whole-plan-design-audit",
  "design_fingerprint": "2ca864d24b66e3b41c4532a1f9f4d82d07e001e5db5bfa3dd2768052aabe1175",
  "owner_provenance": {
    "path": "artifacts/design-audit-owner-waiver-2026-09-30-d54/owner-message.md",
    "sha256": "a60342876a40cd9b2a30ade83613f2a62e306a34a5a81113cfdc766bf1675c0e",
    "message": "ревью будет в конце фазы, а сейчас поправь, чтобы до конца плана было зафиксировано использование SONnet 5.5"
  },
  "reason": "Владелец зафиксировал пул Sonnet 5.5 + codex gpt-sol до конца плана и перенёс independent review P07.1/P07.2 в конец фазы."
}
```
