# Reference research: Laravel package best practices + high-load messenger DB

- Дата обращения ко всем источникам: **2026-07-26** (если не указано иное).
- Метод: Perplexity (web) + context7 (`/websites/laravel_12_x` — прямые цитаты доков Laravel 12.x). Факты, взятые из пересказа поисковика без прямой проверки первоисточника, помечены `[UNVERIFIED]`.
- Контекст: пакет chatom, PHP ^8.2, Laravel ^11|^12, MIT open-core, монорепо `packages/*`, PostgreSQL-first.

---

## A. Лучшие практики Laravel-пакетов (2025–2026)

### A1. Публичный API и SemVer

- Laravel: фреймворк и first-party пакеты следуют SemVer; minor/patch не содержат breaking changes, major — могут. Bug-фиксы 18 мес., security-фиксы 2 года на релиз. Источник: https://laravel.com/docs/12.x/releases (2026-07-26).
- Laravel явно исключает **имена параметров (named arguments)** из BC-гарантий — параметры могут переименовываться в minor. Источник: https://laravel.com/docs/12.x/releases#named-arguments (2026-07-26) [UNVERIFIED: точный анкор].
- Практический консенсус «что публично»: контракты/интерфейсы — стабильный API; документированные методы конкретных классов — публичны в рамках SemVer; недокументированное и помеченное `@internal` — вне контракта, зависеть нельзя. `@internal` (PHPDoc) — стандартный маркер «не для потребления», его понимает PHPStan (репортит вызовы `@internal` из чужого namespace).
- Filament имеет отдельную операционную политику поддержки версий: фичи — только последний major, bug-фиксы предыдущего major — год после нового major, security — ≥2 года. Источник: https://filamentphp.com/docs/4.x/introduction/version-support-policy (2026-07-26) [UNVERIFIED: поисковик дал путь `5.x`, версия пути может отличаться].
- У Spatie нет единой BC-политики на все пакеты; контракт де-факто = документированная поверхность каждого пакета (docs per package: https://spatie.be/docs/laravel-permission/v6/introduction). Их гайдлайны стиля: https://spatie.be/guidelines/laravel (2026-07-26).
- Вывод для chatom: публичный контракт = namespace `Contracts\*` + фасады + config-схема + события + опубликованные миграции/stubs; всё остальное — `@internal` в докблоке класса + arch-тест (см. A6).

### A2. ServiceProvider-канон

- `register()` — только биндинги контейнера, без side-effects; в доках прямо запрещено регистрировать там слушателей/маршруты. `boot()` вызывается после регистрации всех провайдеров — там routes/views/translations/publishes/macros/команды. Источник: https://laravel.com/docs/12.x/providers (2026-07-26).
- Deferred: `implements DeferrableProvider` + `provides(): array`; работает только для провайдеров «binding-only» — наличие содержательного `boot()` делает деферацию бессмысленной. Источник: https://laravel.com/docs/12.x/providers#deferred-providers (2026-07-26).
- `mergeConfigFrom`: **мёрджит только первый уровень массива** — «If your users partially define a multi-dimensional configuration array, the missing options will not be merged» (прямая цитата доков). Источник: https://laravel.com/docs/12.x/packages#default-package-configuration (проверено через context7, 2026-07-26).
- Config-cache safety: «You should not define closures in your configuration files. They cannot be serialized correctly when users execute the `config:cache` Artisan command» (прямая цитата). То же относится к объектам: кэш конфига сериализуется через `var_export`. Источник: https://laravel.com/docs/12.x/packages#configuration (context7, 2026-07-26). `env()` можно звать только внутри config-файлов: https://laravel.com/docs/12.x/configuration (2026-07-26).
- Следствие для chatom: в config — только скаляры/массивы/class-strings (FQCN как строка — ок, closure/instance — нет); плоские ключи верхнего уровня для всего, что консьюмер будет переопределять частично.

### A3. Расширяемость: Manager/driver, extend, bind vs singleton

- `Illuminate\Support\Manager` — канонический registry драйверов: `driver()`, `createXxxDriver()`, `extend($name, Closure)`, `getDefaultDriver()`; так устроены Cache/Session/Auth/Queue. API: https://api.laravel.com/docs/12.x/Illuminate/Support/Manager.html; исходник: https://github.com/laravel/framework/blob/12.x/src/Illuminate/Support/Manager.php (2026-07-26).
- Пример `extend()` для консьюмера: `Cache::extend('mongo', fn () => ...)` — https://laravel.com/docs/12.x/cache#writing-the-driver-close (2026-07-26) [UNVERIFIED: точный анкор].
- Биндинг контрактов: `bind` — новый инстанс на каждый resolve (дефолт для stateless), `singleton` — один на приложение (дорогие/разделяемые сервисы; осторожно со state под Octane), `scoped` — один на request/job lifecycle (правильный выбор для request-bound state под Octane/queue-workers). Источник: https://laravel.com/docs/12.x/container (2026-07-26).
- `Macroable` — расширение поверхности API (методы на чужих классах), не подмена реализации; для swappable-бэкендов использовать биндинги/Manager, не макросы. Обзор паттерна: https://dev.to/bhaidar/mastering-the-manager-pattern-in-laravel-build-pluggable-scalable-architectures-47kp (2026-07-26).
- Вывод для chatom: сменные подсистемы (поиск, storage, delivery) — Manager+`extend()`; сервисы ядра — контракт→`singleton`/`scoped`; модельные фабрики/резолверы — через config class-strings.

### A4. Миграции пакета

- Anonymous-class миграции (`return new class extends Migration {...}`) — современный базис, исключает коллизии имён классов между пакетами. Источник: https://laravel.com/docs/12.x/migrations, обзор: https://laravel-news.com/laravel-anonymous-migrations (2026-07-26).
- `loadMigrationsFrom()` — когда пакет остаётся source of truth схемы (миграции бегут из vendor, обновляются с пакетом); `publishesMigrations()` (Laravel 11+; переписывает timestamp на текущий) — когда консьюмер должен видеть/править/форкать миграции. Источник: https://laravel.com/docs/12.x/packages#migrations (2026-07-26). Разбор trade-off: https://darkghosthunter.medium.com/laravel-packages-load-or-publish-migrations-119db770c870 (2026-07-26).
- Кастомные колонки консьюмера — через **follow-up-миграции в приложении** (отдельная миграция `table()->...` поверх опубликованной схемы), а не через правку опубликованной миграции пакета: так апгрейд пакета не конфликтует с локальными правками. [Консенсус-практика; прямой канонической страницы нет — UNVERIFIED как «официальная» рекомендация.]
- Кастомизация имён таблиц: предпочтительно через подмену модели (`$table` в модели консьюмера, см. A5), а не динамическая интерполяция имён в миграциях; если нужен config-префикс — читать config в миграции можно (это runtime), но держать схему стабильной. Источник (паттерн): https://freek.dev/2442-strategies-for-making-laravel-packages-customizable (2026-07-26).
- morph vs mono-FK: `foreignIdFor(User::class)` — когда пакет привязан к одной модели пользователя; `morphs()`/`nullableMorphs()` — когда владельцев несколько типов. При morph — обязательно alias-ы через morph map, чтобы в БД не лежали FQCN; `Relation::enforceMorphMap()` кидает `ClassMorphViolationException` на незамапленный класс. Источники: https://laravel.com/docs/12.x/migrations#available-column-types; https://laravel-news.com/enforcing-morph-maps-in-laravel (2026-07-26).

### A5. Модели пакета: подмена консьюмером

- Паттерн Spatie `config('package.models.xxx')`: пакет **везде** резолвит класс модели через config, никогда не хардкодит FQCN; консьюмер extends базовую модель пакета и переопределяет `$table`/`$connection`/casts/relations. Источники: https://spatie.be/docs/laravel-permission/v6/advanced-usage/extending; https://freek.dev/2442-strategies-for-making-laravel-packages-customizable (2026-07-26).
- Relations на пользовательскую модель — через config-ключ (`user_model` / `providers.users.model` из auth config), не через `App\Models\User` хардкод.
- Фабрики: в модели пакета — `protected static function newFactory(): Factory { return PackageItemFactory::new(); }`; фабрики лежат в пакете (`database/factories` пакета со своим namespace). Источник: https://laravel.com/docs/12.x/eloquent-factories#factory-and-model-discovery-conventions (2026-07-26). Более глубокая индирекция — `Factory::guessFactoryNamesUsing()` в тестах [UNVERIFIED: точное имя API].
- morphMap: alias-ы (`'chatom_message' => Message::class`) регистрировать в `boot()` провайдера пакета; НО учесть — если консьюмер подменил модель, morphMap должен читать класс из config, а не константу.

### A6. Тестирование пакета

- Матрица версий: Laravel 11 ⇄ Testbench 9.x, Laravel 12 ⇄ Testbench 10.x. Официальные доки: https://packages.tools/testbench (таблица совместимости; 2026-07-26). В composer: `orchestra/testbench: ^9.0|^10.0`.
- Workbench (часть Packages Toolkit): скаффолд мини-приложения вокруг пакета — `vendor/bin/testbench workbench:install`. Доки: https://packages.tools/workbench (2026-07-26).
- Pest arch-тесты — охрана публичного контракта: `arch()->expect('Vendor\Chatom\Contracts')->toBeInterfaces()`, запрет зависимостей слоёв, `->toBeFinal()`/`->toExtend()` для internal-классов, preset security. Доки: https://pestphp.com/docs/arch-testing (2026-07-26). Pest 4: https://pestphp.com/docs/installation (2026-07-26).
- CI-матрица: PHP 8.2/8.3/8.4 × Laravel 11/12 × `prefer-lowest|prefer-stable`, с exclude невозможных комбинаций (Testbench привязан к major Laravel). Референс — workflows пакетов Spatie (шаблон `spatie/package-skeleton-laravel`): https://github.com/spatie/package-skeleton-laravel (2026-07-26) [UNVERIFIED: текущее содержимое workflow].
- Тесты publishables: в Testbench-приложении выполнять `artisan vendor:publish --tag=...`, ассертить существование/загружаемость файлов; миграции — `loadMigrationsFrom` + `RefreshDatabase` в Testbench-контексте.

### A7. Мультипакетное composer-монорепо

- Локальная разработка: **path repositories** (symlink в vendor, wildcard `packages/*`). Доки: https://getcomposer.org/doc/05-repositories.md#path (2026-07-26).
- `replace` — для umbrella-пакета, отдающего код под-пакетов (канон — `symfony/symfony` replaces компоненты); constraint — `self.version`. НЕ инструмент локальной разработки. Доки: https://getcomposer.org/doc/04-schema.md#replace (2026-07-26).
- Публикация под-пакетов: read-only split-репозитории per package; инструменты — `symplify/monorepo-builder` (https://github.com/symplify/monorepo-builder), GitHub Action «Monorepo Split» (https://github.com/marketplace/actions/monorepo-split), `splitsh-lite` (https://github.com/splitsh/lite; Symfony использует subtree-split). (2026-07-26).
- Тегирование: тег в монорепо → CI пушит тот же тег в split-репо каждого пакета; версии под-пакетов синхронизированы (Symfony-стиль) — проще всего для BC-матрицы. Обзоры: https://blog.logrocket.com/hosting-all-your-php-packages-together-in-a-monorepo/; https://www.smashingmagazine.com/2021/08/public-private-multi-monorepo-php-projects/ (2026-07-26).

### A8. Публичные события пакета

- Naming: прошедшее время, «что случилось» — `MessageSent`, `ChannelCreated` (канон Laravel-доков: `OrderShipped`). Источник: https://laravel.com/docs/12.x/events (2026-07-26).
- Payload: для **публичного контракта пакета** — id/immutable DTO надёжнее полной модели. `SerializesModels` в очереди делает re-fetch из БД при обработке: упадёт, если запись удалена; слушатель из транзакции может выполниться до commit (нужен `ShouldHandleEventsAfterCommit` / `after_commit`). Источники: https://laravel.com/docs/12.x/events#queued-event-listeners-and-database-transactions; https://laravel.com/docs/12.x/queues#jobs-and-database-transactions (2026-07-26).
- Broadcast-события: по умолчанию сериализуются **все public-свойства** — это скрытый контракт с фронтом; фиксировать payload через `broadcastWith()` и имя через `broadcastAs()` (отвязка от имени PHP-класса). BC payload'а: только аддитивные изменения, переименование поля = breaking для фронтов. Источник: https://laravel.com/docs/12.x/broadcasting#broadcast-data (2026-07-26).

---

## B. БД под high-load мессенджер (PostgreSQL-first)

### B1. Keyset-пагинация ленты сообщений

- Канон: keyset (seek) вместо offset — стабильно при конкурентных вставках, O(индекс) вместо scan всех предыдущих строк. Ключ должен задавать total order: `id` bigint (если монотонен) или `(created_at, id)` с id-тайбрейкером (created_at не уникален — иначе дубли/пропуски на границах страниц). Референс: https://use-the-index-luke.com/no-offset (2026-07-26) [UNVERIFIED: содержимое страницы, канонический ресурс по keyset].
- Индекс = форме запроса: `(channel_id, id DESC)`; запрос `WHERE channel_id = ? AND id < ? ORDER BY id DESC LIMIT 50`. Row-value comparison `WHERE (channel_id, id) < (?, ?)` валиден в PG, но нужен только когда tuple-порядок совпадает с семантикой сортировки (для канальной ленты достаточно equality по channel_id + неравенство по id).
- Laravel `cursorPaginate` (проверено по докам 12.x через context7, 2026-07-26): требует `order by`; ordered-колонки должны принадлежать пагинируемой таблице; сортировка минимум по одной уникальной колонке (или уникальной комбинации), **NULL в ключе не поддерживается**; только next/prev, без номеров страниц; выражения в order by — только алиасированные в select, выражения с параметрами не поддерживаются. Источник: https://laravel.com/docs/12.x/pagination#cursor-pagination.

### B2. ID-стратегия

- Консенсус 2025: **bigint identity** — когда одна БД владеет генерацией (самый маленький индекс, лучшая локальность); **UUIDv7** — когда нужна распределённая/клиентская генерация с сохранением локальности B-tree; **UUIDv4 как PK на write-heavy таблице — анти-паттерн** (random insert → page splits, cache churn, WAL-амплификация); snowflake — только если нужен 64-битный time-sortable distributed ID и готовность владеть генератором.
- RFC 9562 прямо говорит: не-time-ordered UUID имеют плохую локальность в B-tree и «dramatic negative performance effects»; рекомендует UUIDv7. Источник: https://www.rfc-editor.org/rfc/rfc9562 (2026-07-26).
- PostgreSQL 18 имеет встроенную `uuidv7()`. Источник: https://www.postgresql.org/docs/current/functions-uuid.html (2026-07-26).
- Бенчмарк (10M строк): индекс bigint ≈214 MB vs ≈301 MB у UUIDv4/UUIDv7; UUIDv4 — кратно больше buffer lookups при index-only scan. Источник: https://www.cybertec-postgresql.com/en/unexpected-downsides-of-uuid-keys-in-postgresql/ (2026-07-26) [UNVERIFIED: точные цифры из пересказа].
- Discord использует snowflake для всех сущностей: https://discord.com/developers/docs/reference#snowflakes (2026-07-26).

### B3. Денормализация last_message / member_count / unread

- Правило: инкременты — **атомарным одностатементным** `UPDATE ... SET count = count + 1` (атомарно на уровне строки, lost update невозможен); read-modify-write из приложения — только под `SELECT ... FOR UPDATE` или optimistic lock. Обсуждение: https://dba.stackexchange.com/questions/319612/postgres-counter-avoiding-race-conditions (2026-07-26).
- `last_message_id`: обновлять монотонно — `SET last_message_id = GREATEST(last_message_id, :new_id)` — тогда порядок применения (в т.ч. из ретраящейся очереди) не важен.
- Расстановка: insert сообщения + `last_message_id` (+счётчики канала) — в **одной транзакции**; вторичные проекции (нотификации, поисковый индекс, badge-кэши) — after-commit listener / очередь с идемпотентными монотонными job'ами. Триггеры — вариант для жёсткой консистентности, но связывают логику с БД и хуже переносимы на MySQL; для пакета — application-layer в транзакции предпочтительнее [консенсус, UNVERIFIED как «официальная» рекомендация].

### B4. Unread/read-state под нагрузкой

- Индустрия (Discord): **cursor-модель** — per-user per-channel `last_read_message_id` (ack); unread = `channel.last_message_id > read_state.last_read_message_id`; mention_count хранится отдельно. Источник (реверс-инжиниринг Discord API, неофициальный, но детальный): https://docs.discord.food/topics/read-state (2026-07-26).
- Cursor масштабируется лучше счётчика: отметка «прочитано» и новое сообщение — O(1) записей, без инкремента N участникам на каждое сообщение.
- Badge для 1000 каналов: один запрос join read_states × channels по индексу (сравнение двух bigint) — дёшево; точный count непрочитанных на канал — дорого (range-count по messages), поэтому UI отдаёт boolean «есть непрочитанные» + отдельно mention_count; агрегированные totals — кэш, пересчитываемый асинхронно [консенсус; Slack публичной схемы не раскрывает — UNVERIFIED].

### B5. Партиционирование / шардируемость

- PG declarative partitioning: range по `created_at` — дефолт для messages (pruning по времени, retention = DROP PARTITION); hash по `channel_id` — только если доминируют point-lookups по каналу и нужно ровное распределение записи. Доки: https://www.postgresql.org/docs/current/ddl-partitioning.html (2026-07-26).
- Что ломается: **PK/unique обязаны включать partition key** (глобальных индексов нет) → уникальность `id` в чистом виде теряется при партиционировании по `created_at`; FK НА партиционированную таблицу поддерживаются с ограничениями по версиям. MySQL жёстче: партиционированные InnoDB-таблицы **не поддерживают FK вообще** (https://dev.mysql.com/doc/refman/8.4/en/partitioning-limitations-partitioning-keys-unique-keys.html, 2026-07-26).
- Когда нужно: нет универсального порога; практический триггер — сотни GB / vacuum и retention становятся болью. Для пакета: **не партиционировать по умолчанию**, но проектировать схему partition-ready (не полагаться на FK на messages, ключи совместимы с (created_at,id)).

### B6. Transactional outbox

- Канон microservices.io: business-строка + outbox-строка в одной транзакции; relay — polling publisher (проще, self-contained — правильный выбор для пакета) или CDC (ниже латентность, больше инфраструктуры). Гарантия — **at-least-once**: relay может опубликовать дважды, консьюмер обязан быть идемпотентным (дедуп по стабильному event id / inbox-таблица). Источники: https://microservices.io/patterns/data/transactional-outbox.html; https://microservices.io/patterns/data/polling-publisher.html (2026-07-26).
- Схема: `id (PK), aggregate_type, aggregate_id, event_type, payload (jsonb), status (pending|processing|sent|failed), attempts, available_at, created_at`; ретраи — exponential backoff + jitter через `available_at`; исчерпан бюджет попыток → status failed / DLQ-таблица. Claim строк relay'ем — `FOR UPDATE SKIP LOCKED` [консенсус-практика].

### B7. Идемпотентность отправки сообщения

- Stripe-модель: клиент генерирует idempotency key (UUID-подобный), сервер хранит первый результат по ключу; повтор с тем же ключом возвращает **тот же результат** (существующий ресурс, обычно 200/201 с оригинальным телом), а не ошибку. Источник: https://docs.stripe.com/api/idempotent_requests (2026-07-26).
- Реализация: колонка `client_message_id` (nullable) + уникальный индекс `(channel_id, sender_id, client_message_id)` (partial WHERE NOT NULL); на конфликт — SELECT существующего сообщения и вернуть его. Ключам задать TTL/скоуп по времени при необходимости [консенсус].

### B8. Конкурентность

- Optimistic locking: колонка `version`, `UPDATE ... WHERE id = ? AND version = ?` + инкремент; 0 rows → конфликт, ретрай. Для обычных read-modify-write.
- PG advisory locks (`pg_advisory_xact_lock(key)`) — application-defined mutex для сериализации горячих агрегатов (например, per-channel операции), не занимая row locks; держать коротко. Доки: https://www.postgresql.org/docs/current/explicit-locking.html#ADVISORY-LOCKS (2026-07-26).
- Счётчики — только атомарные UPDATE-инкременты (см. B3); `SELECT FOR UPDATE` — когда обновление зависит от текущего состояния нескольких колонок.

### B9. Полнотекстовый поиск сообщений

- PG FTS достаточно, когда поиск — вторичная фича: stored generated column `tsvector` + GIN-индекс, ранжирование `ts_rank`. Пределы: нет typo-tolerance (нужен pg_trgm), слабо с CJK, поиск конкурирует с OLTP за ресурсы той же БД. Доки: https://www.postgresql.org/docs/current/textsearch.html; ограничения: https://www.postgresql.org/docs/current/textsearch-limitations.html (2026-07-26).
- Отдельный движок (Meilisearch/Typesense) — когда нужны search-as-you-type, typo-tolerance, фасеты, мультиязычность; Elasticsearch — только при уже существующей Elastic-инфраструктуре. Сравнение: https://www.meilisearch.com/docs/resources/comparisons/postgresql (2026-07-26).
- Сменный драйвер: Laravel Scout — готовая абстракция (engines: database/Meilisearch/Typesense/Algolia, per-model `searchableUsing()`). Доки: https://laravel.com/docs/12.x/scout (2026-07-26). Для chatom: собственный контракт `MessageSearch` + Manager (default-драйвер `database`/PG-FTS, опциональный scout/meilisearch) — не тянуть Scout в обязательные зависимости пакета [проектное решение].

### B10. Нагрузочное тестирование чат-системы

- Инструмент по умолчанию для REST+WebSocket: **k6** — встроенный WebSocket-модуль + декларативные thresholds как CI-gate (fail билда). Доки: https://grafana.com/docs/k6/latest/using-k6/protocols/websockets/; https://grafana.com/docs/k6/latest/using-k6/thresholds/ (2026-07-26). Альтернативы: Artillery — лучший для Socket.IO (https://www.artillery.io/blog/load-testing-socketio-with-artillery); Gatling — JVM-шопы (https://docs.gatling.io/guides/use-cases/websocket/); Locust — Python (WS через плагины); pgbench — только микробенчмарк слоя persistence, не end-to-end (2026-07-26).
- Метрики: p95/p99 латентность отправки (ack) и end-to-end доставки, msg/s (send и receive, с учётом fan-out), concurrent connections, error/disconnect rate, время WS-upgrade. Ориентиры для интерактивного чата: **p95 send/deliver < 100 ms, p99 < 250 ms, WS-upgrade p99 < 100–500 ms, http_req_failed < 1%** [UNVERIFIED: отраслевого стандарта-документа нет, это сводный консенсус из практики WebSocket load-testing; зависят от региона/payload/архитектуры].
- Датасет: зеркалить форму продакшена, не только объём — mix малых/средних/больших каналов + 1–2 «горячих» канала (fan-out) + «холодный» класс; достаточно истории на канал, чтобы упражнять пагинацию и unread; auth/подписки пресоздать до фазы измерения. Источник (практика): https://tests.ws/testing/load-testing-websockets (2026-07-26) [UNVERIFIED: авторитетность источника].
- Gate-критерии: k6 thresholds раздельно на REST (setup) и WS (messaging) фазы; `abortOnFail` для жёстких порогов; гейтить проценты успеха доставки и tail-латентности, не средние. Источник: https://grafana.com/docs/k6/latest/using-k6/thresholds/ (2026-07-26).

---

## Решения для chatom

| Решение для chatom | Обоснование | Источник URL |
|---|---|---|
| Публичный контракт = `Contracts\*` + фасады + config-схема + события + published-миграции; остальное `@internal` + arch-тест | Канон SemVer Laravel: контракты стабильны, internals — нет; named args вне BC | https://laravel.com/docs/12.x/releases |
| ServiceProvider: `register` только биндинги+`mergeConfigFrom`; `boot` — routes/publishes/morphMap; без deferred (есть boot-логика) | Прямое требование доков; deferred несовместим с содержательным boot | https://laravel.com/docs/12.x/providers |
| Config: только скаляры/массивы/FQCN-строки; переопределяемые консьюмером ключи — плоские (top-level) | `mergeConfigFrom` мёрджит только 1-й уровень; closures ломают `config:cache` | https://laravel.com/docs/12.x/packages#configuration |
| Сменные подсистемы (search, delivery) — `Illuminate\Support\Manager` + `extend()`; ядро — контракт→singleton/scoped | Канон расширяемости первой стороны (Cache/Queue/Auth) | https://api.laravel.com/docs/12.x/Illuminate/Support/Manager.html |
| Миграции: anonymous-class, `publishesMigrations()` (консьюмер владеет схемой), кастомные колонки — follow-up-миграциями приложения | Публикация даёт консьюмеру контроль; anonymous исключает коллизии | https://laravel.com/docs/12.x/packages#migrations |
| Модели: резолв везде через `config('chatom.models.*')`; `newFactory()`; user-модель из config; morphMap-алиасы из config-классов | Проверенный паттерн Spatie; переименования классов не ломают morph-данные | https://spatie.be/docs/laravel-permission/v6/advanced-usage/extending |
| Тесты: Testbench `^9\|^10` + Workbench, Pest 4 arch-тесты на Contracts (toBeInterfaces/toBeFinal), CI-матрица PHP 8.2–8.4 × L11/12 × lowest/stable | Официальная карта совместимости; arch-тест = автоматическая охрана BC | https://packages.tools/testbench ; https://pestphp.com/docs/arch-testing |
| Монорепо: path-repos для dev, split через monorepo-split GitHub Action, синхронные версии под-пакетов, `replace` только в umbrella | Symfony/Spatie-модель «develop together, publish separately» | https://getcomposer.org/doc/05-repositories.md#path ; https://github.com/symplify/monorepo-builder |
| События: past-tense, payload = id+DTO (не модель) для public, broadcast — `broadcastAs()`+`broadcastWith()`, только аддитивные изменения payload | SerializesModels re-fetch/transaction-гонки; public-свойства = скрытый контракт с фронтом | https://laravel.com/docs/12.x/broadcasting#broadcast-data |
| Лента: PK bigint, индекс `(channel_id, id DESC)`, `cursorPaginate` по id DESC (NOT NULL, unique) | Требования cursorPaginate; keyset стабилен при конкурентных вставках | https://laravel.com/docs/12.x/pagination#cursor-pagination |
| ID: bigint identity как PK (дефолт), `public_id` UUIDv7 для внешнего API; UUIDv4-PK запрещён | RFC 9562: random UUID = плохая B-tree локальность; bigint — минимальный индекс | https://www.rfc-editor.org/rfc/rfc9562 |
| Денормализация: insert+`last_message_id` (GREATEST) в одной транзакции; счётчики — атомарные `+1`; вторичное — after-commit/queue идемпотентно | Атомарный UPDATE исключает lost updates; GREATEST даёт монотонность при ретраях | https://dba.stackexchange.com/questions/319612/postgres-counter-avoiding-race-conditions |
| Unread: cursor `last_read_message_id` per user/channel + `mention_count`; badge = сравнение bigint, без per-message счётчиков | Модель Discord; O(1) на ack и на новое сообщение | https://docs.discord.food/topics/read-state |
| Партиционирование: не включать в пакет; схему держать partition-ready (без FK на messages, ключ совместим с range по времени) | PG: unique обязан включать partition key; порог — сотни GB, не дефолт | https://www.postgresql.org/docs/current/ddl-partitioning.html |
| Outbox: таблица pending/attempts/available_at, polling relay + `FOR UPDATE SKIP LOCKED`, backoff+jitter, DLQ-статус; консьюмеры идемпотентны | At-least-once — единственная честная гарантия; polling self-contained для пакета | https://microservices.io/patterns/data/transactional-outbox.html |
| Идемпотентность send: `client_message_id` + unique `(channel_id, sender_id, client_message_id)`, на повтор — вернуть существующее сообщение | Stripe-модель idempotency keys — индустриальный канон | https://docs.stripe.com/api/idempotent_requests |
| Конкурентность: атомарные инкременты > optimistic `version` > advisory locks (только горячие агрегаты, коротко) | Эскалация от дешёвого к дорогому; advisory — app-defined mutex | https://www.postgresql.org/docs/current/explicit-locking.html#ADVISORY-LOCKS |
| Поиск: контракт `MessageSearch` + Manager; default-драйвер PG tsvector(stored)+GIN; opt-in драйвер Meilisearch (без Scout в require) | PG FTS достаточно как вторичная фича; движок — когда typo/CJK/instant-search | https://www.postgresql.org/docs/current/textsearch.html |
| Нагрузка: k6 (REST+WS) с thresholds как gate; p95<100ms/p99<250ms доставка, <1% ошибок; сид: mix каналов + hot-канал fan-out | k6 — единый инструмент + декларативные CI-гейты | https://grafana.com/docs/k6/latest/using-k6/thresholds/ |
