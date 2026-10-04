---
id: D02
date: 2026-10-01
status: accepted
item: P08
items: [P08, P08.1, P08.2, P08.3, P08.4, P08.5, P08.6, P08.7, P08.8, P08.9]
supersedes: []
superseded_by: null
---
# D02 — Дизайн P08 выполняется до формального закрытия PLAN2.P07; исполнение P08 — только после закрытия

**Actor:** owner (2026-10-01), `artifacts/P08-design-owner/owner-message.md`.
**Evidence:** RAG:— `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/handoff.md` (Next = `plan-close … P07`), `…/journal.jsonl` (нет `plan-close` P07),
`git status` 2026-10-01 (138 незакоммиченных путей P07-ревью, в т.ч. `packages/core/src/Schema/Internal/Services/*`).

## Solution

1. Гейт D01 п.1 «после закрытия `PLAN2.P07`» для **дизайна** P08 снят владельцем: P08 проектируется на коде HEAD `e4529945`
   + незакоммиченное P07-ревью (оно меняет только внутренности `Chatom\Schema\Internal\*` и тесты схемы; публичные
   `SchemaComponent`/`SchemaStep`/`SpaceSchema`/`StageDefinition`/`ConfigSection` — входы P08 — не затронуты).
2. Гейт **исполнения** не меняется: `P08.1` стартует только когда `PLAN2.P07` закрыта (`plan-close`) и PLAN2 архивирован
   (`plans/ACTIVE.md` указывает на этот план). Это проверяется первым шагом runbook каждого P08 item (`research/P08-design.md` §4.0).
3. Если закрытие P07 изменило публичный SPI схемы/конфигурации/стадий (команда в §4.0 печатает непустой diff по
   `packages/core/src/{Schema,Configuration,Operations/Pipeline}/{Contracts,Data,Pipeline}` и `php-api.json`), исполнитель
   останавливается и возвращает Next = `design-item` для затронутых P08 items — без самостоятельной адаптации.

## Why

Владелец сообщил, что в P07 остались мелочи и агент закроет фазу сам. Дизайн — обратимый артефакт; исполнение по
незакрытому фундаменту — нет. Проверка п.3 делает расхождение машинно видимым.

## Consequences

`phases/P08/P08.md` §Dependencies, runbook §4.0 досье, `handoff.md` (Next указывает на дизайн P09, исполнение P08 — после finish/audit
и закрытия PLAN2).
