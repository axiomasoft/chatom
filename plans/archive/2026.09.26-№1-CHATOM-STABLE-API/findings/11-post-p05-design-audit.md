# 11 — Independent design audit после P05/D51

**Вердикт: RED.** Один существенный пробел интеграции P07.1 не позволяет
допустить весь законченный дизайн. D51 и metadata recovery не являются
причиной RED. Продукт и нормативные документы этим review не менялись.

- Owner invocation: `task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design`;
  явное разрешение владельца использовать Sol.
- Reviewer: независимый агент `/root/independent_design_audit`, configured
  `codex/gpt-6-sol/xhigh`. Автор finish — другой actor/context. Это идентичность
  и конфигурация данного review; provider-thread capture координатора не
  выдаётся за идентичность reviewer.
- Candidate fingerprint, независимо пересчитанный через
  `task.plan_readiness.design_snapshot`:
  `5adbc55721ae9105da97e3ebd626dfe91e3920eeecda04138ac8bbfe63c5efc9`.
- Область: восемь фаз, 47 items, зависимости и 32 admissions; углублённая
  проверка D51, текущих binding/cache/transaction seams, будущих P06/P07 и
  семи metadata-recovery observations. Это design review, не phase audit,
  исполнение successor или новый product test run.

## Единственная блокирующая находка

**DA11-01 — Major, owning P07.1: интеграция schema compilation не согласована
с фактически доставленным P05.**

Нормативный интеграционный пример
`artifacts/P07-design/examples.md:40` помещает сборку schema в
`ConfigurationCompiler::build()`. Строка 47 обращается к
`$this->container` и `$this->registration`; строка 49 требует promoted
`public CompiledSchema $schema` в `RuntimeDefinitions`. Затем строка 115
возвращает это же `RuntimeDefinitions->schema` из биндинга `CompiledSchema`.

В доставленном коде `packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php:33`
метод `build` статический, без этих collaborators; строка 68 передаёт
`schema: $sections->schema`. В
`packages/core/src/Configuration/Internal/Services/RuntimeDefinitions.php:20`
`$schema` определён как строки reference-схемы конфигурации, а строка 28
типизирует его `array`. Таким образом, буквальное добавление поля даёт
повтор свойства; замена его типа на `CompiledSchema` оставляет существующий
named argument с массивом и ломает построение definitions. Поля для двух
результатов и соответствующая передача в конструктор не определены.

Одновременно не определён рабочий маршрут получения компонентов для pure
stage-2 compilation. `DefinitionsLoader.php:51` вызывает текущий static
`ConfigurationCompiler::build($compiled, $context)`; интеграционный пример
не добавляет переданный список компонентов. `LegacyRegistration.php:33`
и остальные существующие entrypoints используют static методы с
`Application`. Пример P07, напротив, объявляет instance методы
(`examples.md:56`) и использует отсутствующий `LegacyRegistration::for()`
для forum (`examples.md:307`). Простого изменения синтаксиса `$this` здесь
недостаточно: нужны согласованные registration → materialization → pure
compiler inputs и cache/fingerprint inputs, без захвата lifecycle-сервисов
в process-owned definitions.

Проверена нормативная граница адаптации. `research/P07-design.md:175`
§3.9 даёт конкретные реакции для metadata СУБД, имён колонок/forum settings,
карты таблиц Space и outbox status; ни передачи компонентов, ни двух
schema outputs там нет. Frontier-выбор `:189`–`:207` разрешает форму SPI
по перечисленным критериям, но фиксирует stage 2 → `RuntimeDefinitions->schema`
(`:200`). `phases/P07/P07.1.md:48` связывает отклонения с этими критериями;
`:52` требует чистые данные и codec round-trip. P07.2 затем требует
ровно данный provider example (`research/P07-design.md:213`). Поэтому это
не только признанное изменение projected имени: текущие carriers не
содержат совместимой интеграции, которую downstream implementation item
может применить без нового решения.

**Одна owning continuation:** узкая авторская поправка дизайна **P07.1**,
с согласованными зависимыми примерами P07.2/P07.4. Она должна определить
раздельное хранение config reference rows и `CompiledSchema`, существующий
static `LegacyRegistration` seam, materialization компонентов на текущей
application boundary, передачу данных в pure compiler и вклад этих inputs
в codec/cache/fingerprint. Приёмка поправки — небольшая integration proof
на реальной форме P05: оба результата сохраняются, constructor/binding
типы согласованы, boot/optimize hydration сохраняет schema components и
pipelines, compile kernel не захватывает container. Полная реализация
future product suites для этой design-поправки не требуется.

Это manual owner-invoked author continuation: fully detailed unfinished P07
нельзя выдавать за автоматически допустимый generated design-phase запуск.
После поправки — новый finish и независимый audit его нового fingerprint.
Данный reviewer поправку или новый audit cycle не выполняет.

## Проверенный изменённый риск

| Область | Независимая оценка |
| --- | --- |
| D51, §3.6/§3.7/D-P05-19 | Согласовано. Provider `:173` биндит loader; `:200` сохраняет singleton definitions; `:209`/`:213` биндят space adapters; `:223` и `:310` дают scoped manager/root. Authorizer/ChannelPolicies transient. Public root освобождает цепочку realtime/driver при scope reset. |
| Definitions/cache | Loader читает текущие inputs и возвращает immutable definitions; scope reset не recompiles их. P06 runner binding (`artifacts/P06-design/examples.md:112`) transient: container stage resolver и transaction adapter не становятся process-owned. Граф pipelines — данные из singleton definitions. |
| Transaction seams | Delivered `ConnectionSpaceTransactions.php:37` переводит public SpaceId через definitions в named connection; `:75` возвращает transaction level к исходной границе при исключении. P06 сохраняет dual-port semantics и исправляет receipt-work callbacks в P06.2. D51 не требует их нового product решения. |
| Testkit ownership | `IsolatedSpaceDatabase.php:25`–`:35` хранит owner как application instance, без static properties и shared binding. `DefinitionsReset.php:20` забывает bindings; scoped reset забывает scoped instances. Поэтому owner остаётся до явного teardown и не переносится между приложениями. |
| Проверки lifecycle | Прочитаны architecture graph walk и negative fixture, HTTP/public realtime и daemon tests. `artifacts/P05.5-execution/validation.md` и `review-round-2.md` переиспользованы как историческое исполнение; их результаты не названы новым прогоном этого audit. Actual Octane smoke остаётся PLAN3.P14. |

## Metadata recovery: ограничение доказательства

Независимо пересчитаны `verify-terminal-metadata.py` и
`task_contract.evaluate` для семи отдельных metadata contracts: **7/7 exact
match** с `terminal-verification.json` и `metadata-recovery-gates.json`.
P01.1, P01.2, P04.2, P04.4, P05.2, P05.3, P05.4 сохраняют исходные
closed-green terminal/spec/artifact связи. Journal lines 179–185 —
`plan-design/no-op`, явно исключающие product replay и historical gate
attestation. Контракты принимают только текущую сверку metadata.

**Исторические product write-site gates этим не доказаны.** Сейчас
allow/allow относится к metadata recovery. Например, generated
`phases/P05/P05.2.state.md:16` показывает unqualified write-site строку;
её происхождение и ограничение нужно читать вместе с recovery observation,
а не трактовать как найденный pre-mutation/pre-final record исходного
product execution. Linter success не устраняет эту epistemic границу.

Это **раскрытое историческое процедурное ограничение**, а не самостоятельный
блокер будущего дизайна: сохранены прежние product validation evidence,
нет отрицательного historical gate result, новой product GREEN записью
recovery не создано. Audit delivery/handoff должен сохранить эту оговорку;
future execution по-прежнему требует свои реальные gates. Восстановление
несуществующего исторического доказательства не назначается новой работой.

## Полнота и reuse

Независимые read-only вызовы canonical runtime подтвердили 8 phase carriers,
47 routing items, 32 exact sheet rows без ошибок; все 12 future bundles
dry-render и schema validation проходят. Среди remaining items dependency-ready
только P06.1; 35 прежних items closed-green, active execution нет. B07-C
сохраняет точную пару P07.3+P07.4, implementation/xhigh/full и общую
Validation/review границу до first close. Исправленные Required Reads
существуют; P06.6 явно сравнивает прототип с доставленным P06.1 runner.

Переиспользован прежний GREEN `findings/10-post-p00-design-audit.md` для
неизменённого дизайна и старых DA proofs. Отдельно сверены byte-identical
sources с его commit `25a7ece7f3de1946380a28e217d7eb5950ddeec7`:
P06 dual-port adapter/runner, P07 inspector/comparator/repair command.
Пробел DA11-01 относится к их интеграции с теперь доставленным P05;
чистые schema/transaction probes не доказывали этот bootstrap seam.
Внешний premise не менялся; внешний поиск, DB suites, Composer/client
product проверки и broad harness replay в этом review не выполнялись.

Coordinator deterministic evidence:
`artifacts/post-p05-design-audit-2026-09-29/static-verification.json`.
Вердикт выше получен этим reviewer из нормативных carriers и live code,
не принятием авторского self-check или coordinator verdict.

**Результат:** current-fingerprint GREEN не выдаётся; P06.1 остаётся за
whole-plan design gate. Требуется только описанная owning P07.1 design
поправка. Product execution, phase closure, исходные evidence и нормативные
inputs сохранены; этот агент записал только данный standalone report.
