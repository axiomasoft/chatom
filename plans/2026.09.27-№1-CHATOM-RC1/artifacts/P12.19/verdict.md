# P12.19 — независимое scoped stabilization review

verdict: findings:1

**Итог:** 0 подтверждённых release-blocking находок; 1 optional PLAUSIBLE сценарий. Ревью завершено без новых прогонов и без изменений кодовой базы. Метод принят владельцем в D44.

**Ревьюер:** свежий native agent `/root/p1219_readonly`; маршрут `collaboration.spawn_agent → gpt-6-astra/xhigh`. Ревьюер отделён от исполнителя предыдущих исправлений. Task start зарегистрирован на `codex/gpt-6-astra/xhigh`, route ok; регистратор `codex/unspecified`.

**Кандидат:** HEAD `621ea8af467d8440bfadc5a072e0b836f4ba7689`; worktree product SHA-256 `9d18e8c30b45e93555d8ccf33ac32b80df66824466c3ea98b75981a50a5c4177`. Все 2805 файлов прежнего product-fingerprint совпадают. Перед и после этой работы также совпадают все 2899 non-plan files из `readonly-baseline.json`. Одобрение относится к текущей кандидатуре, включая незакоммиченные исправления, и только к прочитанному scope.

## Находка

| ID | Severity / confidence | Classification | Ось / файл:строка | Сценарий | Owning item |
| --- | --- | --- | --- | --- | --- |
| R01 | Minor / PLAUSIBLE, без воспроизведения | optional | lifecycle: `packages/core/js/core/hydration.ts:81`; `packages/core/js/core/realtime.ts:231`; `packages/core/js/core/store.ts:716`, `:786` | `message.updated` для отсутствующего в загруженной истории сообщения запускает GET без создания строки. Затем `removeChannel()` очищает канал. Ответ приходит при `before === undefined` и `current === undefined`; guard не срабатывает, и `applyHydratedMessage()` может вставить сообщение в очищенный канал. A04 regression начинает с существующей строки и этот вариант не покрывает. | P12.16; optional проверка при будущей разрешённой верификации |

R01 получен трассировкой исходников, без исполнения сценария. По правилу P12.19 он не объявляется CONFIRMED или доказанным блокером. В рамках этой работы не запрошены новые правки; дальнейшая верификация не выполнялась.

## Перепроверка прежних исправлений

- **A04:** воспроизведённый ранее вариант с существующей строкой закрыт: после удаления строки ответ завершается до записи (`hydration.ts:79–81`, regression `__tests__/hydration.test.ts:199`). Это ограниченное исправление; R01 сохраняет отличие отсутствующей строки.
- **A05:** замена `nodes`/`reaction_summary` во время GET вызывает повторное чтение, максимум три попытки и затем recovery (`hydration.ts:84–89`). Методы изменения реакций/узлов заменяют соответствующие ссылки; тесты описывают оба interleaving. Tombstone, проверка message revision и отмена при disconnect сохранены.

## Охват

Сверены D35 и SemVer policy, docs/plugins/extending и примеры acme-badge/echo-bot; декларации/providers восьми companions и основные публичные SPI/DTO; registry/фабрики Vue/React, exports и unknown-node fallback; public hooks/markers/manifest PHP testkit и JS harness; optional realtime content/partial и бюджет; GET с текущей read-policy/viewer projection и TS getter; подписанный HistoryCursor без unsigned fallback. Дополнительных подтверждённых несовпадений в прочитанных контрактах не найдено. Документированное lockstep-исключение testkit для Internal учтено.

## Доказательства и метод без прогонов

V1/V2 заменены ручными процедурами D44; первоначальные shell-команды сохранены в `original-validation.json`. Новые command exits не выдуманы.

| Проверка | Ручной итог | Переиспользованные доказательства |
| --- | --- | --- |
| V1 | pass | `../audit-2026-10-09/api.log` — 27 API/classification/ownership/package-docs tests; `docs-final.log` — contracts/AsyncAPI и schema generators; `checks.json`; unchanged product hash |
| V2 | pass | `core-clients.log` — 157/113/30/15 core/Vue/React/widget tests, включая 16 hydration tests; `typecheck.log` — ранее полученный exit0 всех owning clients; независимое чтение кода и A04/A05 |
| V3 | pass | Этот nonempty verdict содержит scope, SHA, native reviewer, findings/limits и явный no-run метод |

Дополнительно прочитаны прежние boundaries (9 tests), acme-badge (11) и результаты аудита. Эти результаты не выдаются за выполненные ревьюером прогоны.

Выполнялись только чтение файлов/поиск, git status/rev-parse/diff и чтение с SHA-256 сверкой. Успешные read/git/hash операции: exit0. Отдельные поиски предполагаемых путей имели exit1/2, после чего актуальные пути найдены; это не продуктовые проверки. Новых тестов, анализаторов, сборок, installers, mutation/coverage/benchmark запусков нет.

Одобрение ограничено этой кандидатурой и public-contract scope с сохранением R01 как optional follow-up. Release readiness, live DB/transport, mutation и performance здесь не доказывались; D42/D43 сохранены.
