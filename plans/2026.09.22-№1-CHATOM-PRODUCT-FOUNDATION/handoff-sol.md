# Передача Sol: как детализировать без потери качества

> Historical owner input preserved for provenance. Its P00→P12 design sequence is fulfilled;
> current lifecycle authority is `handoff.md` plus `findings/design-audit.md`.

## Задача и граница полномочий

Владелец заказал верхний слой плана по аудиту и глубокую основу для последующей детализации. Сейчас подготовлена эта основа. Фазы не разбиты на implementation items; код не изменён. Продолжение — **детализация P00**, затем P01/P02 по полученным фактам. Не начинать исполнение всей программы только потому, что здесь есть критерии приёмки.

**Последующее указание владельца, 2026-09-22:** сначала детализация всех P00–P12, затем общий design-аудит всего плана и устранение блокирующих замечаний, затем выполнение. До успешного общего аудита implementation запрещена, даже если отдельная фаза уже готова. После очередной детализации следующий шаг — следующая недетализированная фаза; после последней — общий аудит, не `plan-exec` первой готовой задачи.

Первый вызов `task:plan-design` должен адаптировать эту верхнеуровневую основу к актуальному формату Task и детализировать P00. Сохранить каталог, F/UX/CH/N, содержание несущих решений и P00–P12; назначить служебные идентификаторы штатным механизмом workflow. Не выполнять будущие implementation items ради заполнения отчётности и не выдавать ещё не произведённые артефакты предыдущих фаз за существующие: зависимости остаются явными.

Выбор пользователем Sol для следующей работы не является просьбой запускать subagent сейчас. Этот комплект не запускает Task lifecycle, публикацию, новые сессии или автоматическую реализацию. Если последующая команда явно выбирает Task workflow, преобразовать конкретную фазу в его актуальный контракт без переизобретения содержания основы.

## Required reads

1. [plan.md](plan.md) полностью — продукт, scope, dependencies и phase outcomes.
2. [foundation.md](foundation.md) полностью — F01–F14 и UX01–UX07.
3. [decisions.md](decisions.md) — рекомендации и допустимые развилки.
4. [coverage.md](coverage.md) — обязательства аудита и владельцы evidence.
5. [evidence/code-findings.md](evidence/code-findings.md) — подтверждённые paths, гипотезы и поправки к аудиту.
6. [research/sources.md](research/sources.md), затем нужные тематические записи [query-log.md](research/query-log.md); не перечитывать все источники без задачи.
7. Текущий [аудит](../../audits/2026-09-22-audit.md), релевантные source files, tests и существующие docs. Для P00 также [архивный бриф](../archive/2026.07.26-CHATOM-API-FREEZE/brief/01-refinements.md), [core boundary](../../docs/architecture/core-boundary.md), [SemVer](../../docs/reference/semver-policy.md) и [CI](../../.github/workflows/ci.yml).

Исследование привязано к `00302acc3f5f19472789d2eaec13101b48d28e87`, 2026-09-22. Перед детализацией установить новый HEAD и проверить relevant drift. Изменившийся факт не требует полного повторного исследования всей программы.

## Порядок детализации одной фазы

1. Сформулировать наблюдаемый итог фазы из plan.md; сохранить её исключения.
2. Для обязательных CH/N/F/UX строк собрать актуальные evidence: declaration → actual call path → test → consumer. Не принимать название теста за доказательство сценария.
3. Отделить подтверждённый дефект, гипотезу, принятое решение и улучшение. Для гипотезы сначала задать маленький reproducer; не проектировать исправление предполагаемой архитектуры.
4. Закрыть load-bearing choices из decisions.md до привязки задач к файлам. У решения записать rationale/alternative/tradeoff/migration/evidence.
5. Разложить фазу на небольшие semantic outcomes. В одном item не смешивать behavior correction и namespace/naming move, если они не неразрывны.
6. Для каждого outcome задать evidence, которое стало бы красным на ошибочной реализации. Race требует независимых DB sessions; crash требует потерю процесса/connection на конкретной границе, а не только mock exception; authorization требует negative path.
7. Выделить изменения публичных контрактов и необходимые migrations/consumer fixes в ту же фазу. Проверить incoming/outgoing dependencies и не создать цикл.
8. Обновить traceability и составить phase design review: полнота, непротиворечивость, реалистичность acceptance, минимальность abstractions, compatibility.

## Шаблон будущего phase artifact

```text
Фаза и цель
Статус design / implementation (раздельно)
Baseline commit, условия среды, assumptions
Required reads и входные решения
Scope / exclusions
Named seams и data/transaction ownership
Решения: что выбрано, почему, что не обещается
Items: outcome → CH/N/F/UX → dependency → artifacts → evidence
Support/feature/identity/storage combinations для проверки
Failure, security, migration и consumer checks
Public API / config / schema / event compatibility impact
Exit criteria и downstream handoff
Open risks: severity, owner, next evidence, блокирующая сила
```

Для рискованной фазы явно описать assurance: impact, auth/data/transaction/transport seams, live/irreversible effects, intent отдельного review и почему выбранного объёма проверки достаточно. Не подменять это большим списком формальных файлов.

## Несокращаемые доказательства

| Область | Проверка, которую нельзя заменить слабой |
|---|---|
| Send | Nested context, same-key concurrent race, changed-payload conflict, rollback children, потерянный response |
| PostgreSQL | Реальный unique conflict в открытой транзакции, savepoint recovery, write connection, outer rollback |
| Extension action | Failed claim + retry, in-flight duplicate, другой message/action с тем же key, правильная viewer projection |
| Read/membership | Старое устройство, unknown/foreign/deleted target, add/remove/rejoin race, readBy parity |
| Delivery | Crash до fan-out, partial fan-out, enqueue ambiguity, stale lease, receiver success + lost acknowledgment |
| Isolation | Совпадающие IDs в разных panels, custom models/relations, jobs/cache/broadcast authorization |
| API/client | Реальные HTTP/event fixtures, bigint strings, thin event после полного HTTP, duplicate/out-of-order/delete/reconnect |
| Packaging | Core-only nonempty history без attachments; каждый companion установлен как независимый consumer dependency |
| Evolution | Fresh vs upgraded data/schema, supported old/new workers/clients, irreversible recovery |

## Типичные ошибки, которых эта основа не допускает

- Закрыть audit ID проверкой присутствия слова в Markdown.
- Объявить static finding воспроизведённым runtime defect.
- Заменить `instance()` на `scoped()` и считать nested send исправленным.
- Использовать `created`/`replayed` result, но оставить новые effects на replay.
- Поймать PostgreSQL unique error и продолжить SELECT в aborted transaction.
- Назвать cache `add()` транзакционной идемпотентностью.
- Поставить outbox `dispatched` до recoverable fan-out.
- Считать UUIDv7/tuple cursor порядком commits или lossless sync token.
- Сделать readonly объект с изменяемыми вложенными registries и назвать его frozen.
- Считать panel в URL или event envelope доказательством изоляции.
- Сериализовать viewer state в общий broadcast либо восстановить revoked state из старого snapshot.
- Добавить closed Feature enum, который блокирует third-party capability.
- Перенести пакет и считать его независимым без standalone Composer install.
- Ввести обязательные новые infrastructure dependencies для простого comments сценария.
- Считать документацию существующей реализации доказательством фактического snapshot/CI enforcement.
- Переписать существующий runtime floor из-за версии test runner без отдельного решения.

## Definition of ready для детализированной фазы

Её можно выполнить, не принимая по ходу несущих продуктовых решений и не угадывая гарантии соседних фаз. Есть конкретные evidence carriers, boundary ownership, dependencies и безопасные тестовые условия. Неразрешённая гипотеза оформлена диагностическим первым item, а не спрятана в обязательном rewrite.

## Definition of done для design

Все входные CH/N/F/UX obligations этой фазы имеют items либо мотивированное сохранение у другого named owner. Assertions не противоречат foundation и support matrix. Compatibility/data lifecycle не забыты. Артефакты связаны и читаются без истории чата. Implementation остаётся не выполненной до фактических изменений и проверок.

## Чего эта сессия не доказала

Не запускались product test suites, concurrency tests, migrations, benchmarks или release pipeline. Нет доказательства отсутствия внешних consumers. Нет заявления, что все security risks воспроизводимы или что все audit recommendations верны. Есть сильная проверенная основа для получения этих доказательств без дрейфа целей.
