# Основа продукта и API

Этот документ — ограничения для детализации фаз, а не готовые PHP signatures или обещание реализованной функциональности. `F-*` — обязательные инварианты целевого продукта. Конкретные механизмы выбираются в фазах с доказательствами. Предложения из аудита не получают статус решения только потому, что содержат пример класса.

## Продуктовый ориентир

Chatom — встраиваемый self-hosted движок общения для Laravel: от комментариев к сущности до мессенджера и форума. Хороший результат означает простую первую интеграцию, предсказуемые гарантии при сбоях, независимые companions и расширение без форка. Он не означает обязательный broker, event sourcing, SaaS control plane или максимальное число абстракций.

Сохраняется принятая идея компактного core и наращивания возможностей слоями: [философия](../../docs/architecture/philosophy.md), [граница ядра](../../docs/architecture/core-boundary.md). Отдельно проверяется, где эти документы описывают ещё не реализованную цель. PHP API, HTTP API, events, schema/config и поддерживаемые TS consumers рассматриваются вместе; UI redesign не входит в текущую программу.

### Обязательные эталонные сценарии

| ID | Сценарий | Что он доказывает |
|---|---|---|
| UX01 | Комментарии к внешней сущности, core-only, без Redis/очереди/WebSocket | Компактность, понятный bootstrap, отсутствие скрытых optional dependencies |
| UX02 | Чат с retry send, optimistic UI, двумя устройствами и reconnect | Idempotency, read-state, eventual convergence, ограничения realtime |
| UX03 | Два изолированных пространства с пересекающимися ID/именами extensions | Полный scope через storage, auth, jobs, cache, event routing и клиент |
| UX04 | Forum: тема, пост, голос, модерация, accepted answer, категории | Реальная пригодность extension points и целостность companion |
| UX05 | Consumer заменяет identity, model, policy, driver и добавляет extension | Маленький, документированный implementer API; отсутствие зависимости от внутренних классов |
| UX06 | Worker падает, transport недоступен, повтор и восстановление | Durable state, наблюдаемая деградация, отсутствие потери принятой команды |
| UX07 | Обновление установленного пакета и rolling deployment | Совместимость schema/config/events/SDK, безопасные migrations и recovery |

## F01 — Контекст и границы доверия

- `Panel` означает именованную конфигурацию storage/isolation, `ChannelType` — поведение. Panel не становится tenant, сайтом или UI-панелью по совпадению названия.
- Request selector, включая route segment/host/header, остаётся недоверенным входом до разрешения и проверки доступа. Перенос `panel` из body в URL сам по себе ничего не защищает.
- После разрешения операция получает явный immutable context: actor identity, panel, connection, capabilities и необходимые policy inputs. Он передаётся в nested operations и jobs явно.
- Mutable send state не хранится в общем container, static cache или глобальном current-panel. Request-scoped binding недостаточен для nested send.
- Scope одинаков для primary queries, relations, raw SQL, caches, locks, idempotency, broadcast names/auth, attachments, search и queue hydration. Указание panel в envelope не заменяет server-side scoping.
- Trust boundary: устанавливаемый PHP-код consumer/companion доверенный и технически может обойти API. Обязательные проверки защищают поддерживаемые extension paths от случайного обхода; это не sandbox произвольного PHP.

## F02 — Конфигурация компилируется, runtime не меняет правила

Fluent builder допустим при bootstrap. Runtime получает неизменяемое разрешённое определение; registry нельзя незаметно перезаписать после freeze. Определить lifecycle: registration → validation → freeze → use, late registration и намеренную замену definition.

Компиляция проверяет обязательные pipeline stages, connection/model/table соответствие, capabilities, известные core keys, уникальность registrations, ID/FK compatibility и настройки. SQL identifiers проверяются с учётом dialect и длины генерируемых index/constraint names; schema-qualified names имеют отдельный явный контракт.

Core keys можно типизировать enums. Namespaced third-party capability/extension/type IDs остаются расширяемыми через registry; закрытый enum всех будущих extensions запрещён. Deep immutability нельзя доказать одним `readonly`, если definition содержит mutable objects.

Чистая проверка config работает без живой БД при `config:cache`/`route:cache`. Проверка фактической schema/connectivity принадлежит отдельному режиму doctor/readiness. Fingerprint не включает секреты и не публикует их через диагностику.

## F03 — Один application contract для всех входов

HTTP, PHP facade, jobs и CLI вызывают одни application operations. FormRequest отвечает за wire validation, но не является единственным местом бизнес-инвариантов и авторизации. Trusted/system execution — явная возможность с отдельным policy contract, не отсутствие actor по умолчанию.

Команды имеют определённые inputs и immutable intent. Результат выражает реальный outcome (`created`, `replayed`, `unchanged`, `conflict` там, где это нужно). Не вводить несколько независимых booleans, допускающих невозможные сочетания. Не оборачивать каждый простой query в пять новых классов.

Repository не становится универсальным публичным CRUD для произвольных attributes. Сохранить модели там, где Eloquent — осознанный extension point; не обещать framework-agnostic PHP API при фактической зависимости от Laravel.

## F04 — Неразрывное ядро write pipeline

В расширяемой операции всегда остаются validation конечного persistable payload, authorization, ровно одна persistence boundary и установленная transactional policy. Core владеет вызовом этих стадий. Marker interface или имя класса не доказывают, что произвольный pipe реально валидирует или вызывает `$next`.

Extension slots явно различают transformation, validation, atomic local write и post-commit effect. После transformation повторно проверяются затронутые invariants. Изменение actor/channel после authorization недопустимо. Порядок deterministic при нескольких companions, ошибки композиции обнаруживаются до первого send.

Нет сетевого I/O, irreversible storage effects или enqueue как единственной durable записи внутри повторяемой транзакции. Transaction retries не должны повторять внешние действия. Mandatory stages распространяются и на companion actions, а не только на отправку сообщения.

## F05 — Транзакция совпадает с consistency boundary

Message, atomic children, idempotency result и необходимый durable event intent коммитятся на одном connection. Schema creation, models, repositories, lock queries, callbacks и jobs используют то же разрешённое соединение. Отдельная глобальная outbox DB не является участником локальной ACID-транзакции.

Dedicated tables — исходный безопасный режим для изолированных panels. Shared tables допускаются только с доказанным discriminator enforcement и scoped constraints/relations. Если режим не поддержан, compiler отклоняет опасную конфигурацию вместо молчаливой деградации. Несколько definitions, намеренно разделяющих один storage namespace, должны быть явно alias одной границы, а не называться изолированными.

Deadlocks/serialization failures имеют bounded retry policy, единый lock order и тесты. PostgreSQL unique violation обрабатывается через корректный savepoint/conflict path, без маскировки других integrity errors; follow-up reads не уходят на отстающую replica.

## F06 — Идемпотентность описывает intent и durable outcome

- Scope содержит security/storage boundary, actor identity namespace, operation, target и client key. Для message send решение о добавлении actor в существующий unique key требует отдельной migration; одно изменение lookup не меняет DB uniqueness.
- Fingerprint строится из версионированного нормализованного намерения: defaults, null/omitted, order-sensitive arrays, content, attachments, mentions, extensions, reply/parent и target. Нельзя хешировать один body или произвольно нормализовать Unicode/порядок массива с изменением смысла.
- Один ключ и другое намерение → стабильный conflict без новой mutation. Разные ключи и одинаковый текст могут быть двумя намеренными сообщениями.
- Replay проверяет актуальное право видеть результат. Ключ не даёт доступ к чужому сообщению после смены ACL. Ограничения текущей видимости могут изменить replay representation; это явно документируется.
- Успех сообщается после durable commit. In-flight, rolled-back и completed — разные состояния. Cache lock допустим как оптимизация, не как доказательство завершения.
- Replay не создаёт повторно children, transition events, delivery intents и domain counters. Transport retries по уже созданному intent разрешены.
- Зафиксировать результат повтора: stable operation receipt + актуальная разрешённая projection предпочтительны как базовый вариант; exact response snapshot нужен только там, где это часть контракта. Aggregate payload нельзя подменять viewer result.
- Retention, expiry, deleted/soft-deleted resource, purge, late retry и deployment со старой версией fingerprint имеют явную семантику. TTL не назначается заимствованием чужого числа без собственного retry horizon.

## F07 — Read-state, history и изменяемые проекции различаются

History имеет полный deterministic order, единые tie-breaker/type comparison и bounded page size. Курсор хранит достаточные значения для продолжения после удаления boundary row, связан со scope/filter/sort/version; ограничен размером и безопасно парсится. Подпись cursor полезна для целостности, но не заменяет ACL.

Read position обновляется атомарно и монотонно; повтор и старое устройство не двигают её назад и не создают ложный event. `read_at` — время подтверждения, не позиция истории. Неизвестный или чужой target не превращается в «прочитать всё». ReadBy, unread, silent/own/hidden/deleted messages используют одну семантику видимости.

History cursor, private read watermark, public receipt и recovery checkpoint — отдельные понятия. Timestamps, sequence allocation и UUIDv7 не доказывают порядок commit. P05 обязан выбрать поведение при late commit; если нужен строгий channel order, сериализация/sequence проектируются с измерением contention. Нельзя выдавать изменение tuple comparison за полное решение этой проблемы.

Activity/ranking feeds могут менять порядок между страницами. Для них явно выбрать live semantics с dedup/refresh либо snapshot/epoch, не обещать неподвижный список при mutable score. `latest_activity_at` и nullable `last_message_at` имеют разные значения.

## F08 — Delivery и recovery имеют измеримые гарантии

Для каждого event family определить: producer, durability, audience, ordering scope, retry owner, retention, consumer recovery. Core без delivery companion остаётся полезным; установка надёжной доставки не заставляет базового consumer поднимать broker.

| Уровень | Целевая гарантия |
|---|---|
| Local domain mutation | Один committed transition на intent в объявленном retention scope |
| Durable integration intent | Создаётся атомарно с mutation при включённой delivery capability |
| Durable transport | At-least-once attempts, bounded retry/DLQ, stable event ID; внешняя exactly-once delivery не обещается |
| Best-effort realtime | Может теряться; клиент обязан иметь рабочий путь reconciliation |
| Presence/typing | Ephemeral TTL, допустимая потеря; не требует durable outbox по умолчанию |

Claim не равен delivered. Fan-out/retry state recoverable, уникальность event × destination enforced, внешний I/O вне долгой row lock, stale worker не может перезаписать новый claim. Lease token защищает локальное состояние; он не отменяет уже отправленный HTTP request и не доказывает внешнюю exactly-once семантику.

Recovery покрывает create/edit/delete, moderation, membership, reactions, extension state и viewer state. «Загрузить новые сообщения после ID» недостаточно. Минимальный контракт — корректная scoped snapshot reconciliation; incremental change feed добавляется только при определённых retention/cost/ordering гарантиях. Snapshot и подписка должны закрывать race между initial load и live events. Клиентский snapshot — восстанавливаемая projection, а не второй authoritative источник; resync удаляет stale/revoked state, а поздний event не воскрешает удалённый объект.

## F09 — Wire contract проектируется как самостоятельный продукт

Одна система общих resource schemas связывает HTTP, events и SDK fixtures, но serializers разделяют общий payload и viewer projection. Нельзя просто положить весь `MessageResource` текущего пользователя в общий broadcast.

API specification покрывает routes, inputs, success/errors, limits, optional capability absence, auth, retry, nullability, deletes, pagination и примеры. Рекомендуемая основа — OpenAPI 3.1 + соответствующие JSON Schemas после проверки toolchain. Не генерировать два независимых «источника истины», расходящихся в PHP и TS.

Explicit stable error code не зависит от exception FQCN. Error mapping работает на package routes независимо от mount prefix/Accept; не меняет чужие Laravel routes. RFC 9457 — вариант нового wire contract, не причина обязательной второй схемы ошибок или немедленного BC break. Human message не используется SDK для branching.

IDs передаются строками, включая bigint и внешние actor IDs. Схема отличает ID от bounded numeric counters. Dates: согласованные UTC format/precision. Для PATCH явно описать omitted/null, разрешённые поля и поведение unknown input. Closed/open enums объявлены отдельно для commands и responses.

Event schema version, document schema version, extension schema version, entity revision и stream cursor имеют отдельные поля/смысл. Существующий envelope переиспользуется после сверки; CloudEvents — возможный adapter, не обязательная замена.

Concurrent edit/moderation требуют явного выбора: optimistic precondition либо документированный last-write-wins. Для HTTP If-Match failure применяется 412; domain conflict может использовать 409. Не объявлять 425 универсальным «операция выполняется»: его HTTP-смысл другой. Retryable responses и Retry-After задаются операционно.

Не менять все action routes ради «идеального REST». Проверяется идемпотентность, понятность и согласованность операции, а не отсутствие глагола в path.

## F10 — Headless identity и терминология

| Понятие | Канонический смысл |
|---|---|
| Actor | Внешняя identity в известном namespace; человек, bot или system subject |
| Membership | Связь actor ↔ channel с ролью и состоянием участия |
| Participant | Actor в контексте участия; не вторая конкурирующая identity-модель |
| Sender / author | Роль actor относительно сообщения/поста |
| Viewer | Actor, для которого строится разрешённая projection |
| Forum post | Публичное форумное представление core message |
| Forum topic | Capability/sidecar channel при сохранении текущего shared identity |

При нескольких внешних identity types числовой ID сам по себе недостаточен. P01 определяет namespace, lifecycle удалённого actor, отображение anonymized identity и trust для system/bot origin. User-controlled `origin`, role, permission или sender override не принимаются как доверенный факт.

`Panel` пока сохраняется: понятное определение важнее массового rename. `ChannelMembership` и `accepted_by_actor_id` — сильные кандидаты на семантическое исправление, но итоговый список и migration path решаются после P00/P01. Не вводить независимый topic ID или новую таблицу participants без отдельного обоснования.

## F11 — Расширяемость доказана companions

Core не зависит от конкретных forum/poll/voice classes. Companion обращается только к объявленным extension contracts, а не к удобным internal classes. Установка/удаление capability не оставляет безусловные relation queries, routes, config references или boot listeners на отсутствующий пакет.

Extension definition описывает schema/version, validation, supported actions, limits, persistence ownership, viewer projection и lifecycle. Unknown node сохраняется без потери данных там, где это безопасно, но не получает произвольное выполнение handler или небезопасный HTML renderer. Unknown action fail-closed.

Companion correctness включает votes/revotes/closed polls, topic/channel atomicity, accept/delete/restore, taxonomy cycles, slug scope, score precision, read/subscription state; voice — bounded media processing и storage lifecycle. Upload до DB commit требует staging/ownership/finalize/cleanup semantics, а не иллюзии rollback файлов через DB.

## F12 — Безопасность встроена в каждую границу

Сервер доказывает права на object + operation + panel и разрешённые свойства. Смена membership между lookup и write имеет определённую linearization policy. HTTP и прямой PHP action не расходятся. Отказ не раскрывает наличие чужого объекта или private metadata.

Targeted tests обязательны для SSRF (DNS/redirect/IP ranges), uploads (ownership/MIME/path/size/decompression), XSS/unsafe URLs, oversized documents/trees/mentions, extension source allowlist, HMAC exact bytes/timestamp/replay, shared rate-limit store, websocket subscription/revocation и log redaction. Trusted consumer endpoints в private network требуют явной конфигурации, не безусловного разрешения произвольного URL.

Private read state и publicly shared receipts различаются. Delete-for-self, delete-for-everyone, moderation hide, soft delete, physical purge, attachments/search/outbox retention имеют согласованный scope. Отозванный доступ должен прекращать последующую выдачу данных в live и async путях; уже доставленные внешнему получателю данные нельзя объявлять автоматически отозванными.

Acceptance-time authorization команды и delivery-time entitlement получателя различаются: последующая revocation не отменяет committed mutation, но может подавлять выдачу content. Для viewer delivery и доверенного integration endpoint устанавливаются отдельные правила. Suppression фиксируется как outcome; сохранённый payload или replay receipt не являются бессрочным разрешением читать данные.

## F13 — Проекции, производительность и эксплуатация

Для каждого counter/projection известны source of truth, writer, transaction, dedup strategy, freshness и rebuild. Repair не молча переписывает источник истины; dry-run, scope, resumability и поведение при concurrent writes задаются заранее.

Query/index matrix строится по реальным запросам. Query count для страницы не растёт линейно от числа messages/extensions; pagination не грузит все memberships. Performance budgets выводятся из воспроизводимого baseline и согласованных L0/L1/L2 профилей, не из придуманных миллисекунд.

Метрики отражают send outcome, replay/conflict, outbox age, delivery attempts/DLQ, projection lag/drift и recovery failures. Labels имеют bounded cardinality: даже panel нельзя использовать как label без оценки числа dynamic contexts. Body, tokens, secrets и приватная projection не логируются по умолчанию. Correlation связывает command → event → delivery без обязательного vendor exporter.

## F14 — Совместимость и качество можно проверить

Существующая SemVer policy — вход для сверки, не повод игнорировать безопасное исправление уязвимости. Public contract включает caller и implementer стороны, named parameters, behavior, config defaults, command names, table mappings, events и migrations.

До первого внешнего релиза возможен согласованный clean break без искусственного legacy layer; факт отсутствия потребителей должен быть установлен. Для существующих установок — versioned migration/deprecation contract. Aliases не добавляются автоматически и не скрывают необходимость migrate data/config/SDK.

Fresh и upgraded schema эквивалентны по нужным constraints/indexes/data semantics. Проверять rollback только там, где он обещан и не уничтожает данные; для необратимого изменения — backup/restore/forward recovery. Published migrations не перезаписываются как способ обновления consumer.

Набор доказательств: regression/concurrency/failure injection, negative auth tests, architecture boundaries, cross-language fixtures, standalone package installs, migrations, static analysis и реальные query plans. Coverage percentage и snapshot текста не заменяют behavioral proof. Полный Cartesian product конфигураций заменяется обязательными risk cases + обоснованным pairwise покрытием, не отказом от критичных combinations.

## Что не закладывается автоматически

Event sourcing/CQRS framework, обязательный UnitOfWork framework, GraphQL, глобальный event order, shared-table multitenancy, federation, E2EE, новый UI, универсальный workflow engine, все СУБД и все возможные SDK — отдельные продуктовые решения. Их отсутствие не мешает исправить найденные дефекты и довести заявленный API. Массовые DDD-каталоги, value objects для каждого scalar и package extraction без реального seam не считаются улучшением сами по себе.
