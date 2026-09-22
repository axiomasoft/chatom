# Журнал поиска и исследовательских решений

Сессия: 2026-09-22. Выполнены **15 запросов Perplexity**: один завершился tool timeout,
четырнадцать вернули ответы разной полноты. Дополнительно выполнены **48 прямых HTTP-обращений к
34 уникальным URL**: 45 успешных HTTP-ответов, 3 ошибки получения. Повторные обращения использованы
для проверки конкретных разделов. Точные URL/статусы находятся в
[retrieval-log.json](retrieval-log.json). Полные формулировки Perplexity-запросов сохранены в
[queries.json](queries.json).

Обычный `web.run` был вызван дважды (сначала пакет из четырёх поисковых формулировок, затем одиночный запрос RFC 9457). Результатов получить не удалось: ошибка соединения, подтверждённая повторным вызовом — `Fatal error: connection failed: error sending request`. Поэтому поисковая часть продолжена через Perplexity, проверка найденного — прямым чтением official URLs и исходного кода. Недоступность одного канала не оформлялась как успешный поиск.

## Запросы Perplexity

В таблице указан смысл запроса; буквальный текст находится в queries.json. Ответы — материал для проверки, не нормативные требования.

| ID | Тема запроса | Результат и применение | Проверка / ограничение |
|---|---|---|---|
| R01 | Laravel chat: isolation, outbox, nested context, idempotency, composite scope | Ответ не получен: `page.waitForFunction: Timeout 10000ms exceeded.` | Не используется как evidence; темы покрыты R02–R07. |
| R02 | PostgreSQL unique violation, aborted transaction, Laravel createOrFirst/savepoint | Уточнён риск N01; P04 должен проверять реальную гонку и write readback. | S01/S03 прочитаны напрямую. Framework primitive не заменяет fingerprint/actor scope. |
| R03 | Matrix/Zulip/Stream/Mattermost: retry, read state, reconnect, audience | Добавлены F07/F08/F09, UX02, distinction private receipt/public state. | Matrix проверен напрямую; Zulip fetch failed. Часть ответа ушла в provider-adapter architecture — это отклонено как другой продукт. |
| R04 | Outbox relay crash windows, SKIP LOCKED, leases, retries, signatures | P06 развёрнута в полный delivery lifecycle; no exactly-once promise; failure matrix. | S06/S09/S10/S11 и реальный OutboxRelay. Универсальная unique(aggregate,version) не принята. |
| R05 | Interactive action idempotency: cache claim, fingerprint, failure, retention, replay | N03 поднята в раннюю correctness phase; явные in-flight/completed и viewer result. | S08 + локальный код; AWS primary fetch failed. Чужие TTL/response policies не копируются. |
| R06 | Tuple vs commit order, read watermark, deleted boundary, mutable ranking, bigint | N10/F07; история, чтение и recovery разделены; string IDs; live-feed semantics. | S02/S12/S13/S14/S34. Предложение подписывать cursor не считается заменой ACL. |
| R07 | OWASP: tenant surfaces, TOCTOU, SSRF, uploads, XSS, HMAC | Security включена в P03/P05/P06/P08, а не оставлена финальному checklist. | Ответ частичный, некоторые заявленные таблицы не отобразились. Опора на S21–S24 и собственную threat-to-test декомпозицию. |
| R08 | OpenAPI/JSON Schema, RFC 9457/9110, CloudEvents, version/revision/cursor, enum evolution | F09 и D13–D15; wire contract связывает PHP/HTTP/events/TS. | S17–S20 проверены. Рекомендация немедленно добавить второй error format отклонена без consumer need. |
| R09 | JSON/JSONB, composite FK, migrations, PHP/Laravel/Pest, standalone packages | P02/P08/P09; N05/N09; fresh/upgrade и dependency artifact proofs. | S25–S29/S32. Ответ частичный; конкретный API `online()` не принят без проверки minimum Laravel support. |
| R10 | Реальные DB sessions/barriers, crash injection, model/property/mutation tests | P02 evidence rules: real race, negative controls, trace seed и independent connections. | S01/S02/S09 + существующие tests. Ни uniform mutation threshold, ни production test hooks не навязываются. |
| R11 | OpenTelemetry, query plans, queue timing, repair/recovery, measured gates | F13/P10: bounded labels, no secrets/content, operational repair, own baseline. | Ответ обрезан и содержит один source URL; S10/S30/S31 проверены отдельно. Нет утверждения, что ответ покрыл всю operational область. |
| R12 | Критика самой основы: permissions after acceptance, late commit, deleted replay, media, evolution | Уточнены D12/F08/F12: revocation не откатывает mutation; stale snapshot не resurrects data; media cleanup lifecycle. | Разделены useful concerns и неверное смешение changing response с repeated effect. Это внешний challenge, не независимый code audit. |
| R13 | Минимальный набор вопросов для P01: identity/domain/outcomes/cursors/delivery/surfaces | Подтвердил полезность отдельного evidence gate и шести конечных артефактов P01; использован для проверки полноты item contracts, не для выбора архитектуры. | Ответ дал только три ссылки и частично смешал universal invariants с product choices. Новых verified claims не принято; Stripe уже S08, Laravel version-sensitive, GraphQL cursor pattern не требуется Chatom. |
| R14 | Минимальная проверка docs и reference consumers на Composer/npm artifacts | P11 ограничена marked snippets, одним clean Laravel consumer harness, clean npm tarball imports и reference из public exports; current/target разделены. | Получены official-source leads S35–S39; прямое чтение отложено до P11.1. Не принят broad docs/UI tooling и не добавлен отдельный review gate. |
| R15 | Минимальный pre-publication release-candidate evidence contract | P12 ограничена одним immutable candidate manifest, двумя параллельными qualification-потоками и итоговым deterministic verdict; проверяются exact archives/tarballs, public/migration/security/recovery/load evidence. | Получены official-source leads S40–S42 и повторно S28; ответ частичен. Не принят exhaustive matrix или каскад из трёх ревью: один light review на item дополняется уже запланированным independent whole-plan design audit и явным owner disposition material risk. |

## Тематический синтез

### Корректность

Исследование усилило audit-first порядок: context → transaction → outcome → state transitions → delivery. Outbox и cache-idempotency требуют не отдельных флажков, а понятных состояний и восстановления после прерывания. Критерии сформулированы по наблюдаемым эффектам, не наличию конкретных паттернов в коде.

### API и продукт

Сравнение существующих chat APIs полезно для вопросов, которые легко забыть: private receipts, snapshot recovery, expired cursors, event ordering. Chatom сохраняет маленький headless core. Не копируются federation, provider normalization, queue registration API и архитектура облачного chat vendor.

### Данные и эволюция

Нужно проверить собственные schema/ID/config promises, особенно связь UUIDv7 с ordering и JSON с JSONB. Поддержка версии PHP или DB — это установленный и проверенный dependency/runtime profile, не поле в README. Package splitting требует consumer install, а migrations — реальных данных и recovery path.

### Безопасность

Scope должен проходить через запрос, relation, cache, job, webhook, broadcast и клиент. Команда может быть допустима в момент принятия и недоступна определённому viewer позже. Для каждого семейства данных нужен policy его выдачи и удаления; ни immutable context, ни outbox сами по себе эту политику не определяют.

## Оставшиеся целевые исследования при детализации

Это не обязательный новый общий поиск перед каждой фазой. Исследовать только развилку, которая влияет на выбранный механизм:

- P00/P02: фактические external consumers/releases, lowest/highest dependency graph и реальный snapshot tooling.
- P03: точные связи custom model/relations/jobs/connection, существующий storage isolation contract и minimum Laravel lifecycle APIs.
- P04: PostgreSQL и SQLite conflict behavior, soft-deleted idempotency identity, retention/fingerprint migration.
- P05: required late-commit/read semantics и стоимость per-channel serialization на baseline workload.
- P06: текущая queue/scheduler конфигурация, delivery scope и permission-revocation behavior; signing protocol details перед wire freeze.
- P07: фактическая поддержка OpenAPI/JSON Schema выбранным TS tooling, status/enum compatibility текущего consumer.
- P08/P09: реальные companion constraints/identity и published migrations, feature combinations с omitted tables.
- P10: измерения, EXPLAIN и recovery exercise; численные цели не выводить из результатов поиска.
- P11: напрямую проверить только применимые версии S35–S39 при реализации packed-consumer gate; новый широкий поиск не нужен.
- P12: проверить применимость S28/S40–S42 при сборке candidate manifest; новый широкий поиск и отдельный review-stage не нужны без конкретного риска.

## Что сохранено

В artifacts сохранены запросы, статусы обращения к источникам, первичные URL, собственные выводы, ограничения, принятые/отклонённые идеи и их связь с фазами. Полные страницы и длинные AI-ответы не дублируются: они не являются canonical specification продукта. Ни один пункт с неподтверждённым источником не должен автоматически получить статус Verified при дальнейшей детализации.
