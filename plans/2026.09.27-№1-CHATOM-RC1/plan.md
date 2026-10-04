# 2026.09.27-№1-CHATOM-RC1 — План №1 — Chatom 1.0.0-rc.1: плагины, security, wire, performance, качество, docs и квалификация

## 0. Meta

| Field | Meaning |
|:--|:--|
| Plan ID | 2026.09.27-№1-CHATOM-RC1 |
| Short ID | PLAN3 |
| Title | Plan №1 — Chatom 1.0.0-rc.1: плагины, security, wire, performance, качество, docs и квалификация |
| Layout | v2 |
| Document Type | Executable Master Plan (P08–P10 детализированы (2026-10-01…04); P11–P14 — скелеты, катящийся дизайн PLAN2.D33/D01) |
| Authoring Model | claude-opus-5-5/high (Claude Code, 2026-09-27) |
| Repository | chatom |
| Related Packages | все `packages/*` (после PLAN2), `examples/*`, `docs/`, CI, tooling, release |
| Input | PLAN2 `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/` (фундамент `PLAN2.P00`–`PLAN2.P07`, решения `PLAN2.D16`–`PLAN2.D33`, research, findings, brief) |
| Predecessor | PLAN2 — `plans/archive/2026.09.26-№1-CHATOM-STABLE-API` (D33: фазы P08–P14 перенесены без смены номеров) |
| Execution Mode | катящийся дизайн (D05): design Pn → исполнение Pn по execution-sheet → close Pn → design Pn+1; старт P08 — после закрытия `PLAN2.P07` и архивации PLAN2 (D02); whole-plan audit не требуется |
| Target Operator Classes | per-item class/effort — §3 Routing; конкретные модели, дизайн фаз и аудиты — `session-routing.md` |
| Approval Owner | repository owner |
| Home | repo:chatom |
| visibility | private |
| supersedes | — |
| Paused By | — |

## 1. Context

PLAN2 (`plans/archive/2026.09.26-№1-CHATOM-STABLE-API`) строит фундамент 1.0: пакеты (`PLAN2.P02`–`PLAN2.P03`), классифицированный
Application API / Extension SPI (`PLAN2.P04`), typed config (`PLAN2.P05`), operation pipelines
(`PLAN2.P06`), schema steps и baseline v1 (`PLAN2.P07`). Решением `PLAN2.D33` (катящийся дизайн,
2026-09-27) фазы, которые строятся на фактическом результате фундамента, вынесены в этот план
с сохранением номеров: детальный дизайн «вперёд» требовал бы проекций на непостроенный код, а до
`1.0.0-rc.1` ничего не публикуется (`PLAN2.D16`) — переделка дешёвая.

Цель плана — **квалифицированный кандидат `1.0.0-rc.1`** экосистемы: плагинная модель, на
которой построены все first-party companions и синтетический сторонний плагин без правки core
(P08, включая Agent SPI `PLAN2.D31`), некомпрометируемая безопасность (P09), стандартные
wire-форматы CloudEvents / Standard Webhooks / problem+json и TS-типы из схем (P10), измеренный
performance envelope (P11), максимальная планка статического анализа и mutation (P12), docs и DX
(P13), RC-квалификация на артефактах и dry-run публикации (P14). Публикация
(Packagist/npm/split repos/теги) — только owner-gate `[OWNER-GATE:PUBLISH-1.0-RC]` (P14.5).

Нормативные источники остаются в PLAN2 и цитируются квалифицированно: целевая архитектура —
`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/research/02-target-architecture.md` (норма по `PLAN2.D16`–`PLAN2.D33`), внешние факты —
`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/research/01-external-research.md`, чек-лист готовности — `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/research/03-global-acceptance.md`,
верификация аудита — `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/findings/00-audit-verification.md`, бриф — `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/brief/`. Досье фаз
PLAN2 (`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/research/P0*-design.md`, §6 «Для последующих фаз») — вход дизайна фаз этого плана.
Решения, риски и отложенное PLAN2 (`PLAN2.D-P0x-*`, `PLAN2.F-P0x-*`) — там же.

## 2. Execution Rules

- **Неприкасаемого кода нет** (PLAN2 `brief/00-brief.md` №2). Любое имя/namespace/таблица/wire-поле меняется, если
  это приближает к целевой архитектуре. Критерий — качество продукта, не объём диффа.
- **Без алиасов и deprecated-мостов** (PLAN2.D16). Перенос = перемещение + правка
  всех ссылок + тесты + docs в одном item. Остаточная ссылка на старое имя — дефект.
- **Катящийся дизайн (PLAN2.D33, D05 вместо D01).** Фаза проектируется (`task:plan-design <ID> <Pn>`) на фактическом коде после
  исполнения и закрытия предыдущей; затем исполняется по своим строкам execution-sheet. Порядок фаз: P08 → (P09 ∥ P10) → P11 → P12 → P13 → P14 (`roadmap.md`).
- Решения PLAN3 — `decisions/D##-*.md` (append-only, собственная нумерация с D01). Решения
  PLAN2 (`PLAN2.D16`–`PLAN2.D33`) действуют и цитируются квалифицированно. Proposal в PLAN2
  `research/02-target-architecture.md` не является нормой, пока не подтверждён D#.
- Страховочная сетка `PLAN2.P01` и гейты `PLAN2.P04`–`PLAN2.P07` остаются зелёными после
  каждого item (`composer check` + per-package тесты + JS-проверки затронутых пакетов).
- Механические массовые переносы выполняются **инструментом** (Rector `RenameClassRector` /
  `RenameNamespaceRector` с картой, `git mv`, скрипт), карта переносов коммитится как
  артефакт фазы; ручные правки — только остаток, который инструмент не покрыл.
- Каждый item закрывается только по своим Validation-командам; «тест есть» ≠ доказательство
  поведения; негативный контроль (тест, который падает на внедрённом нарушении) обязателен для
  каждого нового гейта.
- Комментарии в коде объясняют «почему», не историю плана. Ссылки на работу вне каталога плана —
  только квалифицированные (`PLAN3.D05`, `PLAN2.D25`) и только когда без них решение непонятно.
- Документация меняется в том же item, что и код (docs claim gate в CI).
- Repository-grounded утверждения — `RAG:—`; внешние — `RAG:✅` с источником; непроверенное —
  `[UNVERIFIED]`. Версии инструментов перепроверяются исполнителем фазы на дату исполнения.
- **Внешний ресерч обязателен и сохраняется** (требование владельца): каждая фаза при дизайне и
  исполнении использует perplexity-web / context7 / web-поиск для решений, зависящих от внешних
  фактов, и **каждый ответ** сохраняет дословно в `artifacts/<Pn>-design-rag/<tool>-NN-<topic>.md`
  (запрос, дата, инструмент, ответ, источники) + строка в индексе `README.md` этого каталога;
  синтез — в `research/<Pn>-design-rag.md`. Captures верхнего слоя —
  `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/artifacts/research-rag/`. Ответ поисковика — провенанс, не доказательство.
- **Ресерч при дизайне фазы — обязательный шаг до записи item-контрактов** (владелец,
  2026-09-26, после пропуска в дизайне PLAN2.P00). Для полной уверенности, но только там, где нужно:
  1. Дизайнер выписывает решения фазы, зависящие от внешних фактов: версии и совместимость
     пакетов/инструментов, флаги и поведение CLI, наличие адаптеров/расширений/образов,
     спецификации и стандарты, поддержка PHP/Laravel/СУБД/Node, поведение внешних API.
  2. По каждому такому решению — **perplexity-web** (для документации библиотек дополнительно
     context7); утверждение, меняющее контракт, подтверждается первичным источником (реестр
     Packagist/npm/PECL, официальная документация, исходники нужной версии) — capture `http-NN`.
  3. Вывод и влияние на контракт — строкой в `research/<Pn>-design-rag.md`; item, опирающийся
     на вывод, ссылается на него в `Inputs`.
  Не нужно искать: факты репозитория (`RAG:—`, проверяются кодом/командами), внутренние решения
  плана и владельца, то, что уже покрыто captures `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/artifacts/research-rag/` и не устарело.
  «Исполнитель перепроверит» не заменяет ресерч при дизайне. No-search record допустим, только
  если список п.1 пуст, и тогда он перечисляет проверенные решения с их `RAG:—`-источниками.
- **Стандарт детализации фазы — план самодостаточен для младших моделей** (владелец,
  2026-09-26, после дизайна PLAN2.P00/PLAN2.P01). Цель: implementation/economy-item исполняет codex/cursor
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
- **Пропорциональность дизайна** (владелец, 2026-09-27, после дизайна PLAN2.P03; исполнители — codex/grok,
  приоритет — качество при разумном расходе мощностей). Экономится работа дизайнера, **не** содержимое
  для исполнителя: стандарт детализации для implementation/economy items не ослабляется.
  1. **Сухой прогон** (scratch-worktree + полный suite) обязателен только для массовых механических
     items (перенос/переименование/перегенерация по карте ≥ ~20 файлов, сквош/перевод по образцу).
     Для items с новым кодом (гейт, сервис, SPI, скрипт) вместо прогона — готовый код и тесты
     (с негативным контролем) в `artifacts/<Pn>-design/examples.md` и worked example «вход → выход».
  2. **Инструменты переиспользуются** (`plans/archive/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P02-design/scripts/*`, `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03-design/scripts/*`):
     новый скрипт пишется, только если существующий не покрывает задачу; доработка — с записью в досье.
  3. **Досье — в форме таблиц, команд и кода**; проза — только для обоснования решений.
  4. **Frontier-items** — варианты, критерии выбора и acceptance (без runbook); runbook/playbook — только
     для implementation/economy.
  5. Маршруты items (class/effort/review) при дизайне не понижаются ради экономии; понижение — только D#.
- Внешние действия (Packagist, npm, GitHub repos/orgs, теги, push) запрещены без явного
  owner-gate; P14.1–P14.4 готовят, публикация — только P14.5 `[OWNER-GATE:PUBLISH-1.0-RC]`.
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
  5. Порядок PLAN3 (`D05`): design P08 → строки P08 execution-sheet → `close` P08 → design P09/P10 → … → design P14 → строки → `close`;
     P14.5 — `waiting:` owner-gate `[OWNER-GATE:PUBLISH-1.0-RC]`; затем `archive: task:plan-close archive 2026.09.27-№1-CHATOM-RC1`.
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

Items ещё не детализированы: class/effort/review ниже — исходный маршрут исполнения каждого item
(риск-оценка верхнего слоя PLAN2, перенесена без изменений по `PLAN2.D33`); Batch уточняется при
`task:plan-design <ID> <Pn>`, окончательная группировка — execution-sheet в `roadmap.md` при
`finish`. Маршрут дизайна фаз, аудитов и конкретные модели провайдеров — `session-routing.md`.

| Batch | Items | Model class/effort | Exec | Review | Why |
|:--|:--|:--|:--|:--|:--|
| solo | P08.1 | frontier/high | manual | full | Отдельный маршрут модели (frontier/high, review full) несовместим с соседними items: Plugin SPI и компилятор графа. |
| solo | P08.2 | implementation/xhigh | manual | full | Отдельный маршрут модели (implementation/xhigh, review full) несовместим с соседними items: codecs/upgraders/unknown nodes — целостность данных. |
| solo | P08.3 | implementation/high | manual | full | Отдельный маршрут модели (implementation/high, review full) несовместим с соседними items: attachments + voice-message на SPI. |
| solo | P08.4 | implementation/xhigh | manual | full | Отдельный маршрут модели (implementation/xhigh, review full) несовместим с соседними items: forum (11k строк) вскроет пробелы SPI. |
| solo | P08.5 | implementation/high | manual | full | Отдельный маршрут модели (implementation/high, review full) несовместим с соседними items: перевод остальных companions. |
| B08-F | P08.6 | implementation/high | manual | light | recommended: frontend registry. |
| B08-F | P08.7 | implementation/high | manual | light | recommended: testkit по контрактам. |
| solo | P08.8 | frontier/high | manual | full | Отдельный маршрут модели (frontier/high, review full) несовместим с соседними items: внешнее доказательство SPI без правки core. |
| solo | P08.9 | frontier/high | manual | full | Отдельный маршрут модели (frontier/high, review full) несовместим с соседними items: Agent SPI (PLAN2.D31) — новая публичная точка расширения, анти-цикл и асинхронность. |
| solo | P09.1 | implementation/xhigh | run | full | required: SSRF security boundary + schema step (named hard risk); исполнитель sol, независимое ревью другой моделью сразу после item (D17). |
| B09-B | P09.2 | implementation/high | run | none | recommended: секреты и no-leak; после P09.1 (общие файлы webhooks). |
| B09-B | P09.3 | implementation/high | run | none | recommended: probe guard и upload authority. |
| B09-B | P09.4 | implementation/high | run | none | recommended: матрица; исполняется после P09.3 внутри группы. |
| solo | P09.5 | implementation/medium | run | none | Отдельный маршрут (implementation/medium): fuzz + CI-гейты + docs, после P09.1. |
| solo | P09.6 | frontier/high | run | none | Review P09: один независимый read-only verdict по P09.2–P09.5 + интеграция с P09.1 (D17); named hard risk — Phase Assurance security-external. |
| solo | P10.1 | implementation/high | run | none | Отдельный маршрут: CE envelope + ActorRef — основа P10.2–P10.5 (D19); self-check + affected tests, независимое ревью — P10.7. |
| B10-A | P10.2 | implementation/high | run | none | recommended: Standard Webhooks; после P10.1, независим от P10.3. |
| B10-A | P10.3 | implementation/high | run | none | recommended: problem+json + OpenAPI по пакетам + conformance маршрутов. |
| B10-B | P10.4 | implementation/medium | run | none | recommended: генерация TS + AsyncAPI; после P10.1/P10.3. |
| B10-B | P10.5 | implementation/high | run | none | recommended: клиенты на generated-типах; после P10.4. |
| B10-B | P10.6 | implementation/medium | run | none | recommended: policy/docs/reconciliation последним в группе. |
| solo | P10.7 | frontier/high | run | none | Review P10: один независимый read-only verdict по всей фазе (D19 §10); Phase Assurance public-contract. |
| B11-A | P11.1 | implementation/medium | manual | light | recommended: окружение/датасеты. |
| B11-A | P11.2 | implementation/high | manual | light | recommended: профили и метрики. |
| B11-A | P11.3 | implementation/high | manual | light | recommended: plan-регресс. |
| solo | P11.4 | frontier/high | manual | full | Отдельный маршрут модели (frontier/high, review full) несовместим с соседними items: диагностика hotspots по доказательствам. |
| solo | P11.5 | implementation/medium | plan-exec | light | Отдельный маршрут модели (implementation/medium, review light) несовместим с соседними items: CI-гейт + публикация. |
| solo | P12.1 | implementation/high | manual | light | Отдельный маршрут модели (implementation/high, review light) несовместим с соседними items: PHPStan max по пакетам, серийно. |
| solo | P12.2 | economy/high | manual | light | Отдельный маршрут модели (economy/high, review light) несовместим с соседними items: Rector/type coverage — механика. |
| solo | P12.3 | implementation/medium | plan-exec | light | Отдельный маршрут модели (implementation/medium, review light) несовместим с соседними items: Infection конфиги и пороги. |
| solo | P12.4 | economy/high | manual | light | Отдельный маршрут модели (economy/high, review light) несовместим с соседними items: гигиена комментариев/dead code. |
| solo | P12.5 | implementation/medium | plan-exec | light | Отдельный маршрут модели (implementation/medium, review light) несовместим с соседними items: JS lint + Roave prep. |
| B13-A | P13.1 | implementation/medium | manual | light | recommended: генераторы reference. |
| B13-A | P13.2 | implementation/medium | manual | light | recommended: tutorials/how-to. |
| B13-A | P13.3 | implementation/high | manual | light | recommended: plugin author guide. |
| solo | P13.4 | economy/high | manual | light | Отдельный маршрут модели (economy/high, review light) несовместим с соседними items: README/policies. |
| solo | P13.5 | implementation/medium | plan-exec | light | Отдельный маршрут модели (implementation/medium, review light) несовместим с соседними items: DX-сообщения, about. |
| B14-A | P14.1 | implementation/high | manual | light | recommended: freeze + manifest. |
| B14-A | P14.2 | implementation/high | manual | full | recommended: матрица комбинаций на артефактах. |
| B14-A | P14.3 | implementation/high | manual | full | recommended: BC baseline + release dry-run. |
| solo | P14.4 | frontier/high | manual | full | Отдельный маршрут модели (frontier/high, review full) несовместим с соседними items: readiness verdict. |
| solo | P14.5 | frontier/high | manual | full | Owner-gate `[OWNER-GATE:PUBLISH-1.0-RC]`: необратимая публикация, несовместимый Exec=manual. |

## 5. Decision Log

Каталог решений: `decisions/` (D01–D19; решения PLAN2 — `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/decisions/`); собрать: `python3 <task-package>/scripts/plan-views.py decisions --plan-dir <plan-dir>`.

## 7. Contracts

### Exported

| Contract | Version | Status | Consumers | Notified |
|:--|:--|:--|:--|:--|
| `resources/contracts/php-api.json` (Application API + Extension SPI) | 1.0.0-rc.1 (цель P14) | draft | внешние приложения/плагины | — |
| `resources/contracts/{openapi.json,events/}` (wire) | 1 (цель P10) | draft | HTTP/realtime/webhook клиенты | — |

### Consumed

| Contract | Donor plan | Pinned | Spotted | Reaction |
|:--|:--|:--|:--|:--|
| `resources/contracts/php-api.json` (foundation), `config-schema.json` пакетов, schema baseline v1 + golden DDL | `chatom:PLAN2` | закрытие `PLAN2.P07` (commit фиксируется при дизайне P08) | 2026-09-27 | Вход P08; отклонения фундамента — через решения PLAN2 (`D-P0x-X*`) до его закрытия, после — D# этого плана. |
