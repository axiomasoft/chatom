# Первичные источники и выводы для Chatom

Дата исследования: 2026-09-22. Perplexity использовался для поиска и критического сопоставления; его ответы не являются спецификациями. Решения для Chatom — выводы автора плана на основе источников и кода, а не утверждение, что внешние продукты предписывают конкретную архитектуру.

Обозначения: **D** — первичный документ получен напрямую, релевантные фрагменты прочитаны; **P** — источник найден через Perplexity, прямое чтение не подтверждено; **L** — подтверждение также есть в текущем локальном коде/manifests. Это targeted research, не полный аудит всех перечисленных спецификаций. Документы `current`/`latest` могут меняться; перед реализацией version-sensitive механизма проверить документацию минимально поддерживаемой версии. Сейчас страницы PostgreSQL `current` отдают документацию 18, тогда как CI проекта использует 16.

## Реестр

| ID | Источник | Статус | Что он обосновывает / применение |
|---|---|---|---|
| S01 | [PostgreSQL: Transactions](https://www.postgresql.org/docs/current/tutorial-transactions.html) | D | Восстановление aborted transaction через rollback/savepoint. N01, P04. |
| S02 | [PostgreSQL: Transaction Isolation](https://www.postgresql.org/docs/current/transaction-iso.html) | D | Snapshot visibility и нетранзакционный порядок sequence allocation. Основание различать display order и commit visibility, N10. |
| S03 | [Laravel 12 Eloquent Builder](https://raw.githubusercontent.com/laravel/framework/12.x/src/Illuminate/Database/Eloquent/Builder.php) | D | `createOrFirst` использует savepoint и write-PDO readback. Ориентир для conflict path, не готовый fingerprint/replay protocol. |
| S04 | [Laravel 12 container](https://raw.githubusercontent.com/laravel/docs/12.x/container.md) | D | Scoped lifecycle — request/job; `instance` возвращает общий зарегистрированный объект. Вывод для Chatom: nested invocation требует operation-local context. |
| S05 | [Laravel 12 Octane](https://raw.githubusercontent.com/laravel/docs/12.x/octane.md) | D | Повторное использование приложения, состояние singleton/static и lifecycle hazards. P03. |
| S06 | [AWS: Transactional outbox](https://docs.aws.amazon.com/prescriptive-guidance/latest/cloud-design-patterns/transactional-outbox.html) | D | Atomic domain/event intent и необходимость consumer idempotency при повторных доставках. P04/P06. |
| S07 | [AWS Builders Library: Safe retries](https://aws.amazon.com/builders-library/making-retries-safe-with-idempotent-APIs/) | P | Intent token, changed intent и atomic receipt. Прямой fetch завершился ошибкой; механизмы плана независимо обоснованы кодом и S01/S06/S08. |
| S08 | [Stripe: Idempotent requests](https://docs.stripe.com/api/idempotent_requests) | D | Parameter mismatch, сохранение результата, конечная retention policy. Политика Stripe — пример; её TTL/status replay не копируются автоматически. |
| S09 | [PostgreSQL: SELECT / locking clauses](https://www.postgresql.org/docs/current/sql-select.html) | D | SKIP LOCKED подходит для queue-like work, но не даёт общей consistency/order guarantee. Lease/recovery — отдельная конструкция Chatom. |
| S10 | [Laravel 12 queues](https://raw.githubusercontent.com/laravel/docs/12.x/queues.md) | D | Worker timeout/retry_after влияют на повторную обработку; после commit и durable dispatch — разные гарантии. P06/P10. |
| S11 | [Stripe: Webhooks](https://docs.stripe.com/webhooks) | D | Практика duplicate/unordered events, event IDs и signature/replay protection. Для Chatom нужен собственный описанный протокол. |
| S12 | [Laravel: Cursor pagination](https://laravel.com/docs/12.x/pagination) | D | Unique ordering combination и ограничение null ordering. P05/P07; не доказательство lossless incremental sync. |
| S13 | [RFC 9562: UUID](https://www.rfc-editor.org/rfc/rfc9562.txt) | D | UUIDv7 содержит время генерации, не DB commit position. Использовать как ID strategy, не watermark доставки. |
| S14 | [Matrix Client-Server API](https://spec.matrix.org/latest/client-server-api/) | D | Transaction identifiers и scoped retry; sync continuation/private receipts исследованы как сравнительные конструкции, не обязательный Matrix protocol. |
| S15 | [Zulip: Get events](https://zulip.com/api/get-events) | P | Queue expiry/reinitialization и event cursor — полезный recovery precedent; прямой fetch недоступен. Не используется как единственное основание release guarantee. |
| S16 | [Zulip: Register queue](https://zulip.com/api/register-queue) | P | Initial state + event queue contract и feature negotiation. Прямые fetch попытки неуспешны. |
| S17 | [RFC 9457: Problem Details](https://www.rfc-editor.org/rfc/rfc9457.txt) | D | Стандарт HTTP errors и extension fields. Это кандидат формата, не обязанность ломать текущий error envelope. |
| S18 | [RFC 9110: HTTP semantics](https://www.rfc-editor.org/rfc/rfc9110.txt) | D | If-Match/preconditions и 412. Сверять domain conflicts отдельно от HTTP validators. |
| S19 | [OpenAPI 3.1.1](https://spec.openapis.org/oas/v3.1.1.html) | D | Формальное описание HTTP и JSON Schema dialect. Версия взята как конкретная baseline reference, не названа последней. |
| S20 | [CloudEvents 1.0.2 specification](https://raw.githubusercontent.com/cloudevents/spec/v1.0.2/cloudevents/spec.md) | D | Разделение envelope specification metadata и event data. Опциональный adapter при реальной interoperability need. |
| S21 | [OWASP Authorization Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html) | D | Server-side object/action authorization, least privilege и отрицательные тесты. P03/P05/P07. |
| S22 | [OWASP SSRF Prevention](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html) | D | Egress/URL/IP/redirect safeguards. P06; private trusted integrations требуют явного policy. |
| S23 | [OWASP File Upload](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html) | D | Недоверие к MIME header, ограничение размера, безопасное имя/storage location. P08. |
| S24 | [OWASP XSS Prevention](https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html) | D | Контекстная обработка output; сохранение unknown nodes не означает безопасность HTML. P08/P11. |
| S25 | [PostgreSQL JSON types](https://www.postgresql.org/docs/current/datatype-json.html) | D/L | JSONB indexing зависит от operators/query shape. Локальная Laravel grammar отдельно подтверждает различие json/jsonb. N09. |
| S26 | [PostgreSQL constraints](https://www.postgresql.org/docs/current/ddl-constraints.html) | D | Composite FK и согласованность referenced columns. Возможный механизм shared scope, не требование вводить shared tenancy. |
| S27 | [PostgreSQL CREATE INDEX](https://www.postgresql.org/docs/current/sql-createindex.html) | D | Concurrent index build нельзя считать обычным transactional DDL; migration/recovery constraints. P09/P12. |
| S28 | [Composer CLI](https://getcomposer.org/doc/03-cli.md) | D | Lowest dependency resolution как инструмент support verification. Не заменяет standalone consumer install. |
| S29 | [Pest 4 composer.json](https://raw.githubusercontent.com/pestphp/pest/4.x/composer.json) | D/L | PHP `^8.3.0`, несовместимость с PHP 8.2 CI при Pest 4. N05/P02. |
| S30 | [OpenTelemetry security configuration](https://opentelemetry.io/docs/security/config-best-practices/) | D | Redaction/allowlists и защита ресурсов. Bounded chat labels/no-op instrumentation — проектное решение, не обязательный vendor stack. |
| S31 | [PostgreSQL EXPLAIN](https://www.postgresql.org/docs/current/using-explain.html) | D | Измерять реальные планы и понимать выполнение statement при ANALYZE. P10. |
| S32 | [Composer schema: repositories](https://getcomposer.org/doc/04-schema.md#repositories) | D | Root repository declarations не превращают monorepo dependency graph в proof независимости пакета. P09. |
| S33 | [OWASP Multi-Tenant Security](https://cheatsheetseries.owasp.org/cheatsheets/Multi_Tenant_Security_Cheat_Sheet.html) | P | Дополнительная карта surfaces; прямое чтение не выполнено. F01 опирается также на собственный scope analysis и S21. |
| S34 | [MDN: Number.MAX_SAFE_INTEGER](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Number/MAX_SAFE_INTEGER) | D | Ограничения JavaScript integer representation; IDs в JSON сохраняются строками. P07. |
| S35 | [Laravel 12: Package Development](https://laravel.com/docs/12.x/packages) | P | Lead для provider discovery, publishable config/migrations и clean-consumer assertions. Перед P11 implementation проверить применимость к support matrix. |
| S36 | [npm: package.json](https://docs.npmjs.com/cli/v11/configuring-npm/package-json/) | P | Lead для `files`, `exports` и tarball-bound consumer checks. P11. |
| S37 | [TypeScript: Modules Reference](https://www.typescriptlang.org/docs/handbook/modules/reference.html) | P | Lead для Node-aware resolution через package exports в clean consumer. P11. |
| S38 | [TypeScript: Publishing declaration files](https://www.typescriptlang.org/docs/handbook/declaration-files/publishing.html) | P | Lead для declaration/package validation; compile-time types не заменяют runtime import. P11. |
| S39 | [TypeDoc](https://typedoc.org/) | P | Lead для export-driven generated reference; выбранный toolchain остаётся под D22/P11.1 verification. |
| S40 | [npm: npm pack](https://docs.npmjs.com/cli/v11/commands/npm-pack/) | P | Lead для exact tarball identity/file-list checks и clean external install в P12; version-sensitive CLI поведение проверяется при исполнении. |
| S41 | [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html) | P | Lead для явного public API и классификации candidate delta; structural diff не заменяет behavioral evidence. |
| S42 | [GitHub: Dependency review](https://docs.github.com/en/code-security/concepts/supply-chain-security/dependency-review) | P | Lead для dependency/supply-chain disposition в candidate manifest; конкретный hosted control не становится обязательным для Chatom без применимости. |

## Что исследование изменило в плане

1. **Transaction correctness повышена выше naming.** N01 следует из реального create/catch/select path и поведения PostgreSQL (S01/S03), а не из общей рекомендации «использовать transactions». P04 требует реальный конфликт на независимых соединениях.
2. **Outbox рассматривается как lifecycle.** Одной таблицы недостаточно: N02 показывает loss между claim и fan-out. P06 проверяет каждую границу, distinguished intent/delivery identity и recovery. Основание S06/S09/S10 плюс локальный код.
3. **Idempotency расширена на interactive actions.** Наличие Cache::add не делает действие transactional. Fingerprint, in-flight/completed, failure retry, retention и viewer result закреплены в F06/D08/D09. Примеры Stripe/AWS помогли сформулировать вопросы, решение выведено для текущих операций Chatom.
4. **Read/history/recovery не объединены одним cursor.** S02/S12/S13 поддерживают разделение; Matrix/Zulip дают варианты UX, но их весь protocol в Chatom не переносится. Отдельный incremental log не обязателен для минимального профиля, корректная reconciliation обязательна.
5. **Стандарты используются избирательно.** Schema-first evidence полезно; обязательная смена errors на RFC 9457, events на CloudEvents или маршрутов на один REST-стиль не обоснована. D13 сохраняет decision point и compatibility cost.
6. **Security охватывает async visibility.** Package обязан определить не только право выполнить команду, но и право получить content позже. Committed command может остаться успешной при suppressed delivery после revocation. Media cleanup и replay retention согласуются с deletion lifecycle.
7. **Независимость пакетов проверяется установкой.** Состояние root monorepo и зелёный test suite не являются proof опубликованного dependency artifact. PHP 8.2/Pest 4 contradiction — конкретный ранний gate, а не повод молча отказаться от PHP 8.2.

## Идеи, которые сознательно не превращены в требования

- Полный Matrix/Zulip protocol, federation или отдельный event store: у Chatom иной deployment/consumer contract.
- Exactly-once HTTP delivery, global total order или бессрочный replay: нет механизма, доказывающего такое обещание.
- Общий enum `ReplayMode` и универсальная таблица receipt для любой операции: сначала конкретные operation families и минимальная нужная модель.
- Сохранение всех 500 responses и TTL Stripe по умолчанию: политика другого API не определяет semantics Chatom.
- `UNIQUE(aggregate, version)` для всех событий: одна mutation может законно порождать несколько событий; event identity и revision должны быть разведены.
- Mandatory CloudEvents/Problem Details, дополнительная схема ошибок через content negotiation «на всякий случай».
- JSONB и GIN на каждой metadata-колонке; новые MySQL guarantees только из переносимого DDL.
- Cache locks/unique jobs как замена DB invariants; SKIP LOCKED как доказательство delivery ordering.
- Рекомендация трактовать изменившийся response после deletion как автоматическое нарушение idempotency: F06 различает повторную mutation и текущую разрешённую representation.
- Любые произвольные latency/coverage/retention числа без принятого product contract или собственного baseline.

## Пределы доказательств

У некоторых Perplexity ответов отсутствовали таблицы или обрывалась часть текста; из них не выводилась полнота покрытия. Direct fetch AWS Builders Library и Zulip не удался — это отражено статусом P. Выводы о реальном коде основаны на source inspection; product tests ещё предстоят. Полные тексты внешних страниц не копировались: сохранены адреса, метаданные проверок и собственные выводы.
