---
title: Конфигурация
---

# Конфигурация

Каждая настройка, которую открывает chatom, живёт в одном полностью прокомментированном файле — `config/chatom.php`. Эта страница проходит по каждому блоку: что он контролирует, его значение по умолчанию, как его переопределить (ключ конфига или `.env`) и какие ключи безопасны под `config:cache`.

После [установки](./installation) файл публикуется в ваше приложение:

```bash
php artisan vendor:publish --tag=chatom-config
```

Дальше вы редактируете `config/chatom.php` (или задаёте задокументированные переменные окружения). Типизированные аксессоры над этим деревом живут в `Chatom\Support\Config` — пакет никогда не читает сырые строки `config('chatom.*')` ad hoc, так что файл ниже — единственный источник истины для имён ключей.

::: tip Безопасность config-cache
Весь файл **безопасен под config-cache**: каждое значение — это скаляр, строка, массив или class-string (FQCN), но никогда не замыкание и не объект. Вы можете запускать `php artisan config:cache` в продакшене, не теряя ни одного поведения chatom. Единственное правило, которое это обеспечивает: там, где chatom нужно *поведение* (пресеты типов каналов, драйверы, панели), конфиг хранит **имена классов и массивы**, а пакет гидрирует их во время выполнения.
:::

[[toc]]

## `route` — HTTP-маршрутизация

REST-поверхность монтируется под настраиваемым префиксом с настраиваемым базовым стеком middleware.

```php
'route' => [
    'prefix' => env('CHATOM_ROUTE_PREFIX', 'api/v1/chatom'),
    'middleware' => ['api'],
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `route.prefix` | `api/v1/chatom` | URL-префикс для каждого маршрута chatom. Env: `CHATOM_ROUTE_PREFIX`. |
| `route.middleware` | `['api']` | Базовый middleware, применяемый **перед** собственным `chatom.user` от chatom. |

Маршруты регистрируются так:

```php
Route::prefix(Config::routePrefix())
    ->middleware([...Config::routeMiddleware(), 'chatom.user'])
    ->name('chatom.')
    ->group(/* … */);
```

Итак, эффективный стек — это **сначала ваш `route.middleware`, затем `chatom.user`** (middleware `ResolveChatomUser`, зарегистрированный под алиасом сервис-провайдером). `chatom.user` разрешает действующий `Chatable` и возвращает `401`, когда не может — chatom никогда не владеет аутентификацией, только разрешением актора.

::: warning Не выбрасывайте базовый middleware
`route.middleware` *добавляется в начало*; `chatom.user` всегда добавляется в конец. Если вы заменяете `['api']`, убедитесь, что ваш стек по-прежнему устанавливает контекст аутентификации, на который опирается ваш [резолвер пользователя](#user-acting-actor-resolution) (например, `auth:sanctum`).
:::

Чтобы смонтировать chatom в другом месте:

```php
'route' => [
    'prefix' => 'api/chat',
    'middleware' => ['api', 'auth:sanctum', 'throttle:120,1'],
],
```

Полную таблицу маршрутов см. в [справочнике REST API](/ru/reference/rest-api).

## `user` — разрешение действующего актора {#user-acting-actor-resolution}

chatom headless: у него нет таблицы пользователей и нет процесса логина. Middleware `chatom.user` разрешает действующий `Chatable` через настроенный резолвер, откатываясь к аутентифицированному пользователю гварда.

```php
'user' => [
    'resolver' => env('CHATOM_USER_RESOLVER'),
    'model' => env('CHATOM_USER_MODEL'),
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `user.resolver` | `null` | FQCN кастомного `UserResolver`. `null` использует встроенный `AuthUserResolver` (аутентифицированный пользователь гварда). Env: `CHATOM_USER_RESOLVER`. |
| `user.model` | `null` → откат к `auth.providers.users.model` | Модель `Chatable`, используемая для разрешения актора **по id**. Env: `CHATOM_USER_MODEL`. |

`Config::userModel()` сначала разрешает `user.model` и только потом `auth.providers.users.model`, так что, оставив `user.model` незаданным, вы прозрачно переиспользуете модель пользователя вашего приложения.

```php
'user' => [
    'resolver' => \App\Chat\TenantUserResolver::class,
    'model' => \App\Models\User::class,
],
```

::: tip Подключите свою идентичность
Ваша модель актора должна реализовывать `Chatom\Contracts\Chatable`. Кастомное разрешение (мультиарендность, API-токены, бот-акторы) выносится в `UserResolver`. См. [Участники, роли и гранты](/ru/concepts/members-and-grants).
:::

## `models` — заменяемые Eloquent-модели

Каждая сущность панели по умолчанию разрешает свой класс через эту карту (D3). Связи разрешают *связанный* класс через ту же карту, так что вы можете расширить или заменить модель без форка пакета.

```php
'models' => [
    'channel' => Channel::class,
    'member' => ChannelMember::class,
    'message' => Message::class,
    'reaction' => Reaction::class,
    'attachment' => Attachment::class,
    'pin' => Pin::class,
    'mention' => Mention::class,
    'outbox' => OutboxMessage::class,
    'webhook_endpoint' => WebhookEndpoint::class,
    'webhook_delivery' => WebhookDelivery::class,
],
```

| Ключ | Модель по умолчанию |
| --- | --- |
| `models.channel` | `Chatom\Models\Channels\Channel` |
| `models.member` | `Chatom\Models\Members\ChannelMember` |
| `models.message` | `Chatom\Models\Messages\Message` |
| `models.reaction` | `Chatom\Models\Reactions\Reaction` |
| `models.attachment` | `Chatom\Models\Attachments\Attachment` |
| `models.pin` | `Chatom\Models\Pins\Pin` |
| `models.mention` | `Chatom\Models\Mentions\Mention` |
| `models.outbox` | `Chatom\Models\Webhooks\OutboxMessage` |
| `models.webhook_endpoint` | `Chatom\Models\Webhooks\WebhookEndpoint` |
| `models.webhook_delivery` | `Chatom\Models\Webhooks\WebhookDelivery` |

Чтобы переопределить, расширьте модель и подмените биндинг:

```php
'models' => [
    // …
    'message' => \App\Chat\Models\Message::class,
],
```

::: tip Наследуйте, а не переписывайте
Расширяйте поставляемую модель (`class Message extends \Chatom\Models\Messages\Message`), чтобы касты, связи и поведение стратегии ключей переносились автоматически. Разрешайте модель в коде через `Chatom\Support\Config::model('message')`.
:::

## `table_names` — имена таблиц панели по умолчанию

Миграции и модели читают их во время выполнения (D12). Они именуют общую схему **панели по умолчанию**. Кастомные [панели](/ru/concepts/panels) переопределяют имена таблиц для каждой сущности через собственную карту.

```php
'table_names' => [
    'channels' => 'chatom_channels',
    'members' => 'chatom_members',
    'messages' => 'chatom_messages',
    'reactions' => 'chatom_reactions',
    'attachments' => 'chatom_attachments',
    'pins' => 'chatom_pins',
    'mentions' => 'chatom_mentions',
    'outbox' => 'chatom_outbox',
    'webhook_endpoints' => 'chatom_webhook_endpoints',
    'webhook_deliveries' => 'chatom_webhook_deliveries',
],
```

| Ключ | Таблица по умолчанию |
| --- | --- |
| `table_names.channels` | `chatom_channels` |
| `table_names.members` | `chatom_members` |
| `table_names.messages` | `chatom_messages` |
| `table_names.reactions` | `chatom_reactions` |
| `table_names.attachments` | `chatom_attachments` |
| `table_names.pins` | `chatom_pins` |
| `table_names.mentions` | `chatom_mentions` |
| `table_names.outbox` | `chatom_outbox` (транзакционный outbox для вебхуков) |
| `table_names.webhook_endpoints` | `chatom_webhook_endpoints` |
| `table_names.webhook_deliveries` | `chatom_webhook_deliveries` |

::: warning Меняйте имена до миграции
Эти значения читают сами миграции. Переименуйте их **до** запуска `php artisan migrate`, иначе вы создадите таблицы по умолчанию и придётся мигрировать заново. Разрешайте имя в коде через `Config::table('messages')`.
:::

## `ids` — стратегия первичного ключа

Ключи chatom выдаются подключаемой стратегией. Значение по умолчанию применяется к панели по умолчанию; каждая кастомная панель может выбрать собственную стратегию во время генерации.

```php
'ids' => [
    'default' => env('CHATOM_ID_STRATEGY', 'uuid7'),
    'strategies' => [
        'uuid7' => Uuid7Ids::class,
        'ulid' => UlidIds::class,
        'bigint' => AutoIncrementIds::class,
    ],
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `ids.default` | `uuid7` | Стратегия ключа по умолчанию: `uuid7` \| `ulid` \| `bigint`. Env: `CHATOM_ID_STRATEGY`. |
| `ids.strategies` | три встроенные ниже | Реестр стратегий (ключ → класс реализации). |

| Стратегия | Реализация | Когда использовать |
| --- | --- | --- |
| `uuid7` | `Chatom\Schema\Uuid7Ids` | **Рекомендуется.** Сортируемые по времени UUID — хорошая локальность индекса, нет центрального счётчика, детерминированные id личных переписок (DM). |
| `ulid` | `Chatom\Schema\UlidIds` | Лексикографически сортируемые 26-символьные id. |
| `bigint` | `Chatom\Schema\AutoIncrementIds` | Классические автоинкрементные целые (наименьшие ключи; жертвует глобальной уникальностью и детерминизмом DM, которые даёт путь UUID). |

`ids.strategies` — это **открытый реестр**, а не закрытый enum — зарегистрируйте свою:

```php
'ids' => [
    'default' => 'snowflake',
    'strategies' => [
        'uuid7' => \Chatom\Schema\Uuid7Ids::class,
        'ulid' => \Chatom\Schema\UlidIds::class,
        'bigint' => \Chatom\Schema\AutoIncrementIds::class,
        'snowflake' => \App\Chat\SnowflakeIds::class,
    ],
],
```

::: warning Выберите стратегию до миграции
Стратегия id определяет тип колонки каждого первичного и внешнего ключа. `php artisan chatom:install` спрашивает её и записывает `ids.default`. Изменение после того, как таблицы существуют, требует свежей миграции.
:::

## Модель `user` vs `panels` — быстрая карта

`models`/`table_names`/`ids.default` конфигурируют **панель по умолчанию**. Чтобы встроить несколько изолированных чатов — каждый с собственными таблицами, моделями, стратегией id, фича-флагами и переопределениями драйверов — зарегистрируйте вместо этого панель. См. `panels` / `default_panel` ниже и [концепцию Панели](/ru/concepts/panels).

## `panels` + `default_panel` — зарегистрированные модули

```php
'panels' => [],
'default_panel' => DefaultChatPanel::class,
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `panels` | `[]` | Список FQCN провайдеров `ChatPanelProvider` для регистрации (безопасно под config-cache — только class-string). |
| `default_panel` | `Chatom\Panels\DefaultChatPanel` | Провайдер, используемый, когда вызов опускает панель. Поставляется предзарегистрированным, так что ядро работает из коробки. |

`DefaultChatPanel` просто задаёт `id('default')` и `channelType('messaging')`, отображаясь на таблицы `chatom_*` и вашу модель пользователя.

Регистрируйте кастомные панели, перечислив их провайдеры:

```php
'panels' => [
    \App\Chat\SupportPanel::class,
    \App\Chat\CommunityPanel::class,
],
```

Метод `panel(Panel $panel)` каждого провайдера переопределяет таблицы, модели, стратегию id, [типы каналов](#channel-types-typed-presets-override-surface), драйверы, политики, фичи и пайплайн для этого встраивания — всё, что осталось незаданным, откатывается к глобальному конфигу отсюда. Скаффолд панели — через `php artisan chatom:make-panel`. См. [Панели](/ru/concepts/panels) и `migrations.path` ниже.

## `migrations` — генерируемый по панелям вывод миграций

```php
'migrations' => [
    'path' => null,
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `migrations.path` | `null` → `database_path('migrations')` | Выходная директория для `PanelMigrationGenerator` (`chatom:panel:migrations`). `null` пишет в `database/migrations` вашего приложения. |

Актуально только когда вы генерируете таблицы для отдельных панелей. Укажите другой путь, чтобы держать сгенерированные миграции в выделенной папке:

```php
'migrations' => [
    'path' => database_path('migrations/chat'),
],
```

## `channel_types` — типизированные пресеты (поверхность переопределения) {#channel-types-typed-presets-override-surface}

**Тип канала** — это ось поведения/политики (переключатели фич, slow-mode и матрица грантов «роль→действие»), строго отдельная от *панели* (хранилище/изоляция). Три встроенных пресета — `messaging`, `team`, `support` — это **типизированный источник истины** в `Chatom\Support\ChannelTypePresets`, с матрицами грантов, выведенными напрямую из enum'ов `ChannelAction` и `MemberRole`. Они *не* повторяются в конфиге.

```php
'channel_types' => [],
```

Эта карта — **поверхность переопределения / расширения**:

- Ключ, совпадающий со встроенным (`messaging` | `team` | `support`), **заменяет этот пресет целиком**.
- Новый ключ **регистрирует новый кастомный тип**.

Записи — **только массивы** (чтобы конфиг оставался cache-safe); каждая гидрируется через `ChannelTypeDefinition::fromArray`. Ключи грантов — значения `MemberRole`; значения грантов — значения `ChannelAction`.

### Значения встроенных пресетов по умолчанию

| Тип | typing | reads | reactions | threads | attachments | slow-mode |
| --- | --- | --- | --- | --- | --- | --- |
| `messaging` | ✓ | ✓ | ✓ | ✗ | ✓ | `0` |
| `team` | ✓ | ✓ | ✓ | ✓ | ✓ | `0` |
| `support` | ✓ | ✓ | ✗ | ✗ | ✓ | `5` |

Ключи `ChannelTypeDefinition::fromArray` и их откаты: `typing_events` (`true`), `read_events` (`true`), `reactions` (`true`), `threads` (`false`), `attachments` (`true`), `slow_mode_seconds` (`0`), `grants` (`[]`), `extra_pipes` (`[]`).

### Переопределите встроенный тип и добавьте кастомный

```php
'channel_types' => [

    // Заменяет встроенный пресет 'support' целиком.
    'support' => [
        'typing_events' => true,
        'read_events' => true,
        'reactions' => false,
        'threads' => false,
        'attachments' => true,
        'slow_mode_seconds' => 15, // поднять нижний порог slow-mode
        'grants' => [
            'owner' => [
                'send_message', 'edit_own_message', 'delete_own_message',
                'delete_any_message', 'add_members', 'remove_members',
                'update_channel', 'pin_message', 'mute_members', 'add_reaction',
            ],
            'moderator' => ['send_message', 'delete_any_message', 'mute_members'],
            'member' => ['send_message'],
            'guest' => ['send_message'],
        ],
    ],

    // Совершенно новый тип.
    'announcement' => [
        'reactions' => false,
        'attachments' => false,
        'grants' => [
            'owner' => ['send_message', 'update_channel', 'pin_message'],
            'member' => ['add_reaction'],
        ],
    ],
],
```

::: warning Переопределение заменяет, а не сливает
Совпавший ключ подменяет весь пресет — глубокого слияния нет. Заново перечислите каждый флаг и грант, который вам нужен, включая те, что совпали со значением по умолчанию. Значения `MemberRole` — `owner` / `moderator` / `member` / `guest`; значения `ChannelAction` включают `send_message`, `edit_own_message`, `delete_own_message`, `delete_any_message`, `add_members`, `remove_members`, `update_channel`, `pin_message`, `mute_members`, `add_reaction`.
:::

Модель грантов см. в [Участники, роли и гранты](/ru/concepts/members-and-grants).

## `pipeline.send_message` — пайплайн отправки сообщения

Упорядоченные стадии, которые `MessageService::send` прогоняет над `SendMessageData` (ADR-004). Пайпы **до** `PersistMessage` синхронны и могут отклонить отправку (бросить исключение). `PersistMessage` — граница, сохраняющая сообщение; `PersistMentions` пишет распарсенные строки упоминаний в той же транзакции; остальные — побочные эффекты над сохранённым сообщением.

```php
'pipeline' => [
    'send_message' => [
        NormalizeContent::class,
        ParseMentions::class,
        AuthorizeSender::class,
        ValidateAttachments::class,
        ApplyContentFilters::class,
        EnforceRateLimit::class,
        PersistMessage::class,     // ← граница персистентности
        PersistMentions::class,
        BroadcastMessage::class,
        TriggerWebhooks::class,
        NotifyOfflineMembers::class,
    ],
],
```

| # | Пайп | Роль |
| --- | --- | --- |
| 1 | `NormalizeContent` | Обрезка и контроль длины тела (см. [`messages.max_length`](#messages-message-body-normalisation)). |
| 2 | `ParseMentions` | Извлечение упоминаний из тела в команду. |
| 3 | `AuthorizeSender` | Контроль членства отправителя + грант отправки по типу канала. |
| 4 | `ValidateAttachments` | Allow-list типов + лимиты размера (см. [`attachments`](#attachments-validation)). |
| 5 | `ApplyContentFilters` | Блок-лист подстрок (см. [`content_filters`](#content_filters-cheap-synchronous-filtering)). |
| 6 | `EnforceRateLimit` | Проверка slow-mode (определена типом канала). |
| 7 | **`PersistMessage`** | **Граница:** сохранить сообщение в транзакции. |
| 8 | `PersistMentions` | Сохранить строки упоминаний (та же транзакция). |
| 9 | `BroadcastMessage` | Realtime-рассылка в канал. |
| 10 | `TriggerWebhooks` | Поставить строку outbox для доставки вебхука. |
| 11 | `NotifyOfflineMembers` | Push-уведомления офлайн-получателям. |

Вы можете заменить этот список целиком здесь, но предпочтителен **аддитивный** путь: тип канала может дописать `extra_pipes`, а панель может дописать `extraPipes()` или полностью заменить базовый список через `pipeline()` — всё без патчей пакета.

```php
'pipeline' => [
    'send_message' => [
        \Chatom\Pipeline\Pipes\NormalizeContent::class,
        \App\Chat\Pipes\TranslateBody::class, // кастомное обогащение до персистентности
        \Chatom\Pipeline\Pipes\ParseMentions::class,
        // …оставьте остальное…
    ],
],
```

::: tip Порядок важен
Пайп, которому нужен сохранённый `Message` (id, временные метки), должен стоять **после** `PersistMessage`. Пайп, который может отклонить отправку, должен стоять **до** него.
:::

## `drivers` — заменяемые транспорты

Пять аспектов — это интерфейсы, разрешаемые `ChatManager` по этим именам драйверов. Работайте на поставляемых значениях по умолчанию или подмените свои.

```php
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis|null
    'storage' => env('CHATOM_STORAGE', 'flysystem'),    // flysystem|null
    'push' => env('CHATOM_PUSH', 'null'),               // null|…
    'search' => env('CHATOM_SEARCH', 'database'),       // database|null
    'presence' => env('CHATOM_PRESENCE', 'cache'),      // cache|array
],
```

| Ключ | По умолчанию | Env | Встроенные имена |
| --- | --- | --- | --- |
| `drivers.broadcast` | `null` | `CHATOM_BROADCAST` | `echo`, `redis`, `null` |
| `drivers.storage` | `flysystem` | `CHATOM_STORAGE` | `flysystem`, `null` |
| `drivers.push` | `null` | `CHATOM_PUSH` | `null` |
| `drivers.search` | `database` | `CHATOM_SEARCH` | `database`, `null` |
| `drivers.presence` | `cache` | `CHATOM_PRESENCE` | `cache`, `array`, `redis` |

::: tip Realtime по умолчанию выключен
`broadcast` поставляется как `null` (no-op), чтобы установка не делала ничего неожиданного. Задайте `CHATOM_BROADCAST=echo` (или `redis`), чтобы включить realtime. См. [Realtime-вещание](/ru/realtime/broadcasting).
:::

Драйверы — это **открытый реестр** — зарегистрируйте кастомный и ссылайтесь на него по имени:

```php
// В сервис-провайдере:
$this->app->make(\Chatom\ChatManager::class)
    ->extend('search', 'meilisearch', fn () => new \App\Chat\MeilisearchDriver());
```

```ini
CHATOM_SEARCH=meilisearch
```

Панели могут переопределить любой драйвер для каждого встраивания (`panel-override ?? global`). Полные контракты и встроенные реализации — в [справочнике Драйверы](/ru/reference/drivers).

## `presence` — эфемерное присутствие и TTL набора текста

Состояние «онлайн» и «печатает» никогда не касается базы данных — оно живёт в [хранилище присутствия](/ru/reference/drivers) под TTL (секунды).

```php
'presence' => [
    'heartbeat_ttl' => 30,
    'typing_ttl' => 5,
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `presence.heartbeat_ttl` | `30` | Сколько секунд актор остаётся «онлайн» после heartbeat. Клиент должен слать POST `presence/heartbeat` чаще, чем это значение. |
| `presence.typing_ttl` | `5` | Сколько секунд живёт индикатор набора текста до автоистечения. |

::: tip Настраивайте heartbeat вместе с клиентом
Выбирайте `heartbeat_ttl` с комфортным запасом над интервалом heartbeat клиента (например, heartbeat каждые 20с, TTL 30с), чтобы один пропущенный сигнал не сбрасывал актора в офлайн. См. [Прочтения, набор текста и присутствие](/ru/features/presence).
:::

## `attachments` — валидация {#attachments-validation}

Эти настройки применяют пайп `ValidateAttachments` и запрос загрузки. `disk` — это место, куда `FlysystemStorageDriver` пишет бинарные файлы.

```php
'attachments' => [
    'disk' => env('CHATOM_ATTACHMENTS_DISK'),
    'allowed_types' => [],
    'max_size' => [
        'default' => 25 * 1024 * 1024, // 25 MB
    ],
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `attachments.disk` | `null` → диск приложения по умолчанию (`filesystems.default`) | Диск файловой системы для бинарных файлов. Env: `CHATOM_ATTACHMENTS_DISK`. |
| `attachments.allowed_types` | `[]` (разрешить все) | Allow-list значений `AttachmentType` (`image`, `audio`, `video`, `file`, `document`). |
| `attachments.max_size` | `{ default: 26214400 }` | Максимальный размер в **байтах**, с ключом по значению `AttachmentType` плюс `default`. `0` = без ограничения. |

`Config::attachmentsDisk()` трактует пустую строку как `null`, так что незаданная env прозрачно использует диск приложения по умолчанию. Лимиты по типу переопределяют `default`:

```php
'attachments' => [
    'disk' => 's3',
    'allowed_types' => ['image', 'file'],
    'max_size' => [
        'default' => 10 * 1024 * 1024,
        'image' => 5 * 1024 * 1024,
        'video' => 100 * 1024 * 1024,
    ],
],
```

Слишком большие загрузки бросают `AttachmentTooLargeException` (`413`); недопустимый тип бросает ошибку валидации. См. [Вложения и поиск](/ru/features/attachments-and-search).

## `webhooks` — HTTP-рассылка через outbox-реле

Надёжный боковой канал (в отличие от низколатентного realtime-вещания). `OutboxRelay` сливает ожидающие строки outbox в строки `WebhookDelivery` для каждого эндпоинта и рассылает подписанные POST-запросы с доставкой **at-least-once** — экспоненциальный backoff при сбое, терминальное состояние dead-letter после `max_attempts` и авто-отключение эндпоинта после `disable_after_failures` подряд идущих мёртвых доставок.

```php
'webhooks' => [
    'timeout' => env('CHATOM_WEBHOOK_TIMEOUT', 10),
    'max_attempts' => env('CHATOM_WEBHOOK_MAX_ATTEMPTS', 5),
    'backoff' => [10, 30, 60, 300],
    'disable_after_failures' => env('CHATOM_WEBHOOK_DISABLE_AFTER', 10),
    'retention_days' => env('CHATOM_WEBHOOK_RETENTION_DAYS', 30),
],
```

| Ключ | По умолчанию | Env | Назначение |
| --- | --- | --- | --- |
| `webhooks.timeout` | `10` | `CHATOM_WEBHOOK_TIMEOUT` | HTTP-таймаут (секунды) для одного POST-запроса доставки. |
| `webhooks.max_attempts` | `5` | `CHATOM_WEBHOOK_MAX_ATTEMPTS` | Всего попыток, прежде чем доставка паркуется как мёртвая (DLQ). |
| `webhooks.backoff` | `[10, 30, 60, 300]` | — | Задержка на повтор (секунды), индексируемая по только что провалившейся **1-индексированной** попытке; последняя запись ограничивает дальнейшие повторы. |
| `webhooks.disable_after_failures` | `10` | `CHATOM_WEBHOOK_DISABLE_AFTER` | Сколько подряд идущих сбоев эндпоинта выключают `is_active` (circuit breaker). |
| `webhooks.retention_days` | `30` | `CHATOM_WEBHOOK_RETENTION_DAYS` | Возраст (дни), старше которого разосланные строки outbox и терминальные (`delivered`/`dead`) доставки вычищаются командой `chatom:prune`. |

`Config::webhookBackoff($attempt)` возвращает задержку для только что провалившейся попытки; как только номер попытки превышает длину списка, последняя запись повторяется. Пустой массив `backoff` даёт `0` (немедленный повтор).

```php
'webhooks' => [
    'timeout' => 5,
    'max_attempts' => 8,
    'backoff' => [5, 15, 60, 300, 900],
    'disable_after_failures' => 20,
    'retention_days' => 14,
],
```

::: tip Запланируйте воркеры
Доставка вебхуков происходит только когда запускается `chatom:relay`, а очистка — когда запускается `chatom:prune`. Запланируйте оба (relay часто, prune ежедневно). См. [Вебхуки и outbox](/ru/realtime/webhooks) и [События и консольные команды](/ru/reference/events-and-commands).
:::

## `pagination` — границы курсора

Все list-эндпоинты пагинируются курсором.

```php
'pagination' => [
    'default_limit' => 50,
    'max_limit' => 100,
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `pagination.default_limit` | `50` | Размер страницы, когда запрос его опускает. |
| `pagination.max_limit` | `100` | Жёсткая верхняя граница; больший запрошенный лимит обрезается до неё. |

## `extra_data` — JSONB-лазейка

Глобальный переключатель для колонки `extra_data` типа JSONB, добавляемой в таблицы chatom — построчная лазейка для специфичных для приложения полей без форка схемы.

```php
'extra_data' => [
    'enabled' => true,
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `extra_data.enabled` | `true` | Когда `false`, миграции пропускают колонку `extra_data`. |

::: warning Решайте на этапе миграции
`ChatomSchema` добавляет колонку только когда это включено, так что фактически это решение **на этапе миграции** для панели по умолчанию. Панели могут переключать фичу `extra_data` независимо (по умолчанию она включена для каждой панели через `Panel::featureEnabled('extra_data')`).
:::

## `messages` — нормализация тела сообщения {#messages-message-body-normalisation}

```php
'messages' => [
    'max_length' => 4000,
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `messages.max_length` | `4000` | Максимальная длина тела (символы, `mb_strlen`), контролируемая `NormalizeContent`. `0` отключает лимит. |

`NormalizeContent` читает это через панель: `$panel->settingValue('messages.max_length', 4000)`, что сначала разрешает настройку уровня панели `setting('messages.max_length', …)`, а иначе откатывается к этому глобальному ключу конфига. Так что панель может ужесточить или ослабить лимит, но это значение — общеприложенческое значение по умолчанию.

```php
'messages' => [
    'max_length' => 0, // без лимита
],
```

## `content_filters` — дешёвая синхронная фильтрация {#content_filters-cheap-synchronous-filtering}

Регистронезависимый блок-лист подстрок, применяемый пайпом `ApplyContentFilters`. Пустой = no-op. Более тяжёлая автомодерация — это аспект *драйвера*, а не флаг конфига.

```php
'content_filters' => [
    'blocklist' => [],
],
```

| Ключ | По умолчанию | Назначение |
| --- | --- | --- |
| `content_filters.blocklist` | `[]` | Регистронезависимые подстроки, отклоняющие тело сообщения. |

```php
'content_filters' => [
    'blocklist' => ['spamword', 'badlink.example'],
],
```

Заблокированное сообщение бросает `MessageRejectedException` (`422`).

## Собираем всё вместе — продакшен `.env`

Распространённое продакшен-переопределение только через переменные окружения (сохраняет `config:cache` нетронутым, без правок файла):

```ini
CHATOM_ROUTE_PREFIX=api/chat
CHATOM_ID_STRATEGY=uuid7
CHATOM_USER_MODEL=App\Models\User

CHATOM_BROADCAST=echo
CHATOM_STORAGE=flysystem
CHATOM_SEARCH=database
CHATOM_PRESENCE=redis
CHATOM_PUSH=null

CHATOM_ATTACHMENTS_DISK=s3

CHATOM_WEBHOOK_TIMEOUT=10
CHATOM_WEBHOOK_MAX_ATTEMPTS=5
CHATOM_WEBHOOK_DISABLE_AFTER=10
CHATOM_WEBHOOK_RETENTION_DAYS=30
```

::: tip Чтение конфига в коде
Всегда читайте конфиг chatom через `Chatom\Support\Config` (`Config::routePrefix()`, `Config::model('message')`, `Config::driver('broadcast')`, `Config::webhookBackoff(2)`, …), а не через сырые вызовы `config('chatom.*')` — одно место владеет именами ключей и типами возвращаемых значений.
:::

## Связанное

- [Установка](./installation) — публикация конфига и миграций, `chatom:install`
- [Быстрый старт](./quick-start) — первый канал и сообщение
- [Панели](/ru/concepts/panels) — переопределения этих настроек для каждого встраивания
- [Справочник Драйверы](/ru/reference/drivers) — контракты broadcast / storage / search / push / presence
- [Вебхуки и outbox](/ru/realtime/webhooks) — блок `webhooks` в действии
- [События и консольные команды](/ru/reference/events-and-commands) — `chatom:install`, `chatom:relay`, `chatom:prune`
