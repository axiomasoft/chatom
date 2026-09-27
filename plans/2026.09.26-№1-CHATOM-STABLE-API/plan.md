# 2026.09.26-№1-CHATOM-STABLE-API — План №1 — Chatom Stable API 1.0: фундамент (пакеты, API/SPI, config, pipelines, schema)

## 0. Meta

| Поле | Значение |
|:--|:--|
| Plan ID | 2026.09.26-№1-CHATOM-STABLE-API |
| Short ID | PLAN2 |
| Title | План №1 — Chatom Stable API 1.0: фундамент (пакеты, API/SPI, config, pipelines, schema) |
| Layout | v2 |
| Document Type | Executable Master Plan (P00–P07 детализированы; катящийся дизайн — D33) |
| Authoring Model | claude-opus-5-5/high (Claude Code, 2026-09-26) |
| Repository | chatom |
| Related Packages | все `packages/*`, все `clients/*` (переезжают в пакеты), `docs/`, CI, tooling |
| Input | `audits/2026-09-25-audit.md` (входная точка, не норматив) |
| Execution Mode | design P00–P07 по одной фазе → finish → независимый whole-plan design audit (GREEN) → execute; `PLAN3.P08`–`PLAN3.P14` — план-преемник (D33) |
| Target Operator Classes | per-item class/effort — §3 Routing; конкретные модели, дизайн фаз и аудиты — `session-routing.md` (claude-code основной: haiku/sonnet/opus; codex и cursor — эквиваленты) |
| Approval Owner | repository owner |
| Home | repo:chatom |
| visibility | private |
| supersedes | — |
| Successor | PLAN3 — `plans/2026.09.27-№1-CHATOM-RC1` (`PLAN3.P08`–`PLAN3.P14`: плагины, security, wire, performance, качество, docs, `1.0.0-rc.1`; D33) |
| Paused By | — |

## 1. Context

Chatom — self-hosted Laravel-движок коммуникаций: core, companion-пакеты и TypeScript-клиенты.
PLAN1 (архив `plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION`) довёл продукт до
квалифицированного кандидата `0.5.0`: идемпотентные операции, outbox/webhooks, PostgreSQL
concurrency-доказательства, API-snapshot, контрактные фикстуры, consumer-сценарии.

Аудит 2026-09-25 и проверка кода (`findings/00-audit-verification.md`,
`findings/01-repo-baseline.md`) показывают, что фиксировать API как 1.0 рано: границы пакетов
размыты (4 пакета пишут в корневой `Chatom\`, core владеет схемой/конфигом delivery и
attachments), публичный API не классифицирован (companions используют ~60 core-типов неявно),
schema lifecycle не детерминирован и не расширяем плагинами, pipeline расширяется списком FQCN
без якорей, конфиг — сырые массивы со static-геттерами, качество-гейты неполны (PHPStan level 6,
5 пакетов вне анализа, `minMsi 0`), JS живёт отдельно от пакетов.

**Ключевой факт:** `0.5.0` не опубликован (Packagist/npm пусты, GitHub приватный). Это окно, в
котором любые переименования, переносы, смена схемы и wire-форматов бесплатны. План
использует его полностью: сначала решения и страховочная сетка, затем крупные структурные
изменения, затем проектирование API/SPI и подсистем; доказательства и релиз-квалификация — план-преемник
PLAN3 (D33).

Цель плана — **фундамент 1.0: пакеты, API/SPI, config, pipelines, schema** — кодовая база, на
которой строится `1.0.0-rc.1`: однозначная граница каждого пакета (PHP + JS колоцированы,
P02–P03), классифицированный и машинно-защищённый Application API / Extension SPI (P04),
typed config с optimize-кэшем (P05), operation pipelines с некомпрометируемыми инвариантами
(P06), детерминированная схема на schema steps с baseline v1 (P07) — всё под страховочной сеткой
P01 и на решениях P00. Внутренние швы `LegacyRegistration::*` и interim-SPI остаются до
плагинной модели преемника.

**Разделение (D33, катящийся дизайн).** Плагинная модель, security hardening, wire-стандарты,
performance envelope, максимальная планка анализа, docs и квалификация `1.0.0-rc.1` — план-
преемник **PLAN3** (`plans/2026.09.27-№1-CHATOM-RC1`, фазы `PLAN3.P08`–`PLAN3.P14`, номера
сохранены). Его фазы детализируются по фактическому коду после закрытия `PLAN2.P07`. Публикация
(Packagist/npm/split repos/теги) — owner-gate PLAN3.

Целевая архитектура — `research/02-target-architecture.md` (норма по принятым D16–D30).
Внешние факты — `research/01-external-research.md`. Спорное — `open-questions.md`.

## 2. Execution Rules

- **Неприкасаемого кода нет** (бриф №2). Любое имя/namespace/таблица/wire-поле меняется, если
  это приближает к целевой архитектуре. Критерий — качество продукта, не объём диффа.
- **Без алиасов и deprecated-мостов** (D16, по умолчанию). Перенос = перемещение + правка
  всех ссылок + тесты + docs в одном item. Остаточная ссылка на старое имя — дефект.
- Порядок фаз обязателен: структурные механические изменения (P02, P03) идут ДО
  проектирования API/подсистем (P04+), чтобы не делать работу дважды.
- Каждое принятое решение — `decisions/D##-*.md` (append-only). Proposal в `research/02` не
  является нормой, пока не подтверждён D#.
- Страховочная сетка P01 должна быть зелёной перед началом P02 и оставаться зелёной после
  каждого item (`composer check` + per-package тесты + JS-проверки затронутых пакетов).
- Механические массовые переносы выполняются **инструментом** (Rector `RenameClassRector` /
  `RenameNamespaceRector` с картой, `git mv`, скрипт), карта переносов коммитится как
  артефакт фазы; ручные правки — только остаток, который инструмент не покрыл.
- Каждый item закрывается только по своим Validation-командам; «тест есть» ≠ доказательство
  поведения; негативный контроль (тест, который падает на внедрённом нарушении) обязателен для
  каждого нового гейта.
- Комментарии в коде объясняют «почему», не историю плана. Ссылки на работу вне каталога плана —
  только квалифицированные (`PLAN2.D05`) и только когда без них решение непонятно.
- Документация меняется в том же item, что и код (docs claim gate в CI).
- Repository-grounded утверждения — `RAG:—`; внешние — `RAG:✅` с источником; непроверенное —
  `[UNVERIFIED]`. Версии инструментов перепроверяются исполнителем фазы на дату исполнения.
- **Внешний ресерч обязателен и сохраняется** (требование владельца): каждая фаза при дизайне и
  исполнении использует perplexity-web / context7 / web-поиск для решений, зависящих от внешних
  фактов, и **каждый ответ** сохраняет дословно в `artifacts/<Pn>-design-rag/<tool>-NN-<topic>.md`
  (запрос, дата, инструмент, ответ, источники) + строка в индексе `README.md` этого каталога;
  синтез — в `research/<Pn>-design-rag.md`. Captures верхнего слоя —
  `artifacts/research-rag/`. Ответ поисковика — провенанс, не доказательство.
- **Ресерч при дизайне фазы — обязательный шаг до записи item-контрактов** (владелец,
  2026-09-26, после пропуска в дизайне P00). Для полной уверенности, но только там, где нужно:
  1. Дизайнер выписывает решения фазы, зависящие от внешних фактов: версии и совместимость
     пакетов/инструментов, флаги и поведение CLI, наличие адаптеров/расширений/образов,
     спецификации и стандарты, поддержка PHP/Laravel/СУБД/Node, поведение внешних API.
  2. По каждому такому решению — **perplexity-web** (для документации библиотек дополнительно
     context7); утверждение, меняющее контракт, подтверждается первичным источником (реестр
     Packagist/npm/PECL, официальная документация, исходники нужной версии) — capture `http-NN`.
  3. Вывод и влияние на контракт — строкой в `research/<Pn>-design-rag.md`; item, опирающийся
     на вывод, ссылается на него в `Inputs`.
  Не нужно искать: факты репозитория (`RAG:—`, проверяются кодом/командами), внутренние решения
  плана и владельца, то, что уже покрыто captures `artifacts/research-rag/` и не устарело.
  «Исполнитель перепроверит» не заменяет ресерч при дизайне. No-search record допустим, только
  если список п.1 пуст, и тогда он перечисляет проверенные решения с их `RAG:—`-источниками.
- **Стандарт детализации фазы — план самодостаточен для младших моделей** (владелец,
  2026-09-26, после дизайна P00/P01). Цель: implementation/economy-item исполняет codex/cursor
  (`gpt-6-sol`, `composer-2.5`, `haiku`) без поиска по репозиторию сверх Required Reads и без
  собственных решений. Дизайнер делает работу «найти и решить», исполнитель — «применить и
  проверить». Обязательно для каждой фазы с implementation/economy items:
  1. **Досье** `research/<Pn>-design.md`: (a) карта кода — каждый затрагиваемый файл с якорями
     (строки/функции) и что в нём сейчас; (b) **предвычисленные факты** репозитория, которые
     исполнитель иначе искал бы сам (списки классов/таблиц/маршрутов/событий/команд/ключей,
     зависимости) — полученные командой или runtime-дампом, с командой воспроизведения и сырым
     выводом в `artifacts/<Pn>-design/`; (c) **runbook на item**: нумерованные шаги «команда →
     ожидаемый результат → что делать при расхождении»; (d) **failure playbook**: типовые
     падения (по классам ошибок) и предписанная реакция, включая «стоп и эскалация»; (e)
     решения по всем развилкам — формулировки «выбрать одно», «по образцу», «аналогично»,
     «при необходимости» без конкретики запрещены для implementation/economy.
  2. **Примеры** `artifacts/<Pn>-design/examples.md`: готовые к вставке скелеты каждого нового
     файла (конфиги, YAML, скрипты с сигнатурами и ядром алгоритма), before/after для каждого
     изменяемого manifest/конфига, worked examples «вход → ожидаемый выход» для каждого
     нормализатора/гейта/парсера, эталонные ожидаемые выходы гейтов на текущем коде.
  3. **Item-контракт** ссылается на досье/примеры в `Inputs` и `Required Reads` (с якорем
     секции); Validation — точные команды с ожидаемым выводом (число, строка, exit code).
  4. **Объём (ориентир, не квота):** implementation-item — контракт 80–150 строк + своя секция
     досье 100–300 строк + примеры; economy-item — каждое изменение перечислено (файл, якорь,
     before/after); frontier-item — варианты, критерии выбора и acceptance, без runbook.
  5. **Тест самодостаточности** перед `finalize-design`: дизайнер перечитывает каждый
     implementation/economy item «холодно» и отвечает в досье (§Self-check) на три вопроса:
     какие факты исполнитель должен найти сам (цель — ни одного); какие решения ему остаются
     (цель — ни одного); чем он докажет готовность (точные команды). Непустой ответ на первые
     два — доработать дизайн.
  Факты репозитория собираются при дизайне (worktree + runtime-дамп разрешены — это evidence,
  не исполнение); если нужно окружение, недоступное при дизайне, — факт помечается
  `VERIFY-AT-EXEC` с командой проверки и предписанной реакцией на каждый исход.
- **Пропорциональность дизайна** (владелец, 2026-09-27, после дизайна P03; исполнители — codex/grok,
  приоритет — качество при разумном расходе мощностей). Экономится работа дизайнера, **не** содержимое
  для исполнителя: стандарт детализации для implementation/economy items не ослабляется.
  1. **Сухой прогон** (scratch-worktree + полный suite) обязателен только для массовых механических
     items (перенос/переименование/перегенерация по карте ≥ ~20 файлов, сквош/перевод по образцу).
     Для items с новым кодом (гейт, сервис, SPI, скрипт) вместо прогона — готовый код и тесты
     (с негативным контролем) в `artifacts/<Pn>-design/examples.md` и worked example «вход → выход».
  2. **Инструменты переиспользуются** (`artifacts/P02-design/scripts/*`, `artifacts/P03-design/scripts/*`):
     новый скрипт пишется, только если существующий не покрывает задачу; доработка — с записью в досье.
  3. **Досье — в форме таблиц, команд и кода**; проза — только для обоснования решений.
  4. **Frontier-items** — варианты, критерии выбора и acceptance (без runbook); runbook/playbook — только
     для implementation/economy.
  5. Маршруты items (class/effort/review) при дизайне не понижаются ради экономии; понижение — только D#.
- Внешние действия (Packagist, npm, GitHub repos/orgs, теги, push) запрещены: PLAN2 ничего не
  публикует; подготовка и owner-gate публикации — `PLAN3.P14`.
- **Катящийся дизайн (D33).** Фазы, зависящие от фактического результата P04–P07, проектируются
  в PLAN3 после закрытия `PLAN2.P07`. Ссылки на них из PLAN2 — только квалифицированные
  (`PLAN3.P08.4`); перенос работы в преемник оформляется в Scope Excluded/Deferred такой ссылкой.
- Canonical statuses: `⬜ Not started`, `🟡 In progress`, `🟢 Done`, `🟠 Done with deviations`,
  `🔴 Blocked`, `⛔ Skipped by decision`.
- Generated carriers (state, status, bundles, decision views, journal) — только через Task tooling.
- **Маршрут запуска (обязателен).** Модель/effort — строго по §3 Routing через пины
  `session-routing.md` (claude-code: economy=`haiku`, implementation=`sonnet`, frontier=`opus`).
  `Exec = plan-exec` только для `implementation/medium` (команда сама ставит sonnet/medium);
  всё остальное — `Exec = manual`: `/model <пин>` → `/effort <effort>` → `/task:plan-run <ID> <items>`.
  Запуск на более слабом классе/effort, чем у любого члена батча, запрещён (runtime:
  `ROUTE_UNDERSHOOT`); понижение — только новым D#.
- **Эстафета между агентами (обязательна; claude-code, codex, cursor равноправны, машины любые).**
  Каждая команда Task (design, audit, plan-run/plan-exec, plan-close) завершается переписанным
  `handoff.md` с ровно одним semantic Next и launch-block — следующий агент стартует только по нему:
  1. Следующее исполнение — первая незакрытая строка execution-sheet `roadmap.md` (порядок строк =
     порядок исполнения); группировку не придумывать, ready-подмножество — только внутри своей
     строки `recommended:`.
  2. Закрыт последний item фазы → `close: task:plan-close <ID> Pn` (все фазы `direct-close-eligible`),
     затем следующая строка sheet. Фазовый аудит в цепочку не входит: только по явному решению
     владельца (audit-admission); без него Next аудит не называет.
  3. Launch-block содержит команды всех трёх провайдеров по пинам класса Next
     (`session-routing.md` §«Эстафета»); ревью `full` — модель другой линии, чем исполнитель.
  4. Не-GREEN или блок → Next = владеющее продолжение (repair того же item или `design-item`),
     не пропуск строки; `waiting:` — только для внешнего/owner-гейта с проверяемым условием.
  5. Конец PLAN2 (после `close` P07): `archive: task:plan-close archive 2026.09.26-№1-CHATOM-STABLE-API`; тот же агент в том
     же шаге выполняет переход в PLAN3 по `session-routing.md` §«Эстафета» п.«Переход PLAN2 → PLAN3»
     (пути PLAN3 → `plans/archive/…`, `plans/ACTIVE.md` → PLAN3, `waiting` PLAN3 → `design-phase` P08).
- **frontier-items не смешиваются в батче с implementation/economy** — решения и дизайн API/SPI
  исполняет только frontier-модель в своей сессии.
- **Review `full` = независимое ревью другой моделью (обязательно для GREEN).** После реализации и
  зелёной Validation, до `finalize`, исполнитель запускает отдельный контекст ревью на
  **frontier-модели, отличной от модели исполнителя**: claude-code — subagent `chatom-reviewer`
  (или `general-purpose`) с `model: opus`; codex — `gpt-6-astra`; cursor — `grok-4.7`. Если
  исполнитель сам на `opus` (frontier-item) — ревьюер другого провайдера (`gpt-6-astra`) либо
  `chatom-reviewer` на `opus` в чистом контексте с запретом видеть рассуждения исполнителя.
  Вход ревьюера: item-spec + diff + вывод Validation. Итог записывается в Completion Notes строкой
  `review: <provider>/<model> <GREEN|findings:N>`; findings чинятся в том же item и ревью
  повторяется (≤2 раунда, дальше — эскалация). Item с Review `full` без этой строки не GREEN.
  Review `light` — self-check + affected tests той же сессией.
- Каждая фаза при `task:plan-design` переносит эти правила в Validation своих items (строка
  «Independent review: …» для `full`) — дизайн фазы без неё неполон.

## 3. Routing

Items P00–P07 детализированы. Class/effort/review — маршрут исполнения каждого item; Batch —
предложение группировки для `task:plan-design <ID> finish` (группы `recommended:`), порядок строк
= порядок исполнения (P01 Phase Context, D-P02-01, D-P03-01, D-P04-01, D-P05-01, D-P06-01,
D-P07-01). Окончательная группировка и команды — execution-sheet в `roadmap.md` при `finish`.
Маршрут дизайна, аудитов и конкретные модели провайдеров — `session-routing.md`. Routing фаз
`PLAN3.P08`–`PLAN3.P14` — PLAN3 (`plans/2026.09.27-№1-CHATOM-RC1/plan.md` §3, D33).

| Batch | Items | Model class/effort | Exec | Review | Почему |
|:--|:--|:--|:--|:--|:--|
| B00-A | P00.1 | implementation/medium | manual | light | recommended: измерения по готовым командам, без решений. |
| B00-A | P00.2 | implementation/high | manual | light | recommended: детерминированный скрипт каталога; ошибки в нём искажают P01–P04. |
| B00-B | P00.3 | frontier/high | manual | full | recommended: glossary задаёт все имена продукта. |
| B00-B | P00.4 | frontier/high | manual | full | recommended: сверка принятых D16–D30 с фактами P00.1–P00.3. |
| B00-B | P00.5 | frontier/high | manual | full | recommended: финальная архитектура и карты переносов. |
| B01-A | P01.1 | implementation/high | manual | light | recommended: платформа D18 (Pest 5/PHPUnit 13) + PHPStan baseline guard; повышено с medium при дизайне P01 — мажорный апгрейд тест-стека. |
| B01-A | P01.2 | implementation/high | manual | light | recommended: Testbench per package + analyser на собственном vendor: изоляция autoload. |
| solo | P01.3 | implementation/high | manual | full | Граница контекста: ownership gate v2 правит все 9 `composer.json` и гейт с независимым full-ревью; вместе с B01-A (апгрейд тест-стека) или B01-C не укладывается в одну сессию. |
| B01-C | P01.5 | implementation/high | manual | light | recommended: golden-нормализатор должен быть детерминирован; первым в B01-C (порядок P01: P01.5 → P01.4). |
| B01-C | P01.4 | implementation/medium | manual | light | recommended: CI-интегратор по принятым D18/D19; вторым в B01-C — подключает гейты P01.1–P01.3 и P01.5. |
| B02-A | P02.1 | implementation/medium | plan-exec | light | recommended: имена/версии по таблице и скрипту досье (повышено с economy/high при дизайне P02: claim gate, consumer-install и ретайр 0.5.0 — правка скриптов); первым в B02-A. |
| B02-A | P02.2 | implementation/medium | plan-exec | light | recommended: перенос по move-map инструментом move-classes (сухой прогон при дизайне); вторым в B02-A. |
| solo | P02.5 | implementation/medium | plan-exec | light | Граница смежности: по D-P02-01 исполняется между B02-A и B02-C (P02.2 → P02.5 → P02.3); номер не смежен ни с одной группой — канон batch допускает только смежные номера. Тот же route, что B02-A: запускать сразу после неё в той же сессии, если хватает контекста. |
| B02-C | P02.3 | implementation/high | manual | full | recommended: split delivery меняет семантику записи outbox (D-P02-08); первым в B02-C. |
| B02-C | P02.4 | implementation/high | manual | full | recommended: вынос attachments + временные швы, wire-неизменность; вторым в B02-C. |
| solo | P02.6 | economy/high | manual | light | Граница маршрута: economy/high — единственный economy-item фазы; соседи implementation (P02.4 manual, P02.7 manual full). |
| solo | P02.7 | implementation/high | manual | full | Граница маршрута: соседи — economy (P02.6) и `plan-exec` (P02.8); JS-сборка/exports/peers — публичная поверхность npm, full-ревью. |
| solo | P02.8 | implementation/medium | plan-exec | light | Граница Exec: `plan-exec` (implementation/medium) после manual P02.7; docs + перевод гейта в strict. |
| B03-A | P03.1 | implementation/medium | plan-exec | light | recommended: перемещения по нормативной карте модулей инструментом relayout (сухой прогон при дизайне); первым в B03-A. |
| B03-A | P03.2 | implementation/medium | plan-exec | light | recommended: раскладка companions + voice-message тем же инструментом и V-правилами; вторым в B03-A. |
| solo | P03.3 | implementation/high | manual | full | Граница контекста: panel→space во всех поверхностях (схема, wire, config, TS/CSS) инструментом + full-ревью; вместе с P03.4 (второе массовое переименование) не укладывается в одну сессию. |
| solo | P03.4 | implementation/high | manual | full | Граница контекста: термины D23/D31 + glossary v1 во всех внешних поверхностях + full-ревью; отдельная сессия после P03.3. |
| B03-D | P03.5 | implementation/medium | plan-exec | light | recommended: glossary-гейт по готовому коду examples; первым в B03-D. |
| B03-D | P03.6 | implementation/medium | plan-exec | light | recommended: reconciliation по готовым скриптам; вторым в B03-D. |
| solo | P04.1 | implementation/high | manual | full | Граница смежности: по D-P04-01 за P04.1 следует P04.3 (не P04.2, frontier); смежной группы нет. API-гейт — главный SemVer-механизм, full-ревью. |
| solo | P04.3 | implementation/high | manual | light | Граница смежности: второй по D-P04-01 (после P04.1), соседи по номеру — frontier P04.2/P04.4; иерархия исключений + `ErrorCode` по таблице досье, проверяется гейтом P04.1. |
| solo | P04.2 | frontier/high | manual | full | Граница маршрута: frontier-item (проектирование Application API) не смешивается с implementation (plan.md §2); третьим по D-P04-01. |
| solo | P04.6 | implementation/high | manual | full | Граница маршрута: соседи по порядку D-P04-01 — frontier P04.2 и P04.4; события и HTTP Resources на views — wire-неизменность, full-ревью. |
| solo | P04.4 | frontier/high | manual | full | Граница маршрута: frontier-item (вердикты SPI по каждому импорту companions); пятым по D-P04-01. |
| solo | P04.5 | implementation/medium | plan-exec | light | Граница Exec: `plan-exec` (implementation/medium) последним по D-P04-01 после frontier P04.4; генерация docs/snapshot. |
| solo | P05.1 | implementation/high | manual | full | Граница контекста: компилятор, кэш и гейт — основа P05.2–P05.5 и P06/P07, full-ревью; вместе с B05-B (4 items) не укладывается в одну сессию. |
| B05-B | P05.2 | implementation/high | manual | light | recommended: 17 секций ядра и замены по таблице досье; первым в B05-B (D-P05-01). |
| B05-B | P05.3 | implementation/medium | manual | light | recommended: секции companions по таблице досье + strict-гейт; вторым в B05-B. |
| B05-B | P05.4 | implementation/high | manual | light | recommended: гейт safe defaults над готовыми схемами + production guard; третьим в B05-B. |
| solo | P05.5 | implementation/high | manual | full | Граница контекста: lifecycle-утечки (daemon-воркер, HTTP) и consumer-матрица под optimize, full-ревью; после B05-B отдельной сессией. |
| solo | P06.1 | frontier/high | manual | full | Граница маршрута: frontier-item (публичный SPI стадий и компилятор графа); готовое ядро + worked example в досье, отклонения — `D-P06-X*`. |
| solo | P06.2 | implementation/xhigh | manual | full | Граница маршрута: implementation/xhigh — выше соседей (B06-C high); единая транзакционная реализация и receipts, фикс F-P06-01 — риск потери/дубля событий. |
| B06-C | P06.3 | implementation/high | manual | full | recommended: send по нормативному каталогу стадий + удаление старого pipeline; первым в B06-C (D-P06-01). |
| B06-C | P06.4 | implementation/high | manual | full | recommended: 19 операций по каталогу, коммит на операцию; вторым в B06-C. |
| B06-D | P06.5 | implementation/high | manual | full | recommended: broadcasting/forum side effects стадиями пакетов, prune outbox; первым в B06-D. |
| B06-D | P06.6 | implementation/high | manual | full | recommended: негативная матрица M1–M14, docs, reconciliation; вторым в B06-D. |
| solo | P07.1 | frontier/high | manual | full | Граница маршрута: frontier-item (SPI схемы, нейминг, компиляция и коллизии); готовое ядро + worked example в досье, отклонения — `D-P07-X*`. |
| solo | P07.2 | implementation/high | manual | full | Граница маршрута/контекста: implementation/high между frontier P07.1 и xhigh P07.3; исполнитель миграций D25 на реальном миграторе, full-ревью. |
| solo | P07.3 | implementation/xhigh | manual | full | Граница маршрута: implementation/xhigh — сквош baseline core, удаление дискриминатора, пары акторов (188 src-сайтов), golden DDL; необратимо после публикации. |
| B07-D | P07.4 | implementation/high | manual | full | recommended: baseline companions по готовым шагам (poll per space, forum по forum-space); первым в B07-D (D-P07-01). |
| B07-D | P07.5 | implementation/high | manual | full | recommended: doctor/repair/uninstall без destructive действий, негативные контроли по харнессу; вторым в B07-D. |
| B07-D | P07.6 | implementation/high | manual | full | recommended: two-space матрица M1–M8 + fresh≡upgraded на PG/MySQL/SQLite, G-01/G-03, data-model docs; третьим в B07-D. |

## 5. Decision Log

Каталог решений: `decisions/`; собрать: `python3 <task-package>/scripts/plan-views.py decisions --plan-dir <plan-dir>`.

## 7. Contracts

### Exported

| Контракт | Версия | Статус | Потребители | Уведомлены |
|:--|:--|:--|:--|:--|
| `resources/contracts/php-api.json` (Application API + Extension SPI, манифест P04.1) | foundation (P04.5; `1.0.0-rc.1` — `PLAN3.P14`) | draft | PLAN3 (`PLAN3.P08`–`PLAN3.P14`), внешние приложения/плагины | 2026-09-27 (D33) |
| `packages/*/resources/contracts/config-schema.json` (typed config sections) | foundation (P05) | draft | PLAN3, приложения | 2026-09-27 (D33) |
| schema baseline v1 + golden DDL (`SchemaComponent`/`SchemaStep`) | v1 (P07.3/P07.6) | draft | PLAN3 (плагины `PLAN3.P08`, индексы `PLAN3.P11`), установки | 2026-09-27 (D33) |

### Consumed

| Контракт | Донор-план | Pinned | Замечено | Реакция |
|:--|:--|:--|:--|:--|
| Candidate `0.5.0` evidence, docs/reference | `chatom:PLAN1` (archive) | `v0.5.0` / `a99c90a` | 2026-09-26 | Исходная точка; совместимость не обязательна (D16). |
