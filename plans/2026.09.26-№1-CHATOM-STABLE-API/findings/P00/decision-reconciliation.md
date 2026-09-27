# P00.4 — Decision reconciliation

Проверено по фактам P00.1–P00.3 на коммите `ab78fe7`. `RAG:—`: все ссылки ниже — на
нормативные решения или измеренные артефакты этого плана. Фактов, опровергающих
предпосылку D16–D31, не найдено; решения не заменяются и личный выбор владельца не меняется.

## Вердикты

| D# | Вердикт | Проверенный факт (`RAG:—`) | Где отражается | Действие |
|:--|:--|:--|:--|:--|
| D16 | holds | P00.1/P00.2 работают на неопубликованной поверхности; glossary требует 14 breaking renames (`root/glossary.md`) | architecture §1, §4; P02/P03/P07 | Применять без aliases/deprecations |
| D17 | holds-with-consequence | Каталог фиксирует текущие mixed Composer vendors и npm `@chatom/*`; owner-only регистрации нет (`findings/P00/surface-catalog.md`, owner decisions) | architecture §2–3; P02.1/P02.7, PLAN3.P14.5 | Переименовать в P02; статус owner-only = `not-started` |
| D18 | holds-with-consequence | PHP 8.4.25 успешно разрешил Laravel 13.33/Testbench 11.3; текущий Pest 4.7.8 ещё не целевой Pest 5 (`baseline.md`) | architecture §11; P01.4/PLAN3.P12.2 | Поднять manifests/CI по D18; baseline не править |
| D19 | holds-with-consequence | Baseline измерил только SQLite in-memory; PostgreSQL/MySQL ещё не доказаны (`baseline.md` §Limits) | architecture §7, §11; P01.4/P07.6/PLAN3.P11.3 | Добавить точную DB matrix; не ослаблять D19 |
| D20 | holds-with-consequence | 27 delivery types, 4 `core→attachments` и 1 `forum→attachments` ссылка; tables delivery/attachments объявлены core (`surface-catalog.md`) | architecture §2; P02.2–P02.4/P07.4/PLAN3.P08.4 | Удалить core→companion; D32 остаётся proposed до PLAN3.P08.4 |
| D21 | holds-with-consequence | Каталог фиксирует типы в `Audit`, `Repair`, `Telemetry`, `Capabilities`, `Configuration` и дргих границах; P03 даёт им полную 31-сегментную раскладку (`surface-catalog.json`, `research/P03-design.md` §3.2) | architecture §4; P03.1/P04.1 | Принять полный закрытый набор в D36 |
| D22 | holds-with-consequence | 44 foreign-namespace types ровно в attachments/delivery/presence/search (`surface-catalog.md`) | architecture §4; P02.2/P03.1 | Перенести в owning companion segments; зарезервировать scanner-ом |
| D23 | holds-with-consequence | 49 canonical terms, 57 forbidden synonyms, 228 scoped counts и 14 explicit renames (`root/glossary.md`, `synonym-counts.tsv`) | architecture §4/§10; P03.3–P03.5 | Принять новые glossary names в D35; D23 mappings сохранить |
| D24 | holds-with-consequence | 221 тип каталог считает implementer-public, а companions импортируют concrete core models/services (`surface-catalog.md`) | architecture §5–6; P04.2/P04.4 | Классифицировать DTO vs model SPI; не расширять Application API моделями |
| D25 | holds-with-consequence | `PanelTablesBuilder` владеет чужими tables; 14 ownership-unresolved entries, а glossary классифицирует builder как removal (`surface-catalog.md`, glossary) | architecture §7; P07.1–P07.5 | Перейти на components/steps без второго journal |
| D26 | holds-with-consequence | Текущие 15 registry literals + 22 schema files и own envelope/signature подтверждают объём стандартизации (`surface-catalog.md`, F00 M-10/M-11) | architecture §10; PLAN3.P10.1–P10.3 | Сохранить схемы как источник; сменить envelope/signature/error format |
| D27 | holds-with-consequence | 167 JS source files; граф имеет `react→vue` CSS edge и нетопологичный workspace order (`baseline.md`, `surface-catalog.md`) | architecture §3; P02.7/PLAN3.P08.6 | Колоцировать JS, убрать cross-adapter edge, перейти на pnpm topo order |
| D28 | holds | Никакой registry publication нет; текущий monorepo уже единый source (`brief/01-owner-decisions.md`, D16) | architecture §2–3; PLAN3.P14.3 | Сохранить lockstep/split/publish как release-gate |
| D29 | holds-with-consequence | Forum — 136 PHP types и 225 `forum→core` references, самый крупный companion (`surface-catalog.md`) | architecture §2/§6; PLAN3.P08.4 | Использовать forum как SPI proof; React не добавлять до 1.0 |
| D30 | holds-with-consequence | React workspace имеет 25 source files и недопустимый `react→vue` style edge (`baseline.md`, `surface-catalog.md`) | architecture §3; P02.7/PLAN3.P08.6 | Сохранить core React; отвязать от Vue implementation |
| D31 | holds-with-consequence | Каталог содержит `UserResolver`, `ChatAgent`, `AgentHandler`; data model имеет 22 bare actor-role references/usages без type; consumers для трёх contracts пока отсутствуют (`surface-catalog.json`, `docs/reference/data-model.md`) | architecture §12; P03.3/P04.2/P06.4/P07.3/PLAN3.P08.9/P10 | Ввести `ActorRef`, `ActorProvider`, Agent SPI и echo-bot proof без ослабления D31 |

## Новые решения

- [D35 — glossary v1 names](../../decisions/D35-glossary-v1-names-accepted.md): принимает все предложения P00.3 одним
  решением; D23/D31 остаются источниками уже принятых имён.
- [D36 — closed core module set](../../decisions/D36-core-module-set-accepted.md): закрывает список модулей D21/D22 для
  P00.5/P03/P04.

## Факты без нового решения

- Baseline serial tests: 1705 passed, 20 errors + 2 failures из-за отсутствия GD; measurement не меняет
  архитектурных D#, окружение/сетка качества принадлежит P01/PLAN3.P12.
- PHPStan level 10: core strict 599 file errors, forum 330, delivery 91; core non-strict crash. Это baseline для
  P01/PLAN3.P12, а не основание ослабить D18/D21/D24.
- Mutation score не измерен из-за initial parallel-test exit 2; Infection остановился на
  неизвестной `--only-covered`. Владелец: PLAN3.P12.
- `forum→attachments` — реальное ребро, но окончательная SPI-форма остаётся proposed D32 до PLAN3.P08.4;
  P02 только делает существующую зависимость явной.

## Owner-only

| Действие | Статус | Блокирует | Примечание |
|:--|:--|:--|:--|
| Зарегистрировать Packagist vendor `axiomasoft` | not-started | только PLAN3.P14.5 | Не выполнялось; owner-only |
| Зарегистрировать npm org `@axiomasoft` | not-started | только PLAN3.P14.5 | Не выполнялось; owner-only |

## Open questions

Нет. Новые факты не меняют D16/D17/D18/D19/D23 и не ослабляют требование D31, поэтому owner-вопрос
не создавался.
