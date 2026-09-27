# F02 — Согласованность P00–P07 перед finish (2026-09-27)

Проверка после разделения плана (D33): зависимости фаз, порядок items (D-P0x-01), ссылки досье, маршруты,
перекрёстные ссылки на преемника. Инструменты: `task_contract.compile_batch_routing` и `plan_work.design_context(finish)`
(swissknifeman Task, вызов библиотеки на scratch-копии плана), `plan-lint`, скрипт сверки Inputs/Required Reads с деревом.
`RAG:—` всё.

## Порядок items (нормативный) и Routing

| Фаза | Порядок | Источник | Routing §3 (строки в порядке исполнения) |
|:--|:--|:--|:--|
| P00 | P00.1 → P00.2 → P00.3 → P00.4 → P00.5 | `phases/P00/P00.md` Phase Context, `research/P00-design.md` D-P00-01 | B00-A (P00.1, P00.2), B00-B (P00.3–P00.5) |
| P01 | P01.1 → P01.2 → P01.3 → P01.5 → P01.4 | `phases/P01/P01.md` «Порядок и зависимости» | B01-A, solo P01.3, B01-C (строки P01.5, P01.4) |
| P02 | P02.1 → P02.2 → P02.5 → P02.3 → P02.4 → P02.6 → P02.7 → P02.8 | D-P02-01 | B02-A, solo P02.5, B02-C, solo ×3 |
| P03 | P03.1 → … → P03.6 | D-P03-01 | B03-A, solo P03.3, solo P03.4, B03-D |
| P04 | P04.1 → P04.3 → P04.2 → P04.6 → P04.4 → P04.5 | D-P04-01 | 6 × solo в этом порядке |
| P05 | P05.1 → … → P05.5 | D-P05-01 | solo, B05-B (P05.2–P05.4), solo |
| P06 | P06.1 → … → P06.6 | D-P06-01 | solo, solo, B06-C, B06-D |
| P07 | P07.1 → … → P07.6 | D-P07-01 | solo, solo, solo, B07-D |

Компилятор Routing: 32 группы, все смежны по номерам, один Exec и одна фаза на группу (канон Task: batch — только
смежные номера; внутри группы команда перечисляет items по номеру, фактический порядок — `recommended:`).

## Найдено и исправлено

| # | Что | Было | Исправление |
|:--|:--|:--|:--|
| C1 | Зависимость P07 | `roadmap.md`: P07 ← P05, «P06 ∥ P07»; `phases/P05/P05.md` Dependencies: «P06 и P07 стартуют после P05 (параллельно)» — противоречит DoR `phases/P07/P07.md` («P06 закрыта»: `SpaceTransactions`, receipt store, операции на раннере) и `research/P07-design.md` (факты «после P06») | roadmap: P07 ← P05, P06, строго последовательно; P05 Dependencies: «P07 — после P06» |
| C2 | P00.1 ∥ P00.2 | `phases/P00/P00.md`: «P00.1 ∥ P00.2 (P00.2 использует окружение P00.1)» — взаимоисключающе | «P00.1 → P00.2» (D-P00-01) |
| C3 | `session-routing.md` Этап C | нет блока P04.6; E17–E21 в порядке номеров (P04.1, P04.2, P04.3, …), не D-P04-01 | блоки P04 переупорядочены по D-P04-01, добавлен E19a (P04.6) |
| C4 | Routing: порядок строк | B01-C строки P01.4, P01.5; P04 по номерам | строки в порядке исполнения; «Почему» solo-строк называет конкретную границу (маршрут/Exec/смежность/контекст) вместо «отдельный маршрут модели» при совпадающем маршруте |
| C5 | Ссылки досье (finish `self-contained-design/v1`) | индексы P01–P07 не ссылались на `artifacts/Pn-design/examples.md` и `artifacts/Pn-design-rag/README.md` явно (brace-форма); Inputs 13 items без `research/Pn-design-rag.md`; P00 — без досье и примеров | строка «Design dossier» в каждом индексе P00–P07; недостающие пути добавлены в Inputs (P01.3, P01.5, P02.5, P02.6, P02.8, P03.5, P03.6, P05.2–P05.4, P06.3, P06.4, P00.*) |
| C6 | Ссылки на `PLAN3.P08`–`PLAN3.P14` | ≈300 неквалифицированных в P00–P07, досье, examples, findings | `PLAN3.Pnn` (D33); ссылки на фазу `PLAN1.P12` (артефакты 0.5.0) — `PLAN1.P12`; литерал продукта `packed P12 core …` (`scripts/docs-claim-gate.php:556`) оставлен (D33 п.5) |
| C7 | P00.1/P00.2 ниже стандарта детализации | нет досье/примеров; развилки «выбрать одно», «при необходимости», fallback-парсер; Validation с `<HEAD>` | `research/P00-design.md`, `artifacts/P00-design/{examples.md,code/,facts/}`; готовый проверенный код; точные Validation |
| C8 | F-P00-01 | порядок workspaces в `clients/package.json` ставит `forum` до `vue`/`poll` | baseline — в топологическом порядке; вход P02.7 (`research/P00-design.md` §3.5) |
| C9 | Входы bundle (`task.plan_bundle.model` по всем 47 items) | 36 якорей `§N` не находились (заголовки досье/примеров P00/P01 — `## §N`, а резолвер ищет `## N`); 11 glob-путей (`**`, `*`, brace с каталогами); 4 позиции без пути; `$A/…` (не-внутренний путь); `decisions/D16` без имени файла; URL в бэктиках; `файл.php:41-110` — упали бы при исполнении P00.1, P01.1–P01.5, P04.6, P05.1, P06.1/3/5, P07.1–P07.5 | заголовки `## N`; glob → конкретный файл или каталог с `/` в той же позиции; позиции без пути привязаны к файлу; `$A` → дизайн-факты; полные имена D-записей; URL → capture; диапазон строк — прозой. Остаток «missing» (107 позиций) — только продукты предшественников (`findings/P00/*`, `root/*`, `artifacts/P0x/*`, новые пути пакетов, `scripts/{golden,phpstan-baseline-guard,generate-config-schema}.php`, `tests/Arch/{ApiClassificationTest.php,api-classification-baseline.json}`, `tests/Feature/ContainerLifecycleTest.php`) — `dependency-not-ready`, не дефект |

## Проверено без изменений

- Каждый item P00–P07 имеет строку Routing; review `full` → строка «Independent review» в Validation (все 27); `light` —
  self-check или affected tests.
- Запрещённые формулировки («выбрать одно», «по образцу», «аналогично», «при необходимости») в implementation/economy
  items: остаток — `P04.3` Validation «механическая миграция по образцу с тестом уникальности» — образец задан явно
  (`artifacts/P04-design/examples.md` §P04.3, таблица кодов досье), развилки нет.
- Inputs/Required Reads: все отсутствующие на `18fdea8` пути — продукты предшественников (P00 → `findings/P00/*`,
  `root/*`, `artifacts/P00/*`; P01 → `scripts/phpstan-baseline-guard.php`, `scripts/golden.php`; P02/P03 → новые пути
  пакетов и карты `artifacts/P03/*`; P04–P06 → новые классы); проверены по Files предшественников.
- Frontier-items P04.2, P04.4, P06.1, P07.1 — механизмы отклонений `D-P04-X*`/`D-P06-X*`/`D-P07-X*` согласованы с
  досье последующих фаз (P05–P07 берут имена командой «после предшественника», не проекцией).
- Контракты P02–P07 между собой: швы `LegacyRegistration::{stage,configSections,schemaComponent}` (P02.5 → P05/P06/P07)
  объявлены в P02.5 Deliverables и потребляются по имени; снимаются в `PLAN3.P08.1`.

## Остаточные риски (не дефекты дизайна)

Docker-доступ исполнителя (P00/P01 §1); PG и MySQL jobs для P06/P07; VERIFY-AT-EXEC P04.1/P07 §3.9; R-ACTOR (имена
акторных колонок после P03.4) — см. `handoff.md` Open risks.
