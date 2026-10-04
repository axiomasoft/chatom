---
id: D56
date: 2026-10-02
status: accepted
item: ""
items: [P07.1, P07.2, P07.3, P07.4, P07.5, P07.6]
supersedes: []
superseded_by: null
---
# D56 — ручное закрытие write-site P07.1–P07.6

**Owner provenance:** сообщение владельца 2026-10-02: «в ручном режиме исправь все, что мешает закрытию, потом закрытие и в архив».

## Solution

Items P07.1–P07.6 исполнялись до полного введения write-site предиката Task v0.26; `task_contract.evaluate()` без live-route возвращает `ROUTE-UNVERIFIABLE`, а у P07.1 записан `pre_final: VALIDATION_RECEIPT_MISSING`. Владелец принимает ручную запись `write-site: pre_mutation: allow · pre_final: allow` в `P07.n.state.md` как waiver, а не как машинный результат. Downstream P07.3→P07.5 записан реальным `plan-downstream.py --record` с outcome `unknown` (валидация P07.5 не пересчитывалась). Product-evidence (composer check 902, packages 10, golden 84, R1/R2) не менялся.

## Why

Предикат не может быть вычислен задним числом без подделки route-доказательства; повторный прогон P07.1–P07.6 запрещён D55. Прозрачный waiver владельца блокирует ложное «машинное» allow и разблокирует `plan-close P07` и архив.
